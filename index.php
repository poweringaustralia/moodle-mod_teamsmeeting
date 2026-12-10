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
 * List of Teams meetings in a course.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$course = $DB->get_record('course', ['id' => $id], '*', MUST_EXIST);
require_course_login($course, true);
$PAGE->set_pagelayout('incourse');

\mod_teamsmeeting\event\course_module_instance_list_viewed::create(['context' => context_course::instance($course->id)])
    ->trigger();

$p = 'mod_teamsmeeting';
$PAGE->set_url('/mod/teamsmeeting/index.php', ['id' => $id]);
$PAGE->set_title(format_string($course->shortname) . ': ' . get_string('modulenameplural', $p));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('modulenameplural', $p));
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', $p));

$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = [get_string('name'), get_string('openingtime', $p), get_string('closingtime', $p)];
foreach (get_all_instances_in_course('teamsmeeting', $course) as $tm) {
    $link = html_writer::link(new moodle_url('/mod/teamsmeeting/view.php', ['id' => $tm->coursemodule]),
        format_string($tm->name), $tm->visible ? [] : ['class' => 'dimmed']);
    $table->data[] = [$link, $tm->openingtime ? userdate($tm->openingtime) : '-',
        $tm->closingtime ? userdate($tm->closingtime) : '-'];
}
echo $table->data ? html_writer::table($table) : $OUTPUT->notification(get_string('nonewmodules', 'moodle'), 'info');
echo $OUTPUT->footer();
