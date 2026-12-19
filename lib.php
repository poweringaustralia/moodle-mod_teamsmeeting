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
 * Library functions for mod_teamsmeeting.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_teamsmeeting\local\graph\client;
use mod_teamsmeeting\local\graph\graph_exception;
use mod_teamsmeeting\local\meeting_service;
use mod_teamsmeeting\local\options;

/**
 * Supported features.
 *
 * @param string $feature
 * @return mixed
 */
function teamsmeeting_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_BACKUP_MOODLE2:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_COMPLETION_HAS_RULES:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_GRADE_OUTCOMES:
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_COMMUNICATION;
        default:
            return null;
    }
}

/**
 * Normalise form data before saving.
 *
 * @param stdClass $data
 */
function teamsmeeting_normalise(stdClass $data): void {
    foreach (['allowcamera', 'allowmic', 'allowreactions', 'allowrecording', 'recordautomatically',
              'allowtranscription', 'passcoderequired', 'addparticipants', 'sendinvites', 'showrecordings',
              'showtranscripts', 'completionjoin', 'recapenabled', 'recapavatar'] as $flag) {
        $data->$flag = empty($data->$flag) ? 0 : 1;
    }
    if (empty($data->completionattendanceenabled)) {
        $data->completionattendance = 0;
    }
    $data->openingtime = $data->openingtime ?? 0;
    $data->closingtime = $data->closingtime ?? 0;
    if (is_array($data->welcome ?? null)) {
        $data->welcome = $data->welcome['text'];
    }
    if ((int)$data->instancetype === options::TYPE_RECORDINGS_ONLY) {
        $data->sendinvites = 0;
    }
    if (empty($data->allowtranscription)) {
        $data->recapenabled = 0;
    }
    $data->recapquestions = max(1, min(10, (int)($data->recapquestions ?? 5)));
    // The recap section is only on the form when recaps are enabled site-wide, so the field may be missing.
    $notify = $data->recapnotify ?? 'all';
    $data->recapnotify = in_array($notify, ['all', 'absent', 'none'], true) ? $notify : 'all';
    // The course's transcription and AI policy always wins over the activity settings.
    \mod_teamsmeeting\local\course_policy::enforce($data);
}

/**
 * Create the activity and its Teams meeting.
 *
 * @param stdClass $data
 * @param mod_teamsmeeting_mod_form|null $mform
 * @return int
 */
function teamsmeeting_add_instance($data, $mform = null) {
    global $DB;
    teamsmeeting_normalise($data);
    $data->timecreated = $data->timemodified = time();
    $data->id = $DB->insert_record('teamsmeeting', $data);

    teamsmeeting_set_events($data, $data->coursemodule);
    teamsmeeting_grade_item_update($data);

    // Create the whole-course meeting now so the link is ready (group rooms are created on first join).
    // Core links the course module to this instance only after add_instance() returns, so
    // get_coursemodule_from_id() can't find it yet: read the raw course_modules row instead.
    $cm = $DB->get_record('course_modules', ['id' => $data->coursemodule], '*', MUST_EXIST);
    $cm->instance = $data->id;
    $cm->modname = 'teamsmeeting';
    if ((int)$data->instancetype !== options::TYPE_RECORDINGS_ONLY && client::is_configured()
            && groups_get_activity_groupmode($cm) != SEPARATEGROUPS) {
        try {
            (new meeting_service())->ensure_room($DB->get_record('teamsmeeting', ['id' => $data->id]), $cm, 0);
        } catch (moodle_exception $e) {
            // Don't block saving the activity; the meeting is created on first join instead.
            \core\notification::warning(get_string('meetingcreatelater', 'mod_teamsmeeting', $e->getMessage()));
        }
    }

    $completiontimeexpected = !empty($data->completionexpected) ? $data->completionexpected : null;
    \core_completion\api::update_completion_date_event($data->coursemodule, 'teamsmeeting', $data->id,
        $completiontimeexpected);
    return $data->id;
}

/**
 * Update the activity and push changes to Teams.
 *
 * @param stdClass $data
 * @param mod_teamsmeeting_mod_form|null $mform
 * @return bool
 */
