=== BDACI Portal Access ===
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 2.17.1
License: GPLv2 or later

Restricts the BDACI Board & Committee Governance Portal to authorized users.

== Description ==

* Portal sign-in page at /portal-login/ (email + password, Microsoft 365, Google).
* A 6-digit code is emailed after the password (can be turned off).
* Only people on the Authorized Users list (BDACI Portal > Authorized Users) can get in.
* Roles: Board Member, Education Committee Member, Finance Committee Member, Portal Admin.
* Everything under the chosen "Portal home page" is protected; single pages can be narrowed to Board-only, Education Committee or Finance Committee.
* Sections can be hidden until they're ready (BDACI Portal > Sections); hidden pages show "not found" to everyone but admins.
* Private document storage for agendas, minutes and reports, with drag-and-drop, paste and multi-file upload.
* Activity log of sign-ins and access changes.
* The portal itself (2.0): its own layout with a dashboard, calendar, meetings with RSVP, Leadership and committee directories, Governance folders with minutes by year, New Director Orientation and Quality Assurance sign-offs with an audit trail, Request access for committee sections, profile pictures and a Support form.

Shortcodes:
* [bdaci_document id="123" text="Agenda (PDF)"]: link to a private document.
* [bdaci_portal_only level="board|committee|finance|portal"]...[/bdaci_portal_only]: show content to portal users only.
* [bdaci_login_link] and [bdaci_logout_link]: sign-in and sign-out links.

See SETUP-GUIDE.md for installation and Microsoft/Google setup.

== Changelog ==

= 2.17.1 =
* The sign-in page's built-in picture is now the photo from Eric's design (a group meeting around a table), in place of the illustration. A picture set in Settings › Sign-in picture still takes its place.

= 2.17.0 =
* New sign-in page design: a full-height picture on the left with a blue-to-green band carrying the headline ("We all have value. We all have dreams.") and the tagline ("Building inclusive communities, together."), the 70 Years badge in the corner, and on the right the BDACI logo, "Board & Committee Portal", "Welcome back.", Email, Password with a show/hide eye, "Keep me signed in on this device", Sign in, "Forgot your password?", the access note and "Back to BDACI".
* The built-in picture is an illustration of people meeting around a table (no photos of real people). Swap it for any picture in Settings › Sign-in page › Sign-in picture.
* Microsoft 365 and Google buttons now sit under "Forgot your password?" ("or sign in with your work account") when they are switched on. The emailed code step and "Remember this browser" are unchanged.
* New default wording: Welcome text "Sign in to access your board and committee resources." and tagline "Building inclusive communities, together." Sites still on the old default wording switch to the new wording; wording an admin changed is kept.

= 2.16.0 =
* The portal now builds meeting agendas and minutes and makes the PDFs. Portal admin › Meeting Records › open a meeting › Agenda & minutes (also WordPress admin › BDACI Portal › Meeting Records).
* Agenda builder: numbered items with Presented by, Info / Discussion / Decision, agenda notes (bullets with "-"), sub-items numbered 9.1, 9.2 (e.g. consent agenda reports), and an optional workplan table (Area, Task, Responsibility, Dates, Outcome). Add, Edit, ↑ ↓ and Remove; forms open in pop-ups.
* Start an agenda from the last meeting of the same group (items and workplan copied, minutes left out), from a standard agenda, or by pasting the agenda text from Word or a PDF (numbered lines become items, lower numbers become sub-items, bullets become notes).
* Items the portal fills in: Approval of agenda lists the consent items members asked to pull (or says none were), Declarations of conflict lists what members declared ("None noted" otherwise), Business arising lists open action items from earlier meetings with their updates.
* Minutes: a Minutes pop-up on each item for what was said or decided, and motions can be added under an item (also from + Add motion, with a new "Agenda item" choice). Attendance, motions, action items and "Next meetings" are written into the minutes.
* Create the agenda PDF / Create the draft minutes PDF: US Letter, logo and "Board Meeting DRAFT AGENDA / DRAFT MINUTES", date, time and place on top, boxed table. Filed with the meeting in the Agenda or Minutes section for the meeting's group, dated the meeting day; minutes start as Draft. Update re-makes the same document, so links and sign-off requests stay. When a motion approves the minutes they are made again as "MINUTES" without the draft label. Preview opens the PDF without saving it.
* Database version 9 (meeting agenda, agenda item on motions). Bundles FPDF 1.9 (permissive licence) to make the PDFs.

