# Teams meeting (mod_teamsmeeting)

A Moodle activity that replaces BigBlueButton with Microsoft Teams. Teachers add a "Teams meeting" activity in the
same way they would add a BigBlueButton room. The plugin creates the Teams meeting through Microsoft Graph and gives
teachers and students the right Teams roles. Recordings, transcripts and attendance come back into the course.

- Moodle 4.3 – 5.0, PHP 8.1+
- Status: **beta, not yet tested against a live Moodle or Microsoft 365 tenant.** Lints cleanly; see "Testing" below.

## How it maps BigBlueButton features to Teams

| BigBlueButton | Teams meeting plugin | Notes |
|---|---|---|
| Room / room + recordings / recordings only | `Activity type` (same three types) | |
| Open / close times | Open / close; students may join 15 min early; `joinanytime` for teachers | Adds a course calendar and timeline event |
| Moderator vs viewer | `mod/teamsmeeting:moderate` → Teams **co-organiser** or **presenter**; others **attendee** | Teachers are added to the meeting automatically |
| Wait for moderator | Lobby: "Only organisers and co-organisers" | Teams lobby; teachers admit people |
| Guest access | Lobby bypass scope + Teams anonymous join | Guests always pass through the lobby |
| Lock settings: mic, webcam, public chat | Attendees can unmute / turn on camera; Chat enabled, limited or disabled | Applied by Teams to attendees only |
| Mute on start | "Attendees can unmute" off | Teams has no "muted but may unmute" switch per meeting |
| Record / record from start | Allow recording / start recording automatically | |
| Recordings list, hide/show, rename | Synced from Graph; teachers hide/show and rename; streamed via Moodle | Students do not need OneDrive access |
| — | Transcripts (VTT) listed beside recordings | New compared with BBB |
| Separate groups | One Teams meeting per group, created on first join | |
| Completion: attendance minutes | `Attend for at least N minutes` (from Teams attendance reports) + `Must join` | |
| — | Attendance-based grade (minutes attended ÷ target × max grade) | |
| Attendance / logs | Per-learner attendance (Moodle join click + minutes in Teams), Teams records, CSV/Excel download, events | Anonymous attendees are matched by name (see below) |
| Dial-in | Meeting ID, passcode and phone dial-in shown on the activity page | Requires Teams audio conferencing licences |
| Backup / restore / course copy | Settings (and attendance with user data) | Restored activities get **new** meetings |
| Migration | `cli/migrate_from_bigbluebutton.php` converts existing BBB activities | Recordings stay on the BBB server |

### Not possible through Microsoft Graph (handled in Teams instead)

- **Pre-uploaded presentations.** Graph can't preload slides, so attach files to the activity or course and share them in Teams.
- **Polls, breakout rooms and whiteboard.** These exist in Teams. Co-organisers run them from the Teams client, but Moodle can't set them up in advance.
- **Shared notes and live learning analytics.** Use Teams meeting notes or Loop instead. Attendance is imported after the meeting.
- **Join with a Moodle identity.** Users sign in with their Microsoft account. People who can't be matched join through the lobby as guests.
- **Real-time "is the meeting running" status.** Graph has no cheap way to report it.

## How it covers what LTI apps provide (Microsoft 365 LTI, Zoom LTI Pro)

| LTI 1.3 Advantage service | Equivalent here |
|---|---|
| OIDC launch / SSO, role claims | Moodle login + capabilities; Microsoft account matched by a configurable user field |
| Names & Roles Provisioning | Enrolled users synced into the Teams participant list (scheduled task, roster-hash based) |
| Assignment & Grade Services | Native gradebook item and completion rules driven by attendance |
| Deep Linking | Not needed: the meeting is a first-class course activity |
| Tool-side meeting list, attendance, recordings | Course index page, attendance report, recordings panel |

The trade-off is that this plugin only works in Moodle. An LTI tool can be used from any LMS.

## Microsoft 365 setup

