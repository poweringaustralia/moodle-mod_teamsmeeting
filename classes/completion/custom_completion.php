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

namespace mod_teamsmeeting\completion;

use core_completion\activity_custom_completion;

/**
 * Custom completion rules: joined the meeting; attended at least N minutes (from Teams attendance reports).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_completion extends activity_custom_completion {

    /**
     * State of one rule.
     *
     * @param string $rule
     * @return int
     */
    public function get_state(string $rule): int {
        global $DB;
        $this->validate_rule($rule);
        $tmid = $this->cm->instance;
        if ($rule === 'completionjoin') {
            $done = $DB->record_exists('teamsmeeting_logs', ['teamsmeetingid' => $tmid, 'userid' => $this->userid]);
        } else {
            $required = (int)$this->cm->customdata['customcompletionrules']['completionattendance'] * MINSECS;
            $seconds = (int)$DB->get_field_sql('SELECT COALESCE(SUM(duration), 0) FROM {teamsmeeting_attendance}
                WHERE teamsmeetingid = ? AND userid = ?', [$tmid, $this->userid]);
            $done = $seconds >= $required;
        }
        return $done ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
    }

    /**
     * Rules this module defines.
     *
     * @return array
     */
    public static function get_defined_custom_rules(): array {
        return ['completionjoin', 'completionattendance'];
    }

    /**
     * Rule descriptions for the activity page.
     *
     * @return array
     */
    public function get_custom_rule_descriptions(): array {
        $minutes = $this->cm->customdata['customcompletionrules']['completionattendance'] ?? 0;
        return [
            'completionjoin' => get_string('completiondetail:join', 'mod_teamsmeeting'),
            'completionattendance' => get_string('completiondetail:attendance', 'mod_teamsmeeting', $minutes),
        ];
    }

    /**
     * Display order.
     *
     * @return array
     */
    public function get_sort_order(): array {
        return ['completionview', 'completionjoin', 'completionattendance', 'completionusegrade'];
    }
}
