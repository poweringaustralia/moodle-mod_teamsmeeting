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

use mod_teamsmeeting\local\recap\transcript;

/**
 * Teacher review form for an AI-generated recap.
 *
 * Custom data: recap (record), cmid, questions (count to show), avatar (bool).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recap_form extends \moodleform {

    /**
     * Definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $p = 'mod_teamsmeeting';
        $count = $this->_customdata['questions'];

        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'recapid', $this->_customdata['recap']->id);
        $mform->setType('recapid', PARAM_INT);
        $mform->addElement('hidden', 'action', 'edit');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement('static', 'aiwarning', '',
            \html_writer::div(get_string('recapreviewwarning', $p), 'alert alert-warning'));

        $mform->addElement('text', 'title', get_string('recaptitle', $p), ['size' => 60]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addRule('title', null, 'required');

        $mform->addElement('textarea', 'summary', get_string('recapsummary', $p), ['rows' => 18, 'cols' => 80]);
        $mform->setType('summary', PARAM_RAW);
        $mform->addHelpButton('summary', 'recapsummary', $p);
        $mform->addRule('summary', null, 'required');

        $mform->addElement('textarea', 'keypoints', get_string('recapkeypoints', $p), ['rows' => 8, 'cols' => 80]);
        $mform->setType('keypoints', PARAM_TEXT);
        $mform->addHelpButton('keypoints', 'recapkeypoints', $p);

        $mform->addElement('textarea', 'actionitems', get_string('recapactionitems', $p), ['rows' => 4, 'cols' => 80]);
        $mform->setType('actionitems', PARAM_TEXT);
        $mform->addHelpButton('actionitems', 'recapactionitems', $p);

        if ($this->_customdata['avatar']) {
            $mform->addElement('textarea', 'script', get_string('recapscript', $p), ['rows' => 8, 'cols' => 80]);
            $mform->setType('script', PARAM_TEXT);
            $mform->addHelpButton('script', 'recapscript', $p);
        }

        for ($i = 0; $i < $count; $i++) {
            $mform->addElement('header', "qheader$i", get_string('recapquestionn', $p, $i + 1));
            $mform->setExpanded("qheader$i", $i < 3);
            $mform->addElement('textarea', "question[$i]", get_string('recapquestiontext', $p), ['rows' => 2, 'cols' => 80]);
            $mform->setType("question[$i]", PARAM_TEXT);
            for ($j = 0; $j < 4; $j++) {
                $mform->addElement('text', "option[$i][$j]", get_string('recapoption', $p, chr(65 + $j)), ['size' => 70]);
                $mform->setType("option[$i][$j]", PARAM_TEXT);
            }
            $mform->addElement('select', "correct[$i]", get_string('recapcorrect', $p),
                ['A', 'B', 'C', 'D']);
            $mform->addElement('textarea', "explanation[$i]", get_string('recapexplanation', $p), ['rows' => 2, 'cols' => 80]);
            $mform->setType("explanation[$i]", PARAM_TEXT);
            $mform->addElement('text', "qtime[$i]", get_string('recaptime', $p), ['size' => 8]);
            $mform->setType("qtime[$i]", PARAM_TEXT);
        }

        $buttons = [
            $mform->createElement('submit', 'savedraft', get_string('recapsavedraft', $p)),
            $mform->createElement('submit', 'approve', get_string(
                $this->_customdata['recap']->status === 'published' ? 'recapsavepublished' : 'recapapprove', $p)),
            $mform->createElement('cancel'),
        ];
        $mform->addGroup($buttons, 'buttonar', '', ' ', false);
        $mform->closeHeaderBefore('buttonar');
    }

    /**
     * Validation: at least one complete question.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $complete = 0;
        foreach ($data['question'] ?? [] as $i => $q) {
            if (trim($q) === '') {
                continue;
            }
            $correct = (int)$data['correct'][$i];
            if (trim($data['option'][$i][$correct] ?? '') === '') {
                $errors["correct[$i]"] = get_string('recapcorrectempty', 'mod_teamsmeeting');
            }
            $complete++;
        }
        if (!$complete) {
            $errors['question[0]'] = get_string('recapneedquestion', 'mod_teamsmeeting');
        }
        return $errors;
    }

    /**
     * Form defaults from a recap record.
     *
     * @param \stdClass $recap
     * @return array
     */
    public static function to_form(\stdClass $recap): array {
        $data = [
            'title' => $recap->title,
            'summary' => $recap->summary,
            'script' => $recap->script,
            'keypoints' => implode("\n", array_map(fn($k) => transcript::clock((int)$k['seconds']) . ' | ' . $k['text'],
                json_decode($recap->keypoints ?? '[]', true) ?: [])),
            'actionitems' => implode("\n", json_decode($recap->actionitems ?? '[]', true) ?: []),
        ];
        // QuickForm looks up "name[i][j]" elements in nested arrays.
        foreach (json_decode($recap->questions ?? '[]', true) ?: [] as $i => $q) {
            $data['question'][$i] = $q['question'];
            foreach ($q['options'] as $j => $o) {
                $data['option'][$i][$j] = $o;
            }
            $data['correct'][$i] = $q['correct'];
            $data['explanation'][$i] = $q['explanation'];
            $data['qtime'][$i] = transcript::clock((int)$q['seconds']);
        }
        return $data;
    }

    /**
     * Apply submitted data to a recap record.
     *
     * @param \stdClass $recap
     * @param \stdClass $data
     * @return bool Whether spoken content (script or questions) changed.
     */
    public static function from_form(\stdClass $recap, \stdClass $data): bool {
        $before = [$recap->script, $recap->questions];
        $recap->title = \core_text::substr(trim($data->title), 0, 255);
        $recap->summary = trim($data->summary);
        if (isset($data->script)) {
            $recap->script = trim($data->script);
        }
        $keypoints = [];
        foreach (preg_split('/\R/', (string)$data->keypoints) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$time, $text] = str_contains($line, '|') ? array_map('trim', explode('|', $line, 2)) : ['0', trim($line)];
            $keypoints[] = ['text' => $text, 'seconds' => transcript::seconds($time)];
        }
        $recap->keypoints = json_encode($keypoints);
        $recap->actionitems = json_encode(array_values(array_filter(array_map('trim', preg_split('/\R/',
            (string)$data->actionitems)), 'strlen')));
        $questions = [];
        foreach ($data->question ?? [] as $i => $q) {
            if (trim($q) === '') {
                continue;
            }
            $options = [];
            $correct = 0;
            foreach ($data->option[$i] as $j => $o) {
                if (trim($o) === '') {
                    continue;
                }
                if ((int)$j === (int)$data->correct[$i]) {
                    $correct = count($options);
                }
                $options[] = trim($o);
            }
            $questions[] = ['question' => trim($q), 'options' => $options, 'correct' => $correct,
                'explanation' => trim($data->explanation[$i] ?? ''), 'seconds' => transcript::seconds($data->qtime[$i] ?? '0')];
        }
        $recap->questions = json_encode($questions);
        $recap->timemodified = time();
        return $before !== [$recap->script, $recap->questions];
    }
}
