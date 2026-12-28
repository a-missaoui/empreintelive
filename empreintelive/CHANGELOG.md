# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.3.0 – 2026-12-28

### Changed
- **The EMPREINTE Live page puts your meetings first.** The meeting in progress and its "Join" button are at the top, followed by today's meetings, the upcoming ones, and the ended ones, folded. The page uses the full width of the window, and the EMPREINTE account is in a menu at the top right.
- **A new meeting is created in a dialog.** Dates follow the Nextcloud language and are filled in (next half hour, for one hour), the end follows the start, and the description is optional.
- **The address follows the meeting.** Opening a meeting adds `?live=<id>` to the address: the browser's "Back" button returns to the list, and reloading the page opens the same meeting again.
- **End of a meeting.** When the meeting ends, Nextcloud shows its own screen, with a button back to the meetings and access to the documents and the recording.

### Fixed
- **The page scrolled down to the meeting list during a meeting.** The list was displayed below the open meeting. Only one of the two is displayed now.
- **A meeting ended by its organizer stayed "in progress" until its planned end time.** It is now listed with the ended meetings as soon as it is over.
- **Events of a disconnected account could come back.** Synchronisation now runs one at a time for each user, and stops if the account was disconnected or changed in the meantime.
- **Notes written under the meeting link were lost.** Changing the event sent the meeting a description without the text placed below the link. Only the link line is removed now.
- **A meeting without an end time lasts one hour everywhere.** It used to be created at EMPREINTE with an end equal to its start. Events that carry a duration instead of an end time are also read correctly.

### Security
- **EMPREINTE tokens are encrypted in the database.** Tokens already stored are encrypted the first time they are read, and nobody is disconnected. If a token can no longer be decrypted (the instance secret has changed, for example), the user is asked to connect again.
- **Disconnecting revokes both tokens.** The access token and the refresh token are revoked at EMPREINTE, and a failed revocation is logged. The local disconnection takes place first, in all cases.
- **Only the calendar's owner acts on the meeting.** In a shared calendar, a change or a deletion made by a colleague stays in the calendar and no longer reaches the EMPREINTE meeting. Actions on a meeting are logged with who made them.
- **Only the participant link is written in the calendar event.** When a meeting has no participant link, no event is created, and the reason is logged.
- **Logs carry neither tokens nor organizer links.** Network errors are logged without the content of the request.

## 1.2.2 – 2026-10-13

### Changed
- **The calendar event carries the participant link.** The event created for a meeting had the organizer link in its location and description for the meeting's creator, and the calendar sent that same event to the invitees. It now always has the participant link. The creator joins as organizer from the EMPREINTE Live page. Events created before this change keep the link they had.

### Fixed
- **Copying the meeting link from inside the meeting did nothing.** The copy button of the meeting's own window ("Your meeting is ready") had no effect when the meeting was opened in Nextcloud: the page did not let the embedded meeting write to the clipboard. It now does.

## 1.2.1 – 2026-10-12

### Changed
- **The Talk bot is easier to find.** When Talk is available, the EMPREINTE Live page explains how a moderator enables the bot in a conversation and which command to type. The note can be hidden once read.
- **Bot description in English and French.** The description shown to moderators under Conversation settings → Bots now gives the command in both languages, and mentions `/empreinte help`. It is updated by the upgrade; bots already enabled in conversations stay enabled.
- **App Store description reorganised.** The features are grouped by where meetings start: Talk, Files, Calendar, then the app itself and security.

### Security
- **Unused relay endpoint removed.** `/apps/empreintelive/proxy`, left over from an earlier version and no longer called by the app, let a logged-in user make the server send requests to a host of their choice. It is removed.

## 1.2.0 – 2026-10-02

