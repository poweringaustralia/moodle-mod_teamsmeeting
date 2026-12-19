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
 * Activity settings form.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use mod_teamsmeeting\local\options;

/**
 * Activity settings form.
 */
class mod_teamsmeeting_mod_form extends moodleform_mod {

    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;
        $p = 'mod_teamsmeeting';
        $cfg = get_config($p);

        if (!\mod_teamsmeeting\local\graph\client::is_configured()) {
            $mform->addElement('static', 'notconfigured', '',
                html_writer::div(get_string('notconfigured', $p), 'alert alert-warning'));
        }

        // General.
        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('select', 'instancetype', get_string('instancetype', $p), options::instance_types());
        $mform->addHelpButton('instancetype', 'instancetype', $p);
        $mform->addElement('text', 'name', get_string('name'), ['size' => 64]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();
        $mform->addElement('textarea', 'welcome', get_string('welcome', $p), ['rows' => 3, 'cols' => 60]);
        $mform->setType('welcome', PARAM_TEXT);
        $mform->addHelpButton('welcome', 'welcome', $p);

        // Schedule (BBB "Open"/"Close").
        $mform->addElement('header', 'schedule', get_string('schedule', $p));
        $mform->addElement('date_time_selector', 'openingtime', get_string('openingtime', $p), ['optional' => true]);
        $mform->addHelpButton('openingtime', 'openingtime', $p);
        $mform->addElement('date_time_selector', 'closingtime', get_string('closingtime', $p), ['optional' => true]);
        if (!empty($cfg->allowinvites)) {
            $mform->addElement('advcheckbox', 'sendinvites', get_string('sendinvites', $p));
            $mform->addHelpButton('sendinvites', 'sendinvites', $p);
            $mform->disabledIf('sendinvites', 'openingtime[enabled]');
        }

        // Lobby and roles (BBB "Wait for moderator" / "Participants").
        $mform->addElement('header', 'roles', get_string('lobbyandroles', $p));
        $mform->addElement('select', 'lobbybypass', get_string('lobbybypass', $p), options::lobby_bypass());
        $mform->addHelpButton('lobbybypass', 'lobbybypass', $p);
        $mform->setDefault('lobbybypass', $cfg->default_lobbybypass ?? 'organization');
        // Only organisers/co-organisers skip the lobby, and Teams only makes tenant accounts co-organisers.
        $mform->addElement('static', 'externalmoderatorsnote', '',
            \html_writer::div(get_string('externalmoderatorsnote', $p), 'alert alert-warning mb-0'));
        $mform->hideIf('externalmoderatorsnote', 'lobbybypass', 'neq', 'organizer');
        $mform->addElement('select', 'moderatorrole', get_string('moderatorrole', $p), options::moderator_roles());
        $mform->addHelpButton('moderatorrole', 'moderatorrole', $p);
        $mform->setDefault('moderatorrole', $cfg->default_moderatorrole ?? 'coorganizer');
        $mform->addElement('select', 'allowedpresenters', get_string('allowedpresenters', $p),
            options::allowed_presenters());
        $mform->addHelpButton('allowedpresenters', 'allowedpresenters', $p);
        $mform->setDefault('allowedpresenters', $cfg->default_allowedpresenters ?? 'roleIsPresenter');
        $mform->addElement('advcheckbox', 'addparticipants', get_string('addparticipants', $p));
        $mform->addHelpButton('addparticipants', 'addparticipants', $p);
        $mform->setDefault('addparticipants', $cfg->default_addparticipants ?? 1);
        $mform->addElement('advcheckbox', 'passcoderequired', get_string('passcoderequired', $p));
        $mform->addHelpButton('passcoderequired', 'passcoderequired', $p);

        // Lock settings (BBB "Lock settings").
        $mform->addElement('header', 'locksettings', get_string('locksettings', $p));
        $mform->addElement('select', 'allowchat', get_string('allowchat', $p), options::chat_modes());
        $mform->setDefault('allowchat', $cfg->default_allowchat ?? 'enabled');
        foreach (['allowcamera', 'allowmic', 'allowreactions'] as $flag) {
            $mform->addElement('advcheckbox', $flag, get_string($flag, $p));
            $mform->setDefault($flag, $cfg->{'default_' . $flag} ?? 1);
        }
        $mform->addHelpButton('allowmic', 'allowmic', $p);

        // Recording (BBB "Recording").
        $mform->addElement('header', 'recording', get_string('recordingheader', $p));
        $mform->addElement('advcheckbox', 'allowrecording', get_string('allowrecording', $p));
        $mform->setDefault('allowrecording', $cfg->default_allowrecording ?? 1);
        $mform->addElement('advcheckbox', 'recordautomatically', get_string('recordautomatically', $p));
        $mform->setDefault('recordautomatically', $cfg->default_recordautomatically ?? 0);
        $mform->disabledIf('recordautomatically', 'allowrecording');
        $policy = \mod_teamsmeeting\local\course_policy::get((int)$this->get_course()->id);
        $policynote = function(string $key) use ($mform, $p) {
            $mform->addElement('static', $key . 'note', '', \html_writer::div(get_string($key, $p), 'alert alert-info mb-0'));
        };
        if ($policy->allowtranscription) {
            $mform->addElement('advcheckbox', 'allowtranscription', get_string('allowtranscription', $p));
            $mform->setDefault('allowtranscription', $cfg->default_allowtranscription ?? 1);
        } else {
            // Course policy: transcription is not allowed. Teachers cannot turn it on.
            $mform->addElement('hidden', 'allowtranscription', 0);
            $mform->setType('allowtranscription', PARAM_INT);
            $mform->setConstant('allowtranscription', 0);
            $policynote('policynotranscription');
        }
        $mform->addElement('advcheckbox', 'showrecordings', get_string('showrecordings', $p));
        $mform->setDefault('showrecordings', 1);
        $mform->addHelpButton('showrecordings', 'showrecordings', $p);
        $mform->addElement('advcheckbox', 'showtranscripts', get_string('showtranscripts', $p));
        $mform->setDefault('showtranscripts', 1);

        // AI session recap: summary, quiz and optional avatar video, reviewed by the teacher before publishing.
        if (!empty($cfg->enablerecaps) && !$policy->allowai) {
            // Course policy: no AI in this course.
            $mform->addElement('header', 'recapheader', get_string('recapheader', $p));
            $policynote('policynoai');
        } else if (!empty($cfg->enablerecaps)) {
            $mform->addElement('header', 'recapheader', get_string('recapheader', $p));
            $mform->addElement('advcheckbox', 'recapenabled', get_string('recapenabled', $p));
            $mform->addHelpButton('recapenabled', 'recapenabled', $p);
            $mform->disabledIf('recapenabled', 'allowtranscription');
            $mform->addElement('select', 'recapquestions', get_string('recapquestions', $p),
                array_combine(range(3, 10), range(3, 10)));
            $mform->setDefault('recapquestions', 5);
            $mform->hideIf('recapquestions', 'recapenabled');
            if (\mod_teamsmeeting\local\recap\avatar::is_configured()) {
                $mform->addElement('advcheckbox', 'recapavatar', get_string('recapavatar', $p));
                $mform->addHelpButton('recapavatar', 'recapavatar', $p);
                $mform->hideIf('recapavatar', 'recapenabled');
            }
            $mform->addElement('select', 'recapnotify', get_string('recapnotify', $p), [
                'all' => get_string('recapnotify_all', $p),
                'absent' => get_string('recapnotify_absent', $p),
                'none' => get_string('recapnotify_none', $p),
            ]);
            $mform->hideIf('recapnotify', 'recapenabled');
        }

        // Attendance-based grade (LTI Assignment & Grade Services equivalent).
        $this->standard_grading_coursemodule_elements();
        $mform->addElement('text', 'grademinutes', get_string('grademinutes', $p), ['size' => 5]);
        $mform->setType('grademinutes', PARAM_INT);
        $mform->setDefault('grademinutes', 60);
        $mform->addHelpButton('grademinutes', 'grademinutes', $p);
        $mform->hideIf('grademinutes', 'grade[modgrade_type]', 'eq', 'none');

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Custom completion rules.
     *
     * @return array
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $p = 'mod_teamsmeeting';
        $suffix = $this->get_suffix();

        $mform->addElement('advcheckbox', 'completionjoin' . $suffix, '', get_string('completionjoin', $p));

        $group = [
            $mform->createElement('advcheckbox', 'completionattendanceenabled' . $suffix, '',
                get_string('completionattendance', $p)),
            $mform->createElement('text', 'completionattendance' . $suffix, '', ['size' => 4]),
            $mform->createElement('static', 'completionattendanceunit' . $suffix, '', get_string('minutes')),
        ];
        $mform->setType('completionattendance' . $suffix, PARAM_INT);
        $mform->addGroup($group, 'completionattendancegroup' . $suffix, '', ' ', false);
        $mform->disabledIf('completionattendance' . $suffix, 'completionattendanceenabled' . $suffix);
        return ['completionjoin' . $suffix, 'completionattendancegroup' . $suffix];
    }