1. **Service account.** Create a licensed Microsoft 365 user (Teams + OneDrive), for example
   `teams-moodle@example.edu`. Every meeting is organised by this account, and recordings are stored in its OneDrive.
   Plan for enough storage, or set a Teams recording expiry policy.
2. **App registration** (Entra ID → App registrations). Add a client secret and grant these **application** permissions,
   then give admin consent:
   - `OnlineMeetings.ReadWrite.All`: create and update meetings
   - `OnlineMeetingArtifact.Read.All`: attendance reports
   - `OnlineMeetingRecording.Read.All`, `OnlineMeetingTranscript.Read.All`: recordings and transcripts
   - `User.Read.All`: resolve teachers for the co-organiser role
   - `Calendars.ReadWrite`: only if you enable Outlook invitations (scope it with Exchange RBAC for Applications)
3. **Application access policy.** Teams requires one before an app can act as a user (Teams PowerShell):
   ```powershell
   New-CsApplicationAccessPolicy -Identity Moodle-Teams -AppIds "<client-id>" -Description "Moodle Teams meetings"
   Grant-CsApplicationAccessPolicy -PolicyName Moodle-Teams -Identity "teams-moodle@example.edu"
   ```
   The policy can take up to 30 minutes to apply.
4. **Teams meeting policy** for the service account. Allow cloud recording and transcription, and allow anonymous
   join if you need guests.

## Moodle installation

