"""2.14 meeting records: draft/approved minutes, attendance, motions, action items carried forward,
consent agenda pulls and conflict declarations. Run after e2e.py (needs the portal pages):
    S=/path/to/kit python3 v214_records.py
"""
import requests, re, json, os, subprocess, html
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
def forms(h):
    return re.findall(r'<form.*?</form>', h, re.S)
def hidden(f):
    out = {}
    for tag in re.findall(r'<input[^>]*type="hidden"[^>]*>', f):
        n = re.search(r'name="([^"]+)"', tag); v = re.search(r'value="([^"]*)"', tag)
        if n: out[html.unescape(n.group(1))] = html.unescape(v.group(1)) if v else ''
    return out
def rec_post(ses, page, op, data, needle=''):
    for f in forms(page):
        if f'name="op" value="{op}"' in f and needle in f:
            d = hidden(f); d.update(data)
            return ses.post(B + '/wp-admin/admin-post.php', data=d)
    raise SystemExit('form not found: ' + op + ' ' + needle)
def mails(): return [json.loads(l) for l in open(WP + '/wp-content/mail.log')]
def text(h): return html.unescape(re.sub(r'<[^>]+>', ' ', h))

# --- Set up: one minutes document, two past Board meetings, one upcoming
setup = r'''
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title LIKE 'V214 %'" ) as $id ) { BDACI_PA_Meetings::delete( $id ); }
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'title' => 'V214 Minutes September', 'numberposts' => -1, 'bdaci_pa_all' => true ) ) as $p ) { wp_delete_attachment( $p->ID, true ); }
require_once ABSPATH . 'wp-admin/includes/file.php'; $tmp = wp_tempnam( 'v214' ); copy( dirname( ABSPATH ) . '/test.pdf', $tmp );
$doc = BDACI_PA_Documents::sideload( $tmp, 'v214-minutes-september.pdf', 'V214 Minutes September', 'board' );
BDACI_PA_Sections::set_doc_sections( $doc, array( 'minutes' ) );
update_post_meta( $doc, '_bdaci_doc_date', '2026-09-28' );
$d = function ( $n ) { return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' ' . $n . ' days' ) ); };
$a = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V214 September Board', 'date' => $d( -60 ), 'start' => '18:00', 'end' => '20:00', 'minutes_id' => $doc, 'invite_roles' => array( 'board' ) ) );
$b = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V214 October Board', 'date' => $d( -30 ), 'start' => '18:00', 'end' => '20:00', 'invite_roles' => array( 'board' ) ) );
$c = BDACI_PA_Meetings::save( array( 'grp' => 'board', 'title' => 'V214 November Board', 'date' => $d( 10 ), 'start' => '18:00', 'end' => '20:00', 'invite_roles' => array( 'board' ) ) );
$u = get_user_by( 'email', 'board@example.org' );
$s = get_option( 'bdaci_pa_settings', array() ); $s['support_email'] = 'secretary@example.org'; update_option( 'bdaci_pa_settings', $s );
echo json_encode( array( 'doc' => $doc, 'a' => $a, 'b' => $b, 'c' => $c, 'board' => $u->ID, 'bname' => $u->display_name ) );
'''
ids = json.loads(phpv(setup))
DOC, MA, MB, MC = ids['doc'], ids['a'], ids['b'], ids['c']
check('setup', DOC and MA and MB and MC, ids)
check('minutes without status count as approved (as before 2.14)', phpv(f'echo BDACI_PA_Records::is_draft({DOC}) ? "d" : "a";') == 'a')