function teamsmeeting_update_instance($data, $mform = null) {
    global $DB;
    teamsmeeting_normalise($data);
    $data->id = $data->instance;
    $data->timemodified = time();
    $DB->update_record('teamsmeeting', $data);

    teamsmeeting_set_events($data, $data->coursemodule);
    teamsmeeting_grade_item_update($data);
    teamsmeeting_update_grades($DB->get_record('teamsmeeting', ['id' => $data->id]));

    if (client::is_configured()) {
        $cm = get_coursemodule_from_id('teamsmeeting', $data->coursemodule, 0, false, MUST_EXIST);
        try {
            (new meeting_service())->update_rooms($DB->get_record('teamsmeeting', ['id' => $data->id]), $cm);
        } catch (moodle_exception $e) {
            \core\notification::warning(get_string('meetingupdatefailed', 'mod_teamsmeeting', $e->getMessage()));
        }
    }

    $completiontimeexpected = !empty($data->completionexpected) ? $data->completionexpected : null;
    \core_completion\api::update_completion_date_event($data->coursemodule, 'teamsmeeting', $data->id,
        $completiontimeexpected);
    return true;
}

/**
 * Delete the activity, cancel its Teams meetings and remove local data.
 *
 * @param int $id
 * @return bool
 */
function teamsmeeting_delete_instance($id) {
    global $DB;
    if (!$tm = $DB->get_record('teamsmeeting', ['id' => $id])) {
        return false;
    }
    if (client::is_configured()) {
        try {
            (new meeting_service())->delete_rooms($tm);
        } catch (moodle_exception $e) {
            debugging('mod_teamsmeeting: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
    $recapids = $DB->get_fieldset_select('teamsmeeting_recaps', 'id', 'teamsmeetingid = ?', [$id]);
    if ($recapids) {
        $DB->delete_records_list('teamsmeeting_recap_attempts', 'recapid', $recapids);
    }
    foreach (['teamsmeeting_recaps', 'teamsmeeting_logs', 'teamsmeeting_attendance', 'teamsmeeting_artifacts',
              'teamsmeeting_rooms'] as $t) {
        $DB->delete_records($t, ['teamsmeetingid' => $id]);
    }
    $DB->delete_records('event', ['modulename' => 'teamsmeeting', 'instance' => $id]);
    teamsmeeting_grade_item_delete($tm);
    $DB->delete_records('teamsmeeting', ['id' => $id]);
    return true;
}

/**
 * Create/update the course calendar event for the meeting start.
 *
 * @param stdClass $tm
 * @param int $cmid
 */
function teamsmeeting_set_events(stdClass $tm, int $cmid): void {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/calendar/lib.php');
    $existing = $DB->get_record('event', ['modulename' => 'teamsmeeting', 'instance' => $tm->id,
        'eventtype' => 'meeting_start']);
    if (empty($tm->openingtime) || (int)$tm->instancetype === options::TYPE_RECORDINGS_ONLY) {
        if ($existing) {
            calendar_event::load($existing)->delete();
        }
        return;
    }
    $event = (object)[
        'name' => get_string('calendarstarts', 'mod_teamsmeeting', $tm->name),
        'description' => format_module_intro('teamsmeeting', $tm, $cmid, false),
        'format' => FORMAT_HTML,
        'courseid' => $tm->course,
        'groupid' => 0,
        'userid' => 0,
        'modulename' => 'teamsmeeting',
        'instance' => $tm->id,
        'eventtype' => 'meeting_start',
        'type' => CALENDAR_EVENT_TYPE_ACTION,
        'timestart' => $tm->openingtime,
        'timesort' => $tm->openingtime,
        'timeduration' => $tm->closingtime > $tm->openingtime ? $tm->closingtime - $tm->openingtime : 0,
        'visible' => instance_is_visible('teamsmeeting', $tm),
    ];
    if ($existing) {
        $event->id = $existing->id;
        calendar_event::load($existing)->update($event, false);
    } else {
        calendar_event::create($event, false);
    }
}

/**
 * Refresh calendar events (called by Moodle when resetting events).
 *
 * @param int $courseid
 * @param stdClass|null $instance
 * @param stdClass|null $cm
 * @return bool
 */
function teamsmeeting_refresh_events($courseid = 0, $instance = null, $cm = null) {
    global $DB;
    $records = $instance ? [$instance] : $DB->get_records('teamsmeeting', $courseid ? ['course' => $courseid] : []);
    foreach ($records as $tm) {
        $cm = get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course);
        if ($cm) {
            teamsmeeting_set_events($tm, $cm->id);
        }
    }
    return true;
}

/**
 * Action event shown on the dashboard timeline.
 *
 * @param calendar_event $event
 * @param \core_calendar\action_factory $factory
 * @param int $userid
 * @return \core_calendar\local\event\entities\action_interface|null
 */
function mod_teamsmeeting_core_calendar_provide_event_action(calendar_event $event,
        \core_calendar\action_factory $factory, $userid = 0) {
    global $USER;
    $userid = $userid ?: $USER->id;
    $cm = get_fast_modinfo($event->courseid, $userid)->instances['teamsmeeting'][$event->instance] ?? null;
    if (!$cm || !$cm->uservisible) {
        return null;
    }
    $end = $event->timestart + max($event->timeduration, HOURSECS);
    if (time() > $end) {
        return null;
    }
    return $factory->create_instance(get_string('joinmeeting', 'mod_teamsmeeting'),
        new moodle_url('/mod/teamsmeeting/view.php', ['id' => $cm->id]), 1,
        time() >= $event->timestart - 15 * MINSECS);
}

/**
 * Info for the course page (custom completion rule descriptions).
 *
 * @param stdClass $coursemodule
 * @return cached_cm_info|false
 */
function teamsmeeting_get_coursemodule_info($coursemodule) {
    global $DB;
    $tm = $DB->get_record('teamsmeeting', ['id' => $coursemodule->instance],
        'id, name, intro, introformat, completionjoin, completionattendance');
    if (!$tm) {
        return false;
    }
    $info = new cached_cm_info();
    $info->name = $tm->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('teamsmeeting', $tm, $coursemodule->id, false);
    }
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionjoin'] = $tm->completionjoin;
        $info->customdata['customcompletionrules']['completionattendance'] = $tm->completionattendance;
    }
    return $info;
}

