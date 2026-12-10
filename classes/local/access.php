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
 * Who may join which room and when.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /** Meeting is open. */
    const OPEN = 'open';
    /** Before the opening time. */
    const NOT_STARTED = 'notstarted';
    /** After the closing time. */
    const ENDED = 'ended';

    /**
     * The room group for the current user: one room per group in separate-groups mode, else the shared room.
     *
     * @param \cm_info|\stdClass $cm
     * @return int
     */
    public static function room_group($cm): int {
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS) {
            return 0;
        }
        return (int)groups_get_activity_group($cm, true);
    }

    /**
     * Whether the current user may join the given group's room.
     *
     * @param \cm_info|\stdClass $cm
     * @param \context_module $context
     * @param int $groupid
     * @return bool
     */
    public static function can_access_group($cm, \context_module $context, int $groupid): bool {
        global $USER;
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $context)) {
            return true;
        }
        return $groupid && groups_is_member($groupid, $USER->id);
    }

    /**
     * Time window state for the activity.
     *
     * @param \stdClass $tm
     * @param \context_module $context
     * @return string One of the class constants.
     */
    public static function state(\stdClass $tm, \context_module $context): string {
        $now = time();
        if ($tm->openingtime && $now < $tm->openingtime) {
            return self::NOT_STARTED;
        }
        if ($tm->closingtime && $now > $tm->closingtime) {
            return self::ENDED;
        }
        return self::OPEN;
    }

    /**
     * Whether the current user may join now (moderators with joinanytime ignore the schedule).
     *
     * @param \stdClass $tm
     * @param \context_module $context
     * @return bool
     */
    public static function can_join_now(\stdClass $tm, \context_module $context): bool {
        if (!has_capability('mod/teamsmeeting:join', $context)) {
            return false;
        }
        if (self::state($tm, $context) === self::OPEN || has_capability('mod/teamsmeeting:joinanytime', $context)) {
            return true;
        }
        // Allow learners in 15 minutes early, like BBB's default early-join window.
        return $tm->openingtime && time() >= $tm->openingtime - 15 * MINSECS && self::state($tm, $context) !== self::ENDED;
    }
}