ad = admin()
# Meeting form: draft tick
r = ad.get(P + f'/?manage=meetings&edit={MA}')
check('meeting form has draft tick', 'name="minutes_draft"' in r.text and 'Draft (not approved yet)' in r.text)
f = [x for x in forms(r.text) if 'bdaci_pa_meeting_save' in x][0]
d = hidden(f); d.update({'grp': 'board', 'title': 'V214 September Board', 'date': phpv(f'echo substr(BDACI_PA_Meetings::get({MA})->starts_at,0,10);'), 'start': '18:00', 'end': '20:00', 'minutes_id': str(DOC), 'minutes_draft': '1', 'invite_roles[]': 'board'})
d.pop('send_invites', None)
r = ad.post(B + '/wp-admin/admin-post.php', data=d)
check('saving meeting with draft tick marks minutes draft', phpv(f'echo BDACI_PA_Records::is_draft({DOC}) ? "d" : "a";') == 'd')

# Board member sees draft labels, archive excludes draft
bm = member('board@example.org', 'BoardPass!2345xyz')
r = bm.get(P + '/governance/?folder=minutes')
check('governance shows draft awaiting approval', 'Draft minutes awaiting approval' in r.text and 'V214 Minutes September' in r.text)
check('draft listed once (not also in the approved archive)', r.text.count('<b>V214 Minutes September</b>') == 1, r.text.count('<b>V214 Minutes September</b>'))
check('draft pill shown', '>Draft</span>' in r.text)
ym = phpv(f'echo substr(BDACI_PA_Meetings::get({MA})->starts_at,0,7);')
r = bm.get(P + f'/calendar/?cal={ym}&ev={MA}')
check('meeting button says Minutes (draft)', 'Minutes (draft)' in r.text)
r = bm.get(P + '/meetings/')
check('meetings list links to meeting details', f'ev={MA}' in r.text)

# Admin record screen on October meeting
r = ad.get(P + f'/?manage=meetings&record={MB}')
check('record screen opens in the portal', 'Meeting record: V214 October Board' in r.text and 'rec-att' in r.text and 'rec-motions' in r.text)
check('approve-minutes picker lists September with draft', 'V214 September Board' in r.text and 'draft minutes' in r.text)
r = ad.get(P + '/?manage=meetings')
check('meetings admin list has Meeting record button', f'record={MB}' in r.text)
# Attendance
r = ad.get(P + f'/?manage=meetings&record={MB}')
r = rec_post(ad, r.text, 'attendance', {f'att[{ids["board"]}]': 'present', 'staff': 'Executive Director', 'guests': 'Guest <b>X</b> 6:45-8pm'})
check('attendance saved', 'Attendance saved' in r.text, r.url)
att = json.loads(phpv(f'echo BDACI_PA_Meetings::get({MB})->attendance;'))
check('attendance stored', ids['board'] in att['present'] and att['staff'] == 'Executive Director')
check('guest tags stripped', '<b>' not in att['guests'])
# Motion approving September minutes
r = rec_post(ad, r.text, 'motion_add', {'body': 'Motion to approve previous minutes of September', 'who': 'Lisa', 'who2': 'Joeal', 'status': 'carried', 'ref_id': str(MA)})
check('motion added + minutes approved message', 'Those minutes are now approved' in r.text)
check('carried motion approves the minutes', phpv(f'echo BDACI_PA_Records::is_draft({DOC}) ? "d" : "a";') == 'a')
check('approved-at recorded', phpv(f'echo get_post_meta({DOC}, "_bdaci_minutes_approved_in", true);') == str(MB))
r = rec_post(ad, r.text, 'motion_add', {'body': '<script>alert(1)</script>Motion to approve the agenda', 'who': 'Lisa', 'who2': 'David', 'status': 'carried', 'ref_id': '0'})
check('script in motion not rendered', '<script>alert(1)</script>Motion' not in r.text)
r = rec_post(ad, r.text, 'motion_add', {'body': '', 'status': 'carried'})
check('empty motion refused', 'Write the motion' in r.text)
r = rec_post(ad, r.text, 'motion_add', {'body': 'x', 'status': 'bogus'})
check('bad result refused', 'Write the motion' in r.text)
r = bm.get(P + '/governance/?folder=minutes')
check('approved minutes move to archive', 'Draft minutes awaiting approval' not in r.text and 'V214 Minutes September' in r.text and '>Approved</span>' in r.text)

