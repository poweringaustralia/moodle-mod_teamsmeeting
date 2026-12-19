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
 * How mod_teamsmeeting signs in to Azure AI services (Microsoft Foundry and Azure AI Speech).
 *
 * In "key" mode the plugin sends the API keys from its settings, as before. In "entra" mode it sends
 * Microsoft Entra access tokens instead, so no Azure key needs to be stored in Moodle. A helper on
 * the host (pa-ai-token) refreshes the tokens from the server's Azure Arc managed identity and writes
 * them, readable by www-data only, to the token folder, which is mounted read-only into the Moodle
 * containers. Each token file has a matching "<name>.expires" file holding its expiry (Unix time).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class azure_auth {
    /** Token for Azure AI Speech (audience https://cognitiveservices.azure.com). */
    const SPEECH = 'cognitiveservices';

    /** Token for Claude on Microsoft Foundry (audience https://ai.azure.com). */
    const FOUNDRY = 'ai';

    /** Default token folder. */
    const DEFAULT_DIR = '/run/pa-ai-token';

    /** Treat a token this close to expiry (seconds) as expired; the helper refreshes far earlier. */
    const MIN_REMAINING = 120;

    /**
     * Whether Azure calls use Microsoft Entra tokens rather than API keys.
     *
     * @return bool
     */
    public static function use_entra(): bool {
        return get_config('mod_teamsmeeting', 'azureauth') === 'entra';
    }

    /**
     * Read a current access token written by the host helper.
     *
     * @param string $name self::SPEECH or self::FOUNDRY
     * @return string the token (never log or display it)
     * @throws \moodle_exception if the token is missing, unreadable or about to expire
     */
    public static function token(string $name): string {
        if (!in_array($name, [self::SPEECH, self::FOUNDRY], true)) {
            throw new \coding_exception("Unknown Entra token name: $name");
        }
        $dir = rtrim(trim((string)get_config('mod_teamsmeeting', 'entratokendir')), '/');
        if ($dir === '') {
            $dir = self::DEFAULT_DIR;
        }
        if ($dir[0] !== '/' || str_contains($dir, '..')) {
            throw new \moodle_exception('entratokenmissing', 'mod_teamsmeeting', '', $dir);
        }
        $file = "$dir/$name";
        $token = is_readable($file) ? trim((string)file_get_contents($file)) : '';
        if ($token === '') {
            throw new \moodle_exception('entratokenmissing', 'mod_teamsmeeting', '', $file);
        }
        $expires = is_readable("$file.expires") ? (int)trim((string)file_get_contents("$file.expires")) : 0;
        if ($expires && $expires - time() < self::MIN_REMAINING) {
            throw new \moodle_exception('entratokenexpired', 'mod_teamsmeeting', '', $file);
        }
        return $token;
    }
}
