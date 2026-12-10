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

namespace mod_teamsmeeting\local;

/**
 * Course-level policy for transcription and AI, set by course creators or managers (not by teachers).
 *
 * Some contracts forbid AI on course materials. The policy overrides every Teams meeting activity in the course:
 * the activity form cannot turn the feature on, saved settings are forced off, the Teams meeting is told not to
 * transcribe, and recap generation, rendering and display all check it again at run time.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_policy {
    /** @var array courseid => policy, per request */
    protected static array $cache = [];

    /**
     * The course's policy, or the site defaults if none has been set.
     *
     * @param int $courseid
     * @return \stdClass allowtranscription, allowai (effective: needs transcription), explicit, usermodified, timemodified
     */
    public static function get(int $courseid): \stdClass {
        global $DB;
        if (isset(self::$cache[$courseid])) {
            return self::$cache[$courseid];
        }
        $record = $courseid ? $DB->get_record('teamsmeeting_course', ['courseid' => $courseid]) : null;
        $default = function(string $name, int $fallback): int {
            $value = get_config('mod_teamsmeeting', $name);
            return $value === false ? $fallback : (int)$value;
        };
        $policy = (object)[
            'allowtranscription' => (int)($record ? $record->allowtranscription : $default('course_allowtranscription', 1)),
            'allowai' => (int)($record ? $record->allowai : $default('course_allowai', 0)),
            'explicit' => (bool)$record,
            'usermodified' => $record->usermodified ?? 0,
            'timemodified' => $record->timemodified ?? 0,
        ];
        // AI recaps are made from transcripts, so they cannot be allowed without transcription.
        $policy->allowai = $policy->allowai && $policy->allowtranscription ? 1 : 0;
        return self::$cache[$courseid] = $policy;
    }

    /**
     * Whether Teams may transcribe meetings in this course.
     *
     * @param int $courseid
     * @return bool
     */
    public static function allows_transcription(int $courseid): bool {
        return (bool)self::get($courseid)->allowtranscription;
    }

    /**
     * Whether AI recaps may be generated and shown in this course.
     *
     * @param int $courseid
     * @return bool
     */
    public static function allows_ai(int $courseid): bool {
        return (bool)self::get($courseid)->allowai;
    }

    /**
     * Force an activity record (form data, restore data or DB record) to obey the policy.
     *
     * @param \stdClass $tm Must have course
     * @return bool Whether anything changed
     */
    public static function enforce(\stdClass $tm): bool {
        $policy = self::get((int)$tm->course);
        $changed = false;
        $off = [];
        if (!$policy->allowtranscription) {
            $off[] = 'allowtranscription';
        }
        if (!$policy->allowai) {
            $off = array_merge($off, ['recapenabled', 'recapavatar']);
        }
        foreach ($off as $field) {
            if (!empty($tm->$field)) {
                $tm->$field = 0;
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Save a course's policy and apply it to existing activities.
     *
     * @param int $courseid
     * @param bool $transcription
     * @param bool $ai
     * @param bool $deleterecaps Delete AI recaps already made in this course
     * @return int Number of activities changed
     */
    public static function set(int $courseid, bool $transcription, bool $ai, bool $deleterecaps = false): int {
        global $DB, $USER;
        $record = (object)['courseid' => $courseid, 'allowtranscription' => (int)$transcription,
            'allowai' => (int)($ai && $transcription), 'usermodified' => $USER->id, 'timemodified' => time()];
        if ($existing = $DB->get_record('teamsmeeting_course', ['courseid' => $courseid])) {
            $record->id = $existing->id;
            $DB->update_record('teamsmeeting_course', $record);
        } else {
            $DB->insert_record('teamsmeeting_course', $record);
        }
        unset(self::$cache[$courseid]);
        \mod_teamsmeeting\event\course_policy_updated::create([
            'context' => \context_course::instance($courseid),
            'other' => ['allowtranscription' => $record->allowtranscription, 'allowai' => $record->allowai,
                'deleterecaps' => (int)$deleterecaps],
        ])->trigger();

        $changed = 0;
        foreach ($DB->get_records('teamsmeeting', ['course' => $courseid]) as $tm) {
            if (self::enforce($tm)) {
                $tm->timemodified = time();
                $DB->update_record('teamsmeeting', $tm);
                $changed++;
                if (!$transcription) {
                    // Tell Teams to stop transcribing in meetings that already exist.
                    $task = new \mod_teamsmeeting\task\apply_course_policy();
                    $task->set_custom_data(['teamsmeetingid' => $tm->id]);
                    \core\task\manager::queue_adhoc_task($task, true);
                }
            }
            if (!self::allows_ai($courseid)) {
                self::stop_recaps($tm, $deleterecaps);
            }
        }
        return $changed;
    }

    /**
     * Stop unfinished recaps, and optionally delete all recaps, of one activity.
     *
     * @param \stdClass $tm
     * @param bool $delete
     */
    protected static function stop_recaps(\stdClass $tm, bool $delete): void {
        global $DB;
        $recapids = $DB->get_fieldset_select('teamsmeeting_recaps', 'id', 'teamsmeetingid = ?', [$tm->id]);
        if (!$recapids) {
            return;
        }
        if ($delete) {
            $DB->delete_records_list('teamsmeeting_recap_attempts', 'recapid', $recapids);
            $DB->delete_records('teamsmeeting_recaps', ['teamsmeetingid' => $tm->id]);
            if ($cm = get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course)) {
                $fs = get_file_storage();
                $fs->delete_area_files(\context_module::instance($cm->id)->id, 'mod_teamsmeeting', 'recapvideo');
            }
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(['pending', 'generating', 'review', 'rendering'], SQL_PARAMS_NAMED);
        $DB->execute("UPDATE {teamsmeeting_recaps}
                         SET status = 'failed', error = :error, timemodified = :now
                       WHERE teamsmeetingid = :tmid AND status $in",
            $params + ['error' => get_string('recapaidisabled', 'mod_teamsmeeting'), 'now' => time(), 'tmid' => $tm->id]);
    }

    /**
     * Forget a deleted course's policy.
     *
     * @param int $courseid
     */
    public static function delete(int $courseid): void {
        global $DB;
        $DB->delete_records('teamsmeeting_course', ['courseid' => $courseid]);
        unset(self::$cache[$courseid]);
    }
}
