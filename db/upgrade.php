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
 * Upgrade steps.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_teamsmeeting_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026121000) {
        // Record how anonymous Teams attendees were matched to Moodle users.
        $table = new xmldb_table('teamsmeeting_attendance');
        $fields = [
            new xmldb_field('matchmethod', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'role'),
            new xmldb_field('matchedby', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'matchmethod'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        // Records matched before this version were matched by email.
        $DB->set_field_select('teamsmeeting_attendance', 'matchmethod', 'email', 'userid IS NOT NULL AND matchmethod IS NULL');
        upgrade_mod_savepoint(true, 2026121000, 'teamsmeeting');
    }
    if ($oldversion < 2026121001) {
        // Course-level policy for transcription and AI.
        $table = new xmldb_table('teamsmeeting_course');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('allowtranscription', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('allowai', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        // Courses that already use AI recaps keep them: record an explicit "allowed" policy for them.
        $courses = $DB->get_fieldset_sql('SELECT DISTINCT course FROM {teamsmeeting} WHERE recapenabled = 1');
        foreach ($courses as $courseid) {
            $DB->insert_record('teamsmeeting_course', (object)['courseid' => $courseid, 'allowtranscription' => 1,
                'allowai' => 1, 'usermodified' => 0, 'timemodified' => time()]);
        }
        upgrade_mod_savepoint(true, 2026121001, 'teamsmeeting');
    }
    return true;
}
