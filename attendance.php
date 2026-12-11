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
 * Attendance: per-learner summary (Moodle join clicks + Teams minutes), matching of anonymous attendees,
 * and the raw Teams attendance records.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/tablelib.php');

use mod_teamsmeeting\local\artifact_sync;
use mod_teamsmeeting\local\attendance_matcher as matcher;

$id = required_param('id', PARAM_INT);
$view = optional_param('view', 'summary', PARAM_ALPHA);
$sid = optional_param('session', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'teamsmeeting');
$tm = $DB->get_record('teamsmeeting', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/teamsmeeting:viewattendance', $context);
$canmanage = has_capability('mod/teamsmeeting:manageattendance', $context);
$view = in_array($view, ['summary', 'review', 'records']) ? $view : 'summary';

$p = 'mod_teamsmeeting';
$baseurl = new moodle_url('/mod/teamsmeeting/attendance.php', ['id' => $cm->id]);
$url = new moodle_url($baseurl, ['view' => $view] + ($sid ? ['session' => $sid] : []));
$PAGE->set_url($url);
$PAGE->set_title(format_string($tm->name) . ': ' . get_string('attendance', $p));
$PAGE->set_heading(format_string($course->fullname));

$groupid = groups_get_activity_group($cm, true);

// Learners expected in a room's group: can join, cannot moderate.
$learners = function(int $roomgroup) use ($context, $groupid): array {
    $group = $roomgroup ?: $groupid;
    $users = get_enrolled_users($context, 'mod/teamsmeeting:join', $group,
        'u.id, u.firstname, u.lastname, u.alternatename, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.email',
        'u.lastname, u.firstname', 0, 0, true);
    $moderators = get_enrolled_users($context, 'mod/teamsmeeting:moderate', $group, 'u.id');
    return array_diff_key($users, $moderators);
};

// Sessions = one Teams attendance report per room. Rooms of other groups are hidden when a group is selected.
$groupsql = '';
$sessionparams = ['tmid' => $tm->id];
if ($groupid) {
    $groupsql = 'AND (COALESCE(r.groupid, 0) = 0 OR r.groupid = :gid)';
    $sessionparams['gid'] = $groupid;
}
$sessions = $DB->get_records_sql("SELECT MIN(a.id) AS sid, a.roomid, a.reportid, COALESCE(r.groupid, 0) AS groupid,
                                         MIN(a.sessionstart) AS sessionstart, MAX(a.sessionend) AS sessionend,
                                         SUM(CASE WHEN a.userid IS NULL AND a.matchmethod IS NULL
                                                   AND a.displayname IS NOT NULL AND a.displayname <> ''
                                                  THEN 1 ELSE 0 END) AS unmatched
                                    FROM {teamsmeeting_attendance} a
                               LEFT JOIN {teamsmeeting_rooms} r ON r.id = a.roomid
                                   WHERE a.teamsmeetingid = :tmid $groupsql
                                GROUP BY a.roomid, a.reportid, r.groupid
                                ORDER BY MIN(a.sessionstart) DESC", $sessionparams);
$sessionlabel = fn($s) => $s->sessionstart ? userdate($s->sessionstart, get_string('strftimedatetimeshort', 'langconfig'))
    : get_string('session', $p) . ' ' . $s->sid;

// Teacher actions.
if ($canmanage && $action && confirm_sesskey()) {
    $touched = [];
    if ($action === 'match') {
        foreach (optional_param_array('match', [], PARAM_INT) as $rowid => $choice) {
            if (!$choice) {
                continue;
            }
            $record = $DB->get_record('teamsmeeting_attendance', ['id' => $rowid, 'teamsmeetingid' => $tm->id,
                'userid' => null]);
            if (!$record || $record->matchmethod !== null) {
                continue;
            }
            $ids = matcher::siblings($record);
            if ($choice < 0) {
                matcher::assign($ids, null, 'ignored', $USER->id);
            } else if (is_enrolled($context, $choice)) {
                matcher::assign($ids, $choice, 'teacher', $USER->id);
                $touched[] = $choice;
            }
        }
    } else if ($action === 'unmatch') {
        $record = $DB->get_record('teamsmeeting_attendance', ['id' => required_param('rowid', PARAM_INT),
            'teamsmeetingid' => $tm->id], '*', MUST_EXIST);
        if (in_array($record->matchmethod, ['name', 'teacher', 'ignored'])) {
            matcher::assign(matcher::siblings($record), null, null);
            if ($record->userid) {
                $touched[] = (int)$record->userid;
            }
        }
    }
    if ($touched) {
        artifact_sync::update_completion_and_grades($tm, $cm, array_unique($touched));
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$unmatchedtotal = array_sum(array_map(fn($s) => (int)$s->unmatched, $sessions));

// Page start: heading, group menu and tabs.
$start = function() use ($OUTPUT, $cm, $baseurl, $view, $unmatchedtotal, $canmanage, $p) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('attendance', $p));
    groups_print_activity_menu($cm, new moodle_url($baseurl, ['view' => $view]));
    $tabs = [new tabobject('summary', new moodle_url($baseurl, ['view' => 'summary']), get_string('attendancelearners', $p))];
    if ($canmanage) {
        $label = get_string('attendancereview', $p) . ($unmatchedtotal
            ? ' ' . html_writer::span($unmatchedtotal, 'badge bg-warning text-dark') : '');
        $tabs[] = new tabobject('review', new moodle_url($baseurl, ['view' => 'review']), $label);
    }
    $tabs[] = new tabobject('records', new moodle_url($baseurl, ['view' => 'records']), get_string('attendancerecords', $p));
    echo $OUTPUT->tabtree($tabs, $view);
};

if ($view === 'review' && $canmanage) {
    $start();
    echo html_writer::div(get_string('attendancereview_help', $p), 'text-muted mb-3');
    $any = false;
    $form = '';
    foreach ($sessions as $s) {
        if (!$s->unmatched) {
            continue;
        }
        $groups = matcher::unmatched((int)$tm->id, (int)$s->roomid, $s->reportid);
        if (!$groups) {
            continue;
        }
        $any = true;
        [$from, $to] = matcher::window((int)$tm->id, (int)$s->roomid, $s->reportid);
        $clicks = matcher::clickers((int)$tm->id, (int)$s->roomid, $from, $to);
        $present = array_flip(matcher::present((int)$tm->id, (int)$s->roomid, $s->reportid));
        $candidates = array_diff_key($learners((int)$s->groupid), $present);

        $table = new html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('attendancetypedname', $p), get_string('duration', $p), get_string('attendancewho', $p)];
        foreach ($groups as $group) {
            $scored = [];
            foreach ($candidates as $user) {
                $score = matcher::score($group['name'], $user);
                if ($score >= matcher::SUGGEST) {
                    $scored[$user->id] = $score;
                }
            }
            arsort($scored);
            $label = function($user) use ($clicks, $p) {
                $text = fullname($user);
                if (isset($clicks[$user->id])) {
                    $text .= ' — ' . get_string('attendanceclickedat', $p, userdate($clicks[$user->id],
                        get_string('strftimetime', 'langconfig')));
                }
                return $text;
            };
            $suggested = $clicked = $others = [];
            foreach ($scored as $userid => $score) {
                $suggested[$userid] = $label($candidates[$userid]);
            }
            foreach ($candidates as $user) {
                if (isset($suggested[$user->id])) {
                    continue;
                }
                if (isset($clicks[$user->id])) {
                    $clicked[$user->id] = $label($user);
                } else {
                    $others[$user->id] = $label($user);
                }
            }
            $options = [-1 => get_string('attendanceignore', $p)];
            foreach (['attendancesuggested' => $suggested, 'attendanceclicked' => $clicked,
                      'attendanceeveryoneelse' => $others] as $key => $list) {
                if ($list) {
                    $options[] = [get_string($key, $p) => $list];
                }
            }
            $first = $group['ids'][0];
            $select = html_writer::select($options, "match[$first]", '', ['' => get_string('attendanceleave', $p)],
                ['class' => 'form-select', 'id' => "tm-match-$first"]);
            $table->data[] = [
                html_writer::label(s($group['name']), "tm-match-$first") .
                    (count($group['ids']) > 1 ? ' ' . html_writer::span(get_string('attendancerejoins', $p,
                        count($group['ids'])), 'text-muted small') : ''),
                format_time($group['duration']),
                $select,
            ];
        }
        $form .= $OUTPUT->heading($sessionlabel($s), 4, 'mt-4');
        $form .= html_writer::table($table);
    }
    if (!$any) {
        echo $OUTPUT->notification(get_string('attendancenothingtomatch', $p), 'success');
    } else {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'match']);
        echo $form;
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
            'value' => get_string('savechanges')]);
        echo html_writer::end_tag('form');
    }
    echo $OUTPUT->footer();
    die();
}