### Added
- **Meeting cards.** A link to an EMPREINTE Live meeting pasted in Talk, Text, Deck, Collectives or a file comment is displayed as a card with a "Join" button. The meeting's creator sees its title, time and status (upcoming, in progress, ended), and joins from the EMPREINTE Live page, with the documents panel. Anyone else sees a card without details that opens the shared link. The organizer link is never shown to another user, and the creator is warned when the organizer link itself has been shared. Cards work without Talk, and update when the meeting is edited or deleted.
- **Insert a meeting from the message box.** The Nextcloud link picker (the "/" or "+" menu in Talk, Text and other apps) offers "EMPREINTE Live": choose one of your upcoming meetings, or create one on the spot, and its participant link is inserted in the message, where it shows as a meeting card. Signing in to EMPREINTE is offered in place when needed.
- **Meetings in the unified search.** Your EMPREINTE Live meetings can be found by title from the Nextcloud search, and open on the EMPREINTE Live page.
- **EMPREINTE Live bot for Talk.** In a conversation where a moderator has enabled it (conversation settings → Bots), `/empreinte <title> [tomorrow|DD/MM] [14:30] [45min]` creates the meeting on behalf of its author, adds it to their calendar, and posts its participant link, shown as a meeting card. `/empreinte help` explains the syntax. The bot is set up by the app itself, on installation, on update, or when Talk is enabled later: no administrator command.
- **Invite the members of a conversation.** The bot's answer links to the EMPREINTE Live page, which lists the conversation's members, all selected: one click sends them an invitation by email. Only the meeting's creator can invite, and only people actually in the conversation are listed.
- **Talk conversation for a meeting.** From the meeting list, "Create a Talk conversation" opens a new conversation with the meeting link as its first message, and "Post in a conversation" shares the link in an existing one. These actions only appear when Talk is available.
- **Clearer EMPREINTE Live page.** The connected account and the "Disconnect account" button are shown at the top of the page instead of below the whole meeting list. Ended meetings are folded under "Show ended meetings", so meetings in progress and upcoming ones come first.

### Fixed
- **"Copy link" copied the organizer link.** In the meeting list and after creating a meeting from Files, "Copy link" copied the link that gives organizer rights to anyone who opens it. It now copies the participant link, which is the one to share.
- **A meeting created without an end time had no duration.** Its end was set to its start, so it showed as "13:41 – 13:41" and counted as ended one minute after starting. It now lasts one hour by default, like meetings created by the Talk bot, and existing meetings without a duration are displayed the same way.
- **An account rejected by EMPREINTE showed a generic error on the EMPREINTE Live page.** When EMPREINTE no longer accepts the account (deleted account, expired token), the meeting list and the creation form only said that the request failed. They now show the EMPREINTE login form with the reason given by EMPREINTE, as the Files dialog does since 1.1.3. The link picker does the same, and keeps the meeting being created as it was filled in.

### Compatibility
- Verified on Nextcloud 32, 33 and 34 with Talk 22, 23 and 24, with and without Talk, on a fresh installation and on an upgrade from 1.1.3, with no administrator configuration.

### Notes
- Talk remains optional: without it, meeting cards, the link picker and the search work in Text, Deck and the other apps, and nothing related to Talk is shown.
- The bot receives the messages of the conversations it is enabled in, like any Talk bot, and only reacts to `/empreinte`. Message contents are never stored or logged.
- A meeting's details and its organizer link are only ever shown to its creator.

## 1.1.3 – 2026-09-29

### Fixed
- **Creating a meeting from Files without a connected EMPREINTE account.** The dialog only said that the meeting could not be created, with no way to sign in. It now checks the connection when it opens and shows the EMPREINTE login form in place; once signed in, the meeting form comes back as it was filled in. The same happens if EMPREINTE rejects the account while the meeting is being created.
- **The reason given by EMPREINTE was lost.** When EMPREINTE rejects the account (for example "User not found" for a deleted account, or an expired token), the app showed the bare code `invalid_token` or a generic failure. The reason EMPREINTE gives is now passed on unchanged, and an account EMPREINTE no longer accepts is disconnected, so the app offers to sign in again.
- **Error details were replaced by Cloudflare in production.** Failed requests answered with HTTP 502, which Cloudflare swaps for its own "Bad gateway" page, so the app never received the actual reason. They now answer with HTTP 500, and the reason reaches the interface.

## 1.1.2 – 2026-09-24

