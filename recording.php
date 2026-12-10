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
 * Stream a recording or transcript from Graph to an authorised Moodle user.
 *
 * Recordings live in the organizer's OneDrive; students do not need SharePoint permissions because
 * Moodle proxies the content after checking Moodle capabilities and group membership.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.RequireLogin.Missing -- require_login is called below.
define('NO_DEBUG_DISPLAY', true);

require(__DIR__ . '/../../config.php');

use mod_teamsmeeting\local\access;
use mod_teamsmeeting\local\graph\client;

$id = required_param('id', PARAM_INT);
$artifactid = required_param('artifact', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'teamsmeeting');
$tm = $DB->get_record('teamsmeeting', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/teamsmeeting:viewrecordings', $context);

$artifact = $DB->get_record('teamsmeeting_artifacts', ['id' => $artifactid, 'teamsmeetingid' => $tm->id], '*', MUST_EXIST);
$room = $DB->get_record('teamsmeeting_rooms', ['id' => $artifact->roomid], '*', MUST_EXIST);
$canmanage = has_capability('mod/teamsmeeting:managerecordings', $context);

if (!$canmanage) {
    $allowed = $artifact->visible
        && ($artifact->type === 'recording' ? $tm->showrecordings : $tm->showtranscripts)
        && access::can_access_group($cm, $context, (int)$room->groupid);
    if (!$allowed) {
        throw new required_capability_exception($context, 'mod/teamsmeeting:managerecordings', 'nopermissions', '');
    }
}

// Log only the initial request, not every byte-range request the video player makes.
if (empty($_SERVER['HTTP_RANGE']) || preg_match('/^bytes=0-/', $_SERVER['HTTP_RANGE'])) {
    \mod_teamsmeeting\event\recording_viewed::create([
        'context' => $context,
        'objectid' => $artifact->id,
        'other' => ['type' => $artifact->type],
    ])->trigger();
}

$base = "/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid);
$name = clean_filename(($artifact->name ?: $tm->name) . '-' . userdate($artifact->timestart, '%Y%m%d-%H%M'));
if ($artifact->type === 'transcript') {
    (new client())->stream("$base/transcripts/" . rawurlencode($artifact->graphid) . '/content?$format=text/vtt',
        'text/vtt', $name . '.vtt');
} else {
    (new client())->stream("$base/recordings/" . rawurlencode($artifact->graphid) . '/content',
        'video/mp4', $name . '.mp4');
}
die();
