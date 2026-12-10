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

namespace mod_teamsmeeting\event;

/**
 * A course's Teams meeting transcription and AI policy was changed.
 *
 * Other: allowtranscription, allowai, deleterecaps (0 or 1).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_policy_updated extends \core\event\base {
    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_course_policy_updated', 'mod_teamsmeeting');
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        $t = empty($this->other['allowtranscription']) ? 'not allowed' : 'allowed';
        $ai = empty($this->other['allowai']) ? 'not allowed' : 'allowed';
        $deleted = empty($this->other['deleterecaps']) ? '' : ' Existing AI recaps were deleted.';
        return "The user with id '$this->userid' set the Teams meeting policy for the course with id " .
            "'$this->courseid': transcription $t, AI recaps $ai.$deleted";
    }

    /**
     * URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/teamsmeeting/coursepolicy.php', ['id' => $this->courseid]);
    }

    /**
     * Validate.
     */
    protected function validate_data() {
        parent::validate_data();
        if ($this->contextlevel != CONTEXT_COURSE) {
            throw new \coding_exception('Context must be a course.');
        }
    }

    /**
     * Other mapping for restore.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
