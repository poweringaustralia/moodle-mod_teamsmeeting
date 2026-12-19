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
 * Activity page: meeting status, join button, meeting details and recordings.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_teamsmeeting\local\access;
use mod_teamsmeeting\local\artifact_sync;
use mod_teamsmeeting\local\graph\client;
use mod_teamsmeeting\local\options;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'teamsmeeting');
$tm = $DB->get_record('teamsmeeting', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/teamsmeeting:view', $context);

$url = new moodle_url('/mod/teamsmeeting/view.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($tm->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->add_body_class('limitedwidth');

// Teacher actions on recordings (BBB "manage recordings").
if ($action && confirm_sesskey()) {
    require_capability('mod/teamsmeeting:managerecordings', $context);
    if ($action === 'sync') {
        try {
            (new artifact_sync())->sync_instance($tm, $cm, true);
            \core\notification::success(get_string('syncdone', 'mod_teamsmeeting'));
        } catch (moodle_exception $e) {
            \core\notification::error($e->getMessage());
        }
    } else if ($action === 'toggle') {
        $artifactid = required_param('artifact', PARAM_INT);
        $a = $DB->get_record('teamsmeeting_artifacts', ['id' => $artifactid, 'teamsmeetingid' => $tm->id], '*', MUST_EXIST);
        $DB->set_field('teamsmeeting_artifacts', 'visible', $a->visible ? 0 : 1, ['id' => $a->id]);
    } else if ($action === 'rename') {
        $artifactid = required_param('artifact', PARAM_INT);
        $name = required_param('name', PARAM_TEXT);
        $DB->get_record('teamsmeeting_artifacts', ['id' => $artifactid, 'teamsmeetingid' => $tm->id], 'id', MUST_EXIST);
        $DB->set_field('teamsmeeting_artifacts', 'name', core_text::substr(trim($name), 0, 255), ['id' => $artifactid]);
    }
    redirect($url);
}

// Viewing events and completion.
$event = \mod_teamsmeeting\event\course_module_viewed::create(['objectid' => $tm->id, 'context' => $context]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('teamsmeeting', $tm);
$event->trigger();
(new completion_info($course))->set_module_viewed($cm);

$groupid = access::room_group($cm);
$state = access::state($tm, $context);
$renderer = $PAGE->get_renderer('mod_teamsmeeting');

echo $OUTPUT->header();

if (!client::is_configured()) {
    echo $OUTPUT->notification(get_string('notconfigured', 'mod_teamsmeeting'), 'warning');
}

if ((int)$tm->instancetype !== options::TYPE_RECORDINGS_ONLY) {
    if (groups_get_activity_groupmode($cm) != NOGROUPS) {
        echo groups_print_activity_menu($cm, $url, true);
    }
    $room = $DB->get_record('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id, 'groupid' => $groupid]);
    echo $renderer->meeting_panel($tm, $cm, $context, $state, $room ?: null, $groupid);
}

if ((int)$tm->instancetype !== options::TYPE_MEETING_ONLY && has_capability('mod/teamsmeeting:viewrecordings', $context)) {
    echo $renderer->recordings_panel($tm, $cm, $context);
}

if (has_capability('mod/teamsmeeting:viewrecaps', $context)) {
    echo $renderer->recaps_panel($tm, $cm, $context);
}

echo $OUTPUT->footer();
