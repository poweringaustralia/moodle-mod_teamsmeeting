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
 * Hook callbacks.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [];

// The course settings form hooks exist from Moodle 4.4. On Moodle 4.3 the policy is set on its own page only.
if (class_exists(\core_course\hook\after_form_definition::class)) {
    $callbacks[] = [
        'hook' => \core_course\hook\after_form_definition::class,
        'callback' => [\mod_teamsmeeting\hook_callbacks::class, 'course_form_definition'],
    ];
    $callbacks[] = [
        'hook' => \core_course\hook\after_form_submission::class,
        'callback' => [\mod_teamsmeeting\hook_callbacks::class, 'course_form_submission'],
    ];
}
