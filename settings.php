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
 * Admin settings for mod_teamsmeeting.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_teamsmeeting\local\options;

if ($ADMIN->fulltree) {
    $p = 'mod_teamsmeeting';

    // Microsoft Entra / Graph connection.
    $settings->add(new admin_setting_heading("$p/connectionheading",
        get_string('settings_connection', $p), get_string('settings_connection_desc', $p)));
    $settings->add(new admin_setting_configtext("$p/tenantid",
        get_string('tenantid', $p), get_string('tenantid_desc', $p), '', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configtext("$p/clientid",
        get_string('clientid', $p), get_string('clientid_desc', $p), '', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configpasswordunmask("$p/clientsecret",
        get_string('clientsecret', $p), get_string('clientsecret_desc', $p), ''));
    $settings->add(new admin_setting_configselect("$p/cloud",
        get_string('cloud', $p), get_string('cloud_desc', $p), 'global', options::clouds()));

    // Organizer and identity mapping (replaces LTI SSO / role claims).
    $settings->add(new admin_setting_heading("$p/identityheading",
        get_string('settings_identity', $p), get_string('settings_identity_desc', $p)));
    $settings->add(new admin_setting_configtext("$p/serviceaccount",
        get_string('serviceaccount', $p), get_string('serviceaccount_desc', $p), '', PARAM_RAW_TRIMMED));

    $fields = [
        'email' => get_string('email'),
        'username' => get_string('username'),
        'idnumber' => get_string('idnumber'),
    ];
    if (!during_initial_install()) {
        global $DB;
        foreach ($DB->get_records('user_info_field', null, 'sortorder', 'id, shortname, name') as $f) {
            $fields['profile_field_' . $f->shortname] = format_string($f->name);
        }
    }
    $settings->add(new admin_setting_configselect("$p/upnfield",
        get_string('upnfield', $p), get_string('upnfield_desc', $p), 'email', $fields));

    // Defaults for new activities.
    $settings->add(new admin_setting_heading("$p/defaultsheading", get_string('settings_defaults', $p), ''));
    $settings->add(new admin_setting_configselect("$p/default_lobbybypass",
        get_string('lobbybypass', $p), get_string('lobbybypass_help', $p), 'organization', options::lobby_bypass()));
    $settings->add(new admin_setting_configselect("$p/default_allowedpresenters",
        get_string('allowedpresenters', $p), get_string('allowedpresenters_help', $p), 'roleIsPresenter',
        options::allowed_presenters()));
    $settings->add(new admin_setting_configselect("$p/default_moderatorrole",
        get_string('moderatorrole', $p), get_string('moderatorrole_help', $p), 'coorganizer', options::moderator_roles()));
    $settings->add(new admin_setting_configselect("$p/default_allowchat",
        get_string('allowchat', $p), '', 'enabled', options::chat_modes()));
    foreach (['allowcamera' => 1, 'allowmic' => 1, 'allowreactions' => 1, 'allowrecording' => 1,
              'recordautomatically' => 0, 'allowtranscription' => 1, 'addparticipants' => 1] as $name => $default) {
        $settings->add(new admin_setting_configcheckbox("$p/default_$name", get_string($name, $p), '', $default));
    }

    // Feature switches (equivalents of BBB "extended capabilities" / LTI services).
    $settings->add(new admin_setting_heading("$p/featuresheading", get_string('settings_features', $p), ''));
    $settings->add(new admin_setting_configcheckbox("$p/syncrecordings",
        get_string('syncrecordings', $p), get_string('syncrecordings_desc', $p), 1));
    $settings->add(new admin_setting_configcheckbox("$p/syncattendance",
        get_string('syncattendance', $p), get_string('syncattendance_desc', $p), 1));
    $settings->add(new admin_setting_configcheckbox("$p/namematching",
        get_string('namematching', $p), get_string('namematching_desc', $p), 1));
    $settings->add(new admin_setting_configcheckbox("$p/allowinvites",
        get_string('allowinvites', $p), get_string('allowinvites_desc', $p), 1));
    $settings->add(new admin_setting_configtext("$p/syncwindowdays",
        get_string('syncwindowdays', $p), get_string('syncwindowdays_desc', $p), 30, PARAM_INT));

    // AI session recaps (summary + quiz) and avatar video.
    $settings->add(new admin_setting_heading("$p/recapheading",
        get_string('settings_recaps', $p), get_string('settings_recaps_desc', $p)));
    $settings->add(new admin_setting_configcheckbox("$p/course_allowtranscription",
        get_string('course_allowtranscription', $p), get_string('course_allowtranscription_desc', $p), 1));
    $settings->add(new admin_setting_configcheckbox("$p/course_allowai",
        get_string('course_allowai', $p), get_string('course_allowai_desc', $p), 0));
    $settings->add(new admin_setting_configcheckbox("$p/enablerecaps",
        get_string('enablerecaps', $p), get_string('enablerecaps_desc', $p), 0));
    $settings->add(new admin_setting_configselect("$p/aiprovider",
        get_string('aiprovider', $p), get_string('aiprovider_desc', $p), 'anthropic', [
            'anthropic' => get_string('aiprovider_anthropic', $p),
            'foundry' => get_string('aiprovider_foundry', $p),
        ]));
    $settings->add(new admin_setting_configselect("$p/azureauth",
        get_string('azureauth', $p), get_string('azureauth_desc', $p), 'key', [
            'key' => get_string('azureauth_key', $p),
            'entra' => get_string('azureauth_entra', $p),
        ]));
    $settings->add(new admin_setting_configtext("$p/entratokendir",
        get_string('entratokendir', $p), get_string('entratokendir_desc', $p), '/run/pa-ai-token', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configpasswordunmask("$p/anthropicapikey",
        get_string('anthropicapikey', $p), get_string('anthropicapikey_desc', $p), ''));
    $settings->add(new admin_setting_configtext("$p/foundrybaseurl",
        get_string('foundrybaseurl', $p), get_string('foundrybaseurl_desc', $p), '', PARAM_URL));
    $settings->add(new admin_setting_configpasswordunmask("$p/foundryapikey",
        get_string('foundryapikey', $p), '', ''));
    $settings->add(new admin_setting_configtext("$p/foundryfallbackmodel",
        get_string('foundryfallbackmodel', $p), get_string('foundryfallbackmodel_desc', $p), 'claude-opus-4-8', PARAM_TEXT));
    $settings->add(new admin_setting_configtext("$p/aimodel",
        get_string('aimodel', $p), get_string('aimodel_desc', $p), 'claude-opus-5-5', PARAM_TEXT));
    $settings->add(new admin_setting_configselect("$p/aieffort",
        get_string('aieffort', $p), get_string('aieffort_desc', $p), 'high',
        ['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh']));

    $settings->add(new admin_setting_heading("$p/avatarheading",
        get_string('settings_avatar', $p), get_string('settings_avatar_desc', $p)));
    $settings->add(new admin_setting_configtext("$p/speechendpoint",
        get_string('speechendpoint', $p), get_string('speechendpoint_desc', $p), '', PARAM_URL));
    $settings->add(new admin_setting_configpasswordunmask("$p/speechkey",
        get_string('speechkey', $p), '', ''));
    $settings->add(new admin_setting_configtext("$p/avatarcharacter",
        get_string('avatarcharacter', $p), get_string('avatarcharacter_desc', $p), 'lisa', PARAM_ALPHANUMEXT));
    $settings->add(new admin_setting_configtext("$p/avatarstyle",
        get_string('avatarstyle', $p), get_string('avatarstyle_desc', $p), 'casual-sitting', PARAM_ALPHANUMEXT));
    $settings->add(new admin_setting_configtext("$p/avatarvoice",
        get_string('avatarvoice', $p), get_string('avatarvoice_desc', $p), 'en-US-AvaMultilingualNeural', PARAM_ALPHANUMEXT));
    $settings->add(new admin_setting_configtext("$p/avatarbackground",
        get_string('avatarbackground', $p), '', '#FFFFFFFF', PARAM_TEXT));
}
