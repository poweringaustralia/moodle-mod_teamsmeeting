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

use mod_teamsmeeting\local\recap\avatar;
use mod_teamsmeeting\local\recap\manager;

/**
 * Submit avatar clips to Azure Speech, then poll every minute until they are stored and the recap is published.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class render_recap_video extends \core\task\adhoc_task {

    /**
     * Run.
     */
    public function execute() {
        global $DB;
        $recapid = (int)$this->get_custom_data()->recapid;
        $recap = $DB->get_record('teamsmeeting_recaps', ['id' => $recapid]);
        if (!$recap || $recap->status !== 'rendering') {
            return;
        }
        $tm = $DB->get_record('teamsmeeting', ['id' => $recap->teamsmeetingid]);
        $cm = $tm ? get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course) : null;
        if (!$cm) {
            return;
        }
        if (!\mod_teamsmeeting\local\course_policy::allows_ai((int)$tm->course)) {
            // The course stopped allowing AI after this was queued: send nothing to the AI or avatar service.
            manager::fail($recapid, get_string('recapaidisabled', 'mod_teamsmeeting'));
            return;
        }
        $avatar = new avatar();
        try {
            $state = $recap->videos ? json_decode($recap->videos, true) : null;
            if (!$state) {
                $state = $avatar->submit($recap);
                $done = false;
            } else {
                [$state, $done] = $avatar->poll($recap, \context_module::instance($cm->id), $state);
            }
            $DB->set_field('teamsmeeting_recaps', 'videos', json_encode($state), ['id' => $recapid]);
            if ($done) {
                $recap->videos = json_encode($state);
                manager::publish($recap, $tm, $cm);
                mtrace("mod_teamsmeeting: recap {$recapid} video ready and published");
            } else {
                manager::queue_render($recapid, 60);
            }
        } catch (\Throwable $e) {
            $detail = $e->getMessage() . (isset($e->debuginfo) ? ' ' . $e->debuginfo : '');
            manager::fail($recapid, $detail);
            manager::notify_teachers($recap, $tm, $cm, 'recapfailedsubject');
            mtrace("mod_teamsmeeting: recap {$recapid} video failed: $detail");
        }
    }
}
