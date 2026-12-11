<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_teamsmeeting\local;

use mod_teamsmeeting\local\graph\client;
use mod_teamsmeeting\local\graph\graph_exception;

/**
 * Pulls recordings, transcripts and attendance reports from Graph, and keeps the meeting roster current.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class artifact_sync {
    /** @var client */
    protected client $graph;

    /**
     * Constructor.
     *
     * @param client|null $graph
     */
    public function __construct(?client $graph = null) {
        $this->graph = $graph ?? new client();
    }

    /**
     * Sync one activity.
     *
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param bool $roster Also push roster changes to Teams.
     * @return array Counts: recordings, transcripts, attendance.
     */
    public function sync_instance(\stdClass $tm, $cm, bool $roster = false): array {
        global $DB;
        $counts = ['recordings' => 0, 'transcripts' => 0, 'attendance' => 0];
        if ($roster && (int)$tm->instancetype !== options::TYPE_RECORDINGS_ONLY) {
            (new meeting_service($this->graph))->update_rooms($tm, $cm, true);
        }
        $touchedusers = [];
        foreach ($DB->get_records('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id]) as $room) {
            $base = "/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid);
            if (get_config('mod_teamsmeeting', 'syncrecordings') && (int)$tm->instancetype !== options::TYPE_MEETING_ONLY) {
                $counts['recordings'] += $this->sync_artifacts($tm, $room, 'recording', "$base/recordings");
                $counts['transcripts'] += $this->sync_artifacts($tm, $room, 'transcript', "$base/transcripts");
            }
            if (get_config('mod_teamsmeeting', 'syncattendance')) {
                $users = $this->sync_attendance($tm, $room, $base);
                $counts['attendance'] += count($users);
                $touchedusers += array_flip($users);
            }
            $DB->set_field('teamsmeeting_rooms', 'lastsync', time(), ['id' => $room->id]);
        }
        if ($touchedusers) {
            $this->update_completion_and_grades($tm, $cm, array_keys($touchedusers));
        }
        return $counts;
    }

    /**
     * Upsert recordings or transcripts.
     *
     * @param \stdClass $tm
     * @param \stdClass $room
     * @param string $type recording|transcript
     * @param string $path Graph collection path
     * @return int New items.
     */
    protected function sync_artifacts(\stdClass $tm, \stdClass $room, string $type, string $path): int {
        global $DB;
        try {
            $items = $this->graph->get_all($path);
        } catch (graph_exception $e) {
            if ($e->status === 404) {
                return 0;
            }
            throw $e;
        }
        $new = 0;
        foreach ($items as $item) {
            if (empty($item['id'])) {
                continue;
            }
            $graphid = \core_text::substr($item['id'], 0, 255);
            $existing = $DB->get_record('teamsmeeting_artifacts',
                ['roomid' => $room->id, 'type' => $type, 'graphid' => $graphid]);
            $start = !empty($item['createdDateTime']) ? strtotime($item['createdDateTime']) : 0;
            $end = !empty($item['endDateTime']) ? strtotime($item['endDateTime']) : 0;
            if ($existing) {
                if ($existing->timeend != $end) {
                    $DB->update_record('teamsmeeting_artifacts', (object)['id' => $existing->id, 'timeend' => $end]);
                }
                continue;
            }
            $artifact = (object)[
                'teamsmeetingid' => $tm->id,
                'roomid' => $room->id,
                'type' => $type,
                'graphid' => $graphid,
                'name' => null,
                'visible' => 1,
                'timestart' => $start,
                'timeend' => $end,
                'timecreated' => time(),
            ];
            $artifact->id = $DB->insert_record('teamsmeeting_artifacts', $artifact);
            if ($type === 'transcript') {
                \mod_teamsmeeting\local\recap\manager::create_for_transcript($tm, $artifact);
            }
            $new++;
        }
        return $new;
    }

    /**
     * Import attendance reports that have not been imported yet.
     *
     * @param \stdClass $tm
     * @param \stdClass $room
     * @param string $base
     * @return int[] Moodle user ids with new attendance.
     */
    protected function sync_attendance(\stdClass $tm, \stdClass $room, string $base): array {
        global $DB;
        try {
            $reports = $this->graph->get_all("$base/attendanceReports");
        } catch (graph_exception $e) {
            if ($e->status === 404) {
                return [];
            }
            throw $e;
        }
        $userids = [];
        foreach ($reports as $report) {
            $reportid = \core_text::substr($report['id'], 0, 255);
            if ($DB->record_exists('teamsmeeting_attendance', ['roomid' => $room->id, 'reportid' => $reportid])) {
                continue;
            }
            $records = $this->graph->get_all("$base/attendanceReports/" . rawurlencode($report['id']) . '/attendanceRecords');
            $emails = array_map(fn($r) => \core_text::strtolower((string)($r['emailAddress'] ?? '')), $records);
            $map = identity::users_for_upns($emails);
            $sessionstart = !empty($report['meetingStartDateTime']) ? strtotime($report['meetingStartDateTime']) : 0;
            $sessionend = !empty($report['meetingEndDateTime']) ? strtotime($report['meetingEndDateTime']) : 0;

            $rows = [];
            foreach ($records as $r) {
                $email = \core_text::strtolower((string)($r['emailAddress'] ?? ''));
                $joins = $leaves = [];
                foreach ($r['attendanceIntervals'] ?? [] as $i) {
                    if (!empty($i['joinDateTime'])) {
                        $joins[] = strtotime($i['joinDateTime']);
                    }
                    if (!empty($i['leaveDateTime'])) {
                        $leaves[] = strtotime($i['leaveDateTime']);
                    }
                }
                $userid = $map[$email] ?? null;
                $rows[] = (object)[
                    'teamsmeetingid' => $tm->id,
                    'roomid' => $room->id,
                    'reportid' => $reportid,
                    'userid' => $userid,
                    'displayname' => \core_text::substr((string)($r['identity']['displayName'] ?? ''), 0, 255),
                    'email' => \core_text::substr($email, 0, 255),
                    'role' => \core_text::substr((string)($r['role'] ?? ''), 0, 40),
                    'matchmethod' => $userid ? 'email' : null,
                    'duration' => (int)($r['totalAttendanceInSeconds'] ?? 0),
                    'firstjoin' => $joins ? min($joins) : 0,
                    'lastleave' => $leaves ? max($leaves) : 0,
                    'sessionstart' => $sessionstart,
                    'sessionend' => $sessionend,
                    'timecreated' => time(),
                ];
                if ($userid) {
                    $userids[] = $userid;
                }
            }
            if ($rows) {
                $DB->insert_records('teamsmeeting_attendance', $rows);
                // Anonymous attendees: match typed names to learners who clicked the Moodle join link.
                $userids = array_merge($userids, attendance_matcher::match_report((int)$tm->id, (int)$room->id, $reportid));
            } else {
                // Remember empty reports so we don't fetch them again.
                $DB->insert_record('teamsmeeting_attendance', (object)['teamsmeetingid' => $tm->id, 'roomid' => $room->id,
                    'reportid' => $reportid, 'sessionstart' => $sessionstart, 'sessionend' => $sessionend,
                    'timecreated' => time()]);
            }
        }
        return array_values(array_unique($userids));
    }

    /**
     * Recalculate completion and attendance grades for affected users.
     *
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param int[] $userids
     */
    public static function update_completion_and_grades(\stdClass $tm, $cm, array $userids): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/teamsmeeting/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $course = get_course($tm->course);
        $completion = new \completion_info($course);
        $cminfo = get_fast_modinfo($course)->get_cm($cm->id);
        foreach ($userids as $userid) {
            if (!empty($tm->grade)) {
                teamsmeeting_update_grades($tm, $userid);
            }
            if ($completion->is_enabled($cminfo) && $tm->completionattendance) {
                $completion->update_state($cminfo, COMPLETION_UNKNOWN, $userid);
            }
        }
    }
}
