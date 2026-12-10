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
 * Maps Moodle users to Microsoft Entra identities (the job LTI's SSO claims do for LTI tools).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class identity {
    /**
     * The configured user field holding the Microsoft UPN.
     *
     * @return string
     */
    public static function field(): string {
        return get_config('mod_teamsmeeting', 'upnfield') ?: 'email';
    }

    /**
     * UPN for a Moodle user, or null if the field is empty.
     *
     * @param \stdClass $user Needs the configured field loaded (profile fields are loaded on demand).
     * @return string|null
     */
    public static function upn(\stdClass $user): ?string {
        global $CFG;
        $field = self::field();
        if (str_starts_with($field, 'profile_field_')) {
            require_once($CFG->dirroot . '/user/profile/lib.php');
            $short = substr($field, strlen('profile_field_'));
            if (!isset($user->profile[$short])) {
                $user->profile = (array)profile_user_record($user->id, false);
            }
            $value = $user->profile[$short] ?? '';
        } else {
            $value = $user->{$field} ?? '';
        }
        $value = \core_text::strtolower(trim((string)$value));
        return ($value !== '' && strpos($value, '@') !== false) ? $value : null;
    }

    /**
     * Find Moodle user ids for a set of UPNs/emails.
     *
     * @param string[] $upns Lower-case UPNs or emails.
     * @return array upn => userid
     */
    public static function users_for_upns(array $upns): array {
        global $DB;
        $upns = array_values(array_unique(array_filter($upns)));
        if (!$upns) {
            return [];
        }
        $field = self::field();
        $map = [];
        foreach (array_chunk($upns, 500) as $chunk) {
            if (str_starts_with($field, 'profile_field_')) {
                $short = substr($field, strlen('profile_field_'));
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                $params['short'] = $short;
                $sql = "SELECT d.userid, LOWER(d.data) AS upn
                          FROM {user_info_data} d
                          JOIN {user_info_field} f ON f.id = d.fieldid AND f.shortname = :short
                         WHERE LOWER(d.data) $in";
                $rows = $DB->get_records_sql($sql, $params);
            } else {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                $sql = "SELECT id AS userid, LOWER($field) AS upn FROM {user} WHERE deleted = 0 AND LOWER($field) $in";
                $rows = $DB->get_records_sql($sql, $params);
            }
            foreach ($rows as $r) {
                $map[$r->upn] = (int)$r->userid;
            }
        }
        return $map;
    }
}
