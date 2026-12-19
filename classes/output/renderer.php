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

namespace mod_teamsmeeting\output;

use html_writer;
use moodle_url;
use mod_teamsmeeting\local\access;

/**
 * Renderer for the activity page.
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renderer extends \plugin_renderer_base {

    /**
     * Status, join button and dial-in details.
     *
     * @param \stdClass $tm
     * @param \cm_info $cm
     * @param \context_module $context
     * @param string $state
     * @param \stdClass|null $room
     * @param int $groupid
     * @return string
     */
    public function meeting_panel(\stdClass $tm, \cm_info $cm, \context_module $context, string $state,
            ?\stdClass $room, int $groupid): string {
        global $USER, $DB;
        $p = 'mod_teamsmeeting';
        $out = '';

        if (trim((string)$tm->welcome) !== '') {
            $out .= html_writer::div(format_text($tm->welcome, FORMAT_PLAIN, ['context' => $context]), 'alert alert-info');
        }

        // Schedule.
        $rows = [];
        if ($tm->openingtime) {
            $rows[] = [get_string('openingtime', $p), userdate($tm->openingtime)];
        }
        if ($tm->closingtime) {
            $rows[] = [get_string('closingtime', $p), userdate($tm->closingtime)];
        }
        $statuskey = 'status_' . $state;
        $rows[] = [get_string('status'), get_string($statuskey, $p)];

        $ismoderator = has_capability('mod/teamsmeeting:moderate', $context);
        $canjoin = access::can_join_now($tm, $context) && access::can_access_group($cm, $context, $groupid)
            && !(groups_get_activity_groupmode($cm) == SEPARATEGROUPS && !$groupid);

        // Meeting ID / passcode / dial-in are useful for phone and room-system participants.
        if ($room && ($ismoderator || $canjoin)) {
            if ($room->joinmeetingid) {
                $rows[] = [get_string('meetingidlabel', $p), s(trim(chunk_split($room->joinmeetingid, 3, ' ')))];
            }
            if ($room->passcode) {
                $rows[] = [get_string('passcode', $p), s($room->passcode)];
            }
            $dial = $room->dialin ? json_decode($room->dialin, true) : [];
            if (!empty($dial['tollnumber'])) {
                $line = s($dial['tollnumber']);
                if (!empty($dial['conferenceid'])) {
                    $line .= ' — ' . get_string('conferenceid', $p) . ' ' . s($dial['conferenceid']) . '#';
                }
                $rows[] = [get_string('dialin', $p), $line];
            }
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable';
        foreach ($rows as [$label, $value]) {
            $table->data[] = [html_writer::tag('strong', $label), $value];
        }
        $out .= html_writer::table($table);

        if ($ismoderator && $tm->lobbybypass === 'organizer') {
            $out .= $this->output->notification(get_string('externalmoderatorsnote', $p), 'warning', false);
        }

        if (groups_get_activity_groupmode($cm) == SEPARATEGROUPS && !$groupid) {
            $out .= $this->output->notification(get_string('selectgroup', $p), 'info');
        } else if ($canjoin) {
            $url = new moodle_url('/mod/teamsmeeting/join.php', ['id' => $cm->id, 'group' => $groupid,
                'sesskey' => sesskey()]);
            $out .= html_writer::div(
                html_writer::link($url, get_string($ismoderator ? 'startmeeting' : 'joinmeeting', $p),
                    ['class' => 'btn btn-primary btn-lg', 'target' => '_blank', 'rel' => 'noopener']) .
                html_writer::div($ismoderator
                    ? get_string('joinhint_moderator', $p, get_string('role_' . $tm->moderatorrole, $p))
                    : get_string('joinhint_' . $tm->lobbybypass, $p), 'text-muted small mt-2'),
                'mb-4');
        } else if ($state === access::NOT_STARTED) {
            $out .= $this->output->notification(get_string('notstartedyet', $p, userdate($tm->openingtime)), 'info');
        } else if ($state === access::ENDED) {
            $out .= $this->output->notification(get_string('meetingended', $p), 'info');
        }

        // The learner's own attendance (synced from Teams attendance reports).
        if (!$ismoderator && $tm->completionattendance + $tm->grade != 0) {
            $seconds = (int)$DB->get_field_sql('SELECT COALESCE(SUM(duration), 0) FROM {teamsmeeting_attendance}
                WHERE teamsmeetingid = ? AND userid = ?', [$tm->id, $USER->id]);
            $out .= html_writer::div(get_string('yourattendance', $p, format_time($seconds ?: 0)), 'text-muted mb-3');
        }
        if (has_capability('mod/teamsmeeting:viewattendance', $context)) {
            $out .= html_writer::link(new moodle_url('/mod/teamsmeeting/attendance.php', ['id' => $cm->id]),
                get_string('viewattendance', $p), ['class' => 'btn btn-secondary mb-4']);
        }
        return $this->output->box($out, 'generalbox teamsmeeting-meeting');
    }

    /**
     * List of synced recordings and transcripts.
     *
     * @param \stdClass $tm
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    public function recordings_panel(\stdClass $tm, \cm_info $cm, \context_module $context): string {
        global $DB;
        $p = 'mod_teamsmeeting';
        $canmanage = has_capability('mod/teamsmeeting:managerecordings', $context);
        if (!$canmanage && !$tm->showrecordings && !$tm->showtranscripts) {
            return '';
        }
        $out = $this->output->heading(get_string('recordings', $p), 3);
        $viewurl = new moodle_url('/mod/teamsmeeting/view.php', ['id' => $cm->id]);

        if ($canmanage) {
            $out .= html_writer::div(
                $this->output->single_button(new moodle_url($viewurl, ['action' => 'sync', 'sesskey' => sesskey()]),
                    get_string('syncnow', $p), 'post'), 'mb-3');
        }

        $sql = "SELECT a.*, r.groupid
                  FROM {teamsmeeting_artifacts} a
                  JOIN {teamsmeeting_rooms} r ON r.id = a.roomid
                 WHERE a.teamsmeetingid = ?
              ORDER BY a.timestart DESC, a.type";
        $artifacts = $DB->get_records_sql($sql, [$tm->id]);

        // Pair transcripts with the recording of the same session.
        $sessions = [];
        foreach ($artifacts as $a) {
            if (!$canmanage) {
                if (!$a->visible || !access::can_access_group($cm, $context, (int)$a->groupid)) {
                    continue;
                }
                if (($a->type === 'recording' && !$tm->showrecordings) || ($a->type === 'transcript' && !$tm->showtranscripts)) {
                    continue;
                }
            }
            $key = $a->roomid . '-' . intdiv((int)$a->timestart, 300);
            $sessions[$key][$a->type][] = $a;
        }
        if (!$sessions) {
            return $out . $this->output->notification(get_string('norecordings', $p), 'info');
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('name'), get_string('date'), get_string('duration', $p), get_string('actions')];
        foreach ($sessions as $s) {
            $primary = $s['recording'][0] ?? $s['transcript'][0];
            $links = [];
            foreach (['recording' => 'play', 'transcript' => 'transcript'] as $type => $label) {
                foreach ($s[$type] ?? [] as $a) {
                    $links[] = html_writer::link(new moodle_url('/mod/teamsmeeting/recording.php',
                        ['id' => $cm->id, 'artifact' => $a->id]), get_string($label, $p), ['target' => '_blank']);
                    if ($canmanage) {
                        $toggle = new moodle_url($viewurl, ['action' => 'toggle', 'artifact' => $a->id, 'sesskey' => sesskey()]);
                        $links[] = $this->output->action_icon($toggle,
                            new \pix_icon($a->visible ? 't/hide' : 't/show', get_string($a->visible ? 'hide' : 'show')));
                    }
                }
            }
            $name = format_string($primary->name ?: $tm->name);
            if ($primary->groupid) {
                $name .= ' (' . format_string(groups_get_group_name($primary->groupid)) . ')';
            }
            if ($canmanage) {
                $name = $this->rename_form($viewurl, $primary, $name);
            }
            $duration = $primary->timeend > $primary->timestart ? format_time($primary->timeend - $primary->timestart) : '';
            $row = new \html_table_row([$name, userdate($primary->timestart), $duration, implode(' ', $links)]);
            if (!$primary->visible) {
                $row->attributes['class'] = 'dimmed_text';
            }
            $table->data[] = $row;
        }
        return $out . html_writer::table($table);
    }

    /**
     * Recap list on the activity page.
     *
     * @param \stdClass $tm
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    public function recaps_panel(\stdClass $tm, \cm_info $cm, \context_module $context): string {
        global $DB;
        $p = 'mod_teamsmeeting';
        $canmanage = has_capability('mod/teamsmeeting:managerecaps', $context);
        if (!\mod_teamsmeeting\local\course_policy::allows_ai((int)$tm->course)) {
            return '';
        }
        $sql = "SELECT rc.*, r.groupid
                  FROM {teamsmeeting_recaps} rc
                  JOIN {teamsmeeting_rooms} r ON r.id = rc.roomid
                 WHERE rc.teamsmeetingid = ?
              ORDER BY rc.sessionstart DESC";
        $items = [];
        foreach ($DB->get_records_sql($sql, [$tm->id]) as $rc) {
            if (!$canmanage && ($rc->status !== 'published' || !access::can_access_group($cm, $context, (int)$rc->groupid))) {
                continue;
            }
            $label = format_string($rc->title ?: get_string('recapdefaulttitle', $p)) . ' — ' . userdate($rc->sessionstart,
                get_string('strftimedatefullshort', 'langconfig'));
            $link = html_writer::link(new moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $rc->id]),
                $label);
            if ($canmanage) {
                $link .= ' ' . $this->status_badge($rc->status);
            }
            $items[] = $link;
        }
        if (!$items) {
            return $canmanage && $tm->recapenabled
                ? $this->output->heading(get_string('recaps', $p), 3) .
                    $this->output->notification(get_string('norecaps', $p), 'info')
                : '';
        }
        return $this->output->heading(get_string('recaps', $p), 3) . html_writer::alist($items, ['class' => 'list-unstyled']);
    }

    /**
     * Status badge for teachers.
     *
     * @param string $status
     * @return string
     */
    protected function status_badge(string $status): string {
        $classes = ['published' => 'bg-success', 'review' => 'bg-warning text-dark', 'failed' => 'bg-danger'];
        return html_writer::span(get_string('recapstatus_' . $status, 'mod_teamsmeeting'),
            'badge ' . ($classes[$status] ?? 'bg-secondary'));
    }

    /**
     * Date, status and teacher actions above a recap.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info $cm
     * @param bool $canmanage
     * @return string
     */
    public function recap_meta(\stdClass $recap, \stdClass $tm, \cm_info $cm, bool $canmanage): string {
        $p = 'mod_teamsmeeting';
        $out = html_writer::div(get_string('recapsession', $p, userdate($recap->sessionstart)) .
            ' · ' . get_string('recapaigenerated', $p), 'text-muted mb-2');
        if (!$canmanage) {
            return $out;
        }
        $url = new moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $recap->id,
            'sesskey' => sesskey()]);
        $out .= html_writer::div($this->status_badge($recap->status), 'mb-2');
        if ($recap->status === 'failed' && $recap->error) {
            $out .= $this->output->notification(get_string('recaperror', $p, s($recap->error)), 'error');
        }
        if (in_array($recap->status, ['pending', 'generating'])) {
            $out .= $this->output->notification(get_string('recapgenerating', $p), 'info');
        }
        if ($recap->status === 'rendering') {
            $out .= $this->output->notification(get_string('recaprendering', $p), 'info');
        }
        $buttons = [];
        if (in_array($recap->status, ['published', 'failed']) && $recap->summary) {
            $buttons[] = $this->output->single_button(new moodle_url($url, ['action' => 'edit']), get_string('edit'), 'get');
        }
        if (in_array($recap->status, ['review', 'failed', 'published'])) {
            $buttons[] = $this->output->single_button(new moodle_url($url, ['action' => 'regenerate']),
                get_string('recapregenerate', $p));
        }
        if ($recap->status === 'failed' && $recap->summary && $tm->recapavatar) {
            $buttons[] = $this->output->single_button(new moodle_url($url, ['action' => 'retryvideo']),
                get_string('recapretryvideo', $p));
        }
        if ($recap->status === 'published') {
            $buttons[] = $this->output->single_button(new moodle_url($url, ['action' => 'unpublish']),
                get_string('recapunpublish', $p));
        }
        return $out . html_writer::div(implode(' ', $buttons), 'd-flex flex-wrap gap-2 mb-3');
    }

    /**
     * The recap itself: avatar video, summary, key points, action items and quiz.
     *
     * @param \stdClass $recap
     * @param \stdClass $tm
     * @param \cm_info $cm
     * @param \context_module $context
     * @param \stdClass|null $attempt Show this attempt's results instead of the quiz form.
     * @return string
     */
    public function recap_content(\stdClass $recap, \stdClass $tm, \cm_info $cm, \context_module $context,
            ?\stdClass $attempt): string {
        global $DB;
        $p = 'mod_teamsmeeting';
        $questions = json_decode($recap->questions ?? '[]', true) ?: [];
        $recording = $this->recording_for($recap);
        $jump = function(int $seconds) use ($cm, $recording): string {
            $clock = \mod_teamsmeeting\local\recap\transcript::clock($seconds);
            if (!$recording) {
                return html_writer::span($clock, 'text-muted');
            }
            $url = new moodle_url('/mod/teamsmeeting/recording.php', ['id' => $cm->id, 'artifact' => $recording->id]);
            return html_writer::link($url->out(false) . '#t=' . $seconds, $clock,
                ['target' => '_blank', 'title' => get_string('recapjump', 'mod_teamsmeeting')]);
        };
        $out = '';

        // Avatar video playlist: clip0 = summary, clip1..n = questions.
        $clips = [];
        $fs = get_file_storage();
        for ($i = 0; $i <= count($questions); $i++) {
            if (!$fs->file_exists($context->id, $p, 'recapvideo', $recap->id, '/', "clip$i.mp4")) {
                break;
            }
            $clips[] = [
                'src' => moodle_url::make_pluginfile_url($context->id, $p, 'recapvideo', $recap->id, '/', "clip$i.mp4")->out(false),
                'vtt' => moodle_url::make_pluginfile_url($context->id, $p, 'recapvideo', $recap->id, '/', "clip$i.vtt")->out(false),
            ];
        }
        $hasvideo = count($clips) === count($questions) + 1 && !$attempt;
        if ($hasvideo) {
            $out .= html_writer::start_div('teamsmeeting-recap-player mb-3', ['data-clips' => json_encode($clips)]);
            $out .= html_writer::tag('video',
                html_writer::empty_tag('track', ['kind' => 'captions', 'src' => $clips[0]['vtt'],
                    'srclang' => current_language(), 'label' => get_string('captions', $p), 'default' => 'default']),
                ['src' => $clips[0]['src'], 'controls' => 'controls', 'playsinline' => 'playsinline', 'preload' => 'metadata',
                 'class' => 'w-100 rounded', 'style' => 'max-width:640px', 'id' => 'tm-recap-video']);
            $out .= html_writer::div(get_string('recapavatardisclosure', $p), 'small text-muted mt-1');
            $out .= html_writer::end_div();
        }

        // Written recap.
        $out .= $this->output->box(format_text($recap->summary, FORMAT_MARKDOWN, ['context' => $context]), 'generalbox');
        $keypoints = json_decode($recap->keypoints ?? '[]', true) ?: [];
        if ($keypoints) {
            $out .= $this->output->heading(get_string('recapkeypoints', $p), 4);
            $out .= html_writer::alist(array_map(fn($k) => s($k['text']) . ' ' . $jump((int)$k['seconds']), $keypoints));
        }
        $actions = json_decode($recap->actionitems ?? '[]', true) ?: [];
        if ($actions) {
            $out .= $this->output->heading(get_string('recapactionitems', $p), 4);
            $out .= html_writer::alist(array_map('s', $actions));
        }
        if (!$questions) {
            return $out;
        }

        // Quiz results.
        $out .= $this->output->heading(get_string('recapquiz', $p), 3, 'mt-4');
        $letters = range('A', 'Z');
        if ($attempt) {
            $answers = json_decode($attempt->answers, true) ?: [];
            $out .= $this->output->notification(get_string('recapscore', $p,
                (object)['score' => $attempt->score, 'max' => $attempt->maxscore]), 'info');
            foreach ($questions as $i => $q) {
                $given = $answers[$i] ?? null;
                $right = $given !== null && (int)$given === (int)$q['correct'];
                $body = html_writer::tag('p', html_writer::tag('strong', ($i + 1) . '. ' . s($q['question'])));
                $body .= html_writer::tag('p', get_string('recapyouranswer', $p,
                    $given !== null ? $letters[$given] . '. ' . s($q['options'][$given] ?? '') : '-'));
                if (!$right) {
                    $body .= html_writer::tag('p', get_string('recapcorrectanswer', $p,
                        $letters[$q['correct']] . '. ' . s($q['options'][$q['correct']])));
                }
                $body .= html_writer::tag('p', s($q['explanation']) . ' ' . $jump((int)$q['seconds']), ['class' => 'mb-0']);
                $out .= html_writer::div($body, 'alert ' . ($right ? 'alert-success' : 'alert-danger'));
            }
            $retry = new moodle_url('/mod/teamsmeeting/recap.php', ['id' => $cm->id, 'recapid' => $recap->id]);
            return $out . html_writer::link($retry, get_string('recapretake', $p), ['class' => 'btn btn-secondary']);
        }

        // Quiz form. Without JavaScript all questions show; with the avatar video, the player reveals one at a time.
        $form = html_writer::start_tag('form', ['method' => 'post', 'id' => 'tm-recap-quiz',
            'action' => (new moodle_url('/mod/teamsmeeting/recap.php'))->out(false)]);
        foreach (['id' => $cm->id, 'recapid' => $recap->id, 'action' => 'submit', 'sesskey' => sesskey()] as $k => $v) {
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $k, 'value' => $v]);
        }
        foreach ($questions as $i => $q) {
            $fieldset = html_writer::tag('legend', ($i + 1) . '. ' . s($q['question']), ['class' => 'fs-6 fw-bold']);
            foreach ($q['options'] as $j => $option) {
                $inputid = "tm-q{$i}-{$j}";
                $fieldset .= html_writer::div(
                    html_writer::empty_tag('input', ['type' => 'radio', 'name' => "answer[$i]", 'value' => $j,
                        'id' => $inputid, 'class' => 'form-check-input', 'required' => 'required']) .
                    html_writer::label($letters[$j] . '. ' . s($option), $inputid, false, ['class' => 'form-check-label']),
                    'form-check');
            }
            if ($hasvideo && $i < count($questions) - 1) {
                $fieldset .= html_writer::tag('button', get_string('recapnext', $p),
                    ['type' => 'button', 'class' => 'btn btn-secondary btn-sm mt-2 tm-next', 'hidden' => 'hidden']);
            }
            $form .= html_writer::tag('fieldset', $fieldset, ['class' => 'tm-question mb-3', 'data-index' => $i]);
        }
        $form .= html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary tm-submit',
            'value' => get_string('recapsubmit', $p)]);
        $form .= html_writer::end_tag('form');
        $out .= $form;

        if ($hasvideo) {
            $this->page->requires->js_init_code(self::player_js(), true);
        }
        return $out;
    }

    /**
     * Player script: summary clip, then each question clip with its question shown underneath.
     *
     * @return string
     */
    protected static function player_js(): string {
        return <<<'JS'
(function() {
    var wrap = document.querySelector('.teamsmeeting-recap-player');
    var video = document.getElementById('tm-recap-video');
    var form = document.getElementById('tm-recap-quiz');
    if (!wrap || !video || !form) { return; }
    var clips = JSON.parse(wrap.dataset.clips);
    var questions = Array.prototype.slice.call(form.querySelectorAll('.tm-question'));
    var submit = form.querySelector('.tm-submit');
    var current = 0;
    questions.forEach(function(q) { q.hidden = true; });
    submit.hidden = true;
    function play(i) {
        current = i;
        video.src = clips[i].src;
        var track = video.querySelector('track');
        if (track) { track.src = clips[i].vtt; }
        video.play().catch(function() {});
    }
    function showQuestion(n) {
        questions.forEach(function(q, k) { q.hidden = k !== n; });
        questions[n].scrollIntoView({behavior: 'smooth', block: 'nearest'});
    }
    video.addEventListener('ended', function() {
        if (current === 0) {
            showQuestion(0);
            play(1);
        }
    });
    questions.forEach(function(q, n) {
        q.addEventListener('change', function() {
            var next = q.querySelector('.tm-next');
            if (next) { next.hidden = false; } else { submit.hidden = false; }
        });
        var next = q.querySelector('.tm-next');
        if (next) {
            next.addEventListener('click', function() {
                showQuestion(n + 1);
                play(n + 2);
            });
        }
    });
    var skip = document.createElement('button');
    skip.type = 'button';
    skip.className = 'btn btn-link btn-sm';
    skip.textContent = M.util.get_string('recapskipvideo', 'mod_teamsmeeting');
    skip.addEventListener('click', function() {
        video.pause();
        questions.forEach(function(q) { q.hidden = false; });
        form.querySelectorAll('.tm-next').forEach(function(b) { b.hidden = true; });
        submit.hidden = false;
        skip.remove();
    });
    wrap.appendChild(skip);
})();
JS;
    }

    /**
     * Teacher view of quiz attempts.
     *
     * @param \stdClass $recap
     * @param \stdClass $course
     * @return string
     */
    public function recap_results(\stdClass $recap, \stdClass $course): string {
        global $DB;
        $p = 'mod_teamsmeeting';
        $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql("SELECT a.id, a.userid, a.score, a.maxscore, a.timecreated, $userfields
                                        FROM {teamsmeeting_recap_attempts} a
                                        JOIN {user} u ON u.id = a.userid
                                       WHERE a.recapid = ?
                                    ORDER BY a.timecreated DESC", [$recap->id]);
        $out = $this->output->heading(get_string('recapresults', $p), 3, 'mt-4');
        if (!$rows) {
            return $out . $this->output->notification(get_string('recapnoattempts', $p), 'info');
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('name'), get_string('recapscorecol', $p), get_string('date')];
        foreach ($rows as $r) {
            $table->data[] = [fullname($r), "{$r->score} / {$r->maxscore}", userdate($r->timecreated)];
        }
        return $out . html_writer::table($table);
    }

    /**
     * The recording of the same session, for "jump to" links.
     *
     * @param \stdClass $recap
     * @return \stdClass|null
     */
    protected function recording_for(\stdClass $recap): ?\stdClass {
        global $DB;
        $rows = $DB->get_records_select('teamsmeeting_artifacts',
            "roomid = :room AND type = 'recording' AND visible = 1 AND timestart BETWEEN :a AND :b",
            ['room' => $recap->roomid, 'a' => $recap->sessionstart - 3 * HOURSECS, 'b' => $recap->sessionstart + 3 * HOURSECS],
            'timestart ASC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * Inline rename form for teachers.
     *
     * @param moodle_url $viewurl
     * @param \stdClass $artifact
     * @param string $display
     * @return string
     */
    protected function rename_form(moodle_url $viewurl, \stdClass $artifact, string $display): string {
        $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $viewurl->out_omit_querystring(),
            'class' => 'form-inline d-flex']);
        foreach (['id' => $viewurl->param('id'), 'action' => 'rename', 'artifact' => $artifact->id,
                  'sesskey' => sesskey()] as $k => $v) {
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $k, 'value' => $v]);
        }
        $form .= html_writer::empty_tag('input', ['type' => 'text', 'name' => 'name', 'value' => $artifact->name,
            'placeholder' => strip_tags($display), 'class' => 'form-control form-control-sm mr-1 me-1',
            'aria-label' => get_string('rename')]);
        $form .= html_writer::empty_tag('input', ['type' => 'submit', 'value' => get_string('save'),
            'class' => 'btn btn-sm btn-secondary']);
        return $form . html_writer::end_tag('form');
    }
}
