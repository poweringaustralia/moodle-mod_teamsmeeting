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

namespace mod_teamsmeeting\local\recap;

use mod_teamsmeeting\local\azure_auth;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/filelib.php');

/**
 * Renders recap clips with Azure AI Speech text-to-speech avatar (batch synthesis).
 *
 * One clip per recap part: clip 0 is the summary narration, clips 1..n each ask one quiz question.
 * Separate jobs keep each output a single MP4 that the player can pause between, and avoid needing
 * an Azure storage container.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class avatar {
    /** Batch synthesis API version. */
    const API_VERSION = '2024-08-01';

    /** Give up after this long. */
    const TIMEOUT = 2 * HOURSECS;

    /** New jobs to submit per task run (Azure S0 allows 2 batch avatar creates a minute). */
    const SUBMITS_PER_RUN = 2;

    /**
     * Whether Azure Speech is configured.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        $c = get_config('mod_teamsmeeting');
        return !empty($c->speechendpoint) && (azure_auth::use_entra() || !empty($c->speechkey));
    }

    /**
     * The spoken text for each clip.
     *
     * @param \stdClass $recap
     * @return string[] index => text
     */
    public static function clip_texts(\stdClass $recap): array {
        $texts = [trim((string)$recap->script)];
        $letters = range('A', 'Z');
        foreach (json_decode($recap->questions ?? '[]', true) ?: [] as $i => $q) {
            $spoken = get_string('avatarquestion', 'mod_teamsmeeting', $i + 1) . ' ' . $q['question'];
            foreach ($q['options'] as $j => $option) {
                $spoken .= "\r\n" . $letters[$j] . '. ' . $option;
            }
            $texts[] = $spoken;
        }
        return $texts;
    }

    /**
     * Queue one batch job per clip and submit the first ones.
     *
     * Azure's S0 tier accepts only 2 new batch avatar jobs a minute (HTTP 429 beyond that), so clips
     * wait as "Queued" and poll() submits the rest on later runs (the task re-runs every minute).
     *
     * @param \stdClass $recap
     * @return array Video state stored in the recap's "videos" field.
     */
    public function submit(\stdClass $recap): array {
        $state = ['submitted' => time(), 'clips' => []];
        foreach (self::clip_texts($recap) as $i => $text) {
            $state['clips'][$i] = ['job' => '', 'status' => 'Queued', 'text' => $text, 'duration' => 0];
        }
        return $this->submit_queued($recap, $state);
    }

    /**
     * Submit up to SUBMITS_PER_RUN queued clips; stop early if Azure says to slow down.
     *
     * @param \stdClass $recap
     * @param array $state
     * @return array Updated state.
     */
    protected function submit_queued(\stdClass $recap, array $state): array {
        $c = get_config('mod_teamsmeeting');
        $sent = 0;
        foreach ($state['clips'] as $i => &$clip) {
            if (($clip['status'] ?? '') !== 'Queued') {
                continue;
            }
            if ($sent >= self::SUBMITS_PER_RUN) {
                break;
            }
            $jobid = 'moodle-tm-' . $recap->id . '-' . $i . '-' . random_string(8);
            $avatarconfig = [
                'talkingAvatarCharacter' => $c->avatarcharacter ?: 'lisa',
                'videoFormat' => 'mp4',
                'videoCodec' => 'h264', // Plays in every browser (the service default, HEVC, does not).
                'subtitleType' => 'none', // Moodle serves its own WebVTT captions.
                'backgroundColor' => $c->avatarbackground ?: '#FFFFFFFF',
            ];
            // Some avatars (rowan, celine, nia, malik) have no styles: leave the setting blank for those.
            $style = trim((string)($c->avatarstyle ?? 'casual-sitting'));
            if ($style !== '') {
                $avatarconfig['talkingAvatarStyle'] = $style;
            }
            $body = [
                'inputKind' => 'PlainText',
                'inputs' => [['content' => $clip['text']]],
                'synthesisConfig' => ['voice' => $c->avatarvoice ?: 'en-US-AvaMultilingualNeural'],
                'avatarConfig' => $avatarconfig,
                'properties' => ['timeToLiveInHours' => 48],
            ];
            if ($this->request('PUT', $jobid, $body, true) === null) {
                break; // Rate limited: try again on the next run.
            }
            $clip['job'] = $jobid;
            $clip['status'] = 'NotStarted';
            $sent++;
        }
        unset($clip);
        return $state;
    }

    /**
     * Poll jobs; download finished clips into Moodle file storage.
     *
     * @param \stdClass $recap
     * @param \context_module $context
     * @param array $state From submit().
     * @return array [updated state, bool all done]
     */
    public function poll(\stdClass $recap, \context_module $context, array $state): array {
        $state = $this->submit_queued($recap, $state);
        $done = true;
        foreach ($state['clips'] as $i => &$clip) {
            if ($clip['status'] === 'Stored') {
                continue;
            }
            if ($clip['status'] === 'Queued') {
                $done = false;
                continue;
            }
            $job = $this->request('GET', $clip['job'], null, true);
            if ($job === null) {
                $done = false; // Rate limited: check again on the next run.
                continue;
            }
            $clip['status'] = $job['status'] ?? 'Unknown';
            if ($clip['status'] === 'Failed') {
                throw new \moodle_exception('avatarfailed', 'mod_teamsmeeting', '', null,
                    json_encode($job['properties']['error'] ?? $job));
            }
            if ($clip['status'] !== 'Succeeded') {
                $done = false;
                continue;
            }
            $clip['duration'] = (int)($job['properties']['durationInMilliseconds'] ?? 0);
            $this->store($context, $recap->id, $i, $job['outputs']['result'], $clip);
            $clip['status'] = 'Stored';
            try {
                $this->request('DELETE', $clip['job']);
            } catch (\moodle_exception $e) {
                // The service deletes it after timeToLiveInHours anyway.
                debugging('mod_teamsmeeting: avatar job cleanup failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        unset($clip);
        if (!$done && time() - ($state['submitted'] ?? time()) > self::TIMEOUT) {
            throw new \moodle_exception('avatartimeout', 'mod_teamsmeeting');
        }
        return [$state, $done];
    }

    /**
     * Download an output video and save it with generated captions.
     *
     * @param \context_module $context
     * @param int $recapid
     * @param int $index
     * @param string $url
     * @param array $clip
     */
    protected function store(\context_module $context, int $recapid, int $index, string $url, array $clip): void {
        $tmp = make_request_directory() . "/clip{$index}.mp4";
        $curl = new \curl(['ignoresecurity' => true]);
        if (!azure_auth::use_entra()) {
            $curl->setHeader(['Ocp-Apim-Subscription-Key: ' . get_config('mod_teamsmeeting', 'speechkey')]);
        } else if (self::same_host($url, (string)get_config('mod_teamsmeeting', 'speechendpoint'))) {
            // Send the Entra token only to the Speech endpoint itself. Results are normally pre-signed
            // (SAS) storage URLs: they need no header, and Azure Storage would try to use one.
            $curl->setHeader([self::auth_header()]);
        }
        $fh = fopen($tmp, 'w');
        $curl->download_one($url, null, ['file' => $fh, 'timeout' => 600, 'followlocation' => true]);
        fclose($fh);
        $status = (int)($curl->get_info()['http_code'] ?? 0);
        if ($status < 200 || $status >= 300 || !filesize($tmp)) {
            throw new \moodle_exception('avatardownloadfailed', 'mod_teamsmeeting', '', null, "HTTP $status");
        }
        $fs = get_file_storage();
        $record = ['contextid' => $context->id, 'component' => 'mod_teamsmeeting', 'filearea' => 'recapvideo',
            'itemid' => $recapid, 'filepath' => '/'];
        foreach (["clip{$index}.mp4", "clip{$index}.vtt"] as $name) {
            if ($existing = $fs->get_file($context->id, 'mod_teamsmeeting', 'recapvideo', $recapid, '/', $name)) {
                $existing->delete();
            }
        }
        $fs->create_file_from_pathname($record + ['filename' => "clip{$index}.mp4", 'mimetype' => 'video/mp4'], $tmp);
        $fs->create_file_from_string($record + ['filename' => "clip{$index}.vtt", 'mimetype' => 'text/vtt'],
            self::captions($clip['text'], $clip['duration']));
    }

    /**
     * Build WebVTT captions by spreading sentences over the clip length in proportion to their length.
     *
     * @param string $text
     * @param int $durationms
     * @return string
     */
    public static function captions(string $text, int $durationms): string {
        $sentences = preg_split('/(?<=[.!?])\s+|\r?\n/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $total = max(1, array_sum(array_map('mb_strlen', $sentences)));
        $duration = max(1000, $durationms ?: (int)($total * 65)); // About 15 characters per second if unknown.
        $out = "WEBVTT\n\n";
        $t = 0;
        foreach ($sentences as $n => $s) {
            $len = (int)round($duration * mb_strlen($s) / $total);
            $out .= ($n + 1) . "\n" . self::stamp($t) . ' --> ' . self::stamp(min($duration, $t + $len)) . "\n" . $s . "\n\n";
            $t += $len;
        }
        return $out;
    }

    /**
     * WebVTT timestamp.
     *
     * @param int $ms
     * @return string
     */
    protected static function stamp(int $ms): string {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000),
            intdiv($ms % 60000, 1000), $ms % 1000);
    }

    /**
     * The header that authenticates to the Speech resource: its key, or a Microsoft Entra token.
     *
     * @return string
     */
    protected static function auth_header(): string {
        $c = get_config('mod_teamsmeeting');
        if (!azure_auth::use_entra()) {
            return 'Ocp-Apim-Subscription-Key: ' . $c->speechkey;
        }
        // Entra tokens are only accepted on the resource's custom domain, not the regional endpoint.
        $host = strtolower((string)parse_url((string)$c->speechendpoint, PHP_URL_HOST));
        if (!str_ends_with($host, '.cognitiveservices.azure.com')) {
            throw new \moodle_exception('entraneedscustomdomain', 'mod_teamsmeeting', '', s($c->speechendpoint));
        }
        return 'Authorization: Bearer ' . azure_auth::token(azure_auth::SPEECH);
    }

    /**
     * Whether two URLs have the same host.
     *
     * @param string $a
     * @param string $b
     * @return bool
     */
    protected static function same_host(string $a, string $b): bool {
        $host = strtolower((string)parse_url($a, PHP_URL_HOST));
        return $host !== '' && $host === strtolower((string)parse_url($b, PHP_URL_HOST));
    }

    /**
     * Call the batch synthesis API.
     *
     * @param string $method PUT, GET or DELETE
     * @param string $jobid
     * @param array|null $body
     * @param bool $soft429 Return null on HTTP 429 (rate limited) instead of throwing.
     * @return array|null
     */
    protected function request(string $method, string $jobid, ?array $body = null, bool $soft429 = false): ?array {
        $c = get_config('mod_teamsmeeting');
        $url = rtrim($c->speechendpoint, '/') . '/avatar/batchsyntheses/' . rawurlencode($jobid)
            . '?api-version=' . self::API_VERSION;
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader([self::auth_header(), 'Content-Type: application/json']);
        switch ($method) {
            case 'PUT':
                $raw = $curl->post($url, json_encode($body), ['CURLOPT_CUSTOMREQUEST' => 'PUT']);
                break;
            case 'DELETE':
                $raw = $curl->delete($url);
                break;
            default:
                $raw = $curl->get($url);
        }
        $status = (int)($curl->get_info()['http_code'] ?? 0);
        if ($status === 429 && $soft429) {
            return null;
        }
        if ($status < 200 || $status >= 300) {
            throw new \moodle_exception('avatarrequestfailed', 'mod_teamsmeeting', '', null, "$method $jobid → HTTP $status: $raw");
        }
        return $raw === '' ? [] : (json_decode($raw, true) ?: []);
    }
}