1. Install the code in `mod/teamsmeeting`, then visit *Site administration → Notifications*. Either:
   - download `teamsmeeting-<version>.zip` from the GitHub releases page, which includes the bundled libraries, and
     install it with *Site administration → Plugins → Install plugins*, or unzip it into `mod/`; or
   - clone this repository to `mod/teamsmeeting` and run `composer install --no-dev` there. The `vendor/` folder is not
     in the repository.
   Keep API keys and secrets in the plugin settings (they are stored in Moodle's database), never in the code.
2. Fill in *Site administration → Plugins → Activity modules → Teams meeting*: tenant ID, client ID, secret, cloud,
   service account and the user field holding each person's Microsoft UPN.
3. Make sure cron runs. The task `\mod_teamsmeeting\task\sync_meeting_artifacts` runs every 15 minutes. It imports
   recordings, transcripts and attendance, and pushes enrolment changes to Teams.
4. Optional: convert existing BigBlueButton activities:
   ```bash
   php mod/teamsmeeting/cli/migrate_from_bigbluebutton.php --course=42            # dry run
   php mod/teamsmeeting/cli/migrate_from_bigbluebutton.php --course=42 --hide-bbb --execute
   ```
   After moving all activities, disable mod_bigbluebuttonbn under *Manage activities*.

## AI session recaps and avatar video

After each transcribed session, Claude drafts a recap. The teacher reviews it and publishes it to the class.

1. **Transcript.** The 15-minute sync imports the Teams transcript, which creates a recap and queues `\mod_teamsmeeting\task\generate_recap`.
2. **Draft.** Claude (default `claude-opus-5-5`, effort `high`) reads the transcript and returns one structured result:
   - a detailed Markdown summary
   - key points linked to their moment in the recording
   - action items and deadlines
   - a 120–200 word narration script for the avatar
   - N multiple-choice questions, each with an explanation
   The prompt tells Claude not to name students and to leave out personal remarks. Teachers get a "ready to review" notification.
3. **Review.** `recap.php` shows an edit form for the summary, key points, script and questions. Nothing reaches students until a teacher clicks **Approve and publish**.
4. **Avatar video (optional).** Azure AI Speech batch avatar synthesis renders one MP4 per part: the summary, then one clip per question. `\mod_teamsmeeting\task\render_recap_video` polls every minute, saves the clips into Moodle file storage with generated captions, and then publishes.
5. **Students.** Students watch the presenter's summary. The video then plays each question clip with the options shown underneath. Students can skip the video and answer directly. After submitting, they see their score and explanations, with links into the recording. Teachers see every student's score.
6. **Notification.** Everyone in the class, only people who missed the session, or nobody (chosen per activity).

### Setup

- **Claude.** Install the SDK with `composer install --no-dev` in `mod/teamsmeeting`; the vendor folder ships with the plugin. Then, under the plugin's *AI session recaps* settings, choose either:
  - **Anthropic Claude API:** an API key. Server-side refusal fallback (`fallbacks: "default"`) is switched on.
  - **Microsoft Foundry:** endpoint, key and deployment name. The SDK's client-side refusal fallback retries a declined transcript on the "Fallback deployment" (default `claude-opus-4-8`). Leave that empty to disable it.
- **Avatar.** Create an Azure AI Speech resource in a region that supports text-to-speech avatar, then enter its endpoint and key. The default presenter is Lisa (`casual-sitting`) with `en-US-AvaMultilingualNeural`. Videos are H.264 MP4 so they play in every browser.
- **Per activity.** In the *Session recap* section, turn recaps on, choose the number of questions, choose whether to use the avatar, and choose who is notified. Transcription must be allowed.

### Cost (one-hour session, rough)

- Claude: about $0.15–0.30.
- Avatar: billed per second by Azure. A recap is typically 1–3 minutes of video.

### Privacy

- Transcripts, which contain participants' names and speech, go to Anthropic, or to Claude in Microsoft Foundry.
- Only the approved script and questions go to Azure Speech.
- Both are declared in the privacy provider. Quiz attempts are exportable and deletable.
- Tell students that sessions are transcribed and summarised by AI. The avatar is labelled as AI-generated on the page.

### Not yet done

- Recaps are not included in backup and restore.
- Recap quiz scores are not in the gradebook (teachers see them on the recap page).
- None of this has been run against the live Claude, Graph or Azure Speech APIs.

## Attendance without Microsoft accounts

Learners don't need an Entra account. Like BBB, the course join link goes through Moodle first:

1. **Join click.** `join.php` records who clicked and when, fires the `meeting_joined` event, completes the "Join the meeting" rule, then redirects to the Teams link. In the browser, learners can join anonymously.
2. **Teams report.** After the session, the sync imports the attendance report. Signed-in people are matched by email. Anonymous people only have the name they typed.
3. **Automatic name match.** A typed name is matched to a learner only if:
   - the learner clicked the Moodle join link between 30 minutes before the session and its end;
   - the name closely matches them, allowing for "Smith, Jane", "Jane Q Smith", "Jane S", accents and "(Guest)" tags;
   - nobody else who clicked is a near-equal match.
4. **Teacher match.** Everything else appears under **Attendance → Needs matching**, with suggestions first, then the learners who clicked join. Teachers can mark a name as "Not a learner". Any automatic or teacher match can be undone under **Teams records**.

Matched minutes count toward the attendance grade, the "attended N minutes" completion rule and "absent only" recap notifications. The **Learners** tab shows, per session, each learner's join click, minutes in Teams, how they were matched, and whether they attended, clicked only or were absent.

Turn off automatic matching with the site setting *Match anonymous attendees by name*. Teachers can still match by hand.

The Teams link is the same for everyone, so a learner could forward it. Use the lobby, or check the Teams records for names that match nobody.

## Course policy: transcription and AI

Some contracts don't allow sessions to be transcribed or AI to be used on course materials. Course creators and managers, but not teachers, set this per course (capability `mod/teamsmeeting:managecoursepolicy`). There are two places to set it:

- **Course settings form (Moodle 4.4 and later):** a *Teams meetings: transcription and AI* section when creating or editing a course, so the creator decides while setting up the course. Users without the capability don't see it, and the value they post is ignored. A new course always records the creator's choice. An existing course only records a policy when a value is changed, so it otherwise keeps following the site defaults.
- **Course menu:** *Teams meetings: transcription and AI* in the course's More menu, on every supported version. This page also offers permanent deletion of existing recaps.

- **Allow transcription = No:** every Teams meeting in the course is created or updated with `allowTranscription: false`, including meetings that already exist (pushed by an adhoc task). The activity form hides the option. AI recaps are off too, because they need a transcript.
- **Allow AI session recaps = No:**
  - The recap section of the activity form is replaced by a notice.
  - No transcript is sent to Claude, and no script is sent to Azure Speech.
  - Queued, draft and rendering recaps are stopped.
  - Existing recaps and their videos are hidden from everyone.
  - The person changing the policy can also delete existing recaps permanently.
- **Where it's enforced:** the policy is checked again when an activity is saved or restored, when the Teams meeting payload is built, when a recap is created, generated or rendered, and when a recap page, list or video is served. A setting saved earlier, or a background job queued earlier, can't get around it.
- **Courses without a policy:** they follow the site defaults *New courses allow transcription* (on) and *New courses allow AI recaps* (off). When upgrading, courses that already use recaps get an explicit "allowed" policy.
- **Logging:** changes are logged as the `course_policy_updated` event.

Microsoft's own AI in Teams (Copilot, intelligent recap) is controlled by your Teams admin policies and licences, not by Graph meeting options. Turning transcription off removes the transcript those features use. To be sure Copilot can't run without one, set the Teams meeting policy for Copilot to "On only with retained transcript".

## Capabilities

| Capability | Default roles |
|---|---|
| `mod/teamsmeeting:addinstance` | editing teacher, manager |
| `mod/teamsmeeting:view` | guest, student, teachers, manager |
| `mod/teamsmeeting:join` | student, teachers, manager |
| `mod/teamsmeeting:moderate` | teachers, manager |
| `mod/teamsmeeting:joinanytime` | teachers, manager |
| `mod/teamsmeeting:viewrecordings` | student, teachers, manager |
| `mod/teamsmeeting:managerecordings` | editing teacher, manager |
| `mod/teamsmeeting:viewattendance` | teachers, manager |
| `mod/teamsmeeting:manageattendance` | teachers, manager |
| `mod/teamsmeeting:managecoursepolicy` (course) | course creator, manager |
| `mod/teamsmeeting:viewrecaps` | student, teachers, manager |
| `mod/teamsmeeting:managerecaps` | editing teacher, manager |

## Code map

- `classes/local/graph/client.php`: app-only Graph client (token cache, retries, paging, Range-aware streaming)
- `classes/local/meeting_service.php`: creates, updates and deletes meetings, builds participants and roles
- `classes/local/artifact_sync.php`: recordings, transcripts, attendance → completion and grades
- `classes/local/attendance_matcher.php`: matches anonymous attendees' typed names to learners who clicked join
- `classes/local/identity.php`: Moodle user ↔ Microsoft UPN matching
- `classes/local/access.php`: schedule and group access rules
- `view.php`, `join.php`, `recording.php`, `attendance.php`, `index.php`: pages
- `classes/local/recap/`: transcript parsing, Claude generator (prompt and schema), Azure avatar renderer, recap lifecycle
- `recap.php`, `classes/form/recap_form.php`: teacher review and the student recap/quiz page
- `cli/migrate_from_bigbluebutton.php`: BBB conversion

## Testing

These still need doing:

- [ ] Install on a Moodle 4.5 test site and run the Moodle code checker (`local_codechecker`)
- [ ] End-to-end against a test tenant: create, update, join, record, then sync recordings and attendance
- [ ] Outlook-invitation mode: confirm Graph lets you PATCH meeting options and participants on a meeting created
      from a calendar event (Microsoft restricts some updates on these meetings)
- [ ] Separate-groups mode with several groups
- [ ] Recording streaming with seeking (Range requests) in Chrome, Safari and the Moodle app
- [ ] PHPUnit and Behat tests (Graph client mocked)

## Licence

GNU General Public License v3 or later (see `LICENSE`), the licence Moodle requires for plugins. The GPL is copyleft:
anyone may use, change and share this plugin, and anything they distribute that is based on it must be shared
under the same licence. The bundled libraries in the release zip keep their own licences (MIT), listed in
`thirdpartylibs.xml`.

