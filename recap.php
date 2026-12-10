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
 * Session recap: teacher review and publishing, and the student view with video and quiz.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_teamsmeeting\form\recap_form;
use mod_teamsmeeting\local\access;
use mod_teamsmeeting\local\recap\avatar;
use mod_teamsmeeting\local\recap\manager;

$id = required_param('id', PARAM_INT);
$recapid = required_param('recapid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'teamsmeeting');
$tm = $DB->get_record('teamsmeeting', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/teamsmeeting:viewrecaps', $context);
$recap = $DB->get_record('teamsmeeting_recaps', ['id' => $recapid, 'teamsmeetingid' => $tm->id], '*', MUST_EXIST);
if (!\mod_teamsmeeting\local\course_policy::allows_ai((int)$course->id)) {
    throw new moodle_exception('recapaidisabled', 'mod_teamsmeeting');
}
$canmanage = has_capability('mod/teamsmeeting:managerecaps', $context);
$groupid = (int)$DB->get_field('teamsmeeting_rooms', 'groupid', ['id' => $recap->roomid]);

if (!$canmanage && ($recap->status !== 'published' || !access::can_access_group($cm, $context, $groupid))) {
    throw new moodle_exception('recapnotavailable', 'mod_teamsmeeting');
}

$p = 'mod_teamsmeeting';
$url = new moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $recap->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($recap->title ?: $tm->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->add_body_class('limitedwidth');
$PAGE->navbar->add(get_string('recaps', $p));
$renderer = $PAGE->get_renderer('mod_teamsmeeting');
$PAGE->requires->string_for_js('recapskipvideo', 'mod_teamsmeeting');
$questions = json_decode($recap->questions ?? '[]', true) ?: [];

// Teacher actions.
if ($canmanage && in_array($action, ['regenerate', 'retryvideo', 'unpublish']) && confirm_sesskey()) {
    if ($action === 'regenerate') {
        $DB->update_record('teamsmeeting_recaps', (object)['id' => $recap->id, 'status' => 'pending', 'error' => null,
            'timemodified' => time()]);
        manager::queue_generation($recap->id);
        redirect($url, get_string('recapqueued', $p));
    } else if ($action === 'retryvideo') {
        manager::approve($recap, $tm, $cm, $USER->id);
        redirect($url, get_string('recaprendering', $p));
    } else {
        $DB->update_record('teamsmeeting_recaps', (object)['id' => $recap->id, 'status' => 'review', 'timemodified' => time()]);
        redirect($url);
    }
}

// Review / edit.
if ($canmanage && ($action === 'edit' || $recap->status === 'review')) {
    $avatarwanted = $tm->recapavatar && avatar::is_configured();
    $form = new recap_form($url, ['recap' => $recap, 'cmid' => $cm->id, 'avatar' => $avatarwanted,
        'questions' => max(count($questions) + 2, (int)$tm->recapquestions)]);
    $form->set_data(recap_form::to_form($recap));
    if ($form->is_cancelled()) {
        redirect(new moodle_url('/mod/teamsmeeting/view.php', ['id' => $cm->id]));
    } else if ($data = $form->get_data()) {
        $spokenchanged = recap_form::from_form($recap, $data);
        if (!empty($data->approve)) {
            if ($recap->status === 'published' && !($spokenchanged && $avatarwanted)) {
                $DB->update_record('teamsmeeting_recaps', $recap);
                redirect($url, get_string('changessaved'));
            }
            manager::approve($recap, $tm, $cm, $USER->id);
            redirect($url, get_string($recap->status === 'rendering' ? 'recaprendering' : 'recappublished', $p));
        }
        $DB->update_record('teamsmeeting_recaps', $recap);
        redirect(new moodle_url($url, ['action' => 'edit']), get_string('changessaved'));
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('recapreview', $p));
    echo $renderer->recap_meta($recap, $tm, $cm, true);
    $form->display();
    echo $OUTPUT->footer();
    die();
}

// Student quiz submission.
if ($action === 'submit' && confirm_sesskey() && $recap->status === 'published' && $questions) {
    $answers = optional_param_array('answer', [], PARAM_INT);
    [$score, $max] = manager::score($recap, $answers);
    $DB->insert_record('teamsmeeting_recap_attempts', (object)['recapid' => $recap->id, 'userid' => $USER->id,
        'answers' => json_encode($answers), 'score' => $score, 'maxscore' => $max, 'timecreated' => time()]);
    redirect(new moodle_url($url, ['action' => 'result']));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($recap->title ?: $tm->name));
echo $renderer->recap_meta($recap, $tm, $cm, $canmanage);

if ($recap->status === 'published' || ($canmanage && in_array($recap->status, ['rendering']))) {
    $attempt = null;
    if ($action === 'result') {
        $attempt = $DB->get_records('teamsmeeting_recap_attempts', ['recapid' => $recap->id, 'userid' => $USER->id],
            'timecreated DESC', '*', 0, 1);
        $attempt = $attempt ? reset($attempt) : null;
    }
    echo $renderer->recap_content($recap, $tm, $cm, $context, $attempt);
    if ($canmanage) {
        echo $renderer->recap_results($recap, $course);
    }
}
echo $OUTPUT->footer();
