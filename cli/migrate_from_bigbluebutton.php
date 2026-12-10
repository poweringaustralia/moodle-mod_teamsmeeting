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
 * Convert BigBlueButton activities into Teams meeting activities, placed directly after each original.
 *
 * Recordings stay on the BigBlueButton server and are not copied.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

[$options, $unrecognised] = cli_get_params([
    'course' => 0, 'all' => false, 'hide-bbb' => false, 'execute' => false, 'help' => false,
], ['c' => 'course', 'h' => 'help']);

if ($options['help'] || (!$options['course'] && !$options['all'])) {
    echo "Convert mod_bigbluebuttonbn activities to mod_teamsmeeting.

Options:
  -c, --course=ID   Only this course
      --all         All courses
      --hide-bbb    Hide the original BigBlueButton activity after converting
      --execute     Make changes (without it, only lists what would be converted)
  -h, --help        Show this help

Example:
  php mod/teamsmeeting/cli/migrate_from_bigbluebutton.php --course=42 --hide-bbb --execute
";
    exit(0);
}
if (!$DB->get_manager()->table_exists('bigbluebuttonbn')) {
    cli_error('mod_bigbluebuttonbn is not installed.');
}

\core\session\manager::set_user(get_admin());
$params = $options['course'] ? ['course' => (int)$options['course']] : [];
$bbbs = $DB->get_records('bigbluebuttonbn', $params, 'course, id');
$done = 0;

foreach ($bbbs as $bbb) {
    $cm = get_coursemodule_from_instance('bigbluebuttonbn', $bbb->id, $bbb->course);
    if (!$cm) {
        continue;
    }
    $already = $DB->record_exists('teamsmeeting', ['course' => $bbb->course, 'name' => $bbb->name,
        'openingtime' => (int)($bbb->openingtime ?? 0)]);
    cli_writeln(sprintf('%s course %d, cm %d: "%s"', $already ? '[skip, exists]' : '[convert]', $bbb->course, $cm->id,
        $bbb->name));
    if ($already || !$options['execute']) {
        continue;
    }

    $course = get_course($bbb->course);
    $data = (object)[
        'modulename' => 'teamsmeeting',
        'course' => $course->id,
        'section' => $DB->get_field('course_sections', 'section', ['id' => $cm->section]),
        'visible' => $cm->visible,
        'visibleoncoursepage' => $cm->visibleoncoursepage ?? 1,
        'groupmode' => $cm->groupmode,
        'groupingid' => $cm->groupingid,
        'availability' => $cm->availability,
        'cmidnumber' => '',
        'name' => $bbb->name,
        'intro' => $bbb->intro,
        'introformat' => $bbb->introformat,
        'showdescription' => $cm->showdescription,
        // BBB types use the same numbering: 0 all, 1 room only, 2 recordings only.
        'instancetype' => (int)($bbb->type ?? 0),
        'welcome' => strip_tags((string)($bbb->welcome ?? '')),
        'openingtime' => (int)($bbb->openingtime ?? 0),
        'closingtime' => (int)($bbb->closingtime ?? 0),
        'lobbybypass' => !empty($bbb->wait) ? 'organizer' : get_config('mod_teamsmeeting', 'default_lobbybypass'),
        'allowedpresenters' => 'roleIsPresenter',
        'moderatorrole' => get_config('mod_teamsmeeting', 'default_moderatorrole') ?: 'coorganizer',
        'allowchat' => !empty($bbb->disablepublicchat) ? 'disabled' : 'enabled',
        'allowcamera' => empty($bbb->disablecam) ? 1 : 0,
        'allowmic' => (empty($bbb->disablemic) && empty($bbb->muteonstart)) ? 1 : 0,
        'allowreactions' => 1,
        'allowrecording' => !empty($bbb->record) ? 1 : 0,
        'recordautomatically' => !empty($bbb->recordallfromstart) ? 1 : 0,
        'allowtranscription' => 1,
        'addparticipants' => 1,
        'showrecordings' => 1,
        'showtranscripts' => 1,
        'completion' => $cm->completion,
        'completionview' => $cm->completionview,
        'completionexpected' => $cm->completionexpected,
        'completionjoin' => 0,
        'completionattendanceenabled' => !empty($bbb->completionattendance) ? 1 : 0,
        'completionattendance' => (int)($bbb->completionattendance ?? 0),
        'grade' => 0,
        'grademinutes' => 60,
    ];
    try {
        $info = add_moduleinfo($data, $course);
        // Place the new activity right after the original.
        $section = $DB->get_record('course_sections', ['id' => $cm->section]);
        $sequence = array_values(array_filter(explode(',', $section->sequence)));
        $next = $sequence[array_search($cm->id, $sequence) + 1] ?? null;
        if ($next && $next != $info->coursemodule) {
            moveto_module(get_coursemodule_from_id('teamsmeeting', $info->coursemodule), $section, $next);
        }
        if ($options['hide-bbb']) {
            set_coursemodule_visible($cm->id, 0);
        }
        cli_writeln("    -> created cm {$info->coursemodule}");
        $done++;
    } catch (Throwable $e) {
        cli_problem('    !! ' . $e->getMessage());
    }
}
cli_writeln($options['execute'] ? "Converted $done activities." : 'Dry run. Add --execute to convert.');
