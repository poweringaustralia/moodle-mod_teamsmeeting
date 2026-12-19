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

use mod_teamsmeeting\local\graph\client;
use mod_teamsmeeting\local\graph\graph_exception;

/**
 * Creates, updates and removes the Teams meetings behind an activity.
 *
 * Each activity has one "room" (Teams meeting) per group in separate-groups mode, or a single room (groupid 0).
 * Every meeting is organized by the configured service account; moderators are added as co-organizers or presenters,
 * other enrolled users as attendees (the equivalent of LTI Names and Roles roster sync).
 *
 * @package    mod_teamsmeeting
 * @copyright  2026
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meeting_service {
    /** Teams interactive meeting limit; extra users still join from the lobby/link. */
    const MAX_ATTENDEES = 1000;

    /** @var client */
    protected client $graph;

    /**
     * Constructor.
     *
     * @param client|null $graph
     */
    public function __construct(?client $graph = null) {
        $this->graph = $graph ?? new client();
    }

    /**
     * Entra object id of the organizing service account.
     *
     * @return string
     */
    public function organizer_id(): string {
        $upn = get_config('mod_teamsmeeting', 'serviceaccount');
        $id = $upn ? $this->graph->user_id($upn) : null;
        if (!$id) {
            throw new graph_exception('serviceaccountnotfound', (string)$upn);
        }
        return $id;
    }

    /**
     * Return the room for a group, creating the Teams meeting if needed.
     *
     * @param \stdClass $tm teamsmeeting record
     * @param \cm_info|\stdClass $cm
     * @param int $groupid 0 for the whole course
     * @return \stdClass room record
     */
    public function ensure_room(\stdClass $tm, $cm, int $groupid = 0): \stdClass {
        global $DB;
        $room = $DB->get_record('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id, 'groupid' => $groupid]);
        if ($room) {
            return $room;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_teamsmeeting')
            ->get_lock("room_{$tm->id}_{$groupid}", 30);
        if (!$lock) {
            throw new graph_exception('roombusy');
        }
        try {
            // Re-check after acquiring the lock.
            if ($room = $DB->get_record('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id, 'groupid' => $groupid])) {
                return $room;
            }
            $organizer = $this->organizer_id();
            $participants = $this->participants($tm, $cm, $groupid);
            $payload = $this->payload($tm, $participants, $groupid);
            $eventid = null;

            if ($tm->sendinvites && get_config('mod_teamsmeeting', 'allowinvites')) {
                // Outlook invitations: create a calendar event with a Teams meeting, then apply meeting options.
                $event = $this->graph->request('POST', "/users/$organizer/events", $this->event_payload($tm, $participants));
                $eventid = $event['id'];
                $joinurl = $event['onlineMeeting']['joinUrl'] ?? null;
                $meeting = $this->find_meeting_by_joinurl($organizer, $joinurl);
                $meeting = $this->graph->request('PATCH', "/users/$organizer/onlineMeetings/" . $meeting['id'], $payload)
                    ?? $meeting;
            } else {
                $meeting = $this->graph->request('POST', "/users/$organizer/onlineMeetings", $payload);
            }

            $room = (object)[
                'teamsmeetingid' => $tm->id,
                'groupid' => $groupid,
                'organizerid' => $organizer,
                'eventid' => $eventid,
                'rosterhash' => $this->roster_hash($participants),
                'timecreated' => time(),
            ];
            $this->apply_meeting_details($room, $meeting);
            $room->id = $DB->insert_record('teamsmeeting_rooms', $room);

            \mod_teamsmeeting\event\meeting_created::create([
                'context' => \context_module::instance($cm->id),
                'objectid' => $tm->id,
                'other' => ['groupid' => $groupid],
            ])->trigger();
            return $room;
        } finally {
            $lock->release();
        }
    }

    /**
     * Bring one room's roster up to date (no Graph call when it hasn't changed).
     *
     * Called on join, so someone given a teacher role after the meeting was created is a
     * co-organiser straight away instead of waiting for the scheduled sync.
     *
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param \stdClass $room
     */
    public function sync_roster(\stdClass $tm, $cm, \stdClass $room): void {
        global $DB;
        $participants = $this->participants($tm, $cm, (int)$room->groupid);
        $hash = $this->roster_hash($participants);
        if ($hash === $room->rosterhash) {
            return;
        }
        $payload = $this->payload($tm, $participants, (int)$room->groupid);
        $this->graph->request('PATCH', "/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid),
            ['participants' => $payload['participants']]);
        $room->rosterhash = $hash;
        $DB->update_record('teamsmeeting_rooms', $room);
    }

    /**
     * Push the activity's current settings and roster to every room.
     *
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param bool $onlyifrosterchanged Skip rooms whose roster has not changed (used by the scheduled task).
     */
    public function update_rooms(\stdClass $tm, $cm, bool $onlyifrosterchanged = false): void {
        global $DB;
        foreach ($DB->get_records('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id]) as $room) {
            $participants = $this->participants($tm, $cm, (int)$room->groupid);
            $hash = $this->roster_hash($participants);
            if ($onlyifrosterchanged && $hash === $room->rosterhash) {
                continue;
            }
            $payload = $this->payload($tm, $participants, (int)$room->groupid);
            if ($onlyifrosterchanged) {
                $payload = ['participants' => $payload['participants']];
            }
            if ($room->eventid && !$onlyifrosterchanged) {
                $this->graph->request('PATCH', "/users/{$room->organizerid}/events/{$room->eventid}",
                    $this->event_payload($tm, $participants, false));
            }
            $meeting = $this->graph->request('PATCH',
                "/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid), $payload);
            if ($meeting) {
                $this->apply_meeting_details($room, $meeting);
            }
            $room->rosterhash = $hash;
            $DB->update_record('teamsmeeting_rooms', $room);
        }
    }

    /**
     * Delete (or cancel) all meetings for an activity. Recordings remain in the organizer's OneDrive.
     *
     * @param \stdClass $tm
     */
    public function delete_rooms(\stdClass $tm): void {
        global $DB;
        foreach ($DB->get_records('teamsmeeting_rooms', ['teamsmeetingid' => $tm->id]) as $room) {
            try {
                if ($room->eventid) {
                    $this->graph->request('POST', "/users/{$room->organizerid}/events/{$room->eventid}/cancel",
                        ['comment' => get_string('meetingcancelled', 'mod_teamsmeeting')]);
                } else {
                    $this->graph->request('DELETE',
                        "/users/{$room->organizerid}/onlineMeetings/" . rawurlencode($room->meetingid));
                }
            } catch (graph_exception $e) {
                if ($e->status !== 404) {
                    debugging('mod_teamsmeeting: could not delete meeting: ' . $e->debuginfo, DEBUG_DEVELOPER);
                }
            }
        }
    }

    /**
     * Build the participant list: moderators as co-organizers/presenters, other enrolled users as attendees.
     *
     * @param \stdClass $tm
     * @param \cm_info|\stdClass $cm
     * @param int $groupid
     * @return array upn => ['role' => ..., 'name' => ..., 'id' => entra id or null]
     */
    public function participants(\stdClass $tm, $cm, int $groupid): array {
        $context = \context_module::instance($cm->id);
        $moderators = get_users_by_capability($context, 'mod/teamsmeeting:moderate', 'u.*');
        $out = [];
        foreach ($moderators as $u) {
            if ($upn = identity::upn($u)) {
                $out[$upn] = ['role' => $tm->moderatorrole, 'name' => fullname($u)];
            }
        }
        if ($tm->addparticipants) {
            $learners = get_enrolled_users($context, 'mod/teamsmeeting:join', $groupid, 'u.*', null, 0, 0, true);
            foreach ($learners as $u) {
                if (count($out) >= self::MAX_ATTENDEES) {
                    break;
                }
                $upn = identity::upn($u);
                if ($upn && !isset($out[$upn])) {
                    $out[$upn] = ['role' => 'attendee', 'name' => fullname($u)];
                }
            }
        }
        // The organizer must not also appear as an attendee.
        unset($out[\core_text::strtolower((string)get_config('mod_teamsmeeting', 'serviceaccount'))]);
        ksort($out);
        return $out;
    }

    /**
     * onlineMeeting JSON body.
     *
     * @param \stdClass $tm
     * @param array $participants From participants().
     * @param int $groupid
     * @return array
     */
    public function payload(\stdClass $tm, array $participants, int $groupid = 0): array {
        [$start, $end] = $this->times($tm);
        $attendees = [];
        foreach ($participants as $upn => $p) {
            $info = ['upn' => $upn, 'role' => $p['role']];
            // Co-organizers must be identified by Entra id; resolve lazily (cached).
            if ($p['role'] !== 'attendee') {
                $id = $this->graph->user_id($upn);
                if (!$id) {
                    continue;
                }
                $info['identity'] = ['user' => ['id' => $id, 'displayName' => $p['name']]];
            }
            $attendees[] = $info;
        }
        return [
            'subject' => $this->subject($tm, $groupid),
            'startDateTime' => gmdate('Y-m-d\TH:i:s\Z', $start),
            'endDateTime' => gmdate('Y-m-d\TH:i:s\Z', $end),
            'lobbyBypassSettings' => ['scope' => $tm->lobbybypass, 'isDialInBypassEnabled' => false],
            'allowedPresenters' => $tm->allowedpresenters,
            'allowMeetingChat' => $tm->allowchat,
            'allowAttendeeToEnableCamera' => (bool)$tm->allowcamera,
            'allowAttendeeToEnableMic' => (bool)$tm->allowmic,
            'allowTeamworkReactions' => (bool)$tm->allowreactions,
            'allowRecording' => (bool)$tm->allowrecording,
            'recordAutomatically' => (bool)($tm->allowrecording && $tm->recordautomatically),
            'allowTranscription' => (bool)$tm->allowtranscription && course_policy::allows_transcription((int)$tm->course),
            'joinMeetingIdSettings' => ['isPasscodeRequired' => (bool)$tm->passcoderequired],
            'participants' => ['attendees' => $attendees],
        ];
    }

    /**
     * Outlook event body for invitation mode.
     *
     * @param \stdClass $tm
     * @param array $participants
     * @param bool $create Include create-only properties.
     * @return array
     */
    protected function event_payload(\stdClass $tm, array $participants, bool $create = true): array {
        [$start, $end] = $this->times($tm);
        $attendees = [];
        foreach ($participants as $upn => $p) {
            $attendees[] = [
                'emailAddress' => ['address' => $upn, 'name' => $p['name']],
                'type' => $p['role'] === 'attendee' ? 'optional' : 'required',
            ];
        }
        $body = [
            'subject' => $this->subject($tm, 0),
            'body' => ['contentType' => 'HTML', 'content' => format_text($tm->welcome ?? '', FORMAT_HTML)],
            'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s', $start), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => gmdate('Y-m-d\TH:i:s', $end), 'timeZone' => 'UTC'],
            'attendees' => $attendees,
            'allowNewTimeProposals' => false,
            'responseRequested' => false,
        ];
        if ($create) {
            $body['isOnlineMeeting'] = true;
            $body['onlineMeetingProvider'] = 'teamsForBusiness';
        }
        return $body;
    }

    /**
     * Locate the onlineMeeting created by a calendar event.
     *
     * @param string $organizer
     * @param string|null $joinurl
     * @return array
     */
    protected function find_meeting_by_joinurl(string $organizer, ?string $joinurl): array {
        if (!$joinurl) {
            throw new graph_exception('meetingnotfound', 'Calendar event has no Teams join URL');
        }
        $filter = rawurlencode("JoinWebUrl eq '" . str_replace("'", "''", $joinurl) . "'");
        // The meeting can take a moment to appear after the event is created.
        for ($i = 0; $i < 3; $i++) {
            $data = $this->graph->request('GET', "/users/$organizer/onlineMeetings?\$filter=$filter");
            if (!empty($data['value'][0])) {
                return $data['value'][0];
            }
            sleep(1);
        }
        throw new graph_exception('meetingnotfound', $joinurl);
    }

    /**
     * Copy the useful fields from a Graph onlineMeeting into a room record.
     *
     * @param \stdClass $room
     * @param array $meeting
     */
    protected function apply_meeting_details(\stdClass $room, array $meeting): void {
        $room->meetingid = $meeting['id'] ?? ($room->meetingid ?? null);
        $room->joinurl = $meeting['joinWebUrl'] ?? ($room->joinurl ?? null);
        $room->joinmeetingid = $meeting['joinMeetingIdSettings']['joinMeetingId'] ?? ($room->joinmeetingid ?? null);
        $room->passcode = $meeting['joinMeetingIdSettings']['passcode'] ?? ($room->passcode ?? null);
        if (!empty($meeting['audioConferencing'])) {
            $a = $meeting['audioConferencing'];
            $room->dialin = json_encode([
                'tollnumber' => $a['tollNumber'] ?? null,
                'tollfreenumber' => $a['tollFreeNumber'] ?? null,
                'conferenceid' => $a['conferenceId'] ?? null,
                'dialinurl' => $a['dialinUrl'] ?? null,
            ]);
        }
        $room->timemodified = time();
    }

    /**
     * Meeting start/end. Teams links stay valid after the end time, so open-ended rooms get a nominal hour.
     *
     * @param \stdClass $tm
     * @return int[] [start, end]
     */
    protected function times(\stdClass $tm): array {
        $start = $tm->openingtime ?: ($tm->timecreated ?: time());
        $end = $tm->closingtime > $start ? $tm->closingtime : $start + HOURSECS;
        return [$start, $end];
    }

    /**
     * Meeting subject, with the group name in separate-groups mode.
     *
     * @param \stdClass $tm
     * @param int $groupid
     * @return string
     */
    protected function subject(\stdClass $tm, int $groupid): string {
        $subject = format_string($tm->name, true, ['context' => \context_course::instance($tm->course)]);
        if ($groupid && ($group = groups_get_group($groupid))) {
            $subject .= ' (' . format_string($group->name) . ')';
        }
        return \core_text::substr($subject, 0, 250);
    }

    /**
     * Hash of a participant list, to detect roster changes cheaply.
     *
     * @param array $participants
     * @return string
     */
    protected function roster_hash(array $participants): string {
        return sha1(json_encode(array_map(fn($p) => $p['role'], $participants)));
    }
}
