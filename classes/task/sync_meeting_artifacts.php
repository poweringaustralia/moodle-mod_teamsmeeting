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

namespace mod_teamsmeeting\task;

use mod_teamsmeeting\local\artifact_sync;
use mod_teamsmeeting\local\graph\client;

/**
 * Sync recordings, transcripts, attendance and rosters for recently active meetings.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_meeting_artifacts extends \core\task\scheduled_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_sync', 'mod_teamsmeeting');
    }

    /**
     * Run.
     */
    public function execute() {
        global $DB;
        if (!client::is_configured()) {
            mtrace('mod_teamsmeeting: Graph connection not configured, skipping.');
            return;
        }
        $days = max(1, (int)get_config('mod_teamsmeeting', 'syncwindowdays'));
        $since = time() - $days * DAYSECS;

        // Activities with a room that is current: no schedule, still open, or closed within the window,
        // or joined recently.
        $sql = "SELECT DISTINCT t.*
                  FROM {teamsmeeting} t
                  JOIN {teamsmeeting_rooms} r ON r.teamsmeetingid = t.id
                 WHERE (t.closingtime = 0 OR t.closingtime >= :since1)
                    OR EXISTS (SELECT 1 FROM {teamsmeeting_logs} l WHERE l.teamsmeetingid = t.id AND l.timecreated >= :since2)";
        $instances = $DB->get_records_sql($sql, ['since1' => $since, 'since2' => $since]);

        $sync = new artifact_sync();
        foreach ($instances as $tm) {
            $cm = get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course);
            if (!$cm) {
                continue;
            }
            try {
                $counts = $sync->sync_instance($tm, $cm, true);
                mtrace("mod_teamsmeeting {$tm->id}: " . json_encode($counts));
            } catch (\Throwable $e) {
                mtrace("mod_teamsmeeting {$tm->id}: " . $e->getMessage() .
                    (isset($e->debuginfo) ? ' ' . $e->debuginfo : ''));
            }
        }
    }
}
