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

/**
 * Restore structure step.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_teamsmeeting_activity_structure_step extends restore_activity_structure_step {

    /**
     * Define structure.
     *
     * @return array
     */
    protected function define_structure() {
        $paths = [new restore_path_element('teamsmeeting', '/activity/teamsmeeting')];
        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element('teamsmeeting_attendance', '/activity/teamsmeeting/attendances/attendance');
            $paths[] = new restore_path_element('teamsmeeting_log', '/activity/teamsmeeting/logs/log');
        }
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore the activity row.
     *
     * @param array $data
     */
    protected function process_teamsmeeting($data) {
        global $DB;
        $data = (object)$data;
        $data->course = $this->get_courseid();
        $data->openingtime = $this->apply_date_offset($data->openingtime);
        $data->closingtime = $this->apply_date_offset($data->closingtime);
        $data->timemodified = time();
        if ($data->grade < 0) {
            $data->grade = -($this->get_mappingid('scale', abs($data->grade)));
        }
        \mod_teamsmeeting\local\course_policy::enforce($data);
        $newid = $DB->insert_record('teamsmeeting', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restore attendance. Rooms are not restored, so roomid is set to 0 (historic data).
     *
     * @param array $data
     */
    protected function process_teamsmeeting_attendance($data) {
        global $DB;
        $data = (object)$data;
        $data->teamsmeetingid = $this->get_new_parentid('teamsmeeting');
        $data->roomid = 0;
        $data->userid = $data->userid ? $this->get_mappingid('user', $data->userid) : null;
        $data->matchedby = !empty($data->matchedby) ? ($this->get_mappingid('user', $data->matchedby) ?: null) : null;
        $DB->insert_record('teamsmeeting_attendance', $data);
    }

    /**
     * Restore join logs.
     *
     * @param array $data
     */
    protected function process_teamsmeeting_log($data) {
        global $DB;
        $data = (object)$data;
        $data->teamsmeetingid = $this->get_new_parentid('teamsmeeting');
        $data->roomid = 0;
        $data->userid = $this->get_mappingid('user', $data->userid);
        if ($data->userid) {
            $DB->insert_record('teamsmeeting_logs', $data);
        }
    }

    /**
     * Files.
     */
    protected function after_execute() {
        $this->add_related_files('mod_teamsmeeting', 'intro', null);
    }
}
