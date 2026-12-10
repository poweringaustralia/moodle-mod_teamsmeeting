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
 * Backup structure step. Teams meetings themselves are not copied: a restored activity creates fresh
 * meetings on first use. Attendance is backed up with user data.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_teamsmeeting_activity_structure_step extends backup_activity_structure_step {

    /**
     * Define structure.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $tm = new backup_nested_element('teamsmeeting', ['id'], [
            'name',
            'intro',
            'introformat',
            'instancetype',
            'welcome',
            'openingtime',
            'closingtime',
            'lobbybypass',
            'allowedpresenters',
            'moderatorrole',
            'allowchat',
            'allowcamera',
            'allowmic',
            'allowreactions',
            'allowrecording',
            'recordautomatically',
            'allowtranscription',
            'passcoderequired',
            'addparticipants',
            'sendinvites',
            'showrecordings',
            'showtranscripts',
            'completionjoin',
            'completionattendance',
            'grade',
            'grademinutes',
            'timecreated',
            'timemodified',
        ]);
        $attendances = new backup_nested_element('attendances');
        $attendance = new backup_nested_element('attendance', ['id'], [
            'userid', 'displayname', 'email', 'role', 'matchmethod', 'matchedby', 'duration', 'firstjoin', 'lastleave',
            'sessionstart', 'sessionend', 'reportid', 'timecreated',
        ]);
        $logs = new backup_nested_element('logs');
        $log = new backup_nested_element('log', ['id'], ['userid', 'ismoderator', 'timecreated']);

        $tm->add_child($attendances);
        $attendances->add_child($attendance);
        $tm->add_child($logs);
        $logs->add_child($log);

        $tm->set_source_table('teamsmeeting', ['id' => backup::VAR_ACTIVITYID]);
        if ($userinfo) {
            $attendance->set_source_table('teamsmeeting_attendance', ['teamsmeetingid' => backup::VAR_PARENTID]);
            $log->set_source_table('teamsmeeting_logs', ['teamsmeetingid' => backup::VAR_PARENTID]);
        }
        $attendance->annotate_ids('user', 'userid');
        $attendance->annotate_ids('user', 'matchedby');
        $log->annotate_ids('user', 'userid');
        $tm->annotate_files('mod_teamsmeeting', 'intro', null);

        return $this->prepare_activity_structure($tm);
    }
}
