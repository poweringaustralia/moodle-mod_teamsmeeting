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

namespace mod_teamsmeeting\local\recap;

use mod_teamsmeeting\task\generate_recap;
use mod_teamsmeeting\task\render_recap_video;

/**
 * Recap lifecycle: pending → generating → review → (rendering →) published; any step may go to failed.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manager {
    /**
     * Create a recap for a newly synced transcript and queue generation.
     *
     * @param \stdClass $tm
     * @param \stdClass $artifact Transcript artifact
     * @return int|null Recap id
     */
    public static function create_for_transcript(\stdClass $tm, \stdClass $artifact): ?int {
        global $DB;
        if (empty($tm->recapenabled) || !generator::is_configured() || $artifact->type !== 'transcript'
                || !\mod_teamsmeeting\local\course_policy::allows_ai((int)$tm->course)) {
            return null;
        }
        if ($DB->record_exists('teamsmeeting_recaps', ['artifactid' => $artifact->id])) {
            return null;
        }
        $id = $DB->insert_record('teamsmeeting_recaps', (object)[
            'teamsmeetingid' => $tm->id,
            'roomid' => $artifact->roomid,
            'artifactid' => $artifact->id,
            'status' => 'pending',
            'sessionstart' => $artifact->timestart,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        self::queue_generation($id);
        return $id;
    }

    /**
     * Queue (re)generation.
     *
     * @param int $recapid
     */
    public static function queue_generation(int $recapid): void {
        $task = new generate_recap();
        $task->set_custom_data(['recapid' => $recapid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Teacher approved: render the avatar video if wanted, otherwise publish now.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param int $userid Approving teacher
     */
    public static function approve(\stdClass $recap, \stdClass $tm, $cm, int $userid): void {
        global $DB;
        $recap->publishedby = $userid;
        if ($tm->recapavatar && avatar::is_configured()) {
            $recap->status = 'rendering';
            $recap->videos = null;
            $recap->error = null;
            $recap->timemodified = time();
            $DB->update_record('teamsmeeting_recaps', $recap);
            $fs = get_file_storage();
            $fs->delete_area_files(\context_module::instance($cm->id)->id, 'mod_teamsmeeting', 'recapvideo', $recap->id);
            self::queue_render($recap->id, 0);
        } else {
            self::publish($recap, $tm, $cm);
        }
    }

    /**
     * Queue a render/poll step.
     *
     * @param int $recapid
     * @param int $delay Seconds
     */
    public static function queue_render(int $recapid, int $delay): void {
        $task = new render_recap_video();
        $task->set_custom_data(['recapid' => $recapid]);
        if ($delay) {
            $task->set_next_run_time(time() + $delay);
        }
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Mark as published and notify participants.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     */
    public static function publish(\stdClass $recap, \stdClass $tm, $cm): void {
        global $DB;
        $first = empty($recap->timepublished);
        $recap->status = 'published';
        $recap->timepublished = $recap->timepublished ?: time();
        $recap->error = null;
        $recap->timemodified = time();
        $DB->update_record('teamsmeeting_recaps', $recap);
        if ($first && $tm->recapnotify !== 'none') {
            self::notify_participants($recap, $tm, $cm);
        }
    }

    /**
     * Record a failure and tell the teachers.
     *
     * @param int $recapid
     * @param string $message
     */
    public static function fail(int $recapid, string $message): void {
        global $DB;
        $DB->update_record('teamsmeeting_recaps', (object)['id' => $recapid, 'status' => 'failed',
            'error' => \core_text::substr($message, 0, 2000), 'timemodified' => time()]);
    }

    /**
     * Users who should receive the recap: everyone who can view it in the room's group, or only absentees.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @return \stdClass[]
     */
    public static function recipients(\stdClass $recap, \stdClass $tm, $cm): array {
        global $DB;
        $context = \context_module::instance($cm->id);
        $groupid = (int)$DB->get_field('teamsmeeting_rooms', 'groupid', ['id' => $recap->roomid]);
        $users = get_enrolled_users($context, 'mod/teamsmeeting:viewrecaps', $groupid, 'u.*', null, 0, 0, true);
        if ($tm->recapnotify === 'absent') {
            // Attended = appears in an attendance report for this room within 3 hours of the transcript start.
            $present = $DB->get_fieldset_select('teamsmeeting_attendance', 'DISTINCT userid',
                'roomid = :room AND userid IS NOT NULL AND sessionstart BETWEEN :a AND :b',
                ['room' => $recap->roomid, 'a' => $recap->sessionstart - 3 * HOURSECS, 'b' => $recap->sessionstart + 3 * HOURSECS]);
            $users = array_diff_key($users, array_flip($present));
        }
        return $users;
    }

    /**
     * Send the "recap published" notification.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     */
    protected static function notify_participants(\stdClass $recap, \stdClass $tm, $cm): void {
        $url = new \moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $recap->id]);
        $a = (object)['name' => format_string($tm->name), 'title' => format_string($recap->title), 'url' => $url->out(false)];
        foreach (self::recipients($recap, $tm, $cm) as $user) {
            $message = new \core\message\message();
            $message->component = 'mod_teamsmeeting';
            $message->name = 'recappublished';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->courseid = $tm->course;
            $message->subject = get_string('recapnotifysubject', 'mod_teamsmeeting', $a);
            $message->fullmessage = get_string('recapnotifybody', 'mod_teamsmeeting', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $a->title;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = $a->title;
            message_send($message);
        }
    }

    /**
     * Tell the teachers a draft is waiting for review (or failed).
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param string $stringkey recapreviewsubject or recapfailedsubject
     */
    public static function notify_teachers(\stdClass $recap, \stdClass $tm, $cm, string $stringkey = 'recapreviewsubject'): void {
        $context = \context_module::instance($cm->id);
        $url = new \moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $recap->id]);
        $a = (object)['name' => format_string($tm->name), 'url' => $url->out(false)];
        foreach (get_users_by_capability($context, 'mod/teamsmeeting:managerecaps', 'u.*') as $user) {
            $message = new \core\message\message();
            $message->component = 'mod_teamsmeeting';
            $message->name = 'recapready';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->courseid = $tm->course;
            $message->subject = get_string($stringkey, 'mod_teamsmeeting', $a);
            $message->fullmessage = get_string($stringkey . '_body', 'mod_teamsmeeting', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = format_string($tm->name);
            message_send($message);
        }
    }

    /**
     * Grade a quiz submission.
     *
     * @param \stdClass $recap
     * @param array $answers question index => option index
     * @return array [score, max]
     */
    public static function score(\stdClass $recap, array $answers): array {
        $questions = json_decode($recap->questions ?? '[]', true) ?: [];
        $score = 0;
        foreach ($questions as $i => $q) {
            if (isset($answers[$i]) && (int)$answers[$i] === (int)$q['correct']) {
                $score++;
            }
        }
        return [$score, count($questions)];
    }
}