### Fixed
- Camera and microphone were refused inside the meeting, without the browser even asking for permission. The page declared both for the meeting domains but not for itself, and a page can only delegate a permission it holds. Both are now declared for the page as well.

## 1.1.1 – 2026-09-24

### Fixed
- The app description could not be published: `info.xml` listed more screenshots than the App Store schema allows, and the dependency block was declared in the wrong position. The metadata is now valid. No change to the application itself.

## 1.1.0 – 2026-09-18

### Added
- **Present a document in a meeting, straight from Files.** A "Present in a meeting" action in the Files context menu of a PDF, PPTX or DOCX creates an EMPREINTE Live meeting with the document already loaded in it, converted into slides and ready to present. The calendar event is created and participants are invited, as for any meeting.
- **Participants suggested from the document.** People the document is already shared with are pre-selected. More can be added by searching Nextcloud users and contacts, or by typing any email address, including for people without a Nextcloud account.
- **Documents panel beside the meeting.** The meeting is embedded in Nextcloud with a documents panel next to it. The document's folder is associated with the meeting: it can be browsed with previews, and more documents can be sent to the meeting or removed from it. The Nextcloud file itself is never modified.
- **Share links from the panel**, for one file or a whole folder, with the standard options: read-only or editable, password, expiration. A folder link gives every participant access, including people without a Nextcloud account.
- **Meeting recordings saved to Nextcloud Files.** When a local recording is stopped in a meeting opened from Nextcloud, the file is saved in the meeting's folder instead of being downloaded, with its progress shown above the meeting. Large recordings are sent in chunks. If the meeting's folder is read-only for the user, the recording goes to their own `EMPREINTE Live/<meeting title>` folder. If saving fails, the recording is downloaded to the device, so it is never lost. If the meeting is opened outside Nextcloud, the recording is downloaded as before.
- **English and French translations.** The interface follows each user's language; dates and file sizes follow their locale.
- **Clearer meeting list.** Meetings in progress are marked and listed first, then upcoming ones, then past ones. Secondary actions are grouped in a menu, and deleting a meeting asks for confirmation.

### Fixed
- **Lazy-loaded components were broken when the app is installed in `custom_apps/`.** The bundler assumed the app is always served from `/apps/<id>/js/`, while `custom_apps/` installations are served from `/custom_apps/<id>/js/`. The public path is now resolved at runtime.
- **A document at the root of a user's files no longer associates their whole personal space with a meeting.** The root folder is never associated, and such a link created earlier is removed automatically.

### Compatibility
- Verified on Nextcloud 32, 33 and 34, including an upgrade from 1.0.1 with no reinstallation and no administrator configuration.

### Notes
- Access to files always goes through the current user's own Nextcloud permissions: a user who may only read a folder can neither present its documents nor share them, and a user with no access to the folder sees nothing of it.

## 1.0.1 – 2026-07-22

### Fixed
- Connecting an EMPREINTE account failed with `invalid_request` when no `redirect_uri` was configured, because the authorization request was sent with an empty `redirect_uri`. The `redirect_uri` is now derived automatically from the current Nextcloud instance URL (`<host>/apps/calendar/empreinte-callback`), so the connection works out of the box with no administrator configuration. It remains overridable via `occ config:app:set empreintelive redirect_uri`.

## 1.0.0 – 2026-07-13

Initial public release.

### Added
- OAuth 2.0 connection to an EMPREINTE Live account, with an explicit consent screen and server-side token management. The app is a public OAuth client secured by PKCE (no client secret), so no administrator configuration is required.
- Dedicated **EMPREINTE Live** app in the top app menu to create, list, join, and delete video meetings.
- Automatic creation of the calendar event when a meeting is created.
- Two-way synchronization with the calendar: trashing, deleting, or editing an event updates the associated meeting.
- Reconciliation of the "EMPREINTE Live" calendar on login (back-fills missing meetings, hides meetings that belong to another account).
- Participant autocomplete (Nextcloud users and contacts).
- Organizer-only meeting link, reserved for the creator.
- PHPUnit (backend) and Vitest (frontend) test suites.
