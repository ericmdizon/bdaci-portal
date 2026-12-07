"""2.16 agenda builder and minutes: building the agenda (standard, from last meeting, pasted text,
add / edit / move / remove), minutes per item, motions under an item, the agenda and minutes PDFs
filed with the meeting (draft, then re-made as final when a motion approves them), Preview and the
Word download, and permissions. Sample text only. Run after e2e.py:
    S=/path/to/kit python3 v216_agenda.py
Needs pdftotext (poppler-utils).
"""
import requests, re, json, os, subprocess, html, io, zipfile, tempfile
B = 'http://localhost:8089'; S = os.environ['S']; WP = S + '/wp'; L = B + '/portal-login/'
P = B + '/board-portal'
ok = 0; bad = 0
def check(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1; print('PASS', name)
    else: bad += 1; print('FAIL', name, extra)
def php(code):
    return subprocess.run(['php', S + '/wpcli.php', WP, code], capture_output=True, text=True, cwd=WP).stdout.strip().splitlines()[-1:] or ['']
def phpv(code): return php(code)[0]
def nonce(h, step):
    for f in re.findall(r'<form.*?</form>', h, re.S):
        if f'value="{step}"' in f:
            m = re.search(r'name="_bdaci_nonce" value="([^"]+)"', f)
            if m: return m.group(1)
def last_code(to):
    for l in reversed([json.loads(x) for x in open(WP + '/wp-content/mail.log')]):
        if l['to'] == to and 'verification code' in l['subject']:
            return re.search(r'code is: (\d{6})', l['message']).group(1)
def member(email, pw):
    s = requests.Session(); r = s.get(L)
    r = s.post(L, data={'log': email, 'pwd': pw, 'bdaci_step': 'password', '_bdaci_nonce': nonce(r.text, 'password')})
    if 'bdaci_step' in r.text and 'code' in r.text:
        s.post(L, data={'code': last_code(email), 'bdaci_step': 'code', '_bdaci_nonce': nonce(r.text, 'code')})
    return s
def admin():
    s = requests.Session(); s.get(B + '/wp-login.php')
    s.post(B + '/wp-login.php', data={'log': 'admin', 'pwd': 'AdminPass!2345', 'testcookie': '1'})
    return s
def forms(h): return re.findall(r'<form.*?</form>', h, re.S)
def hidden(f):
    out = {}
    for tag in re.findall(r'<input[^>]*type="hidden"[^>]*>', f):
        n = re.search(r'name="([^"]+)"', tag); v = re.search(r'value="([^"]*)"', tag)
        if n: out[html.unescape(n.group(1))] = html.unescape(v.group(1)) if v else ''
    return out
def post(ses, page, op, data, needle=''):
    for f in forms(page):
        if f'name="op" value="{op}"' in f and needle in f:
            d = hidden(f); d.update(data)
            return ses.post(B + '/wp-admin/admin-post.php', data=d)
    raise SystemExit('form not found: ' + op + ' ' + needle)
def agenda(mid): return json.loads(phpv(f'echo wp_json_encode(BDACI_PA_Agenda::get(BDACI_PA_Meetings::get({mid})));'))
def pdftext(b):
    with tempfile.NamedTemporaryFile(suffix='.pdf', delete=False) as t: t.write(b)
    out = subprocess.run(['pdftotext', '-layout', t.name, '-'], capture_output=True, text=True).stdout
    os.unlink(t.name); return out
def doc_file(doc): return phpv(f'echo get_attached_file({doc});')

setup = r'''
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title LIKE 'V216 %' OR title LIKE 'T216 %'" ) as $id ) {
	$m = BDACI_PA_Meetings::get( $id );
	foreach ( array( $m->agenda_id, $m->minutes_id ) as $d ) { if ( $d && get_post_meta( $d, '_bdaci_generated', true ) ) { wp_delete_attachment( $d, true ); } }
	BDACI_PA_Meetings::delete( $id );
}
$d = function ( $n ) { return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' ' . $n . ' days' ) ); };
$a = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V216 September Board', 'date' => $d( -70 ), 'start' => '18:00', 'end' => '20:00', 'location' => 'Zoom', 'invite_roles' => array( 'board' ) ) );
$b = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V216 October Board', 'date' => $d( -40 ), 'start' => '18:00', 'end' => '20:00', 'location' => 'Zoom', 'invite_roles' => array( 'board' ) ) );
$c = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V216 November Board', 'date' => $d( 12 ), 'start' => '18:00', 'end' => '20:00', 'location' => 'Zoom', 'invite_roles' => array( 'board' ) ) );
$e = BDACI_PA_Meetings::save( array( 'grp' => 'edu', 'title' => 'V216 Education', 'date' => $d( -20 ), 'start' => '17:00', 'invite_roles' => array( 'committee' ) ) );
echo json_encode( array( 'a' => $a, 'b' => $b, 'c' => $c, 'e' => $e ) );
'''
ids = json.loads(phpv(setup)); MA, MB, MC, ME = ids['a'], ids['b'], ids['c'], ids['e']
check('setup', MA and MB and MC and ME, ids)
check('database version 9 with agenda columns', phpv('echo get_option("bdaci_pa_db_version");') == '9' and phpv(f'echo property_exists(BDACI_PA_Meetings::get({MA}), "agenda") ? "y" : "n";') == 'y')

ad = admin()
R = lambda mid: P + f'/?manage=records&record={mid}'
r = ad.get(R(MA))
check('record has Agenda & minutes panel', 'id="rec-agenda"' in r.text and 'Agenda &amp; minutes' in r.text)
check('empty agenda offers standard and paste (no previous meeting)', 'Use the standard agenda' in r.text and 'Paste an agenda' in r.text and 'value="last"' not in r.text)
check('PDF buttons disabled with no items', re.search(r'value="save">\s*<button class="btn btn-sm btn-primary" disabled', r.text) is not None)

# Paste
paste = "Sample Board Meeting DRAFT AGENDA\n1. Welcome\tChair\n2. Declarations of Conflict\tAll\n3. Approval of Agenda (including consent)\tAll\n4. Approval of Previous Minutes\tAll\n5. Business Arising from previous minutes\n6. Correspondence\tNone noted\n7. Consent agenda\n   1. Finance\tNo meeting this month\n   2. Executive Director\tWritten report provided\n8. New Business\n   1) Community forum update\tMember B and Guest\n   - Debrief of the event\n   - Next steps\n9. In camera and adjournment\tChair\n"
r = post(ad, r.text, 'ag_paste', {'text': paste})
check('paste makes items', '12 agenda items made' in r.text, re.findall(r'agenda items? made[^<]*', r.text))
a = agenda(MA); it = a['items']
check('paste: numbers and sub-items', [x['sub'] for x in it] == [0,0,0,0,0,0,0,1,1,0,1,0], [x['t'] for x in it])
check('paste: presenter after a tab', it[0]['who'] == 'Chair' and it[1]['who'] == 'All')
check('paste: "None noted" goes to notes, not presenter', it[5]['who'] == '' and it[5]['note'] == 'None noted')
check('paste: names kept as presenter', any(x['who'] == 'Member B and Guest' for x in it))
check('paste: bullets into notes', any('- Debrief of the event' in x['note'] for x in it))
check('paste: portal fills in conflicts, consent, business arising', it[1]['auto'] == 'conflicts' and it[2]['auto'] == 'consent' and it[4]['auto'] == 'arising')
check('paste: approvals are decisions', it[2]['type'] == 'decision' and it[3]['type'] == 'decision')
check('heading lines before item 1 skipped', not any('DRAFT AGENDA' in x['t'] for x in it))
r = ad.get(R(MA))
check('numbers shown 7.1 / 7.2', '>7.1<' in r.text and '>7.2<' in r.text)
r = post(ad, r.text, 'ag_paste', {'text': 'no numbers here'})
check('paste without numbered lines refused', 'No numbered items were found' in r.text)

# Add, edit (workplan), XSS
r = post(ad, r.text, 'ag_save', {'t': 'Review workplan <script>x</script>', 'who': 'Chair', 'type': 'discussion', 'note': '- first\n- second', 'sub': '1', 'auto': '',
    'wp[0][0]': 'Outstanding', 'wp[0][1]': 'Package the pilot materials', 'wp[0][2]': 'Staff lead', 'wp[0][3]': 'Sept/Oct', 'wp[0][4]': 'Outstanding',
    'wp[1][0]': '', 'wp[1][1]': '', 'wp[1][2]': '', 'wp[1][3]': '', 'wp[1][4]': ''}, 'ag-new-t')
check('item added', 'Agenda item added' in r.text)
a = agenda(MA); new = a['items'][-1]
check('new item stored with workplan (empty rows dropped)', new['wp'] == [['Outstanding', 'Package the pilot materials', 'Staff lead', 'Sept/Oct', 'Outstanding']] and new['sub'] == 1 and new['type'] == 'discussion', new)
check('script stripped from title', '<script>' not in new['t'])
check('script not rendered on page', '<script>x</script>' not in r.text)
r = post(ad, r.text, 'ag_save', {'t': '', 'key': new['k']}, f'value="{new["k"]}"')
check('empty title refused', 'Write the agenda item' in r.text)
k0 = a['items'][0]['k']
r = post(ad, r.text, 'ag_save', {'key': k0, 't': 'Welcome and call to order', 'who': 'Chair', 'type': 'info', 'note': '', 'auto': ''}, f'ag-e-{k0}-t')
check('item edited', agenda(MA)['items'][0]['t'] == 'Welcome and call to order' and agenda(MA)['items'][0]['type'] == 'info')

# Move: main item 8 (with sub-item) down past 9 and back; sub-item swap
a = agenda(MA); keys = [x['k'] for x in a['items']]
k8 = a['items'][9]['k']; k81 = a['items'][10]['k']
r = post(ad, ad.get(R(MA)).text, 'ag_move', {'dir': 'down'}, f'name="key" value="{k8}"')
a2 = agenda(MA); ks = [x['k'] for x in a2['items']]
check('main item moves with its sub-item (past the next item and its sub-item)', ks.index(k8) == 11 and ks.index(k81) == 12, ks.index(k8))
r = post(ad, r.text, 'ag_move', {'dir': 'up'}, f'name="key" value="{k8}"')
check('and back up', [x['k'] for x in agenda(MA)['items']] == keys)
k71, k72 = a['items'][7]['k'], a['items'][8]['k']
r = post(ad, r.text, 'ag_move', {'dir': 'down'}, f'name="key" value="{k71}"')
ks = [x['k'] for x in agenda(MA)['items']]
check('sub-item moves among its siblings', ks.index(k72) == 7 and ks.index(k71) == 8)
r = post(ad, r.text, 'ag_move', {'dir': 'down'}, f'name="key" value="{k71}"')
check('sub-item does not leave its parent', [x['k'] for x in agenda(MA)['items']].index(k71) == 8)

# Minutes and motions under items
a = agenda(MA); kc = a['items'][2]['k']; kn = [x for x in a['items'] if x['t'] == 'Community forum update'][0]['k']
r = post(ad, r.text, 'ag_min', {'key': kn, 'min': '**Community forum**\nThe Board held a debrief.\n- Staff to draft an outline\n- Co-hosts to review'})
check('minutes saved', 'Minutes saved' in r.text)
check('minutes stored', 'debrief' in [x for x in agenda(MA)['items'] if x['k'] == kn][0]['min'])
r = post(ad, ad.get(R(MA)).text, 'motion_add', {'body': 'Motion to approve the draft agenda', 'who': 'Member C', 'who2': 'Member D', 'status': 'carried', 'ref_id': '0'}, f'name="agenda_key" value="{kc}"')
check('motion added under the item', 'Motion added' in r.text and phpv(f'global $wpdb; echo $wpdb->get_var("SELECT agenda_key FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MA} AND kind=\'motion\'");') == kc)
r = post(ad, r.text, 'motion_add', {'body': 'Motion with a forged item', 'status': 'carried', 'agenda_key': 'zzzzzzzz'}, 'id="rec-agk"')
check('unknown agenda item ignored on a motion', phpv(f'global $wpdb; echo $wpdb->get_var("SELECT agenda_key FROM {{$wpdb->prefix}}bdaci_pa_items WHERE body=\'Motion with a forged item\'");') == '')
check('+ Add motion pop-up has the Agenda item choice', 'name="agenda_key"' in r.text and 'Not under an agenda item' in r.text)
r = post(ad, r.text, 'ag_next', {'next': 'Next Board meeting – sample date 6:00 pm'})
check('next meetings saved', agenda(MA)['next'].startswith('Next Board meeting'))

# Preview
r = post(ad, r.text, 'ag_pdf', {'kind': 'agenda', 'mode': 'preview'}, 'value="preview"')
check('preview is a PDF', r.headers.get('Content-Type') == 'application/pdf' and r.content[:5] == b'%PDF-')
t = pdftext(r.content)
check('agenda PDF heading', 'Board Meeting AGENDA' in t and 'Zoom' in t, t[:300])
check('agenda PDF has items, presenters, sub-numbers', 'Welcome and call to order' in t and 'Chair' in t and '7.1' in t and 'Community forum update' in t)
check('agenda PDF has motion lines for decisions', 'Motion to approve moved by:' in t and 'Carried: Yes or no?' in t)
check('agenda PDF has workplan table', 'Package the pilot' in t and 'Responsibility' in t)
check('agenda PDF does not include minutes', 'held a debrief' not in t)
check('nothing filed by preview', phpv(f'echo BDACI_PA_Meetings::get({MA})->agenda_id;') == '0')

# Create the agenda PDF
r = post(ad, ad.get(R(MA)).text, 'ag_pdf', {'kind': 'agenda', 'mode': 'save'}, 'value="save"')
check('agenda PDF saved message', 'Agenda PDF saved and filed' in r.text)
AG = int(phpv(f'echo BDACI_PA_Meetings::get({MA})->agenda_id;'))
check('agenda filed with meeting', AG > 0)
check('agenda in Agenda section, board level, dated meeting day', phpv(f'echo implode(",", BDACI_PA_Sections::doc_sections({AG})) . "|" . get_post_meta({AG}, "_bdaci_access", true) . "|" . get_post_meta({AG}, "_bdaci_doc_date", true);').startswith('agenda|board|'), phpv(f'echo implode(",", BDACI_PA_Sections::doc_sections({AG})) . "|" . get_post_meta({AG}, "_bdaci_access", true);'))
check('agenda is a private document', phpv(f'echo get_post_meta({AG}, "_bdaci_pa_private", true);') == '1')
check('record shows made in the portal + Update button', 'made in the portal' in r.text and 'Update the agenda PDF' in r.text)
size1 = os.path.getsize(doc_file(AG))
r = post(ad, ad.get(R(MA)).text, 'ag_save', {'t': 'Late added item', 'who': 'Chair', 'type': 'info'}, 'ag-new-t')
r = post(ad, r.text, 'ag_pdf', {'kind': 'agenda', 'mode': 'save'}, 'value="save"')
check('update keeps the same document', int(phpv(f'echo BDACI_PA_Meetings::get({MA})->agenda_id;')) == AG)
check('updated file has the new item', 'Late added item' in pdftext(open(doc_file(AG), 'rb').read()))

# Draft minutes
r = post(ad, r.text, 'ag_pdf', {'kind': 'minutes', 'mode': 'save'}, 'value="save"')
check('draft minutes saved message', 'Draft minutes PDF saved' in r.text)
MN = int(phpv(f'echo BDACI_PA_Meetings::get({MA})->minutes_id;'))
check('minutes filed and marked draft', MN > 0 and phpv(f'echo BDACI_PA_Records::is_draft({MN}) ? "d" : "a";') == 'd')
check('minutes in Minutes section', phpv(f'echo implode(",", BDACI_PA_Sections::doc_sections({MN}));') == 'minutes')
check('minutes title says Draft', 'Draft Minutes' in phpv(f'echo get_the_title({MN});'))
t = pdftext(open(doc_file(MN), 'rb').read())
check('minutes PDF heading DRAFT MINUTES', 'Board Meeting DRAFT MINUTES' in t)
check('minutes PDF: written minutes with bold heading and bullets', 'Community forum' in t and 'held a debrief' in t and 'Staff to draft an outline' in t)
check('minutes PDF: motion under its item', 'Motion to approve the draft agenda' in t and 'Moved by: Member C' in t and 'Second by: Member D' in t)
check('minutes PDF: no pulls -> none pulled sentence', 'No items from the consent agenda were pulled' in t)
check('minutes PDF: no conflicts -> None noted', 'None noted' in t)
check('minutes PDF: motions not under an item listed', 'Other motions' in t and 'Motion with a forged item' in t)
check('minutes PDF: next meetings', 'Next meetings:' in t and 'Next Board meeting' in t)
check('minutes PDF: draft footer', 'Draft: not yet approved' in t)

# Word
r = post(ad, ad.get(R(MA)).text, 'ag_pdf', {'kind': 'minutes', 'mode': 'word'}, 'value="word"')
check('Word download is a .docx', 'wordprocessingml' in r.headers.get('Content-Type', '') and '.docx' in r.headers.get('Content-Disposition', ''))
z = zipfile.ZipFile(io.BytesIO(r.content)); x = z.read('word/document.xml').decode()
check('Word file has the parts Word needs', {'[Content_Types].xml', 'word/document.xml', 'word/styles.xml', '_rels/.rels', 'word/media/logo.png'} <= set(z.namelist()))
check('Word minutes have heading, items, motion and minutes', 'Board Meeting DRAFT MINUTES' in x and 'Welcome and call to order' in x and 'Motion to approve the draft agenda' in x and 'held a debrief' in x)
r = post(ad, ad.get(R(MA)).text, 'ag_pdf', {'kind': 'agenda', 'mode': 'word'}, 'value="word"')
x = zipfile.ZipFile(io.BytesIO(r.content)).read('word/document.xml').decode()
check('Word agenda has workplan and motion lines', 'Package the pilot materials' in x and 'Motion to approve moved by:' in x and 'PRESENTED BY' in x)
check('Word download logged', phpv('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bdaci_pa_log WHERE event=\'word_downloaded\'");') not in ('', '0'))

# Members see it; approval at the next meeting re-makes the PDF
bm = member('board@example.org', 'BoardPass!2345xyz')
r = bm.get(B + f'/?bdaci_doc={AG}')
check('board member can open the agenda PDF', r.status_code == 200 and r.content[:5] == b'%PDF-', r.status_code)
r = bm.get(B + f'/?bdaci_doc={MN}')
check('board member can open draft minutes', r.status_code == 200)
r = post(ad, ad.get(R(MB)).text, 'ag_start', {}, 'value="last"')
check('start from last meeting', 'Agenda started from the meeting of' in r.text)
b_items = agenda(MB)['items']
check('copied items without minutes, workplan kept', len(b_items) == len(agenda(MA)['items']) and all(i['min'] == '' for i in b_items) and any(i['wp'] for i in b_items), (len(b_items), len(agenda(MA)['items']), [i['min'] for i in b_items]))
check('copied items get new keys', not set(i['k'] for i in b_items) & set(i['k'] for i in agenda(MA)['items']))
kb = b_items[3]['k']
r = post(ad, ad.get(R(MB)).text, 'motion_add', {'body': 'Motion to approve the previous minutes', 'who': 'Member C', 'who2': 'Member F', 'status': 'carried', 'ref_id': str(MA)}, f'name="agenda_key" value="{kb}"')
check('approving motion approves the made minutes', phpv(f'echo BDACI_PA_Records::is_draft({MN}) ? "d" : "a";') == 'a')
t = pdftext(open(doc_file(MN), 'rb').read())
check('approved minutes re-made as MINUTES', 'Board Meeting MINUTES' in t and 'DRAFT' not in t and 'Draft: not yet approved' not in t)
check('approved minutes title loses Draft', 'Draft' not in phpv(f'echo get_the_title({MN});'))
r = post(ad, r.text, 'item_del', {}, f'name="item" value="{phpv("global $wpdb; echo $wpdb->get_var(\"SELECT MAX(id) FROM {$wpdb->prefix}bdaci_pa_items WHERE kind=\'motion\'\");")}"')
check('removing the motion makes them draft again', phpv(f'echo BDACI_PA_Records::is_draft({MN}) ? "d" : "a";') == 'd' and 'DRAFT MINUTES' in pdftext(open(doc_file(MN), 'rb').read()))

# Uploaded minutes are not overwritten
mk = r'''require_once ABSPATH . 'wp-admin/includes/file.php'; $tmp = wp_tempnam( 'v216' ); copy( dirname( ABSPATH ) . '/test.pdf', $tmp );
$doc = BDACI_PA_Documents::sideload( $tmp, 'v216-uploaded.pdf', 'V216 Uploaded minutes', 'board' ); global $wpdb; $wpdb->update( BDACI_PA_Meetings::table(), array( 'minutes_id' => $doc ), array( 'id' => %d ) ); echo $doc;''' % MB
UP = int(phpv(mk)); upsize = os.path.getsize(doc_file(UP))
r = ad.get(R(MB))
check('uploaded file: confirm before linking a new PDF', 'already has an uploaded file' in r.text and 'uploaded file' in r.text)
r = post(ad, r.text, 'ag_pdf', {'kind': 'minutes', 'mode': 'save'}, 'value="save"')
MN2 = int(phpv(f'echo BDACI_PA_Meetings::get({MB})->minutes_id;'))
check('new PDF linked, uploaded file kept as is', MN2 != UP and os.path.getsize(doc_file(UP)) == upsize and phpv(f'echo get_post_status({UP});') in ('inherit', 'publish'), (MN2, UP, os.path.getsize(doc_file(UP)), upsize, phpv(f'echo get_post_status({UP});')))

# Standard agenda and group levels
r = post(ad, ad.get(R(ME)).text, 'ag_start', {'from': 'standard'}, 'value="standard"')
e_items = agenda(ME)['items']
check('standard agenda for a committee (no consent reports)', len(e_items) >= 7 and not any(i['sub'] for i in e_items))
r = post(ad, r.text, 'ag_pdf', {'kind': 'agenda', 'mode': 'save'}, 'value="save"')
EA = int(phpv(f'echo BDACI_PA_Meetings::get({ME})->agenda_id;'))
check('committee agenda gets the committee level', phpv(f'echo get_post_meta({EA}, "_bdaci_access", true);') == 'committee')
check('committee heading', 'Education Committee Meeting AGENDA' in pdftext(open(doc_file(EA), 'rb').read()))
r = post(ad, r.text, 'ag_start', {'from': 'standard'}, 'value="standard"') if 'value="standard"' in r.text else r
check('cannot start twice', len(agenda(ME)['items']) == len(e_items))

# Remove
a = agenda(MA); n = len(a['items']); k8 = [x for x in a['items'] if x['t'] == 'New Business'][0]['k']
r = post(ad, ad.get(R(MA)).text, 'ag_del', {}, f'name="key" value="{k8}"')
check('removing a main item removes its sub-items', len(agenda(MA)['items']) == n - 2 and 'Removed from the agenda' in r.text, len(agenda(MA)['items']))

# Permissions
r = bm.post(B + '/wp-admin/admin-post.php', data={'action': 'bdaci_pa_record', 'op': 'ag_pdf', 'id': MA, 'kind': 'agenda', 'mode': 'preview'})
check('member cannot preview or change agendas', r.status_code == 403 or 'permission' in r.text.lower(), r.status_code)
r = ad.post(B + '/wp-admin/admin-post.php', data={'action': 'bdaci_pa_record', 'op': 'ag_pdf', 'id': MA, 'kind': 'agenda', 'mode': 'preview'})
check('no nonce refused', r.status_code in (403, 200) and r.content[:5] != b'%PDF-')
r = ad.get(B + f'/wp-admin/admin.php?page=bdaci-portal-records&record={MA}')
check('wp-admin Meeting Records shows the panel too', 'id="rec-agenda"' in r.text)

print(f'\n{ok} passed, {bad} failed')