# Action item on the September meeting, owned by the board member
r = ad.get(P + f'/?manage=meetings&record={MA}')
r = rec_post(ad, r.text, 'action_add', {'body': 'Follow up with the facilitator about timing', 'who': ids['bname'], 'due': 'Sept/Oct'})
check('action item added', 'Action item added' in r.text)
aid = phpv(f'global $wpdb; echo $wpdb->get_var("SELECT id FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MA} AND kind=\'action\'");')
check('owner matched to member', phpv(f'echo BDACI_PA_Records::get({aid})->who_id;') == str(ids['board']))
r = bm.get(P + '/')
check('owner sees action item on Home to-do', 'Action item' in r.text and 'Follow up with the facilitator' in r.text)
r = bm.get(P + '/meetings/')
check('Meetings page lists open action items', 'Open action items' in r.text and 'Follow up with the facilitator' in r.text)
# carried forward to October and November
r = ad.get(P + f'/?manage=meetings&record={MB}')
check('carried forward into October business arising', 'Follow up with the facilitator' in r.text.split('id="rec-arising"', 1)[1].split('</section>', 1)[0])
r = rec_post(ad, r.text, 'action_update', {'update': 'Date set for Sunday Nov 15th', 'status': 'done'}, needle=f'name="item" value="{aid}"')
check('action updated', 'Action item updated' in r.text)
check('update history stored', 'Nov 15th' in phpv(f'echo BDACI_PA_Records::get({aid})->updates;'))
r = ad.get(P + f'/?manage=meetings&record={MC}')
check('done item not carried into November', 'Follow up with the facilitator' not in r.text.split('id="rec-arising"', 1)[1].split('</section>', 1)[0])
r = ad.get(P + f'/?manage=meetings&record={MB}')
check('done item still shows at the meeting where it closed', 'Follow up with the facilitator' in r.text.split('id="rec-arising"', 1)[1].split('</section>', 1)[0])
r = bm.get(P + '/')
check('done item off Home to-do', 'Follow up with the facilitator' not in r.text)

# Member view of the October record
ym = phpv(f'echo substr(BDACI_PA_Meetings::get({MB})->starts_at,0,7);')
r = bm.get(P + f'/calendar/?cal={ym}&ev={MB}')
t = text(r.text)
check('member sees attendance', 'Attendance' in t and 'Present' in t and ids['bname'] in t and 'Executive Director' in t)
check('member sees motions', 'Motions & decisions' in t and 'Moved by Lisa' in t and 'Seconded by Joeal' in t and 'Approves the minutes of' in t)
check('member sees business arising with update', 'Business arising' in t and 'Date set for Sunday Nov 15th' in t)
check('no before-meeting box on past meeting', 'Before the meeting' not in t)
check('member has no edit link', 'Edit meeting record' not in t)

# Committee-only member cannot see the board meeting or its record
cm = member('comm@example.org', 'CommPass!2345xyz')
r = cm.get(P + f'/calendar/?cal={ym}&ev={MB}')
check('committee member cannot see board record', 'Motions & decisions' not in r.text and 'Executive Director' not in r.text)

