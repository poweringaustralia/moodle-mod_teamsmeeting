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
 * Course policy page: whether Teams meetings in this course may be transcribed, and whether AI recaps may be used.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_teamsmeeting\form\course_policy_form;
use mod_teamsmeeting\local\course_policy;

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($course->id);
require_capability('mod/teamsmeeting:managecoursepolicy', $context);

$p = 'mod_teamsmeeting';
$url = new moodle_url('/mod/teamsmeeting/coursepolicy.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('coursepolicy', $p));
$PAGE->set_heading(format_string($course->fullname));

$policy = course_policy::get($course->id);
$hasrecaps = $DB->record_exists_sql('SELECT 1 FROM {teamsmeeting_recaps} r JOIN {teamsmeeting} t ON t.id = r.teamsmeetingid
                                      WHERE t.course = ?', [$course->id]);
$form = new course_policy_form($url, ['courseid' => $course->id, 'hasrecaps' => $hasrecaps]);
$form->set_data(['allowtranscription' => $policy->allowtranscription, 'allowai' => $policy->allowai]);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/course/view.php', ['id' => $course->id]));
} else if ($data = $form->get_data()) {
    $changed = course_policy::set($course->id, (bool)$data->allowtranscription, (bool)$data->allowai,
        !empty($data->deleterecaps));
    redirect($url, get_string('policysaved', $p, $changed), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('coursepolicy', $p));
echo html_writer::div(get_string('coursepolicy_desc', $p), 'mb-3');
if ($policy->explicit && $policy->usermodified && ($who = core_user::get_user($policy->usermodified))) {
    echo html_writer::div(get_string('policylastchanged', $p, (object)['name' => fullname($who),
        'date' => userdate($policy->timemodified)]), 'text-muted mb-3');
} else if (!$policy->explicit) {
    echo $OUTPUT->notification(get_string('policydefault', $p), 'info');
}
if (!get_config($p, 'enablerecaps')) {
    echo $OUTPUT->notification(get_string('policyrecapsoffsite', $p), 'info');
}
$form->display();
echo $OUTPUT->footer();