if ($view === 'records' || !$sessions) {
    // Raw Teams attendance records.
    $params = ['tmid' => $tm->id];
    $where = '';
    if ($groupid) {
        $where = 'AND (a.userid IS NULL OR a.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :gid))';
        $params['gid'] = $groupid;
    }
    $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $records = $DB->get_records_sql("SELECT a.id, a.userid, a.displayname, a.email, a.role, a.duration, a.firstjoin,
                                            a.lastleave, a.sessionstart, a.matchmethod, $userfields
                                       FROM {teamsmeeting_attendance} a
                                  LEFT JOIN {user} u ON u.id = a.userid
                                      WHERE a.teamsmeetingid = :tmid AND a.reportid IS NOT NULL
                                            AND (a.userid IS NOT NULL OR a.displayname IS NOT NULL) $where
                                   ORDER BY a.sessionstart DESC, a.duration DESC", $params);
    $table = new flexible_table('mod_teamsmeeting_attendance');
    $table->define_baseurl(new moodle_url($baseurl, ['view' => 'records']));
    $columns = ['session', 'name', 'typed', 'email', 'role', 'firstjoin', 'lastleave', 'duration', 'matched'];
    $headers = [get_string('session', $p), get_string('name'), get_string('attendancetypedname', $p), get_string('email'),
        get_string('role'), get_string('firstjoin', $p), get_string('lastleave', $p), get_string('duration', $p),
        get_string('attendancematched', $p)];
    $table->define_columns($columns);
    $table->define_headers($headers);
    $table->is_downloadable(true);
    $table->show_download_buttons_at([TABLE_P_BOTTOM]);
    $table->is_downloading($download, clean_filename($tm->name . '-teams-records'), get_string('attendance', $p));
    if (!$table->is_downloading()) {
        $start();
        echo html_writer::div(get_string('attendance_help', $p), 'text-muted mb-3');
    }
    $table->setup();
    $dl = $table->is_downloading();
    $fmt = $dl ? fn($t) => $t ? userdate($t, '%Y-%m-%d %H:%M') : '' : fn($t) => $t ? userdate($t) : '';
    foreach ($records as $r) {
        $name = $r->userid ? fullname($r) : '';
        if ($r->userid && !$dl) {
            $name = html_writer::link(new moodle_url('/user/view.php', ['id' => $r->userid, 'course' => $course->id]), $name);
        }
        $matched = $r->matchmethod ? get_string('match_' . $r->matchmethod, $p) : ($r->userid ? '' : get_string('match_none', $p));
        if (!$dl && $canmanage && in_array($r->matchmethod, ['name', 'teacher', 'ignored'])) {
            $matched .= ' ' . $OUTPUT->single_button(new moodle_url($url, ['action' => 'unmatch', 'rowid' => $r->id,
                'sesskey' => sesskey()]), get_string('attendanceundo', $p), 'post');
        }
        $table->add_data([
            $fmt($r->sessionstart), $name, s($r->displayname), s($r->email), s($r->role), $fmt($r->firstjoin),
            $fmt($r->lastleave), $dl ? round($r->duration / 60) : format_time($r->duration), $matched,
        ]);
    }
    $table->finish_output();
    if (!$dl) {
        echo $OUTPUT->footer();
    }
    die();
}

// Learner summary for one session: Moodle join click + minutes in Teams.
$session = $sessions[$sid] ?? reset($sessions);
[$from, $to] = matcher::window((int)$tm->id, (int)$session->roomid, $session->reportid);
$clicks = matcher::clickers((int)$tm->id, (int)$session->roomid, $from, $to);
$minutes = $DB->get_records_sql("SELECT userid, SUM(duration) AS seconds, MAX(matchmethod) AS matchmethod
                                   FROM {teamsmeeting_attendance}
                                  WHERE teamsmeetingid = ? AND roomid = ? AND reportid = ? AND userid IS NOT NULL
                               GROUP BY userid", [$tm->id, $session->roomid, $session->reportid]);

$table = new flexible_table('mod_teamsmeeting_attendance_summary');
$table->define_baseurl(new moodle_url($baseurl, ['view' => 'summary', 'session' => $session->sid]));
$table->define_columns(['name', 'email', 'clicked', 'duration', 'matched', 'status']);
$table->define_headers([get_string('name'), get_string('email'), get_string('attendanceclickedjoin', $p),
    get_string('attendanceinteams', $p), get_string('attendancematched', $p), get_string('status')]);
$table->is_downloadable(true);
$table->show_download_buttons_at([TABLE_P_BOTTOM]);
$table->is_downloading($download, clean_filename($tm->name . '-' . userdate($session->sessionstart, '%Y-%m-%d')),
    get_string('attendance', $p));
$dl = $table->is_downloading();

if (!$dl) {
    $start();
    $menu = [];
    foreach ($sessions as $s) {
        $menu[$s->sid] = $sessionlabel($s);
    }
    echo $OUTPUT->single_select(new moodle_url($baseurl, ['view' => 'summary']), 'session', $menu, $session->sid, null,
        null, ['label' => get_string('session', $p)]);
    if ($canmanage && $session->unmatched) {
        echo $OUTPUT->notification(html_writer::link(new moodle_url($baseurl, ['view' => 'review']),
            get_string('attendanceneedsmatching', $p, (int)$session->unmatched)), 'warning');
    }
    echo html_writer::div(get_string('attendancelearners_help', $p), 'text-muted my-3');
}
$table->setup();
$counts = ['attended' => 0, 'clickedonly' => 0, 'absent' => 0];
foreach ($learners((int)$session->groupid) as $user) {
    $seconds = (int)($minutes[$user->id]->seconds ?? 0);
    $clicked = $clicks[$user->id] ?? 0;
    $status = $seconds > 0 ? 'attended' : ($clicked ? 'clickedonly' : 'absent');
    $counts[$status]++;
    $method = $minutes[$user->id]->matchmethod ?? '';
    $table->add_data([
        $dl ? fullname($user) : html_writer::link(new moodle_url('/user/view.php', ['id' => $user->id,
            'course' => $course->id]), fullname($user)),
        s($user->email),
        $clicked ? userdate($clicked, $dl ? '%H:%M' : get_string('strftimetime', 'langconfig')) : '',
        $seconds ? ($dl ? round($seconds / 60) : format_time($seconds)) : '',
        $method ? get_string('match_' . $method, $p) : '',
        get_string('attendancestatus_' . $status, $p),
    ]);
}
$table->finish_output();
if (!$dl) {
    echo html_writer::div(get_string('attendancecounts', $p, (object)$counts), 'mt-2');
    echo $OUTPUT->footer();
}
