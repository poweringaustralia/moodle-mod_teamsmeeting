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

use Anthropic\Lib\Middleware\RefusalFallbackMiddleware;
use Anthropic\Lib\Streaming\MessageAccumulator;
use mod_teamsmeeting\local\azure_auth;
use mod_teamsmeeting\local\graph\client as graph_client;

/**
 * Generates a session recap (summary, key points, action items, narration script and quiz) from a
 * Teams transcript using Claude.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generator {
    /** Default model. */
    const DEFAULT_MODEL = 'claude-opus-5-5';

    /** Refuse transcripts longer than this rather than silently truncating (about 8 hours of speech). */
    const MAX_TRANSCRIPT_CHARS = 1500000;

    /**
     * Whether the AI provider is configured.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        $c = get_config('mod_teamsmeeting');
        if (empty($c->enablerecaps)) {
            return false;
        }
        if (($c->aiprovider ?? 'anthropic') === 'foundry') {
            return !empty($c->foundrybaseurl) && (azure_auth::use_entra() || !empty($c->foundryapikey));
        }
        return !empty($c->anthropicapikey);
    }

    /**
     * Generate the recap content and store it on the recap record (status becomes "review").
     *
     * @param \stdClass $recap teamsmeeting_recaps record
     */
    public function generate(\stdClass $recap): void {
        global $DB;
        $tm = $DB->get_record('teamsmeeting', ['id' => $recap->teamsmeetingid], '*', MUST_EXIST);
        $room = $DB->get_record('teamsmeeting_rooms', ['id' => $recap->roomid], '*', MUST_EXIST);
        $artifact = $DB->get_record('teamsmeeting_artifacts', ['id' => $recap->artifactid], '*', MUST_EXIST);
        $course = get_course($tm->course);

        $DB->set_field('teamsmeeting_recaps', 'status', 'generating', ['id' => $recap->id]);

        $vtt = (new graph_client())->download("/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid)
            . '/transcripts/' . rawurlencode($artifact->graphid) . '/content?$format=text/vtt');
        $text = transcript::to_text(transcript::parse($vtt));
        if (trim($text) === '') {
            throw new \moodle_exception('recaptranscriptempty', 'mod_teamsmeeting');
        }
        if (\core_text::strlen($text) > self::MAX_TRANSCRIPT_CHARS) {
            throw new \moodle_exception('recaptranscripttoolong', 'mod_teamsmeeting');
        }

        $questions = max(1, min(10, (int)$tm->recapquestions));
        $context = [
            'course' => format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]),
            'session' => format_string($tm->name),
            'date' => userdate($artifact->timestart ?: time(), get_string('strftimedatefullshort', 'langconfig')),
            'questions' => $questions,
        ];
        [$data, $usage, $model] = $this->call_claude($text, $context);
        $data = $this->validate($data, $questions);

        $recap->status = 'review';
        $recap->title = \core_text::substr($data['title'], 0, 255);
        $recap->summary = $data['summary_markdown'];
        $recap->keypoints = json_encode($data['key_points']);
        $recap->actionitems = json_encode($data['action_items']);
        $recap->script = $data['narration_script'];
        $recap->questions = json_encode($data['questions']);
        $recap->model = $model;
        $recap->usage = json_encode($usage);
        $recap->error = null;
        $recap->timemodified = time();
        $DB->update_record('teamsmeeting_recaps', $recap);
    }

    /**
     * Call Claude with structured output.
     *
     * @param string $transcript
     * @param array $ctx
     * @return array [decoded data, usage, model]
     */
    protected function call_claude(string $transcript, array $ctx): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/teamsmeeting/vendor/autoload.php');
        $c = get_config('mod_teamsmeeting');
        $model = trim($c->aimodel ?? '') ?: self::DEFAULT_MODEL;
        $effort = $c->aieffort ?? 'high';

        $outputconfig = [
            'effort' => $effort,
            'format' => ['type' => 'json_schema', 'schema' => self::schema()],
        ];
        $system = [['type' => 'text', 'text' => self::system_prompt()]];
        $messages = [[
            'role' => 'user',
            'content' => "Course: {$ctx['course']}\nSession: {$ctx['session']}\nDate: {$ctx['date']}\n"
                . "Number of quiz questions to write: {$ctx['questions']}\n\n<transcript>\n{$transcript}\n</transcript>",
        ]];
        $proxy = $this->proxy_options();

        if (($c->aiprovider ?? 'anthropic') === 'foundry') {
            // Foundry has no server-side fallbacks, so use the SDK's client-side refusal fallback.
            $middleware = [];
            if (!empty($c->foundryfallbackmodel)) {
                $middleware[] = new RefusalFallbackMiddleware([['model' => trim($c->foundryfallbackmodel)]]);
            }
            $entra = azure_auth::use_entra();
            $client = \Anthropic\Foundry\Client::withCredentials(
                apiKey: $entra ? null : $c->foundryapikey,
                authToken: $entra ? azure_auth::token(azure_auth::FOUNDRY) : null,
                baseUrl: rtrim($c->foundrybaseurl, '/'),
                requestOptions: ['middleware' => $middleware] + $proxy,
            );
            $stream = $client->messages->createStream(
                maxTokens: 64000,
                messages: $messages,
                model: $model,
                outputConfig: $outputconfig,
                system: $system,
            );
            $accumulator = MessageAccumulator::forMessages();
        } else {
            $client = new \Anthropic\Client(apiKey: $c->anthropicapikey, requestOptions: $proxy ?: null);
            $stream = $client->beta->messages->createStream(
                maxTokens: 64000,
                messages: $messages,
                model: $model,
                // Re-run a safety-classifier decline on Anthropic's recommended fallback model.
                fallbacks: 'default',
                outputConfig: $outputconfig,
                system: $system,
                betas: ['server-side-fallback-2026-07-01'],
            );
            $accumulator = MessageAccumulator::forBetaMessages();
        }

        foreach ($stream as $event) {
            $accumulator->accumulate($event);
        }
        $message = $accumulator->message();

        if ($message->stopReason === 'refusal') {
            $category = $message->stopDetails->category ?? 'unknown';
            throw new \moodle_exception('recaprefused', 'mod_teamsmeeting', '', $category);
        }
        if ($message->stopReason === 'max_tokens') {
            throw new \moodle_exception('recaptruncated', 'mod_teamsmeeting');
        }
        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text; // With structured outputs the JSON is in the (last) text block.
            }
        }
        $data = $json !== null ? json_decode($json, true) : null;
        if (!is_array($data)) {
            throw new \moodle_exception('recapbadoutput', 'mod_teamsmeeting');
        }
        $usage = [
            'input' => $message->usage->inputTokens ?? 0,
            'output' => $message->usage->outputTokens ?? 0,
        ];
        return [$data, $usage, $message->model ?? $model];
    }

    /**
     * Pass Moodle's proxy settings to the SDK's HTTP client where configured.
     *
     * @return array Request options.
     */
    protected function proxy_options(): array {
        global $CFG;
        if (empty($CFG->proxyhost)) {
            return [];
        }
        $proxy = $CFG->proxyhost . (!empty($CFG->proxyport) ? ':' . $CFG->proxyport : '');
        if (!empty($CFG->proxyuser)) {
            $proxy = rawurlencode($CFG->proxyuser) . ':' . rawurlencode($CFG->proxypassword ?? '') . '@' . $proxy;
        }
        $scheme = (($CFG->proxytype ?? 'HTTP') === 'SOCKS5') ? 'socks5://' : 'http://';
        return ['transporter' => new \GuzzleHttp\Client(['proxy' => $scheme . $proxy])];
    }

    /**
     * Check and normalise the model output.
     *
     * @param array $data
     * @param int $wanted Number of questions requested.
     * @return array
     */
    protected function validate(array $data, int $wanted): array {
        $clean = [
            'title' => trim((string)($data['title'] ?? '')),
            'summary_markdown' => trim((string)($data['summary_markdown'] ?? '')),
            'narration_script' => trim((string)($data['narration_script'] ?? '')),
            'key_points' => [],
            'action_items' => [],
            'questions' => [],
        ];
        foreach ($data['key_points'] ?? [] as $kp) {
            if (!empty($kp['text'])) {
                $clean['key_points'][] = ['text' => trim($kp['text']), 'seconds' => max(0, (int)($kp['seconds'] ?? 0))];
            }
        }
        foreach ($data['action_items'] ?? [] as $item) {
            if (trim((string)$item) !== '') {
                $clean['action_items'][] = trim((string)$item);
            }
        }
        foreach ($data['questions'] ?? [] as $q) {
            $options = array_values(array_filter(array_map('trim', (array)($q['options'] ?? [])), 'strlen'));
            $correct = (int)($q['correct_index'] ?? -1);
            if (empty($q['question']) || count($options) < 2 || $correct < 0 || $correct >= min(4, count($options))) {
                continue; // Skip malformed questions; the teacher can add more in review.
            }
            $clean['questions'][] = [
                'question' => trim($q['question']),
                'options' => array_slice($options, 0, 4),
                'correct' => $correct,
                'explanation' => trim((string)($q['explanation'] ?? '')),
                'seconds' => max(0, (int)($q['seconds'] ?? 0)),
            ];
        }
        $clean['questions'] = array_slice($clean['questions'], 0, $wanted);
        if ($clean['summary_markdown'] === '' || !$clean['questions']) {
            throw new \moodle_exception('recapbadoutput', 'mod_teamsmeeting');
        }
        if ($clean['title'] === '') {
            $clean['title'] = get_string('recapdefaulttitle', 'mod_teamsmeeting');
        }
        return $clean;
    }

    /**
     * JSON schema for structured output.
     *
     * @return array
     */
    public static function schema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'Short descriptive title for this session, max 80 characters'],
                'summary_markdown' => ['type' => 'string', 'description' => 'Detailed summary in Markdown'],
                'key_points' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'seconds' => ['type' => 'integer', 'description' => 'Transcript time (seconds) where this is discussed'],
                        ],
                        'required' => ['text', 'seconds'],
                        'additionalProperties' => false,
                    ],
                ],
                'action_items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'narration_script' => ['type' => 'string', 'description' => 'Spoken recap for a video presenter'],
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string'],
                            'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'correct_index' => ['type' => 'integer', 'description' => 'Zero-based index of the correct option'],
                            'explanation' => ['type' => 'string'],
                            'seconds' => ['type' => 'integer', 'description' => 'Transcript time (seconds) that supports the answer'],
                        ],
                        'required' => ['question', 'options', 'correct_index', 'explanation', 'seconds'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['title', 'summary_markdown', 'key_points', 'action_items', 'narration_script', 'questions'],
            'additionalProperties' => false,
        ];
    }

    /**
     * System prompt.
     *
     * @return string
     */
    public static function system_prompt(): string {
        return <<<PROMPT
You prepare follow-up material for students after a live online class held in Microsoft Teams. You are given the class transcript, where each line is "[time] Speaker: words". Your output goes to the teacher for review and is then published to the students in the course.

Write in the language the class was taught in, in a clear, friendly, plain style suited to the students' level as it comes across in the transcript.

What to produce:
- title: a short, specific title for the session's content (not the course name or the date).
- summary_markdown: a detailed summary a student who missed the class could learn from. Organise it with Markdown headings by topic, in teaching order. Include definitions, worked examples, reasoning and any figures the teacher gave. Typically 400 to 900 words; shorter if the session was short.
- key_points: the 4 to 8 most important ideas, each one sentence, with the transcript time in seconds where it is taught, so students can jump to it in the recording.
- action_items: homework, readings, deadlines and preparation the teacher asked for, with dates exactly as stated. Empty if none were given.
- narration_script: a spoken recap of 120 to 200 words that a video presenter will read aloud as the teacher's assistant. Speak directly to the students ("In today's session we..."). Plain sentences only: no Markdown, lists, symbols, URLs, emoji or stage directions, and spell out anything that is awkward to read aloud. Cover the main ideas and any action items. Do not ask the quiz questions; end with a single sentence leading into a short quiz.
- questions: exactly the requested number of multiple-choice questions that check understanding of what was taught, not trivia about who said what or when. Each has 4 options with exactly one correct answer; make the wrong options plausible misconceptions. Vary the position of the correct answer. The explanation says why the answer is right in one or two sentences. seconds points to where the answer is taught.

Accuracy:
- Use only what is in the transcript. Do not add facts, examples or claims that were not said. If the teacher made an obvious slip and corrected it, use the corrected version.
- Transcripts contain recognition errors. Where a word is clearly mis-transcribed, use the evident intended word; where meaning is unclear, leave the point out rather than guess.
- Times must be taken from the transcript lines and converted to seconds.

Privacy:
- Refer to the teacher as "your teacher" or by the name used in the transcript. Never name students, and leave out students' personal remarks, private questions, grades, health or other personal information, and any chat that is off-topic. A student's question may be used only for its subject matter, without saying who asked it.
PROMPT;
    }
}
