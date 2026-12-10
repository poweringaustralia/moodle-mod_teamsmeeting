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

namespace mod_teamsmeeting\task;

use mod_teamsmeeting\local\recap\generator;
use mod_teamsmeeting\local\recap\manager;

/**
 * Generate a recap draft from a transcript with Claude, then ask the teachers to review it.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_recap extends \core\task\adhoc_task {

    /**
     * Run.
     */
    public function execute() {
        global $DB;
        $recapid = (int)$this->get_custom_data()->recapid;
        $recap = $DB->get_record('teamsmeeting_recaps', ['id' => $recapid]);
        if (!$recap || $recap->status === 'published') {
            return;
        }
        $tm = $DB->get_record('teamsmeeting', ['id' => $recap->teamsmeetingid]);
        $cm = $tm ? get_coursemodule_from_instance('teamsmeeting', $tm->id, $tm->course) : null;
        if (!$cm) {
            return;
        }
        if (!\mod_teamsmeeting\local\course_policy::allows_ai((int)$tm->course)) {
            // The course stopped allowing AI after this was queued: send nothing to the AI or avatar service.
            manager::fail($recapid, get_string('recapaidisabled', 'mod_teamsmeeting'));
            return;
        }
        try {
            (new generator())->generate($recap);
            $recap = $DB->get_record('teamsmeeting_recaps', ['id' => $recapid]);
            manager::notify_teachers($recap, $tm, $cm, 'recapreviewsubject');
            mtrace("mod_teamsmeeting: recap {$recapid} ready for review");
        } catch (\Throwable $e) {
            $detail = $e->getMessage() . (isset($e->debuginfo) ? ' ' . $e->debuginfo : '');
            manager::fail($recapid, $detail);
            manager::notify_teachers($recap, $tm, $cm, 'recapfailedsubject');
            mtrace("mod_teamsmeeting: recap {$recapid} failed: $detail");
        }
    }
}
