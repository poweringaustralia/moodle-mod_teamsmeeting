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
 * Matches anonymous Teams attendees (who type their own name) to the Moodle users who clicked join.
 *
 * A Teams attendance record without an email is matched automatically only when:
 *  - the typed name closely matches a learner who clicked the Moodle join link around that session, and
 *  - nobody else is a near-equal match, in either direction.
 * Everything else is left for the teacher, with suggestions.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attendance_matcher {
    /** Score needed to match without a teacher. */
    const AUTO = 0.85;
    /** Score needed to be offered as a suggestion. */
    const SUGGEST = 0.5;
    /** The best match must beat the runner-up by this much. */
    const MARGIN = 0.1;
    /** Join clicks this long before a session starts still count. */
    const EARLY = 30 * MINSECS;
    /** Assumed session length when Teams gives no end time. */
    const DEFAULT_LENGTH = 4 * HOURSECS;

    /**
     * Normalise a name for comparison: drop "(Guest)"-style tags, accents, punctuation and case.
     *
     * @param string $name
     * @return string
     */
    public static function normalise(string $name): string {
        $name = preg_replace('/[\(\[][^\)\]]*[\)\]]/u', ' ', $name);
        $name = \core_text::strtolower(\core_text::specialtoascii($name));
        $name = str_replace(["'", '’'], '', $name);
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name);
        return trim(preg_replace('/\s+/', ' ', $name));
    }

    /**
     * How well a typed name matches a user, 0..1.
     *
     * @param string $typed Name as typed in Teams
     * @param \stdClass $user With firstname, lastname and optionally alternatename
     * @return float
     */
    public static function score(string $typed, \stdClass $user): float {
        $t = self::normalise($typed);
        $last = self::normalise((string)$user->lastname);
        if ($t === '') {
            return 0.0;
        }
        $firsts = array_unique(array_filter([self::normalise((string)$user->firstname),
            self::normalise((string)($user->alternatename ?? ''))]));
        $tokens = explode(' ', $t);
        $best = 0.0;
        foreach ($firsts as $first) {
            $full = trim("$first $last");
            if ($t === $full) {
                return 1.0;
            }
            $fulltokens = explode(' ', $full);
            // "Smith Jane", "Smith, Jane".
            $a = $tokens;
            $b = $fulltokens;
            sort($a);
            sort($b);
            if ($a === $b) {
                $best = max($best, 0.95);
            }
            // "Jane Q Smith": every name token present, plus a middle name or initial.
            if (count($tokens) > count($fulltokens) && !array_diff($fulltokens, $tokens)) {
                $best = max($best, 0.9);
            }
            // "Jane S" or "J Smith".
            if (count($tokens) === 2 && $last !== '') {
                [$x, $y] = $tokens;
                if (($x === $first && strlen($y) === 1 && $y === $last[0]) ||
                        (strlen($x) === 1 && $x === $first[0] && $y === $last)) {
                    $best = max($best, 0.85);
                }
            }
            // Typos: "Jane Smtih".
            $length = max(strlen($t), strlen($full));
            if ($length >= 5) {
                $ratio = 1 - levenshtein($t, $full) / $length;
                if ($ratio >= 0.8) {
                    $best = max($best, round($ratio * 0.95, 3));
                }
            }
            // First name only: never enough on its own.
            if ($t === $first) {
                $best = max($best, 0.6);
            }
        }
        return $best;
    }

    /**
     * Time window for a session, from the attendance report.
     *
     * @param int $teamsmeetingid Activity the rows belong to (restored rows all share roomid 0)
     * @param int $roomid
     * @param string $reportid
     * @return int[] [from, to]
     */
    public static function window(int $teamsmeetingid, int $roomid, string $reportid): array {
        global $DB;
        $r = $DB->get_record_sql("SELECT MIN(sessionstart) AS s, MAX(sessionend) AS e, MIN(NULLIF(firstjoin, 0)) AS fj,
                                         MAX(lastleave) AS ll
                                    FROM {teamsmeeting_attendance}
                                   WHERE teamsmeetingid = ? AND roomid = ? AND reportid = ?",
            [$teamsmeetingid, $roomid, $reportid]);
        $start = (int)($r->s ?: $r->fj);
        $end = (int)($r->e ?: $r->ll ?: $start + self::DEFAULT_LENGTH);
        return [$start - self::EARLY, $end];
    }

    /**
     * Users who clicked the Moodle join link for this room during the window, with their first click.
     *
     * @param int $teamsmeetingid Activity the rows belong to (restored rows all share roomid 0)
     * @param int $roomid
     * @param int $from
     * @param int $to
     * @return int[] userid => first click time
     */
    public static function clickers(int $teamsmeetingid, int $roomid, int $from, int $to): array {
        global $DB;
        return $DB->get_records_sql_menu("SELECT userid, MIN(timecreated)
                                            FROM {teamsmeeting_logs}
                                           WHERE teamsmeetingid = ? AND roomid = ? AND ismoderator = 0
                                                 AND timecreated BETWEEN ? AND ?
                                        GROUP BY userid", [$teamsmeetingid, $roomid, $from, $to]);
    }

    /**
     * Unmatched anonymous records of one report, grouped by normalised name (rejoins appear as separate records).
     *
     * @param int $teamsmeetingid Activity the rows belong to (restored rows all share roomid 0)
     * @param int $roomid
     * @param string $reportid
     * @return array normalised name => ['name' => as typed, 'ids' => record ids, 'duration' => seconds]
     */
    public static function unmatched(int $teamsmeetingid, int $roomid, string $reportid): array {
        global $DB;
        $rows = $DB->get_records_select('teamsmeeting_attendance',
            "teamsmeetingid = ? AND roomid = ? AND reportid = ? AND userid IS NULL AND matchmethod IS NULL
             AND displayname IS NOT NULL
             AND displayname <> '' AND (role IS NULL OR role <> 'Organizer')",
            [$teamsmeetingid, $roomid, $reportid], 'id', 'id, displayname, duration');
        $groups = [];
        foreach ($rows as $row) {
            $key = self::normalise($row->displayname);
            if ($key === '') {
                continue;
            }
            $groups[$key] ??= ['name' => $row->displayname, 'ids' => [], 'duration' => 0];
            $groups[$key]['ids'][] = (int)$row->id;
            $groups[$key]['duration'] += (int)$row->duration;
        }
        return $groups;
    }

    /**
     * Users already present in a report.
     *
     * @param int $teamsmeetingid Activity the rows belong to (restored rows all share roomid 0)
     * @param int $roomid
     * @param string $reportid
     * @return int[]
     */
    public static function present(int $teamsmeetingid, int $roomid, string $reportid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('teamsmeeting_attendance', 'DISTINCT userid',
            'teamsmeetingid = ? AND roomid = ? AND reportid = ? AND userid IS NOT NULL', [$teamsmeetingid, $roomid, $reportid]));
    }

    /**
     * Pick confident one-to-one matches from a score table.
     *
     * @param array $scores group key => [userid => score]
     * @return array group key => userid
     */
    public static function choose(array $scores): array {
        $byuser = [];
        foreach ($scores as $key => $users) {
            foreach ($users as $userid => $score) {
                $byuser[$userid][$key] = $score;
            }
        }
        $chosen = [];
        foreach ($scores as $key => $users) {
            if (!$users) {
                continue;
            }
            arsort($users);
            $userid = array_key_first($users);
            $best = $users[$userid];
            $second = array_values($users)[1] ?? 0;
            $others = $byuser[$userid];
            unset($others[$key]);
            $rival = $others ? max($others) : 0;
            if ($best >= self::AUTO && $best - $second >= self::MARGIN && $best - $rival >= self::MARGIN) {
                $chosen[$key] = $userid;
            }
        }
        return $chosen;
    }

    /**
     * Match one report's anonymous records to the learners who clicked join.
     *
     * @param int $teamsmeetingid Activity the rows belong to (restored rows all share roomid 0)
     * @param int $roomid
     * @param string $reportid
     * @return int[] Matched user ids
     */
    public static function match_report(int $teamsmeetingid, int $roomid, string $reportid): array {
        global $DB;
        if (!get_config('mod_teamsmeeting', 'namematching')) {
            return [];
        }
        $groups = self::unmatched($teamsmeetingid, $roomid, $reportid);
        if (!$groups) {
            return [];
        }
        [$from, $to] = self::window($teamsmeetingid, $roomid, $reportid);
        $clickers = array_diff_key(self::clickers($teamsmeetingid, $roomid, $from, $to),
            array_flip(self::present($teamsmeetingid, $roomid, $reportid)));
        if (!$clickers) {
            return [];
        }
        $users = $DB->get_records_list('user', 'id', array_keys($clickers), '',
            'id, firstname, lastname, alternatename');
        $scores = [];
        foreach ($groups as $key => $group) {
            $scores[$key] = [];
            foreach ($users as $user) {
                $score = self::score($group['name'], $user);
                if ($score >= self::SUGGEST) {
                    $scores[$key][(int)$user->id] = $score;
                }
            }
        }
        $matched = [];
        foreach (self::choose($scores) as $key => $userid) {
            self::assign($groups[$key]['ids'], $userid, 'name');
            $matched[] = $userid;
        }
        return $matched;
    }

    /**
     * Set the user on a group of records.
     *
     * @param int[] $ids
     * @param int|null $userid Null with method "ignored" or to undo
     * @param string|null $method name, teacher, ignored, or null to undo
     * @param int|null $by Teacher id
     */
    public static function assign(array $ids, ?int $userid, ?string $method, ?int $by = null): void {
        global $DB;
        if (!$ids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $DB->execute("UPDATE {teamsmeeting_attendance}
                         SET userid = :userid, matchmethod = :method, matchedby = :by
                       WHERE id $in", $params + ['userid' => $userid, 'method' => $method, 'by' => $by]);
    }

    /**
     * Ids of the records that belong with one record: same activity and session, same typed name, same match state.
     * Scoped to the activity: restored rows all have roomid 0 and keep the original reportid, so copies of one
     * activity restored into several courses would otherwise be treated as one session.
     *
     * @param \stdClass $record
     * @return int[]
     */
    public static function siblings(\stdClass $record): array {
        global $DB;
        $key = self::normalise((string)$record->displayname);
        $ids = [];
        $rows = $DB->get_records('teamsmeeting_attendance', ['teamsmeetingid' => $record->teamsmeetingid,
            'roomid' => $record->roomid, 'reportid' => $record->reportid], '', 'id, displayname, userid, matchmethod');
        foreach ($rows as $row) {
            if (self::normalise((string)$row->displayname) === $key && $row->userid == $record->userid
                    && $row->matchmethod == $record->matchmethod) {
                $ids[] = (int)$row->id;
            }
        }
        return $ids;
    }
}