/**
 * Create or update the grade item. The grade is attendance-based (LTI AGS equivalent).
 *
 * @param stdClass $tm
 * @param array|string|null $grades
 * @return int
 */
function teamsmeeting_grade_item_update($tm, $grades = null) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    $params = ['itemname' => $tm->name, 'idnumber' => $tm->cmidnumber ?? ''];
    if (empty($tm->grade)) {
        $params['gradetype'] = GRADE_TYPE_NONE;
    } else if ($tm->grade > 0) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = $tm->grade;
        $params['grademin'] = 0;
    } else {
        $params['gradetype'] = GRADE_TYPE_SCALE;
        $params['scaleid'] = -$tm->grade;
    }
    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }
    return grade_update('mod/teamsmeeting', $tm->course, 'mod', 'teamsmeeting', $tm->id, 0, $grades, $params);
}

/**
 * Delete the grade item.
 *
 * @param stdClass $tm
 * @return int
 */
function teamsmeeting_grade_item_delete($tm) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    return grade_update('mod/teamsmeeting', $tm->course, 'mod', 'teamsmeeting', $tm->id, 0, null, ['deleted' => 1]);
}

/**
 * Attendance grades: attended minutes / grademinutes × max grade (capped).
 *
 * @param stdClass $tm
 * @param int $userid 0 for all users
 * @return array userid => grade object
 */
function teamsmeeting_get_user_grades($tm, $userid = 0) {
    global $DB;
    $params = ['tmid' => $tm->id];
    $where = '';
    if ($userid) {
        $where = 'AND userid = :userid';
        $params['userid'] = $userid;
    }
    $rows = $DB->get_records_sql("SELECT userid, SUM(duration) AS seconds
                                    FROM {teamsmeeting_attendance}
                                   WHERE teamsmeetingid = :tmid AND userid IS NOT NULL $where
                                GROUP BY userid", $params);
    $grades = [];
    $target = max(1, (int)$tm->grademinutes) * MINSECS;
    foreach ($rows as $r) {
        $ratio = min(1, $r->seconds / $target);
        if ($tm->grade > 0) {
            $raw = round($ratio * $tm->grade, 2);
        } else {
            // Scale: map attendance ratio onto the scale items.
            $scale = $DB->get_field('scale', 'scale', ['id' => -$tm->grade]);
            $count = $scale ? count(explode(',', $scale)) : 1;
            $raw = max(1, (int)ceil($ratio * $count));
        }
        $grades[$r->userid] = (object)['userid' => $r->userid, 'rawgrade' => $raw];
    }
    return $grades;
}

/**
 * Push attendance grades to the gradebook.
 *
 * @param stdClass $tm
 * @param int $userid
 * @param bool $nullifnone
 */
function teamsmeeting_update_grades($tm, $userid = 0, $nullifnone = true) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    if (empty($tm->grade)) {
        teamsmeeting_grade_item_update($tm);
        return;
    }
    $grades = teamsmeeting_get_user_grades($tm, $userid);
    if ($grades) {
        teamsmeeting_grade_item_update($tm, $grades);
    } else if ($userid && $nullifnone) {
        teamsmeeting_grade_item_update($tm, (object)['userid' => $userid, 'rawgrade' => null]);
    } else {
        teamsmeeting_grade_item_update($tm);
    }
}

