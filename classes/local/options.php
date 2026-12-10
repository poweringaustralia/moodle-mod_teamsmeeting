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
 * Option lists shared between settings and the activity form. Values are Microsoft Graph enum values.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class options {
    /** Meeting and recordings (BBB "room with recordings"). */
    const TYPE_ALL = 0;
    /** Meeting only. */
    const TYPE_MEETING_ONLY = 1;
    /** Recordings only (BBB "recordings only", e.g. to show recordings of a deleted room). */
    const TYPE_RECORDINGS_ONLY = 2;

    /**
     * Graph and login endpoints for each national cloud.
     *
     * @return array cloud => [graph base, login base]
     */
    public static function endpoints(): array {
        return [
            'global' => ['https://graph.microsoft.com', 'https://login.microsoftonline.com'],
            'usgov' => ['https://graph.microsoft.us', 'https://login.microsoftonline.us'],
            'usgovdod' => ['https://dod-graph.microsoft.us', 'https://login.microsoftonline.us'],
            'china' => ['https://microsoftgraph.chinacloudapi.cn', 'https://login.chinacloudapi.cn'],
        ];
    }

    /** @return array */
    public static function clouds(): array {
        $out = [];
        foreach (array_keys(self::endpoints()) as $k) {
            $out[$k] = get_string('cloud_' . $k, 'mod_teamsmeeting');
        }
        return $out;
    }

    /** @return array */
    public static function instance_types(): array {
        return [
            self::TYPE_ALL => get_string('instancetype_all', 'mod_teamsmeeting'),
            self::TYPE_MEETING_ONLY => get_string('instancetype_meeting', 'mod_teamsmeeting'),
            self::TYPE_RECORDINGS_ONLY => get_string('instancetype_recordings', 'mod_teamsmeeting'),
        ];
    }

    /**
     * Who skips the lobby. "organizer" is the closest equivalent of BBB "wait for moderator".
     *
     * @return array
     */
    public static function lobby_bypass(): array {
        $out = [];
        foreach (['organizer', 'invited', 'organization', 'organizationExcludingGuests',
                  'organizationAndFederated', 'everyone'] as $k) {
            $out[$k] = get_string('lobby_' . $k, 'mod_teamsmeeting');
        }
        return $out;
    }

    /** @return array */
    public static function allowed_presenters(): array {
        $out = [];
        foreach (['roleIsPresenter', 'organizer', 'organization', 'everyone'] as $k) {
            $out[$k] = get_string('presenters_' . $k, 'mod_teamsmeeting');
        }
        return $out;
    }

    /** @return array */
    public static function moderator_roles(): array {
        return [
            'coorganizer' => get_string('role_coorganizer', 'mod_teamsmeeting'),
            'presenter' => get_string('role_presenter', 'mod_teamsmeeting'),
        ];
    }

    /** @return array */
    public static function chat_modes(): array {
        return [
            'enabled' => get_string('chat_enabled', 'mod_teamsmeeting'),
            'limited' => get_string('chat_limited', 'mod_teamsmeeting'),
            'disabled' => get_string('chat_disabled', 'mod_teamsmeeting'),
        ];
    }
}