= 2.15.0 =
* Meetings and meeting records each have their own admin page, and adding or changing anything opens a pop-up window instead of a long form on the page.
* Portal admin › Meetings (also WordPress admin › BDACI Portal › Meetings) lists the meetings with a "+ Add meeting" button. The meeting form (group, date and time, place, Teams link, agenda, package, minutes, notes, who is invited) opens in a pop-up; Edit opens the same pop-up filled in.
* Agenda, meeting package and minutes can be uploaded straight from the meeting pop-up ("or upload a new file"): the file goes in the matching section, for the meeting's group, dated the day of the meeting. The list shows which documents each meeting has.
* New Portal admin › Meeting Records page (WordPress admin › BDACI Portal › Meeting Records): meetings held and coming up with attendance, motions, action items and minutes status. On a record, Record attendance, + Add motion, + Add action item and Update open pop-ups; the page shows the lists and an attendance summary. Old ?manage=meetings&record=ID links still open the record.
* QA Testing: MEET-06 to MEET-08; record steps updated. No database change.

= 2.14.0 =
* Meeting records, modelled on BDACI's Board agenda and minutes. New Portal admin › Meetings › Meeting record for every Board and committee meeting.
* Draft and approved minutes: tick "draft" when uploading minutes or on the meeting form. Drafts show as "Minutes (draft)" with a Draft label and under "Draft minutes awaiting approval", and stay out of the approved minutes archives. A carried motion that approves them (or Mark as approved) moves them into the archive with "Approved at the meeting of …". Minutes from before 2.14 count as approved.
* Attendance (Present / Regrets, filled in from RSVPs, plus Staff and Guests), motions with mover, seconder and result, shown on the meeting for its group.
* Action items and workplan tasks with who and when, carried forward to later meetings as Business arising until Done, with dated updates. Open items show on Meetings › Open action items and on the owner's Home to-do list.
* Members can ask to pull a consent agenda item for discussion or declare a conflict of interest on an upcoming meeting; the help contact is emailed and admins see them on the record.
* Activity Log entries for all of these; Test data adds a sample record; QA Testing group REC-01 to REC-10. DB version 8 (table wp_bdaci_pa_items, meetings.attendance).

= 2.13.0 =
* Meeting invites by email, like Outlook. When an admin adds or saves a meeting with "Send invites now" ticked (on by default), each invited person gets a branded HTML email in BDACI's blue-to-green style with a plain-text version: title, date, time with time zone, location or online link, agenda and a link to the meeting's documents in the portal.
* A calendar invite is attached (invite.ics, METHOD:REQUEST, one stable UID per meeting) so Outlook, Gmail and Apple Mail show their own Accept / Tentative / Decline buttons and add the meeting to the calendar.
* Accept, Maybe and Decline buttons in the email use signed one-time links that record the answer in the portal without signing in, after one confirm click (so email security scanners cannot answer for people), then show a short confirmation page.
* Who is invited: by role (Board, Education Committee, Finance Committee) and/or individual people, chosen on the meeting form. Individually invited people also see the meeting on their calendar.
* Changing the title, date, time, location, link or agenda notes sends an updated invite (same UID, higher SEQUENCE). A new date or time asks everyone to reply again, like Outlook. People taken off the list, a Cancel meeting and deleting an upcoming meeting send a cancellation (METHOD:CANCEL).
* The meeting page for admins (Invites & replies) lists every invitee as Accepted, Maybe, Declined or No reply, how and when they answered, with Resend invite for each person and Send reminder to non-responders.
* Invites, updates, reminders, cancellations and email replies are recorded in the Activity Log.
* Sent with wp_mail, so any SMTP plugin works.
* QA Testing page and tests cover all of the above.

