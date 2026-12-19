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

namespace mod_teamsmeeting\local\graph;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/filelib.php');

use mod_teamsmeeting\local\options;

/**
 * Minimal Microsoft Graph client using app-only (client credentials) authentication.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class client {
    /** @var string Graph base URL including version. */
    protected string $base;
    /** @var string Login authority base URL. */
    protected string $login;
    /** @var string Graph resource (for the .default scope). */
    protected string $resource;

    /**
     * Constructor.
     */
    public function __construct() {
        $cloud = get_config('mod_teamsmeeting', 'cloud') ?: 'global';
        [$graph, $login] = options::endpoints()[$cloud] ?? options::endpoints()['global'];
        $this->resource = $graph;
        $this->base = $graph . '/v1.0';
        $this->login = $login;
    }

    /**
     * Whether the admin has filled in the connection settings.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        $c = get_config('mod_teamsmeeting');
        return !empty($c->tenantid) && !empty($c->clientid) && !empty($c->clientsecret) && !empty($c->serviceaccount);
    }

    /**
     * Get (and cache) an app-only access token.
     *
     * @param bool $force Ignore the cache.
     * @return string
     */
    protected function token(bool $force = false): string {
        $cache = \cache::make('mod_teamsmeeting', 'token');
        $cached = $force ? false : $cache->get('app');
        if ($cached && $cached['expires'] > time() + 60) {
            return $cached['token'];
        }
        $c = get_config('mod_teamsmeeting');
        if (!self::is_configured()) {
            throw new graph_exception('notconfigured');
        }
        $curl = new \curl();
        $response = $curl->post($this->login . '/' . rawurlencode($c->tenantid) . '/oauth2/v2.0/token', [
            'client_id' => $c->clientid,
            'client_secret' => $c->clientsecret,
            'scope' => $this->resource . '/.default',
            'grant_type' => 'client_credentials',
        ]);
        $data = json_decode($response, true);
        if (empty($data['access_token'])) {
            throw new graph_exception('tokenerror', $data['error_description'] ?? $response);
        }
        $cache->set('app', ['token' => $data['access_token'], 'expires' => time() + (int)($data['expires_in'] ?? 3000)]);
        return $data['access_token'];
    }

    /**
     * Perform a JSON request.
     *
     * @param string $method GET, POST, PATCH or DELETE.
     * @param string $path Path relative to /v1.0 (or an absolute nextLink URL).
     * @param array|null $body JSON body.
     * @param bool $retried Internal: whether we already retried after a 401/429.
     * @return array|null Decoded body (null on 204).
     */
    public function request(string $method, string $path, ?array $body = null, bool $retried = false): ?array {
        $url = str_starts_with($path, 'https://') ? $path : $this->base . $path;
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader([
            'Authorization: Bearer ' . $this->token($retried),
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        $payload = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES);
        switch ($method) {
            case 'GET':
                $raw = $curl->get($url);
                break;
            case 'POST':
                $raw = $curl->post($url, $payload);
                break;
            case 'PATCH':
                $raw = $curl->patch($url, $payload);
                break;
            case 'DELETE':
                $raw = $curl->delete($url);
                break;
            default:
                throw new \coding_exception('Unsupported method ' . $method);
        }
        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);

        if (!$retried && ($status === 401 || $status === 429 || $status === 503)) {
            if ($status !== 401) {
                $headers = $curl->getResponse();
                $wait = min(10, max(1, (int)($headers['Retry-After'] ?? 2)));
                sleep($wait);
            }
            return $this->request($method, $path, $body, true);
        }
        if ($status === 204 || ($status >= 200 && $status < 300 && $raw === '')) {
            return null;
        }
        $data = json_decode($raw, true);
        if ($status < 200 || $status >= 300) {
            $msg = $data['error']['message'] ?? ($curl->error ?: $raw);
            throw new graph_exception('graphrequestfailed', "$method $path → HTTP $status: $msg", $status);
        }
        return $data;
    }

    /**
     * GET following @odata.nextLink.
     *
     * @param string $path
     * @param int $maxpages Safety limit.
     * @return array All items in "value".
     */
    public function get_all(string $path, int $maxpages = 20): array {
        $items = [];
        $next = $path;
        while ($next && $maxpages-- > 0) {
            $data = $this->request('GET', $next);
            $items = array_merge($items, $data['value'] ?? []);
            $next = $data['@odata.nextLink'] ?? null;
        }
        return $items;
    }

    /**
     * Stream binary content (e.g. a recording) straight to the browser, passing through Range requests.
     *
     * @param string $path Graph path to a /content endpoint.
     * @param string $contenttype Content type to send if Graph does not provide one.
     * @param string $filename Download file name.
     */
    public function stream(string $path, string $contenttype, string $filename): void {
        $headers = ['Authorization: Bearer ' . $this->token()];
        if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', $_SERVER['HTTP_RANGE'])) {
            $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
        }
        \core\session\manager::write_close();
        while (ob_get_level()) {
            ob_end_clean();
        }
        $sentheaders = false;
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => true, // Graph may 302 to a pre-authenticated download URL.
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$sentheaders) {
                $trim = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $trim, $m)) {
                    http_response_code((int)$m[1]);
                } else if (preg_match('/^(Content-Length|Content-Range|Accept-Ranges|Content-Type):/i', $trim)) {
                    header($trim);
                    if (stripos($trim, 'Content-Type:') === 0) {
                        $sentheaders = true;
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$sentheaders, $contenttype, $filename) {
                if (!$sentheaders) {
                    header('Content-Type: ' . $contenttype);
                    $sentheaders = true;
                }
                static $disposition = false;
                if (!$disposition) {
                    header('Content-Disposition: inline; filename="' . rawurlencode($filename) . '"');
                    header('Cache-Control: private, max-age=0');
                    $disposition = true;
                }
                echo $chunk;
                flush();
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    /**
     * Download text content (e.g. a VTT transcript) into memory.
     *
     * @param string $path Graph path to a /content endpoint.
     * @return string
     */
    public function download(string $path): string {
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Authorization: Bearer ' . $this->token()]);
        $body = $curl->get($this->base . $path, [], ['CURLOPT_FOLLOWLOCATION' => true, 'CURLOPT_MAXREDIRS' => 5]);
        $status = (int)($curl->get_info()['http_code'] ?? 0);
        if ($status < 200 || $status >= 300) {
            throw new graph_exception('graphrequestfailed', "GET $path → HTTP $status", $status);
        }
        return (string)$body;
    }

    /**
     * Resolve a UPN or email to an Entra object id (cached).
     *
     * @param string $upn
     * @return string|null
     */
    public function user_id(string $upn): ?string {
        $upn = \core_text::strtolower(trim($upn));
        if ($upn === '') {
            return null;
        }
        $cache = \cache::make('mod_teamsmeeting', 'entraids');
        $hit = $cache->get($upn);
        if ($hit !== false) {
            return $hit['id'];
        }
        $id = null;
        try {
            $data = $this->request('GET', '/users/' . rawurlencode($upn) . '?$select=id');
            $id = $data['id'] ?? null;
        } catch (graph_exception $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            // Fall back to mail lookup for tenants where email differs from UPN.
            $filter = rawurlencode("mail eq '" . str_replace("'", "''", $upn) . "'");
            $found = $this->request('GET', '/users?$select=id&$filter=' . $filter);
            $id = $found['value'][0]['id'] ?? null;
        }
        // Only cache hits, so an account created (or fixed) in Entra is picked up straight away.
        if ($id) {
            $cache->set($upn, ['id' => $id]);
        }
        return $id;
    }
}
