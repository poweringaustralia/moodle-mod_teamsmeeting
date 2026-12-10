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

use mod_teamsmeeting\local\meeting_service;

/**
 * Push a changed course policy (for example, transcription turned off) to an activity's existing Teams meetings.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class apply_course_policy extends \core\task\adhoc_task {

    /**
     * Run. Failures are rethrown so the task is retried with back-off.
     */
    public function execute() {
        global $DB;
        $tm = $DB->get_record('teamsmeeting', ['id' => (int)$this->get_custom_data()->teamsmeetingid]);
        $cm = $tm ? get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course) : null;
        if (!$cm || !$DB->record_exists('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id])) {
            return;
        }
        (new meeting_service())->update_rooms($tm, $cm, false);
        mtrace("mod_teamsmeeting: course policy applied to Teams meetings of activity {$tm->id}");
    }
}