= 2.12.0 =
* Remember this browser: after the emailed code, people can tick "Remember this browser" and are not asked for a code there again for 30 days (Settings: Remember a browser for, 0 to 90 days). Signed cookie tied to the person and the browser; it ends when the password changes, access is revoked or they sign out of all devices.
* Sign out of all devices: on My profile (Sign-in & security, with the list of remembered browsers and Forget this browser) and for each person under Authorized Users.
* Saved signature: "Save this signature for next time" when signing off (typed or drawn). Next time it is ready under My saved signature, with Change and Delete. Kept privately per person; every sign-off is still recorded in the audit trail. Also shown on My profile.
* Activity Log is now a portal page (Portal admin > Activity Log) in the portal style with type tabs, search, date range, pages of 50 and CSV export. Portal Admins always see it; other roles only if an admin ticks them under Who can see this page (they get Records > Activity Log in the side menu). No link to WordPress admin.
* Sections & Uploads: the Title is filled in from the file name (no extension, dashes and underscores as spaces) and stays editable; a title already typed is kept. With several files, each gets its own title field.
* QA Testing page and tests cover all of the above.

= 2.11.2 =
* Signatures: the Type tab is the default and already shows the member's first and last name as a signature in a script font. They can change the name (Use my name puts it back) or switch to Draw.
* Bundled script font Great Vibes (SIL Open Font License) so signatures look the same on every computer, including on receipts.

