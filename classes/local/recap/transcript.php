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

/**
 * Turns a Teams WebVTT transcript into compact "[mm:ss] Speaker: text" lines.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transcript {
    /**
     * Parse WebVTT into turns, merging consecutive cues from the same speaker.
     *
     * @param string $vtt
     * @return array[] Each ['seconds' => int, 'speaker' => string, 'text' => string]
     */
    public static function parse(string $vtt): array {
        $vtt = str_replace(["\r\n", "\r"], "\n", $vtt);
        $blocks = preg_split('/\n{2,}/', trim($vtt));
        $turns = [];
        foreach ($blocks as $block) {
            if (!preg_match('/(\d{1,2}):(\d{2}):(\d{2})[.,]\d{3}\s+-->/', $block, $m)) {
                continue;
            }
            $seconds = (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
            $lines = explode("\n", $block);
            $textlines = [];
            $speaker = '';
            $started = false;
            foreach ($lines as $line) {
                if (!$started) {
                    $started = strpos($line, '-->') !== false;
                    continue;
                }
                if (preg_match('/<v\s+([^>]+)>/', $line, $vm)) {
                    $speaker = trim($vm[1]);
                }
                $textlines[] = trim(strip_tags($line));
            }
            $text = trim(preg_replace('/\s+/', ' ', implode(' ', $textlines)));
            if ($text === '') {
                continue;
            }
            $last = count($turns) - 1;
            if ($last >= 0 && $turns[$last]['speaker'] === $speaker && $seconds - $turns[$last]['end'] < 30) {
                $turns[$last]['text'] .= ' ' . $text;
                $turns[$last]['end'] = $seconds;
            } else {
                $turns[] = ['seconds' => $seconds, 'end' => $seconds, 'speaker' => $speaker, 'text' => $text];
            }
        }
        return $turns;
    }

    /**
     * Compact text form for the model.
     *
     * @param array[] $turns
     * @return string
     */
    public static function to_text(array $turns): string {
        $out = [];
        foreach ($turns as $t) {
            $out[] = '[' . self::clock($t['seconds']) . '] ' . ($t['speaker'] !== '' ? $t['speaker'] : 'Unknown') . ': ' . $t['text'];
        }
        return implode("\n", $out);
    }

    /**
     * Format seconds as m:ss or h:mm:ss.
     *
     * @param int $seconds
     * @return string
     */
    public static function clock(int $seconds): string {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    /**
     * Parse "1:02:03", "12:34" or "75" back into seconds.
     *
     * @param string $clock
     * @return int
     */
    public static function seconds(string $clock): int {
        $parts = array_map('intval', explode(':', trim($clock)));
        $seconds = 0;
        foreach ($parts as $p) {
            $seconds = $seconds * 60 + $p;
        }
        return max(0, $seconds);
    }
}