# Before the meeting: consent pull + conflict on the upcoming meeting
ym = phpv(f'echo substr(BDACI_PA_Meetings::get({MC})->starts_at,0,7);')
r = bm.get(P + f'/calendar/?cal={ym}&ev={MC}')
check('before-meeting box on upcoming meeting', 'Before the meeting: pull a consent item or declare a conflict' in r.text)
n0 = len(mails())
d = {'action': 'bdaci_pa_portal', 'do': 'meeting_note', '_bdaci_nonce': nonce(r.text, 'meeting_note'), 'meeting': str(MC), 'kind': 'pull', 'body': '9.4 Executive Director report'}
r = bm.post(B + '/wp-admin/admin-post.php', data=d, headers={'Referer': P + f'/calendar/?cal={ym}&ev={MC}'})
check('pull sent', 'pulled from the consent agenda' in r.text)
m = mails()[n0:]
check('secretary emailed about pull', any(x['to'] == 'secretary@example.org' and 'pull a consent agenda item' in x['subject'] for x in m), [x['subject'] for x in m])
check('member sees what they sent + take back', '9.4 Executive Director report' in r.text and 'Take back' in r.text)
d.update({'kind': 'conflict', 'body': 'Item 10.1, I work with a co-host'})
r = bm.post(B + '/wp-admin/admin-post.php', data=d, headers={'Referer': P + f'/calendar/?cal={ym}&ev={MC}'})
check('conflict sent', 'declaration is recorded' in r.text)
d.update({'kind': 'pull', 'body': '   '})
r = bm.post(B + '/wp-admin/admin-post.php', data=d, headers={'Referer': P + f'/calendar/?cal={ym}&ev={MC}'})
check('empty pull refused', 'Write which consent agenda item' in r.text)
d.update({'meeting': str(MB), 'body': 'late'})
r = bm.post(B + '/wp-admin/admin-post.php', data=d, headers={'Referer': P + '/meetings/'})
check('pull on past meeting refused', 'meeting is over' in r.text)
d.update({'meeting': str(MC), 'kind': 'motion', 'body': 'sneaky'})
bm.post(B + '/wp-admin/admin-post.php', data=d, headers={'Referer': P + '/meetings/'})
check('member cannot add a motion via portal form', phpv(f'global $wpdb; echo $wpdb->get_var("SELECT count(*) FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MC} AND kind=\'motion\'");') == '0')
r = ad.get(P + f'/?manage=meetings&record={MC}')
check('admin sees pulls and conflicts', '9.4 Executive Director report' in r.text and 'I work with a co-host' in r.text)
cm_r = cm.get(P + f'/calendar/?cal={ym}&ev={MC}')
check('committee member cannot send for board meeting', 'Before the meeting' not in cm_r.text)
# take back
r = bm.get(P + f'/calendar/?cal={ym}&ev={MC}')
pid = phpv(f'global $wpdb; echo $wpdb->get_var("SELECT id FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MC} AND kind=\'pull\'");')
r = bm.post(B + '/wp-admin/admin-post.php', data={'action': 'bdaci_pa_portal', 'do': 'meeting_note_del', '_bdaci_nonce': nonce(r.text, 'meeting_note_del'), 'meeting': str(MC), 'item': pid}, headers={'Referer': P + f'/calendar/?cal={ym}&ev={MC}'})
check('member can take a pull back', 'Taken back' in r.text and phpv(f'echo BDACI_PA_Records::get({pid}) ? "y" : "n";') == 'n')