/**
 * Add "Attendance" and "Recordings" to the activity's secondary navigation.
 *
 * @param settings_navigation $settings
 * @param navigation_node $node
 */
function teamsmeeting_extend_settings_navigation(settings_navigation $settings, navigation_node $node) {
    $cm = $settings->get_page()->cm;
    if (!$cm) {
        return;
    }
    $context = context_module::instance($cm->id);
    if (has_capability('mod/teamsmeeting:viewattendance', $context)) {
        $node->add(get_string('attendance', 'mod_teamsmeeting'),
            new moodle_url('/mod/teamsmeeting/attendance.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING, null, 'teamsmeetingattendance');
    }
}

/**
 * Course reset support.
 *
 * @param MoodleQuickForm $mform
 */
function teamsmeeting_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'teamsmeetingheader', get_string('modulenameplural', 'mod_teamsmeeting'));
    $mform->addElement('advcheckbox', 'reset_teamsmeeting_attendance', get_string('resetattendance', 'mod_teamsmeeting'));
}

/**
 * Course reset defaults.
 *
 * @param stdClass $course
 * @return array
 */
function teamsmeeting_reset_course_form_defaults($course) {
    return ['reset_teamsmeeting_attendance' => 1];
}

/**
 * Perform course reset.
 *
 * @param stdClass $data
 * @return array
 */
function teamsmeeting_reset_userdata($data) {
    global $DB;
    $status = [];
    if (!empty($data->reset_teamsmeeting_attendance)) {
        $ids = $DB->get_fieldset_select('teamsmeeting', 'id', 'course = ?', [$data->courseid]);
        if ($ids) {
            [$in, $params] = $DB->get_in_or_equal($ids);
            $DB->delete_records_select('teamsmeeting_attendance', "teamsmeetingid $in", $params);
            $DB->delete_records_select('teamsmeeting_logs', "teamsmeetingid $in", $params);
            foreach ($DB->get_records_list('teamsmeeting', 'id', $ids) as $tm) {
                teamsmeeting_grade_item_update($tm, 'reset');
            }
        }
        $status[] = ['component' => get_string('modulenameplural', 'mod_teamsmeeting'),
            'item' => get_string('resetattendance', 'mod_teamsmeeting'), 'error' => false];
    }
    return $status;
}

/**
 * Serve recap avatar videos and captions.
 *
 * @param stdClass $course
 * @param cm_info|stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool false if the file was not found
 */
function teamsmeeting_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB;
    if ($context->contextlevel != CONTEXT_MODULE || $filearea !== 'recapvideo') {
        return false;
    }
    require_course_login($course, true, $cm);
    require_capability('mod/teamsmeeting:viewrecaps', $context);
    if (!\mod_teamsmeeting\local\course_policy::allows_ai((int)$course->id)) {
        return false;
    }
    $recapid = (int)array_shift($args);
    $recap = $DB->get_record('teamsmeeting_recaps', ['id' => $recapid, 'teamsmeetingid' => $cm->instance]);
    if (!$recap) {
        return false;
    }
    if ($recap->status !== 'published' && !has_capability('mod/teamsmeeting:managerecaps', $context)) {
        return false;
    }
    $groupid = (int)$DB->get_field('teamsmeeting_rooms', 'groupid', ['id' => $recap->roomid]);
    if (!\mod_teamsmeeting\local\access::can_access_group($cm, $context, $groupid)) {
        return false;
    }
    $file = get_file_storage()->get_file($context->id, 'mod_teamsmeeting', 'recapvideo', $recapid, '/', array_pop($args));
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
}

/**
 * Add "Teams meetings: transcription and AI" to the course's More menu for course creators and managers.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 */
function teamsmeeting_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context) {
    if ($course->id == SITEID || !has_capability('mod/teamsmeeting:managecoursepolicy', $context)) {
        return;
    }
    $navigation->add(get_string('coursepolicy', 'mod_teamsmeeting'),
        new moodle_url('/mod/teamsmeeting/coursepolicy.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING, null, 'teamsmeetingcoursepolicy', new pix_icon('i/settings', ''));
}

/**
 * Remove a deleted course's transcription and AI policy.
 *
 * @param stdClass $course
 */
function teamsmeeting_pre_course_delete(stdClass $course) {
    \mod_teamsmeeting\local\course_policy::delete((int)$course->id);
}
