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

namespace mod_teamsmeeting\form;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Course policy form: transcription and AI for all Teams meeting activities in a course.
 *
 * Custom data: courseid, hasrecaps (bool).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_policy_form extends \moodleform {

    /**
     * Definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $p = 'mod_teamsmeeting';
        $mform->addElement('hidden', 'id', $this->_customdata['courseid']);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('selectyesno', 'allowtranscription', get_string('policy_allowtranscription', $p));
        $mform->addHelpButton('allowtranscription', 'policy_allowtranscription', $p);

        $mform->addElement('selectyesno', 'allowai', get_string('policy_allowai', $p));
        $mform->addHelpButton('allowai', 'policy_allowai', $p);
        $mform->hideIf('allowai', 'allowtranscription', 'eq', 0);

        if ($this->_customdata['hasrecaps']) {
            $mform->addElement('advcheckbox', 'deleterecaps', get_string('policy_deleterecaps', $p));
            $mform->addHelpButton('deleterecaps', 'policy_deleterecaps', $p);
            $mform->hideIf('deleterecaps', 'allowai', 'eq', 1);
        }
        $this->add_action_buttons();
    }
}