# Permissions on the admin handler
r = bm.get(P + f'/?manage=meetings&record={MB}')
check('member cannot open record screen', 'Meeting record:' not in r.text)
r = ad.get(P + f'/?manage=meetings&record={MB}')
f = [x for x in forms(r.text) if 'name="op" value="motion_add"' in x][0]
d = hidden(f); d.update({'body': 'forged', 'status': 'carried'})
r = bm.post(B + '/wp-admin/admin-post.php', data=d)
check('member cannot post to record handler', r.status_code == 403)
d['_wpnonce'] = 'bad'
r = ad.post(B + '/wp-admin/admin-post.php', data=d)
check('bad nonce refused', r.status_code in (403, 200) and 'Motion added' not in r.text)
# Item from another meeting can't be deleted through this meeting
other = phpv(f'global $wpdb; echo $wpdb->get_var("SELECT id FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MB} AND kind=\'motion\' ORDER BY id LIMIT 1");')
r = ad.get(P + f'/?manage=meetings&record={MC}')
f = [x for x in forms(r.text) if 'name="op" value="item_del"' in x][0]
d = hidden(f); d['item'] = other
r = ad.post(B + '/wp-admin/admin-post.php', data=d)
check('cannot delete another meeting\'s item', 'not part of this meeting' in r.text and phpv(f'echo BDACI_PA_Records::get({other}) ? "y" : "n";') == 'y')
# Removing the approving motion puts minutes back to draft
r = ad.get(P + f'/?manage=meetings&record={MB}')
r = rec_post(ad, r.text, 'item_del', {}, needle=f'name="item" value="{other}"')
check('removing the approving motion reverts minutes to draft', phpv(f'echo BDACI_PA_Records::is_draft({DOC}) ? "d" : "a";') == 'd')
r = rec_post(ad, ad.get(P + f'/?manage=meetings&record={MA}').text, 'minutes', {})
check('Mark as approved button', phpv(f'echo BDACI_PA_Records::is_draft({DOC}) ? "d" : "a";') == 'a')

# Upload form + edit form tick
r = ad.get(P + '/?manage=docs')
check('upload form has draft minutes tick', 'These are draft minutes (not approved yet)' in r.text)
f = [x for x in forms(r.text) if 'bdaci_pa_doc_upload' in x][0]
d = hidden(f); d.update({'sections[]': 'minutes', 'who[]': 'board', 'minutes_draft': '1', 'title': 'V214 Upload Draft', 'doc_date': '2026-10-26', 'sections_sent': '1'})
r = ad.post(B + '/wp-admin/admin-post.php', data=d, files={'bdaci_file[]': ('v214-up.pdf', open(S + '/test.pdf', 'rb'), 'application/pdf')})
up = phpv('$p = get_posts( array( "post_type" => "attachment", "post_status" => "any", "title" => "V214 Upload Draft", "numberposts" => 1, "bdaci_pa_all" => true ) ); echo $p ? $p[0]->ID : 0;')
check('uploaded as draft minutes', up != '0' and phpv(f'echo BDACI_PA_Records::is_draft({up}) ? "d" : "a";') == 'd')
r = ad.get(P + '/?manage=docs')
f = [x for x in forms(r.text) if f'bdaci_pa_doc_edit_{up}' in x or (f'name="id" value="{up}"' in x and 'doc_edit' in x)][0]
d = hidden(f); d.update({'title': 'V214 Upload Draft', 'doc_date': '2026-10-26', 'sections[]': 'minutes', 'who[]': 'board'})
d.pop('minutes_draft', None)
r = ad.post(B + '/wp-admin/admin-post.php', data=d)
check('edit form untick approves', phpv(f'echo BDACI_PA_Records::is_draft({up}) ? "d" : "a";') == 'a' and 'Marked as approved minutes' in r.text)
php(f'wp_delete_attachment({up}, true);')

# Activity log + deleting a meeting removes its record
check('activity log has record events', int(phpv('global $wpdb; echo $wpdb->get_var("SELECT count(*) FROM {$wpdb->prefix}bdaci_pa_log WHERE event IN (\'record_motion\',\'record_attendance\',\'consent_pull\',\'minutes_approved\')");')) >= 4)
php(f'BDACI_PA_Meetings::delete({MA});')
check('deleting a meeting deletes its record', phpv(f'global $wpdb; echo $wpdb->get_var("SELECT count(*) FROM {{$wpdb->prefix}}bdaci_pa_items WHERE meeting_id={MA}");') == '0')
for x in (MB, MC): php(f'BDACI_PA_Meetings::delete({x});')
php(f'wp_delete_attachment({DOC}, true); $s = get_option( "bdaci_pa_settings", array() ); $s["support_email"] = ""; update_option( "bdaci_pa_settings", $s );')

print(f'\n{ok} passed, {bad} failed')