= 2.11.1 =
* Document viewer: removed the Download and Print buttons, and the browser's own PDF toolbar is hidden where supported. Word, Excel and PowerPoint files still offer a download, since browsers can't show them.
* Full screen now works: the page goes full screen and the viewer fills it (browsers don't allow a pop-up window to go full screen by itself).

= 2.11.0 =
* Document viewer: documents open in a pop-up in the portal instead of a new tab, with Expand, Full screen, Print, Download and Open in new tab. PDFs, pictures and text files show inside it; Word, Excel and PowerPoint files offer a download.
* Sign-off in the viewer: when a document asks for a sign-off, the viewer shows the statement, a confirm box and a signature (type your name or draw it). Closing without signing asks first ("Sign now" or "Close, sign later").
* Sign-off packs (New Director Orientation, Quality Assurance) can be signed from the viewer once every document has been opened, with "Next" buttons for the ones still to open. The sign-off page asks for a signature too.
* Sections & Uploads: "Ask people to sign off after reading it" with an optional statement, on upload and in Edit, rename or move. The document list shows "Sign-off: 2 of 5 signed".
* Sign-off Audit Trail: new "Document sign-offs" tab with who signed (date, time and signature), who opened it, who hasn't, an "Email a reminder" button, CSV and printable exports. Signatures also show for the sign-off packs, in the CSV and on the printable receipts.
* Home: documents waiting for your signature are on your to-do list.

= 2.10.0 =
* Updates from GitHub: new versions show on the Plugins screen like any other plugin update, with "update now" and "View details" (release notes and changelog).
* "Check for updates" link on the Plugins screen and a "Check for updates now" button in Settings › Updates, with the installed version, the newest version and the last check time.
* Automatic updates (on by default, can be turned off in Settings › Updates).
* Settings › Updates: GitHub repository and a read-only GitHub access key for the private repository (or BDACI_PA_UPDATE_REPO / BDACI_PA_UPDATE_TOKEN in wp-config.php). The key is never shown back.
* Plugin updates are recorded in the activity log.

= 2.9.1 =
* QA Testing CSV: notes that start with =, +, - or @ are exported as text so a spreadsheet can't run them as formulas.
* QA Testing screenshots: the size limit now follows the server's upload limit, files that are too big or not pictures are left out before sending (and named), and a post too large for the server shows a clear message instead of a blank page.

= 2.9.0 =
* Rename an uploaded document's file (the name it downloads as); the type stays the same and links keep working.
* Move a document to other sections from its 'Edit, rename or move' panel. Renames and moves are listed on the document with who and when, and written to the activity log.

= 2.8.0 =
* Sections & Uploads: search box above the section cards filters them as you type.
* The document date on the upload form starts as today.
* Upload times shown with every document (member pages, Home, admin list, WordPress admin list), and sign-off sent, reminded and signed times shown on the audit trail.

= 2.7.0 =
* QA Testing: add screenshots to a result (pick, paste with Ctrl+V or drop on the card), and save a note without changing the result. Notes and screenshots show on the card, in the history, in the QA record and as links in the CSV. Screenshots are kept in the protected folder and only people with QA access can open them.
* QA Testing: every scenario shows 'Where to find it' (for example Portal › Portal admin › Meetings) with an Open button.
* Breadcrumbs at the top of every portal page and admin screen, for example Home › Board › Governance & Core Documents.
* Fix: the Skipped button on QA Testing was hidden.

= 2.6.0 =
* New QA Testing page in Portal admin (also under BDACI Portal in WordPress admin). Test scenarios are grouped into tabs by topic, with filters for not tested, failed and marked by me.
* Testers mark each scenario Passed, Failed or Skipped with a note. Every check is recorded with who and when, and the QA record tab can be filtered by group, tester and result.
* Testing rounds, CSV export, and a 'Who can see this page' tab to give chosen members access.

= 2.5.0 =
* New sign-in page design to match the portal: a brand panel on the left (70 years badge, illustration of a board meeting, headline and tagline) and the sign-in form on the right with the BDACI logo.
* Settings: optional Sign-in picture (a photo from the Media Library, tinted with the BDACI colours), Sign-in headline and Sign-in tagline.
* Portal Admins can see the sign-in page while signed in with "Preview the sign-in page" in Settings (/portal-login/?preview=1). Signed-in members are still sent straight to the portal.

= 2.4.0 =
* Section groups now use the full width, each with a large map of the portal page showing every spot where its files appear.
* Point at or click a section to highlight exactly where it shows (menu item and spot on the page). Click any map to zoom it.

= 2.3.0 =
* Sections & Uploads: sections are grouped by where they appear (Meeting documents, Governance & Core Documents, Board sign-offs, Committee pages, Sections you added), each with a mini map of the portal highlighting the menu and page.
* Each section card says where it shows. A live "Where this file will appear" panel updates as you tick sections and who can open it.

= 2.2.0 =
* Portal Admins can now run the portal without going into WordPress admin: Authorized Users (with access requests and directory details), Sign-off Audit Trail, Sections & Uploads, Meetings and Test data open inside the portal from the "Portal admin" side menu. The same screens remain under BDACI Portal in WordPress admin.
* Links in the portal (Edit directory, Add documents, Show to users) open the portal versions.

= 2.1.0 =
* New BDACI Portal > Test data screen (site administrators): "Add sample data" adds people, meetings, documents, RSVPs, sign-off activity and an access request each time it's pressed; "Remove all test data" removes only those; "Get ready for launch" clears all portal activity.
* Fix: adding a meeting returned the wrong ID internally.
* Portal pages also drop Elementor's global styles (unless "Theme styles" is kept on in Settings).

= 2.0.0 =
* Portal layout: pages under the portal home now use the portal's own top bar, side menu and screens (can be turned off in Settings). "Create the portal pages" builds the page tree and reuses existing pages.
* Dashboard: next meeting with RSVP and documents, to-do list, recently posted documents, mini calendar.
* Meetings screen for admins (Board / Education / Finance / Other, Teams link, agenda, package and minutes); member Calendar and Meetings pages; Attending / Regrets / Tentative with replies for admins and the Secretary.
* Sections & Uploads replaces Documents and Sections: file a document in one or more sections, choose one or more groups who can open it, set a document date, edit or delete it, upload history with CSV export, hide/show Governance folders (Strategic Plan hidden by default) and add new sections.
* Sign-offs: New Director Orientation and Quality Assurance with "open every document first", confirmation emails with CC, printable receipts, send and remind, and a Sign-off Audit Trail with CSV and print export.
* Request access for the Education and Finance Committee sections, approved or declined on Authorized Users.
* Leadership and committee directories with directory details per person; My profile with photo upload, 30 illustrated pictures or initials, and an optional shared phone number.
* Support form that emails the help contact.

= 1.2.0 =
* Finance Committee Member role and a "Finance Committee + Board Members" access level for pages and documents.
* Committee Member is now labelled Education Committee Member (same role, nothing to migrate).
* Hide / show sections: "Hide this section" in the Portal access box and a new BDACI Portal > Sections screen. Hidden sections return 404 to everyone except admins, and changes are logged.
* Fix: upgrades now run on init, so updating the plugin no longer fails when its version changes.

= 1.1.0 =
* Documents: drag-and-drop, copy-and-paste (including screenshots) and up to 20 files per upload.

= 1.0.0 =
* First release.
