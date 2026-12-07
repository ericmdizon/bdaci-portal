# Tests

`e2e.py` is the end-to-end suite (478 checks on a fresh kit as of 2.13.0; 398 when the plugin folder is a symlink, which skips the real "update now" install). It runs against the local test site in the BDACI dev kit
(`bdaci-portal-dev-kit.zip`: WordPress on SQLite with seeded members, pages and documents). The site itself is not
kept in this repository because it is a full WordPress install.

1. Unzip the dev kit and copy `plugin/bdaci-portal-access` from this repository over
   `wp/wp-content/plugins/bdaci-portal-access` in the kit.
2. From the kit folder: `php -S localhost:8089 -t wp router.php`
3. In another terminal, from the kit folder: `S=$PWD python3 /path/to/this/repo/tests/e2e.py`

`router.php`, `wpcli.php` and `test-harness.php` (a must-use plugin that captures mail, with headers and attachments such as `invite.ics`, to `mail.log` and fakes the
Microsoft/Google token endpoints) are copies of the kit's harness files, kept here for reference. Test only: never put
`test-harness.php` on a real site.

`test-github.php` is another must-use plugin for the kit (`wp/wp-content/mu-plugins/`). It fakes the GitHub releases API
so the updater can be tested offline (option `test_fake_gh`), and keeps WordPress.org offline. Test only as well.

`v214_records.py` (60 checks) covers 2.14 meeting records: draft and approved minutes (meeting form, upload and edit
ticks, archives), attendance, motions approving earlier minutes (and reverting when removed), action items carried
forward and closed, consent pulls and conflict declarations with the email to the help contact, and permissions.
Run it after `e2e.py`: `S=/path/to/kit python3 v214_records.py`.

`v216_agenda.py` (82 checks) covers 2.16 agendas and minutes: pasting an agenda (items, sub-items, presenters, notes,
filled-in items), add / edit / move / remove, minutes and motions under items, Preview, the agenda and draft minutes PDFs
filed with the meeting (section, level, date, updated in place), the approved minutes re-made without DRAFT (and back),
an uploaded file left alone, Word downloads, committee levels and permissions. Needs `pdftotext`.
Run it after `e2e.py`: `S=/path/to/kit python3 v216_agenda.py`.

## Break tests and browser checks

- `break_tests.py` (51 checks) tries to break the QA Testing page and document rename/move: forged and malformed posts,
  members without access, script injection in notes and names, spreadsheet-formula injection in the CSV, disguised and
  oversized screenshots, tampered screenshot paths, file-name collisions and path tricks.
  Run it after `e2e.py`: `python3 break_tests.py /path/to/this/tests /path/to/kit/wp`
- `browser_qa.js` (30 checks) clicks through the QA page in Chromium at desktop and phone widths: pasting and dropping
  screenshots, size limits, Save note only, filters, the Open buttons and section search.
  Needs Playwright and an admin cookie file (written by the kit's screenshot helper).
- `viewer_qa.js` (52 checks) opens documents in the pop-up viewer in Chromium at desktop and phone widths: expand,
  print and download buttons, the folded sign-off bar, the warning when closing without signing, typed and drawn
  signatures, Excel files offering a download, and signing a sign-off pack from inside the viewer.
  `node viewer_qa.js <kit folder> <board cookie file> <PDF document id> <Excel document id>`; both documents must have
  "Ask people to sign off" ticked.
- `v212_qa.js` (53 checks) covers 2.12 in Chromium at desktop and phone widths: Title filled in from file names (one and
  several files, typed titles kept), the Activity Log page (tabs, search, fits the phone), "Remember this browser" on the
  code step, saving, using, changing and deleting a saved signature in the document viewer, and My profile ›
  Sign-in & security. Run it after `e2e.py` (which creates the test person): `node v212_qa.js <kit folder> [screenshot folder]`.
- `v213_qa.js` (32 checks) covers 2.13 meeting invites in Chromium at desktop and phone widths: the invite email (fits a phone,
  Accept / Maybe / Decline visible, blue-to-green header), the signed-out confirm page and confirmation, the "Who is invited"
  part of the meeting form (group ticks its role, hand-ticked roles kept, people search) and the admin Invites & replies list.
  Run it after `e2e.py`: `node v213_qa.js <kit folder> [screenshot folder]`.
- `v215_qa.js` (76 checks) covers 2.15 in Chromium at desktop and phone widths: the Meetings page is a list with
  "+ Add meeting", the meeting form opens and closes as a pop-up (Cancel, ×, Esc; Edit opens it filled in and Esc
  drops `edit=` from the address), an agenda uploaded from the pop-up lands in the Agenda section for the group and dated
  the meeting day, a form error reopens the pop-up, the Meeting Records page and a record where Record attendance,
  + Add motion, + Add action item and Update each open and save from a pop-up, old `?manage=meetings&record=` links,
  and the WordPress admin menu order. Run it after `e2e.py`: `node v215_qa.js <kit folder> [screenshot folder]`.