    /**
     * Whether any custom rule is enabled.
     *
     * @param array $data
     * @return bool
     */
    public function completion_rule_enabled($data) {
        $suffix = $this->get_suffix();
        return !empty($data['completionjoin' . $suffix])
            || (!empty($data['completionattendanceenabled' . $suffix]) && !empty($data['completionattendance' . $suffix]));
    }

    /**
     * Prepare defaults when editing.
     *
     * @param array $defaults
     */
    public function data_preprocessing(&$defaults) {
        $suffix = $this->get_suffix();
        $defaults['completionattendanceenabled' . $suffix] = !empty($defaults['completionattendance']) ? 1 : 0;
        if (empty($defaults['completionattendance'])) {
            $defaults['completionattendance'] = 30;
        }
    }

    /**
     * Strip disabled completion values.
     *
     * @param stdClass $data
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        if (!empty($data->completionunlocked)) {
            $suffix = $this->get_suffix();
            $autocompletion = !empty($data->{'completion' . $suffix}) &&
                $data->{'completion' . $suffix} == COMPLETION_TRACKING_AUTOMATIC;
            if (!$autocompletion || empty($data->{'completionattendanceenabled' . $suffix})) {
                $data->{'completionattendance' . $suffix} = 0;
            }
            if (!$autocompletion) {
                $data->{'completionjoin' . $suffix} = 0;
            }
        }
    }

    /**
     * Validation.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!empty($data['openingtime']) && !empty($data['closingtime']) && $data['closingtime'] <= $data['openingtime']) {
            $errors['closingtime'] = get_string('closingtimeerror', 'mod_teamsmeeting');
        }
        if (!empty($data['sendinvites']) && empty($data['openingtime'])) {
            $errors['sendinvites'] = get_string('sendinvitesneedstime', 'mod_teamsmeeting');
        }
        if (isset($data['grademinutes']) && $data['grademinutes'] < 1) {
            $errors['grademinutes'] = get_string('err_numeric', 'form');
        }
        return $errors;
    }
}
