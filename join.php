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
 * Join: create the room if needed, log the join, then hand the user to Teams.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_teamsmeeting\local\access;
use mod_teamsmeeting\local\meeting_service;

$id = required_param('id', PARAM_INT);
$groupid = optional_param('group', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'teamsmeeting');
$tm = $DB->get_record('teamsmeeting', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
require_sesskey();
$context = context_module::instance($cm->id);
require_capability('mod/teamsmeeting:join', $context);

$PAGE->set_url(new moodle_url('/mod/teamsmeeting/join.php', ['id' => $cm->id]));
$viewurl = new moodle_url('/mod/teamsmeeting/view.php', ['id' => $cm->id]);

if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS) {
    $groupid = 0;
}
// The group must be one of this activity's groups (this course, and its grouping when one is set). Membership alone is
// not enough: a learner's group in another course would otherwise get a room here, named after that group.
if ($groupid && !array_key_exists($groupid, groups_get_all_groups($course->id, 0, $cm->groupingid, 'g.id'))) {
    throw new moodle_exception('nogroupaccess', 'mod_teamsmeeting', $viewurl);
}
if (!access::can_access_group($cm, $context, $groupid) || (groups_get_activity_groupmode($cm) == SEPARATEGROUPS && !$groupid)) {
    throw new moodle_exception('nogroupaccess', 'mod_teamsmeeting', $viewurl);
}
if (!access::can_join_now($tm, $context)) {
    redirect($viewurl, get_string('cannotjoinnow', 'mod_teamsmeeting'), null, \core\output\notification::NOTIFY_WARNING);
}

try {
    $room = (new meeting_service())->ensure_room($tm, $cm, $groupid);
} catch (moodle_exception $e) {
    redirect($viewurl, get_string('joinfailed', 'mod_teamsmeeting', $e->getMessage()), null,
        \core\output\notification::NOTIFY_ERROR);
}

$ismoderator = has_capability('mod/teamsmeeting:moderate', $context);
$DB->insert_record('teamsmeeting_logs', (object)[
    'teamsmeetingid' => $tm->id,
    'roomid' => $room->id,
    'userid' => $USER->id,
    'ismoderator' => $ismoderator ? 1 : 0,
    'timecreated' => time(),
]);

\mod_teamsmeeting\event\meeting_joined::create([
    'context' => $context,
    'objectid' => $tm->id,
    'other' => ['groupid' => $groupid, 'moderator' => $ismoderator],
])->trigger();

$completion = new completion_info($course);
if ($completion->is_enabled($cm) && $tm->completionjoin) {
    $completion->update_state($cm, COMPLETION_COMPLETE);
}

// The Teams join link opens the desktop/mobile app or the web client and signs the user in with their Microsoft account.
redirect(new moodle_url($room->joinurl));
