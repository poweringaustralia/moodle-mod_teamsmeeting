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

namespace mod_teamsmeeting\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {

    /**
     * Describe stored and exported data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('teamsmeeting_logs', [
            'userid' => 'privacy:metadata:logs:userid',
            'ismoderator' => 'privacy:metadata:logs:ismoderator',
            'timecreated' => 'privacy:metadata:logs:timecreated',
        ], 'privacy:metadata:logs');
        $collection->add_database_table('teamsmeeting_attendance', [
            'userid' => 'privacy:metadata:attendance:userid',
            'displayname' => 'privacy:metadata:attendance:displayname',
            'email' => 'privacy:metadata:attendance:email',
            'role' => 'privacy:metadata:attendance:role',
            'duration' => 'privacy:metadata:attendance:duration',
            'firstjoin' => 'privacy:metadata:attendance:firstjoin',
            'lastleave' => 'privacy:metadata:attendance:lastleave',
            'matchmethod' => 'privacy:metadata:attendance:matchmethod',
            'matchedby' => 'privacy:metadata:attendance:matchedby',
        ], 'privacy:metadata:attendance');
        $collection->add_database_table('teamsmeeting_course', [
            'usermodified' => 'privacy:metadata:course:usermodified',
            'timemodified' => 'privacy:metadata:course:timemodified',
        ], 'privacy:metadata:course');
        $collection->add_database_table('teamsmeeting_recap_attempts', [
            'userid' => 'privacy:metadata:attempts:userid',
            'answers' => 'privacy:metadata:attempts:answers',
            'score' => 'privacy:metadata:attempts:score',
            'timecreated' => 'privacy:metadata:attempts:timecreated',
        ], 'privacy:metadata:attempts');
        $collection->add_external_location_link('anthropic', [
            'transcript' => 'privacy:metadata:anthropic:transcript',
        ], 'privacy:metadata:anthropic');
        $collection->add_external_location_link('azure_speech', [
            'script' => 'privacy:metadata:azure_speech:script',
        ], 'privacy:metadata:azure_speech');
        $collection->add_external_location_link('microsoft_teams', [
            'upn' => 'privacy:metadata:teams:upn',
            'fullname' => 'privacy:metadata:teams:fullname',
            'role' => 'privacy:metadata:teams:role',
        ], 'privacy:metadata:teams');
        return $collection;
    }

    /**
     * Contexts with user data.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :lvl
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'teamsmeeting'
                  JOIN {teamsmeeting} t ON t.id = cm.instance
                 WHERE EXISTS (SELECT 1 FROM {teamsmeeting_logs} l WHERE l.teamsmeetingid = t.id AND l.userid = :u1)
                    OR EXISTS (SELECT 1 FROM {teamsmeeting_attendance} a WHERE a.teamsmeetingid = t.id AND a.userid = :u2)
                    OR EXISTS (SELECT 1 FROM {teamsmeeting_recap_attempts} ra
                                 JOIN {teamsmeeting_recaps} rc ON rc.id = ra.recapid
                                WHERE rc.teamsmeetingid = t.id AND ra.userid = :u3)";
        $list = new contextlist();
        $list->add_from_sql($sql, ['lvl' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid]);
        return $list;
    }

    /**
     * Users in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $params = ['cmid' => $context->instanceid];
        $join = "JOIN {course_modules} cm ON cm.instance = x.teamsmeetingid
                 JOIN {modules} m ON m.id = cm.module AND m.name = 'teamsmeeting'
                WHERE cm.id = :cmid AND x.userid IS NOT NULL";
        $userlist->add_from_sql('userid', "SELECT x.userid FROM {teamsmeeting_logs} x $join", $params);
        $userlist->add_from_sql('userid', "SELECT x.userid FROM {teamsmeeting_attendance} x $join", $params);
        $userlist->add_from_sql('userid', "SELECT ra.userid
                                             FROM {teamsmeeting_recap_attempts} ra
                                             JOIN {teamsmeeting_recaps} rc ON rc.id = ra.recapid
                                             JOIN {course_modules} cm ON cm.instance = rc.teamsmeetingid
                                             JOIN {modules} m ON m.id = cm.module AND m.name = 'teamsmeeting'
                                            WHERE cm.id = :cmid", $params);
    }

    /**
     * Export.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('teamsmeeting', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $joins = array_map(fn($l) => [
                'time' => transform::datetime($l->timecreated),
                'moderator' => transform::yesno($l->ismoderator),
            ], $DB->get_records('teamsmeeting_logs', ['teamsmeetingid' => $cm->instance, 'userid' => $userid]));
            $attendance = array_map(fn($a) => [
                'session' => transform::datetime($a->sessionstart),
                'role' => $a->role,
                'email' => $a->email,
                'firstjoin' => transform::datetime($a->firstjoin),
                'lastleave' => transform::datetime($a->lastleave),
                'seconds' => $a->duration,
            ], $DB->get_records('teamsmeeting_attendance', ['teamsmeetingid' => $cm->instance, 'userid' => $userid]));
            $data = helper::get_context_data($context, $contextlist->get_user());
            $data->joins = array_values($joins);
            $data->attendance = array_values($attendance);
            $data->recapquizzes = array_values(array_map(fn($a) => [
                'recap' => $a->title,
                'score' => $a->score . ' / ' . $a->maxscore,
                'answers' => $a->answers,
                'time' => transform::datetime($a->timecreated),
            ], $DB->get_records_sql("SELECT ra.*, rc.title FROM {teamsmeeting_recap_attempts} ra
                                       JOIN {teamsmeeting_recaps} rc ON rc.id = ra.recapid
                                      WHERE rc.teamsmeetingid = ? AND ra.userid = ?", [$cm->instance, $userid])));
            writer::with_context($context)->export_data([], $data);
            helper::export_context_files($context, $contextlist->get_user());
        }
    }

    /**
     * Delete all user data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_module) {
            return;
        }
        if ($cm = get_coursemodule_from_id('teamsmeeting', $context->instanceid)) {
            $DB->delete_records('teamsmeeting_logs', ['teamsmeetingid' => $cm->instance]);
            $DB->delete_records('teamsmeeting_attendance', ['teamsmeetingid' => $cm->instance]);
            $DB->delete_records_select('teamsmeeting_recap_attempts',
                'recapid IN (SELECT id FROM {teamsmeeting_recaps} WHERE teamsmeetingid = ?)', [$cm->instance]);
        }
    }

    /**
     * Delete one user's data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module && ($cm = get_coursemodule_from_id('teamsmeeting', $context->instanceid))) {
                $DB->delete_records('teamsmeeting_logs', ['teamsmeetingid' => $cm->instance, 'userid' => $userid]);
                $DB->delete_records('teamsmeeting_attendance', ['teamsmeetingid' => $cm->instance, 'userid' => $userid]);
                $DB->delete_records_select('teamsmeeting_recap_attempts',
                    'userid = ? AND recapid IN (SELECT id FROM {teamsmeeting_recaps} WHERE teamsmeetingid = ?)',
                    [$userid, $cm->instance]);
            }
        }
    }

    /**
     * Delete several users' data.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof \context_module || !($cm = get_coursemodule_from_id('teamsmeeting', $context->instanceid))) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['tmid'] = $cm->instance;
        $DB->delete_records_select('teamsmeeting_logs', "teamsmeetingid = :tmid AND userid $in", $params);
        $DB->delete_records_select('teamsmeeting_attendance', "teamsmeetingid = :tmid AND userid $in", $params);
        $DB->delete_records_select('teamsmeeting_recap_attempts',
            "userid $in AND recapid IN (SELECT id FROM {teamsmeeting_recaps} WHERE teamsmeetingid = :tmid)", $params);
    }
}
