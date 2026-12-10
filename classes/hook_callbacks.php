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

namespace mod_teamsmeeting;

use core_course\hook\after_form_definition;
use core_course\hook\after_form_submission;
use mod_teamsmeeting\local\course_policy;

/**
 * Hook callbacks: the transcription and AI policy on Moodle's own course settings form (Moodle 4.4 and later).
 *
 * Shown only to people who hold mod/teamsmeeting:managecoursepolicy (course creators and managers by default),
 * so teachers editing course settings do not see or change it.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /** Capability that controls the policy. */
    const CAP = 'mod/teamsmeeting:managecoursepolicy';

    /**
     * Whether the current user may set the policy for this course, or for a course they are creating here.
     *
     * @param \stdClass $course Course being edited (id empty when new)
     * @param \core\context $context Course context, or the category context for a new course
     * @return bool
     */
    protected static function can_manage(\stdClass $course, \core\context $context): bool {
        if (!empty($course->id)) {
            return has_capability(self::CAP, \core\context\course::instance($course->id));
        }
        return has_capability(self::CAP, $context) || guess_if_creator_will_have_course_capability(self::CAP, $context);
    }

    /**
     * Add the policy section to the course settings form.
     *
     * @param after_form_definition $hook
     */
    public static function course_form_definition(after_form_definition $hook): void {
        $course = $hook->formwrapper->get_course();
        if (!self::can_manage($course, $hook->formwrapper->get_context())) {
            return;
        }
        $p = 'mod_teamsmeeting';
        $mform = $hook->mform;
        $policy = course_policy::get((int)($course->id ?? 0));

        $mform->addElement('header', 'teamsmeetingpolicy', get_string('coursepolicy', $p));
        $mform->addElement('static', 'teamsmeeting_policydesc', '', get_string('coursepolicy_desc', $p));
        $mform->addElement('selectyesno', 'teamsmeeting_allowtranscription', get_string('policy_allowtranscription', $p));
        $mform->addHelpButton('teamsmeeting_allowtranscription', 'policy_allowtranscription', $p);
        $mform->setDefault('teamsmeeting_allowtranscription', $policy->allowtranscription);
        $mform->addElement('selectyesno', 'teamsmeeting_allowai', get_string('policy_allowai', $p));
        $mform->addHelpButton('teamsmeeting_allowai', 'policy_allowai', $p);
        $mform->setDefault('teamsmeeting_allowai', $policy->allowai);
        $mform->hideIf('teamsmeeting_allowai', 'teamsmeeting_allowtranscription', 'eq', 0);
        if (!empty($course->id)) {
            // Deleting existing recaps is a separate, deliberate step on the policy page.
            $link = \html_writer::link(new \moodle_url('/mod/teamsmeeting/coursepolicy.php', ['id' => $course->id]),
                get_string('coursepolicy', $p));
            $mform->addElement('static', 'teamsmeeting_policymore', '', get_string('policyformmore', $p, $link));
        }
    }

    /**
     * Save the policy when the course settings form is submitted.
     *
     * @param after_form_submission $hook
     */
    public static function course_form_submission(after_form_submission $hook): void {
        global $DB;
        $data = $hook->get_data();
        if (!isset($data->teamsmeeting_allowtranscription)) {
            return; // Section not shown to this user.
        }
        $courseid = (int)($data->id ?? 0);
        if (!$courseid && !empty($data->shortname)) {
            $courseid = (int)$DB->get_field('course', 'id', ['shortname' => $data->shortname]);
        }
        if (!$courseid || !has_capability(self::CAP, \core\context\course::instance($courseid))) {
            return; // Never trust a posted value from someone who may not set the policy.
        }
        $transcription = (bool)$data->teamsmeeting_allowtranscription;
        $ai = $transcription && !empty($data->teamsmeeting_allowai);
        $current = course_policy::get($courseid);
        // A new course records the creator's choice. An existing course is only written when something changed,
        // so a course still following the site defaults keeps following them.
        $changed = $current->allowtranscription != $transcription || $current->allowai != $ai;
        if ($hook->isnewcourse || $changed) {
            course_policy::set($courseid, $transcription, $ai);
        }
    }
}
