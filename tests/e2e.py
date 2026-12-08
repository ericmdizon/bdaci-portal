import requests, re, json, sys, os, subprocess, urllib.parse as up
B='http://localhost:8089'; S=os.environ['S']; WP=S+'/wp'
ok=0; bad=0
def check(name, cond, extra=''):
    global ok,bad
    if cond: ok+=1; print('PASS', name)
    else: bad+=1; print('FAIL', name, extra)
def php(code):
    return subprocess.run(['php',S+'/wpcli.php',WP,code],capture_output=True,text=True,cwd=WP).stdout
def last_code(to):
    lines=[json.loads(l) for l in open(WP+'/wp-content/mail.log')]
    for l in reversed(lines):
        if l['to']==to and 'verification code' in l['subject']:
            return re.search(r'code is: (\d{6})', l['message']).group(1)
def fnonce(html, action):
    for f in re.findall(r'<form.*?</form>', html, re.S):
        if f'name="action" value="{action}"' in f:
            return re.search(r'name="_wpnonce" value="([^"]+)"', f).group(1)
DOCRE=r'bdaci_document id=(?:&quot;|")(\d+)'
def nonce(html, step):
    forms = re.findall(r'<form.*?</form>', html, re.S)
    for f in forms:
        if f'value="{step}"' in f:
            return re.search(r'name="_bdaci_nonce" value="([^"]+)"', f).group(1)
L=B+'/portal-login/'
def login_pw(s, email, pw, redirect=None):
    r=s.get(L, params={'redirect_to':redirect} if redirect else None)
    data={'log':email,'pwd':pw,'bdaci_step':'password','_bdaci_nonce':nonce(r.text,'password')}
    if redirect: data['redirect_to']=redirect
    return s.post(L, data=data, allow_redirects=False)

php('foreach(["new@example.org","y@example.org","stranger@gmail.com"] as $e){$r=BDACI_PA_Members::get_by_email($e); if($r) BDACI_PA_Members::delete($r->id);} $u=get_user_by("email","gina@gmail.com"); if($u){require_once ABSPATH."wp-admin/includes/user.php"; wp_delete_user($u->ID);} $r=BDACI_PA_Members::get_by_email("gina@gmail.com"); BDACI_PA_Members::update($r->id,["user_id"=>0]); global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \'%bdaci_pa_rl%\'");')
# --- anonymous
a=requests.Session()
for path in ['/board-portal/','/board-portal/education-committee/','/board-portal/education-committee/edu-minutes/','/board-portal/board-only/']:
    r=a.get(B+path, allow_redirects=False)
    check('anon redirected '+path, r.status_code==302 and '/portal-login/' in r.headers.get('Location',''), r.status_code)
    check('anon no-cache '+path, 'no-cache' in r.headers.get('Cache-Control','') or 'no-store' in r.headers.get('Cache-Control',''))
r=a.get(B+'/about-us/'); check('public page visible', 'PUBLIC-ABOUT' in r.text and 'HIDDEN-SNIPPET' not in r.text)
r=a.get(B+'/?s=SECRET'); check('search hides protected', 'SECRET' not in re.sub(r'<input[^>]*>','',r.text).replace('?s=SECRET','').replace('SECRET</','') or 'Board Only' not in r.text, )
check('search no titles', 'Board Only' not in r.text and 'Education Committee' not in r.text)
r=a.get(B+'/?rest_route=/wp/v2/pages'); titles=[p['title']['rendered'] for p in r.json()]
check('REST list hides protected', set(titles)=={'About Us','Sample Page'} or 'Board Portal' not in titles, titles)
r=a.get(B+'/?rest_route=/wp/v2/pages/7'); check('REST single 404', r.status_code==404, r.status_code)
r=a.get(B+'/?rest_route=/wp/v2/pages&search=SECRET'); check('REST search hides', r.json()==[], r.text[:100])
r=a.get(B+'/wp-sitemap-posts-page-1.xml'); check('sitemap hides', 'board-portal' not in r.text and r.status_code==200, r.status_code)
r=a.get(B+'/?feed=rss2&post_type=page'); check('feed hides', 'SECRET' not in r.text)
r=a.get(B+'/?rest_route=/oembed/1.0/embed&url='+up.quote(B+'/board-portal/board-only/')); check('oembed blocked', r.status_code==404, r.status_code)
r=a.get(L); check('login page renders', 'Sign in with Microsoft 365' in r.text and 'Sign in with Google' in r.text and 'Forgot your password' in r.text)
check('login page frame deny', r.headers.get('X-Frame-Options')=='DENY')

# --- wrong password, outsider
s=requests.Session()
r=login_pw(s,'board@example.org','nope'); check('bad password rejected', r.status_code==200 and 'incorrect' in r.text)
r=login_pw(s,'out@example.org','OutPass!2345xyz'); check('non-allowlisted user rejected', 'not authorized' in r.text)
# bad nonce
r=s.post(L,data={'log':'board@example.org','pwd':'BoardPass!2345xyz','bdaci_step':'password','_bdaci_nonce':'bad'}); check('bad nonce rejected','session expired' in r.text)

# --- board member full flow w/ MFA
s=requests.Session()
target=B+'/board-portal/board-only/'
r=login_pw(s,'board@example.org','BoardPass!2345xyz',redirect=target)
check('board pw -> code step', 'Verification code' in r.text and 'bdaci_pa_mfa' in s.cookies.get_dict())
check('not logged in before code', not any(k.startswith('wordpress_logged_in') for k in s.cookies.get_dict()))
code=last_code('board@example.org')
wrong='000000' if code!='000000' else '111111'
r=s.post(L,data={'code':wrong,'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')}); check('wrong code rejected','not correct' in r.text)
r=s.post(L,data={'code':code,'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')},allow_redirects=False)
check('right code -> redirect to target', r.status_code==302 and r.headers['Location']==target, (r.status_code, r.headers.get('Location')))
r=s.get(target); check('board sees board page','SECRET-BOARD' in r.text)
r=s.get(B+'/board-portal/'); check('board sees home','SECRET-PORTAL-HOME' in r.text and 'Sign out' in r.text)
r=s.get(B+'/board-portal/education-committee/',allow_redirects=False); check('board blocked from committee page', r.status_code==403, r.status_code)
r=s.get(B+'/board-portal/education-committee/edu-minutes/',allow_redirects=False); check('board blocked from committee child', r.status_code==403)
r=s.get(B+'/about-us/'); check('shortcode shows for member','HIDDEN-SNIPPET' in r.text)
r=s.get(B+'/wp-admin/',allow_redirects=False); check('board kept out of wp-admin', r.status_code==302 and 'board-portal' in r.headers['Location'], r.headers.get('Location'))
r=s.get(L,allow_redirects=False); check('login page redirects signed-in', r.status_code==302)
# open redirect attempt
s2=requests.Session()
r=login_pw(s2,'comm@example.org','CommPass!2345xyz',redirect='https://evil.example/')
code=last_code('comm@example.org')
r=s2.post(L,data={'code':code,'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')},allow_redirects=False)
check('open redirect blocked', r.status_code==302 and r.headers['Location'].startswith(B), r.headers.get('Location'))
r=s2.get(B+'/board-portal/education-committee/edu-minutes/'); check('committee sees committee child','SECRET-EDU-CHILD' in r.text)
r=s2.get(B+'/board-portal/board-only/',allow_redirects=False); check('committee blocked from board page', r.status_code==403)
r=s2.get(B+'/?rest_route=/wp/v2/pages/7'); check('committee REST board page 404', r.status_code==404)

# board_sees_committee toggle
php('$s=BDACI_PA_Settings::all(); $s["board_sees_committee"]=1; BDACI_PA_Settings::save($s);')
r=s.get(B+'/board-portal/education-committee/'); check('toggle: board sees committee','SECRET-EDU' in r.text)
php('$s=BDACI_PA_Settings::all(); $s["board_sees_committee"]=0; BDACI_PA_Settings::save($s);')

# --- revoke kills session
php('$r=BDACI_PA_Members::get_by_email("board@example.org"); BDACI_PA_Members::update($r->id,["status"=>"revoked"]);')
r=s.get(B+'/board-portal/',allow_redirects=False); check('revoked board session ended', r.status_code==302 and 'portal-login' in r.headers['Location'], (r.status_code,r.headers.get('Location')))
s3=requests.Session(); r=login_pw(s3,'board@example.org','BoardPass!2345xyz'); check('revoked cannot log in','not authorized' in r.text)
php('$r=BDACI_PA_Members::get_by_email("board@example.org"); BDACI_PA_Members::update($r->id,["status"=>"active"]);')

# --- wp-login.php blocked for portal users
s4=requests.Session(); s4.get(B+'/wp-login.php')
r=s4.post(B+'/wp-login.php',data={'log':'board@example.org','pwd':'BoardPass!2345xyz','testcookie':'1'},allow_redirects=False)
check('wp-login blocked for portal user', r.status_code==200 and 'Portal sign-in' in r.text, r.status_code)
r=s4.post(B+'/wp-login.php',data={'log':'admin','pwd':'AdminPass!2345','testcookie':'1'},allow_redirects=False)
check('wp-login still works for admin', r.status_code==302)
r=s4.get(B+'/board-portal/board-only/'); check('admin sees everything','SECRET-BOARD' in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal'); check('admin members page', 'Authorized Users' in r.text and 'gina@gmail.com' in r.text, r.status_code)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings'); check('admin settings page', 'portal-login/callback/microsoft/' in r.text and 'ms-secret' not in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-log'); check('log page', 'login_success' in r.text and 'code_failed' in r.text)
# admin add member via form
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal'); n=fnonce(r.text,'bdaci_pa_member_add')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_add','_wpnonce':n,'_wp_http_referer':'/wp-admin/admin.php?page=bdaci-portal','email':'new@example.org','display_name':'New Person','roles[]':['committee'],'invite':'1'})
check('admin add via form', 'new@example.org' in r.text and 'Added.' in r.text, r.status_code)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_add','_wpnonce':'bad','email':'x@example.org','roles[]':['board']})
check('admin add bad nonce refused', r.status_code in (403,) or 'link you followed has expired' in r.text, r.status_code)
r=s.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_add','_wpnonce':n,'email':'y@example.org','roles[]':['admin']})
check('board member cannot add', r.status_code==403 or 'y@example.org' not in php('echo json_encode(BDACI_PA_Members::get_by_email("y@example.org"));'), r.status_code)

# password policy on reset
check('weak pw rule', php('echo BDACI_PA_Login::password_problem("short");')!='' and php('echo BDACI_PA_Login::password_problem("Longenough123!x");')=='')

# --- lockout
s5=requests.Session()
for i in range(5): login_pw(s5,'comm@example.org','wrong'+str(i))
r=login_pw(s5,'comm@example.org','CommPass!2345xyz'); check('lockout after 5 failures','Too many failed' in r.text)
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \'%bdaci_pa_rl%\'");')

import time
def claims_google(email, sub='g-sub-1', verified=True, nonce=None, aud='g-client', iss='https://accounts.google.com'):
    return {'iss':iss,'aud':aud,'sub':sub,'email':email,'email_verified':verified,'name':'Gina G','exp':int(time.time())+600,'iat':int(time.time()),'nonce':nonce}
def sso(provider, claim_fn, tamper_state=False, set_nonce=True):
    s=requests.Session()
    r=s.get(L, params={'sso':provider}, allow_redirects=False)
    loc=r.headers['Location']; q=dict(up.parse_qsl(up.urlparse(loc).query))
    c=claim_fn(q['nonce'] if set_nonce else 'wrong-nonce')
    php('update_option("test_fake_claims", '+repr(json.dumps(c))+');')
    state='x'+q['state'] if tamper_state else q['state']
    r=s.get(B+f'/portal-login/callback/{provider}/', params={'state':state,'code':'authcode'}, allow_redirects=False)
    return s, r, q, loc
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n))
check('google authorize URL', loc.startswith('https://accounts.google.com/o/oauth2/v2/auth') and q['code_challenge_method']=='S256' and q['redirect_uri']==B+'/portal-login/callback/google/', loc)
check('google SSO signs in allowlisted', r.status_code==302 and r.headers['Location']==B+'/board-portal/', (r.status_code, r.headers.get('Location')))
r=s.get(B+'/board-portal/education-committee/'); check('google user (board+committee) sees committee page','SECRET-EDU' in r.text)
tok=[json.loads(l) for l in open(WP+'/wp-content/token-req.log')][-1]
check('token request has PKCE verifier + secret', tok[1].get('code_verifier') and tok[1].get('client_secret')=='g-secret' and tok[1]['grant_type']=='authorization_code')
# replay same state
r2=s.get(B+'/portal-login/callback/google/', params={'state':q['state'],'code':'authcode'}, allow_redirects=False)
check('state replay rejected', 'msg=ssofailed' in r2.headers.get('Location',''), r2.headers.get('Location'))
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n), tamper_state=True)
check('tampered state rejected','msg=ssofailed' in r.headers.get('Location',''))
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n), set_nonce=False)
check('wrong nonce rejected','msg=ssofailed' in r.headers.get('Location',''))
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n, aud='other'))
check('wrong audience rejected','msg=ssofailed' in r.headers.get('Location',''))
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n, verified=False))
check('unverified email rejected','msg=unverified' in r.headers.get('Location',''))
s,r,q,loc=sso('google', lambda n: claims_google('gina@gmail.com', nonce=n, sub='attacker-sub'))
check('different subject for bound account rejected','msg=ssomismatch' in r.headers.get('Location',''), r.headers.get('Location'))
s,r,q,loc=sso('google', lambda n: claims_google('stranger@gmail.com', nonce=n, sub='s2'))
check('unknown user -> access request','msg=requested' in r.headers.get('Location',''))
check('request recorded pending', '"pending"' in php('echo json_encode(BDACI_PA_Members::get_by_email("stranger@gmail.com")->status);'))
check('admin notified', any('stranger@gmail.com' in l and 'access request' in l for l in open(WP+'/wp-content/mail.log')))
r=s.get(B+'/board-portal/',allow_redirects=False); check('pending user not signed in', r.status_code==302 and 'portal-login' in r.headers['Location'])
s,r,q,loc=sso('google', lambda n: claims_google('stranger@gmail.com', nonce=n, sub='s2'))
check('pending second try -> pending msg','msg=pending' in r.headers.get('Location',''))
s,r,q,loc=sso('google', lambda n: claims_google('admin@example.org', nonce=n, sub='a1'))
check('admin email not on list -> request (no takeover)','msg=requested' in r.headers.get('Location','') or 'msg=notallowed' in r.headers.get('Location',''))
php('$r=BDACI_PA_Members::get_by_email("admin@example.org"); if($r){ BDACI_PA_Members::update($r->id,["status"=>"active","roles"=>["admin"]]); }')
s,r,q,loc=sso('google', lambda n: claims_google('admin@example.org', nonce=n, sub='a1'))
check('SSO into administrator account blocked','msg=notallowed' in r.headers.get('Location',''), r.headers.get('Location'))
php('$r=BDACI_PA_Members::get_by_email("admin@example.org"); if($r) BDACI_PA_Members::delete($r->id);')
# Microsoft
T='11111111-2222-3333-4444-555555555555'
def claims_ms(email, n, tid=T, extra=None):
    c={'iss':f'https://login.microsoftonline.com/{tid}/v2.0','aud':'ms-client','sub':'ms-sub','oid':'oid-1','tid':tid,'preferred_username':email,'name':'Cal Comm','exp':int(time.time())+600,'iat':int(time.time()),'nonce':n}
    c.update(extra or {}); return c
s,r,q,loc=sso('microsoft', lambda n: claims_ms('comm@example.org', n))
check('ms authorize URL', loc.startswith(f'https://login.microsoftonline.com/{T}/oauth2/v2.0/authorize'))
check('ms SSO signs in existing password user', r.status_code==302 and r.headers['Location']==B+'/board-portal/', r.headers.get('Location'))
s,r,q,loc=sso('microsoft', lambda n: claims_ms('comm@example.org', n, tid='99999999-2222-3333-4444-555555555555'))
check('ms other tenant rejected','msg=ssofailed' in r.headers.get('Location',''))
php('$s=BDACI_PA_Settings::all(); $s["ms_tenant"]="organizations"; BDACI_PA_Settings::save($s);')
s,r,q,loc=sso('microsoft', lambda n: claims_ms('comm@example.org', n, tid='99999999-2222-3333-4444-555555555555'))
check('multi-tenant w/o xms_edov rejected','msg=unverified' in r.headers.get('Location',''), r.headers.get('Location'))
s,r,q,loc=sso('microsoft', lambda n: claims_ms('comm@example.org', n, tid='99999999-2222-3333-4444-555555555555', extra={'xms_edov':True,'oid':'oid-other'}))
check('multi-tenant different oid for bound account rejected','msg=ssomismatch' in r.headers.get('Location',''), r.headers.get('Location'))
php('$s=BDACI_PA_Settings::all(); $s["ms_tenant"]="'+T+'"; BDACI_PA_Settings::save($s);')
# disabled provider
php('$s=BDACI_PA_Settings::all(); $s["google_enabled"]=0; BDACI_PA_Settings::save($s);')
r=requests.get(L, params={'sso':'google'}, allow_redirects=False); check('disabled provider refused','msg=ssodisabled' in r.headers.get('Location',''))
r=requests.get(L); check('disabled provider button hidden','Sign in with Google' not in r.text)
php('$s=BDACI_PA_Settings::all(); $s["google_enabled"]=1; BDACI_PA_Settings::save($s);')

# --- private documents
pdf=WP+'/../test.pdf'; open(pdf,'wb').write(b'%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'Board Agenda','level':'board'},files={'bdaci_file':('agenda.pdf',open(pdf,'rb'),'application/pdf')})
check('upload private doc', 'Uploaded.' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
did=int(re.search(DOCRE, r.text).group(1))
path=php(f'echo get_attached_file({did});')
check('stored in private dir', 'bdaci-portal-private-' in path and os.path.exists(path), path)
check('htaccess deny present', 'Require all denied' in open(os.path.dirname(os.path.dirname(path))+'/.htaccess').read())
url=php(f'echo wp_get_attachment_url({did});'); check('attachment URL is gated endpoint', 'bdaci_doc=' in url, url)
r=requests.get(B+f'/?bdaci_doc={did}',allow_redirects=False); check('anon doc -> login', r.status_code==302 and 'portal-login' in r.headers['Location'])
r=s2.get(B+f'/?bdaci_doc={did}',allow_redirects=False); check('committee denied board doc', r.status_code==403, r.status_code)
sb=requests.Session(); r=login_pw(sb,'board@example.org','BoardPass!2345xyz'); code=last_code('board@example.org'); sb.post(L,data={'code':code,'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')})
r=sb.get(B+f'/?bdaci_doc={did}'); check('board opens doc inline', r.status_code==200 and r.content.startswith(b'%PDF') and r.headers['Content-Disposition'].startswith('inline') and r.headers.get('X-Content-Type-Options')=='nosniff', (r.status_code, r.headers))
r=requests.get(B+f'/?rest_route=/wp/v2/media/{did}'); check('REST media single hidden', r.status_code in (401,404), r.status_code)
r=requests.get(B+'/?rest_route=/wp/v2/media'); check('REST media list hidden', all(m['id']!=did for m in r.json()))

# --- multi-file upload (drag/drop/paste sends bdaci_file[])
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
check('dropzone rendered', 'id="bdaci-dropzone"' in r.text and 'admin-upload.js' in r.text and 'name="bdaci_file[]"' in r.text)
open(WP+'/../notes.txt','w').write('minutes')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'','level':'portal'},files=[('bdaci_file[]',('minutes.pdf',open(pdf,'rb'),'application/pdf')),('bdaci_file[]',('notes.txt',open(WP+'/../notes.txt','rb'),'text/plain'))])
msgs=re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text)
check('multi upload 2 files', any('2' in m for m in msgs) and r.text.count('bdaci_document id=')>=3, msgs)
open(WP+'/../evil.php','w').write('<?php echo 1;')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'','level':'portal'},files=[('bdaci_file[]',('evil.php',open(WP+'/../evil.php','rb'),'text/plain'))])
msgs=re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text)
check('php upload rejected', not any('Uploaded' in m for m in msgs) and not php('echo count(glob(WP_CONTENT_DIR."/uploads/bdaci-portal-private-*/*/*/evil*"));').strip()!='0', msgs)

# --- v1.2: Finance Committee role + hidden sections
check('finance role exists', 'yes' in php('echo get_role("bdaci_finance_member") && get_role("bdaci_finance_member")->has_cap("bdaci_view_finance") ? "yes":"no";'))
check('admin has finance cap', 'yes' in php('echo get_role("administrator")->has_cap("bdaci_view_finance") ? "yes":"no";'))
out=php(r"""
$root=(int)BDACI_PA_Settings::get('portal_root_page');
foreach(['Finance Committee','Strategic Plan','Fin Child','Plan Child'] as $t){ $p=get_page_by_title($t); if($p) wp_delete_post($p->ID,true); }
$fin=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Finance Committee','post_name'=>'finance-committee','post_parent'=>$root,'post_content'=>'SECRET-FIN']);
update_post_meta($fin,'_bdaci_access','finance');
$fc=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Fin Child','post_name'=>'fin-child','post_parent'=>$fin,'post_content'=>'SECRET-FIN-CHILD']);
$sp=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Strategic Plan','post_name'=>'strategic-plan','post_parent'=>$root,'post_content'=>'SECRET-PLAN']);
update_post_meta($sp,'_bdaci_hidden','1');
$pc=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Plan Child','post_name'=>'plan-child','post_parent'=>$sp,'post_content'=>'SECRET-PLAN-CHILD']);
update_post_meta($pc,'_bdaci_access','board');
BDACI_PA_Access::flush_cache();
$r=BDACI_PA_Members::get_by_email('fin@example.org'); if($r) BDACI_PA_Members::delete($r->id);
$u=get_user_by('email','fin@example.org'); if(!$u){ $uid=wp_insert_user(['user_login'=>'finmember','user_email'=>'fin@example.org','user_pass'=>'FinPass!2345xyz','display_name'=>'Fin Member','role'=>'']); } else { $uid=$u->ID; wp_set_password('FinPass!2345xyz',$uid); }
$id=BDACI_PA_Members::add('fin@example.org','Fin Member',['finance']); BDACI_PA_Members::apply_to_account($id);
echo json_encode(['fin'=>$fin,'sp'=>$sp,'roles'=>get_userdata($uid)->roles]);
""")
ids=json.loads(out.strip().splitlines()[-1]); check('finance member gets role', 'bdaci_finance_member' in ids['roles'], ids)
FIN=B+'/board-portal/finance-committee/'; FINC=FIN+'fin-child/'; PLAN=B+'/board-portal/strategic-plan/'; PLANC=PLAN+'plan-child/'
sf=requests.Session(); r=login_pw(sf,'fin@example.org','FinPass!2345xyz'); code=last_code('fin@example.org'); sf.post(L,data={'code':code,'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')})
r=sf.get(FIN); check('finance member sees finance page','SECRET-FIN' in r.text, r.status_code)
r=sf.get(FINC); check('finance member sees finance child','SECRET-FIN-CHILD' in r.text)
r=sf.get(B+'/board-portal/board-only/',allow_redirects=False); check('finance member blocked from board page', r.status_code==403)
r=sf.get(B+'/board-portal/education-committee/',allow_redirects=False); check('finance member blocked from education', r.status_code==403)
r=sb.get(FIN); check('board sees finance page','SECRET-FIN' in r.text)
r=s2.get(FIN,allow_redirects=False); check('education member blocked from finance', r.status_code==403, r.status_code)
r=a.get(FIN,allow_redirects=False); check('anon finance -> login', r.status_code==302 and 'portal-login' in r.headers['Location'])
for who,ses in [('anon',a),('board',sb),('education',s2),('finance',sf)]:
    r=ses.get(PLAN,allow_redirects=False); check(f'hidden section 404 for {who}', r.status_code==404 and 'SECRET-PLAN' not in r.text, r.status_code)
    r=ses.get(PLANC,allow_redirects=False); check(f'hidden child 404 for {who}', r.status_code==404 and 'SECRET-PLAN-CHILD' not in r.text, r.status_code)
r=s4.get(PLAN); check('admin sees hidden section','SECRET-PLAN' in r.text, r.status_code)
r=s4.get(PLANC); check('admin sees hidden child','SECRET-PLAN-CHILD' in r.text)
r=sb.get(B+'/?rest_route=/wp/v2/pages/%d'%ids['sp']); check('hidden REST 404 for board', r.status_code in (401,403,404), r.status_code)
r=sb.get(B+'/?s=SECRET-PLAN'); check('hidden not in board search','Strategic Plan' not in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-sections'); check('sections page lists hidden', 'Portal Sections' in r.text and 'Strategic Plan' in r.text and 'Hidden by parent' in r.text, r.status_code)
m=re.search(r'name="_wpnonce" value="([^"]+)"[^<]*<input type="hidden" name="_wp_http_referer"[^>]*><input type="hidden" name="action" value="bdaci_pa_section_visibility"><input type="hidden" name="id" value="%d"><input type="hidden" name="hide" value="0">'%ids['sp'], r.text)
check('show button for hidden section', bool(m))
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_section_visibility','_wpnonce':m.group(1) if m else '','id':ids['sp'],'hide':'0'})
check('show section via button', 'is now visible' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
r=sb.get(PLAN); check('board sees section after show','SECRET-PLAN' in r.text, r.status_code)
r=sb.get(PLANC); check('board sees child after show (board level)','SECRET-PLAN-CHILD' in r.text)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_section_visibility','_wpnonce':'bad','id':ids['sp'],'hide':'1'}); check('visibility bad nonce rejected', r.status_code in (403,200) and 'is now hidden' not in r.text)
r=sb.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_section_visibility','_wpnonce':'x','id':ids['sp'],'hide':'1'}); check('board cannot hide sections', 'is now hidden' not in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-log'); check('visibility logged','section_shown' in r.text)
# private doc at finance level
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
check('docs page offers finance level','name="who[]" value="finance"' in r.text)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'Fin Statement','level':'finance'},files={'bdaci_file':('fin.pdf',open(pdf,'rb'),'application/pdf')})
print('  upload msg:', re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text)); fid=max(int(x) for x in re.findall(DOCRE, r.text))
check('finance doc stored with finance level', php(f'echo get_post_meta({fid},"_bdaci_access",true);').strip()=='finance', fid)
r=sf.get(B+f'/?bdaci_doc={fid}'); check('finance member opens finance doc', r.status_code==200 and r.content.startswith(b'%PDF'))
r=s2.get(B+f'/?bdaci_doc={fid}',allow_redirects=False); check('education member denied finance doc', r.status_code==403, r.status_code)

# ======================= v2.0 portal features =======================
P=B+'/board-portal'
def fnonce_with(html, action, needle):
    for f in re.findall(r'<form.*?</form>', html, re.S):
        if f'name="action" value="{action}"' in f and needle in f:
            return re.search(r'name="_wpnonce" value="([^"]+)"', f).group(1)
def portal_post(ses, page_html, do, data):
    d={'action':'bdaci_pa_portal','do':do,'_bdaci_nonce':nonce(page_html, do) or ''}; d.update(data)
    return ses.post(B+'/wp-admin/admin-post.php', data=d)
# setup pages (idempotent) via admin button
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_setup_pages')
if n: s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_setup_pages','_wpnonce':n})
smap=json.loads(php('echo json_encode(BDACI_PA_Portal::screen_map());').strip().splitlines()[-1])
check('portal pages created', all(k in smap for k in ['dashboard','calendar','meetings','help','profile','leadership','governance','orientation','qa','education','finance']), smap)
r=a.get(P+'/calendar/',allow_redirects=False); check('anon portal screen -> login', r.status_code==302)
# meetings
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_meetings"); $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_rsvps");')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-meetings'); n=fnonce(r.text,'bdaci_pa_meeting_save')
import datetime; d1=(datetime.date.today()+datetime.timedelta(days=10)).isoformat(); d2=(datetime.date.today()+datetime.timedelta(days=12)).isoformat()
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_meeting_save','_wpnonce':n,'grp':'board','title':'Board Test Meeting','date':d1,'start':'18:00','end':'20:00','location':'Boardroom','video_url':'https://teams.microsoft.com/l/x'})
check('admin adds board meeting','Meeting added' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_meeting_save','_wpnonce':n,'grp':'edu','title':'Edu Test Meeting','date':d2,'start':'17:00','video_url':'http://insecure.example/'})
check('non-https video link refused','https://' in r.text and 'Meeting added' not in r.text)
s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_meeting_save','_wpnonce':n,'grp':'edu','title':'Edu Test Meeting','date':d2,'start':'17:00'})
r=sb.get(P+'/'); check('board dashboard shows next board meeting','Board Test Meeting' in r.text and 'Join video call' in r.text)
r=sb.get(P+'/calendar/?cal='+d1[:7]); check('board calendar hides education meeting','Board Test Meeting' in r.text and 'Edu Test Meeting' not in r.text)
r=s2.get(P+'/calendar/?cal='+d2[:7]); check('education member calendar shows edu meeting','Edu Test Meeting' in r.text and 'Board Test Meeting' not in r.text)
mid=int(php('global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE grp=\'board\'");').strip())
eid=int(php('global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE grp=\'edu\'");').strip())
r=sb.get(P+'/'); r=portal_post(sb, r.text, 'rsvp', {'meeting':mid,'response':'attending'})
check('board RSVP saved', php(f'echo BDACI_PA_Meetings::rsvp({mid}, get_user_by("email","board@example.org")->ID)->response ?? "";').strip() =='attending', php(f'var_export(BDACI_PA_Meetings::rsvp({mid}, get_user_by("email","board@example.org")->ID));'))
r=portal_post(sb, sb.get(P+'/').text, 'rsvp', {'meeting':eid,'response':'attending'})
check('cannot RSVP to a meeting you are not invited to', not php(f'echo BDACI_PA_Meetings::rsvp({eid}, get_user_by("email","board@example.org")->ID) ? "x":"";').strip())
r=sb.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_portal','do':'rsvp','_bdaci_nonce':'bad','meeting':mid,'response':'no'}); check('portal form bad nonce rejected', r.status_code==403)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-meetings&replies=%d'%mid); check('admin sees RSVP replies','Bea Board' in r.text or 'board@example.org' in r.text)
# documents: sections + who + hidden folder
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'EDU-V2-AGENDA','sections[]':['edu','agenda'],'who[]':['committee'],'sections_sent':'1','doc_date':'2026-03-04'},files={'bdaci_file':('e.pdf',open(pdf,'rb'),'application/pdf')})
check('upload with sections + who', 'Uploaded.' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
eduid=int(php('$p=get_posts(["post_type"=>"attachment","post_status"=>"inherit","title"=>"EDU-V2-AGENDA","numberposts"=>1,"suppress_filters"=>true,"bdaci_pa_all"=>true]); echo $p[0]->ID;').strip())
check('doc level/sections/date stored', php(f'echo get_post_meta({eduid},"_bdaci_access",true),"|",get_post_meta({eduid},"_bdaci_sections",true),"|",get_post_meta({eduid},"_bdaci_doc_date",true);').strip()=='committee|edu,agenda|2026-03-04')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'X','sections_sent':'1','who[]':['board']},files={'bdaci_file':('x.pdf',open(pdf,'rb'),'application/pdf')})
check('upload without a section refused','Pick at least one section' in r.text)
r=s2.get(P+'/education-committee/'); check('education page lists the doc','EDU-V2-AGENDA' in r.text)
r=sb.get(P+'/'); check('board dashboard does not list committee-only doc','EDU-V2-AGENDA' not in r.text)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'STRAT-V2','sections[]':['strategic'],'who[]':['board'],'sections_sent':'1'},files={'bdaci_file':('s.pdf',open(pdf,'rb'),'application/pdf')})
sid=int(php('$p=get_posts(["post_type"=>"attachment","post_status"=>"inherit","title"=>"STRAT-V2","numberposts"=>1,"suppress_filters"=>true,"bdaci_pa_all"=>true]); echo $p[0]->ID;').strip())
r=sb.get(B+f'/?bdaci_doc={sid}',allow_redirects=False); check('doc in hidden folder blocked for board', r.status_code in (403,404), r.status_code)
r=s4.get(B+f'/?bdaci_doc={sid}'); check('admin opens doc in hidden folder', r.status_code==200)
r=sb.get(P+'/governance-core-documents/'); check('hidden folder not shown to board','Strategic Plan' not in r.text and 'STRAT-V2' not in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n2=fnonce_with(r.text,'bdaci_pa_folder_visibility','value="strategic"')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_folder_visibility','_wpnonce':n2 or '','id':'strategic','hide':'0'})
r=sb.get(B+f'/?bdaci_doc={sid}',allow_redirects=False); check('folder shown -> board can open', r.status_code==200, r.status_code)
php('BDACI_PA_Sections::set_hidden("strategic", true);')
# custom section
php('foreach(BDACI_PA_Sections::custom() as $k=>$c){ if(stripos(json_encode($c),"Audit Committee")!==false) BDACI_PA_Sections::delete_custom($k); }')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_section_create')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_section_create','_wpnonce':n,'label':'Audit Committee','menu':'committees','who[]':['board']})
r=sb.get(P+'/'); check('new section in board sidebar','Audit Committee' in r.text)
r=s2.get(P+'/'); check('new board-only section marked restricted for committee','Audit Committee' in r.text and 'Restricted' in r.text)
# access requests
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_requests");')
r=sb.get(P+'/education-committee/'); check('board sees request-access form', r.status_code==403 and 'Request access' in r.text, r.status_code)
r=portal_post(sb, r.text, 'request', {'area':'education','reason':'Joining in January'})
check('request recorded', php('echo BDACI_PA_Requests::pending_count();').strip()=='1')
check('admin emailed about request', 'Access request' in open(WP+'/wp-content/mail.log').read().splitlines()[-1])
r=sb.get(P+'/education-committee/'); check('pending request shown','Requested' in r.text or 'with the portal administrator' in r.text)
rid=int(php('global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}bdaci_pa_requests WHERE status=\'pending\'");').strip())
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal'); check('request listed on Authorized Users','Joining in January' in r.text)
n=fnonce_with(r.text,'bdaci_pa_request_decide','value="%d"'%rid)
r=sb.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_request_decide','_wpnonce':n,'id':rid,'do':'approve'}); check('board cannot approve requests', r.status_code==403)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_request_decide','_wpnonce':n,'id':rid,'do':'approve'})
check('admin approves request','can now open' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
r=sb.get(P+'/education-committee/'); check('approved access works', r.status_code==200 and 'SECRET-EDU' in r.text, r.status_code)
check('approval emailed', 'You now have access' in open(WP+'/wp-content/mail.log').read().splitlines()[-1])
php('$u=get_user_by("email","board@example.org"); $m=BDACI_PA_Members::for_user($u->ID); BDACI_PA_Members::update($m->id,["roles"=>"board"]); BDACI_PA_Roles::sync_user($u->ID,["board"]);')
# sign-offs
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_signoff_events");')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'title':'ORIENT-V2','sections[]':['orientation'],'who[]':['board'],'sections_sent':'1'},files={'bdaci_file':('o.pdf',open(pdf,'rb'),'application/pdf')})
r=sb.get(P+'/new-director-orientation/'); odocs=sorted(set(re.findall(r'bdaci_doc=(\d+)', r.text)))
check('orientation lists documents', len(odocs)>=1, odocs)
r=portal_post(sb, r.text, 'signoff', {'pack':'orientation','ack':'1'})
check('sign-off refused before opening docs', php('echo BDACI_PA_Signoffs::status("orientation", get_user_by("email","board@example.org")->ID)["signed"] ? "y":"n";').strip()=='n')
for d in odocs: sb.get(B+f'/?bdaci_doc={d}')
r=sb.get(P+'/new-director-orientation/'); check('opened docs tracked', 'Not opened' not in r.text)
check('sign-off form asks for a signature', 'name="sig_how"' in r.text and 'name="sig_name"' in r.text and 'sig-pad' in r.text)
r=portal_post(sb, r.text, 'signoff', {'pack':'orientation','ack':'1'})
check('sign-off without a signature refused', 'Type your full name as your signature' in r.text and php('echo BDACI_PA_Signoffs::status("orientation", get_user_by("email","board@example.org")->ID)["signed"] ? "y":"n";').strip()=='n')
r=sb.get(P+'/new-director-orientation/'); r=portal_post(sb, r.text, 'signoff', {'pack':'orientation','ack':'1','sig_how':'typed','sig_name':'Bea Board'})
check('sign-off recorded', php('echo BDACI_PA_Signoffs::status("orientation", get_user_by("email","board@example.org")->ID)["signed"] ? "y":"n";').strip()=='y', (r.status_code, r.url, re.sub(r'<[^>]+>',' ',r.text)[:300]))
check('sign-off confirmation emailed', 'board@example.org' in open(WP+'/wp-content/mail.log').read().splitlines()[-1])
r=s2.get(P+'/new-director-orientation/',allow_redirects=False); check('education member cannot open orientation', r.status_code in (403,404))
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-signoffs&pack=orientation'); check('audit trail shows signature','Bea Board' in r.text and 'Signed' in r.text and 'class="sig-typed sig-sm"' in r.text)
check('audit trail shows signed/sent times', re.search(r'(Signed|Sent) [A-Z][a-z]{2} \d{1,2}, \d{1,2}:\d{2} [AP]M', r.text) is not None)
r=s4.get(B+'/wp-admin/admin-post.php?action=bdaci_pa_signoff_export&pack=orientation&format=csv&_wpnonce='+(re.search(r'bdaci_pa_signoff_export[^"]*_wpnonce=([0-9a-f]+)', r.text.replace('&amp;','&')) or re.search('x','x')).group(1) if re.search(r'bdaci_pa_signoff_export[^"]*_wpnonce=([0-9a-f]+)', r.text.replace('&amp;','&')) else B)
check('audit CSV export', 'text/csv' in r.headers.get('Content-Type','') and 'board@example.org' in r.text, r.headers.get('Content-Type'))
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-signoffs&pack=qa'); n=fnonce_with(r.text,'bdaci_pa_signoff_admin','value="remind"') or fnonce_with(r.text,'bdaci_pa_signoff_admin','value="send"')
# profile
r=sb.get(P+'/my-profile/'); r=portal_post(sb, r.text, 'photo', {'mode':'preset','preset':'p7'})
check('preset picture saved', php('echo get_user_meta(get_user_by("email","board@example.org")->ID,"bdaci_avatar",true);').strip()=='preset:p7')
r=sb.get(P+'/'); check('preset shows in top bar','avatars/p7.svg' in r.text)
r=portal_post(sb, sb.get(P+'/my-profile/').text, 'photo', {'mode':'preset','preset':'../../evil'})
check('bad preset ignored', php('echo get_user_meta(get_user_by("email","board@example.org")->ID,"bdaci_avatar",true);').strip()=='preset:p7')
png=bytes.fromhex('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
r=sb.get(P+'/my-profile/'); d={'action':'bdaci_pa_portal','do':'photo','mode':'upload','_bdaci_nonce':nonce(r.text,'photo')}
r=sb.post(B+'/wp-admin/admin-post.php',data=d,files={'photo':('me.png',png,'image/png')})
uid=php('echo get_user_by("email","board@example.org")->ID;').strip()
check('photo uploaded', php(f'echo get_user_meta({uid},"bdaci_avatar",true);').strip().startswith('upload:'), php(f'echo get_user_meta({uid},"bdaci_avatar",true);'))
r=sb.get(B+f'/?bdaci_avatar={uid}'); check('member can load photo', r.status_code==200 and r.content[:4]==b'\x89PNG', r.status_code)
r=requests.get(B+f'/?bdaci_avatar={uid}',allow_redirects=False); check('anon cannot load photo', r.status_code in (302,403,404), r.status_code)
r=portal_post(sb, sb.get(P+'/my-profile/').text, 'photo', {'mode':'initials'})
check('back to initials', php(f'echo get_user_meta({uid},"bdaci_avatar",true);').strip()=='')
r=portal_post(sb, sb.get(P+'/my-profile/').text, 'profile', {'phone':'613-555-0100','show_phone':'1'})
r=s2.get(P+'/leadership/'); check('shared phone on leadership', '613-555-0100' in r.text)
# support (clear the hourly limit so the suite can be re-run)
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \'%bdaci_pa_help_%\'");')
r=sb.get(P+'/support/'); r=portal_post(sb, r.text, 'help', {'topic':'access','message':'Cannot open the agenda'})
check('support message emailed', 'Cannot open the agenda' in open(WP+'/wp-content/mail.log').read().splitlines()[-1])
# directory details (admin)
r=s4.get(B+f'/wp-admin/admin.php?page=bdaci-portal-person&user={uid}'); check('directory details page', r.status_code==200 and 'Bea Board' in r.text)

# ======================= v2.1 test-data tool =======================
def counts():
    return json.loads(php('global $wpdb; $p=$wpdb->prefix; echo json_encode(["users"=>count(get_users(["meta_key"=>"_bdaci_pa_demo"])),"members"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_members"),"meetings"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_meetings"),"docs"=>count(BDACI_PA_Documents::all()),"rsvps"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_rsvps"),"req"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_requests"),"so"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_signoff_events"),"log"=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}bdaci_pa_log"),"admin"=>user_can(1,"manage_options")]);').strip().splitlines()[-1])
php('BDACI_PA_Demo::clear();')
before=counts()
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-test-data'); check('test data screen', r.status_code==200 and 'Add sample data' in r.text)
n=fnonce(r.text,'bdaci_pa_demo_add')
r=sb.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_add','_wpnonce':n}); check('board cannot add test data', r.status_code==403)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_add','_wpnonce':n}); check('add sample data', 'Added 6 test people, 5 meetings and 14 documents' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
c1=counts(); check('first batch counts', c1['users']==before['users']+6 and c1['meetings']==before['meetings']+5 and c1['docs']==before['docs']+14 and c1['rsvps']>before['rsvps'] and c1['req']==before['req']+1 and c1['so']>before['so'], (before,c1))
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_add','_wpnonce':n}); c2=counts(); check('second press adds more', c2['users']==c1['users']+6 and c2['meetings']==c1['meetings']+5, c2)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-test-data'); pw=re.search(r'password <code>([^<]+)</code>', r.text).group(1); em=re.search(r'<code>([^<]*\+bdaci-test-margaret-hughes@[^<]*)</code>', r.text).group(1)
check('test people listed with password', bool(pw) and 'Margaret Hughes' in r.text)
st=requests.Session(); rr=st.get(L); rr=st.post(L,data={'log':em,'pwd':pw,'bdaci_step':'password','_bdaci_nonce':nonce(rr.text,'password')}); code=last_code(em); st.post(L,data={'code':code,'bdaci_step':'code','_bdaci_nonce':nonce(rr.text,'code')})
r=st.get(P+'/'); check('test person can sign in and sees dashboard', 'Good' in r.text and 'Margaret' in r.text, r.status_code)
r=st.get(P+'/leadership/'); check('test people in leadership directory','President' in r.text and 'Daniel Okafor' in r.text)
r=st.get(P+'/governance-core-documents/'); check('test docs in governance','BDACI Bylaws' in r.text)
did=int(php('$s=BDACI_PA_Demo::state(); echo $s["docs"][0];').strip())
r=st.get(B+f'/?bdaci_doc={did}'); check('test PDF opens', r.status_code==200 and r.content.startswith(b'%PDF'), r.status_code)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal'); check('test request awaits approval','test request' in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-signoffs&pack=orientation'); check('test sign-off activity shown','Margaret Hughes' in r.text)
paths=php('$s=BDACI_PA_Demo::state(); foreach($s["docs"] as $d) echo get_attached_file($d),"\n";').split()
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-test-data'); n=fnonce(r.text,'bdaci_pa_demo_clear')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_clear','_wpnonce':n}); check('remove test data', 'Removed 12 test people, 10 meetings and 28 documents' in r.text, re.findall(r'notice-\w+[^<]*<p>([^<]*)',r.text))
c3=counts(); check('back to before (people, meetings, docs, requests)', all(c3[k]==before[k] for k in ['users','members','meetings','docs','req']) and c3['rsvps']==before['rsvps'] and c3['so']==before['so'], (before,c3))
check('test files deleted from disk', paths and not any(os.path.exists(p) for p in paths))
check('real people kept', php('echo get_user_by("email","board@example.org") ? "y":"n";').strip()=='y' and c3['admin'])
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_add','_wpnonce':fnonce(s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-test-data').text,'bdaci_pa_demo_add')})
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-test-data'); n=fnonce(r.text,'bdaci_pa_demo_launch')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_launch','_wpnonce':n,'confirm':'nope','with_test_data':'1'}); check('launch reset needs RESET', 'Type RESET' in r.text and counts()['users']==before['users']+6)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_demo_launch','_wpnonce':n,'confirm':'RESET','with_test_data':'1'}); c4=counts()
check('launch reset clears activity and test data', 'launch state' in r.text and c4['users']==before['users'] and c4['rsvps']==0 and c4['so']==0 and c4['req']==0 and c4['log']<=2 and c4['meetings']==before['meetings'] and c4['docs']==before['docs'], c4)

# ======================= v2.2 admin screens inside the portal =======================
r=s4.get(P+'/'); check('admin sidebar links to portal admin screens', 'manage=users' in r.text and 'manage=docs' in r.text and 'manage=meetings' in r.text and 'manage=signoffs' in r.text)
for k,txt in [('users','Add a person'),('docs','Upload a document'),('meetings','Add a meeting'),('signoffs','Everyone at a glance'),('test','Add sample data')]:
    r=s4.get(P+'/?manage='+k); check(f'portal admin screen {k}', r.status_code==200 and txt in r.text and 'class="bp"' in r.text and 'aria-current="page"' in r.text)
for ses,who in [(sb,'board'),(s2,'education')]:
    r=ses.get(P+'/?manage=users'); check(f'{who} member gets no admin screen', 'Add a person' not in r.text and 'Authorized Users' not in r.text and 'Good' in r.text)
r=s4.get(P+'/?manage=users'); n=fnonce(r.text,'bdaci_pa_member_add'); check('portal form marked as portal', 'name="_bdaci_front"' in r.text)
php('$r=BDACI_PA_Members::get_by_email("front@example.org"); if($r) BDACI_PA_Members::delete($r->id);')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_add','_wpnonce':n,'_bdaci_front':'1','email':'front@example.org','display_name':'Front Person','roles[]':['board']})
check('add person from portal returns to portal', 'manage=users' in r.url and 'front@example.org' in r.text and 'notice-bar' in r.text, r.url)
rid=php('echo BDACI_PA_Members::get_by_email("front@example.org")->id;').strip()
n=fnonce_with(r.text,'bdaci_pa_member_roles','value="%s"'%rid)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_roles','_wpnonce':n,'_bdaci_front':'1','id':rid,'roles[]':['board','finance']})
check('change roles from portal', 'manage=users' in r.url and php(f'echo BDACI_PA_Members::get({rid})->roles;').strip()=='board,finance')
n=fnonce_with(r.text,'bdaci_pa_member_action','value="%s"'%rid)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_member_action','_wpnonce':n,'_bdaci_front':'1','id':rid,'do':'delete'}); check('remove person from portal', 'manage=users' in r.url and not php('echo BDACI_PA_Members::get_by_email("front@example.org") ? "y":"";').strip())
r=s4.get(P+'/?manage=meetings'); n=fnonce(r.text,'bdaci_pa_meeting_save')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_meeting_save','_wpnonce':n,'_bdaci_front':'1','grp':'board','title':'Front Meeting','date':d1,'start':'09:00'})
check('add meeting from portal returns to portal', 'manage=meetings' in r.url and 'Front Meeting' in r.text, r.url)
r=s4.get(P+'/?manage=docs'); n=fnonce(r.text,'bdaci_pa_doc_upload'); check('portal docs screen loads uploader', 'admin-upload.js' in r.text)
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'_bdaci_front':'1','title':'FRONT-DOC','sections[]':['agenda'],'who[]':['board'],'sections_sent':'1'},files={'bdaci_file':('f.pdf',open(pdf,'rb'),'application/pdf')})
check('upload from portal returns to portal', 'manage=docs' in r.url and 'Uploaded.' in r.text, r.url)
r=s4.get(P+'/?manage=signoffs&pack=qa'); check('portal sign-off tabs stay in portal', 'manage=signoffs' in r.text and 'pack=orientation' in r.text)
uid=php('echo get_user_by("email","board@example.org")->ID;').strip()
r=s4.get(P+f'/?manage=person&user={uid}'); n=fnonce(r.text,'bdaci_pa_person_save')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_person_save','_wpnonce':n,'_bdaci_front':'1','user':uid,'display_name':'Bea Board','bdaci_position':'President'})
check('directory details from portal', 'manage=person' in r.url and 'Directory details saved' in r.text, r.url)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-meetings'); n=fnonce(r.text,'bdaci_pa_meeting_save')
r=s4.post(B+'/wp-admin/admin-post.php',data={'action':'bdaci_pa_meeting_save','_wpnonce':n,'grp':'board','title':'Admin Meeting','date':d1,'start':'09:00'})
check('wp-admin forms still return to wp-admin', 'wp-admin/admin.php?page=bdaci-portal-meetings' in r.url, r.url)
php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title IN (\'Front Meeting\',\'Admin Meeting\')");')

# ======================= v2.3 grouped section picker with maps =======================
r=s4.get(P+'/?manage=docs')
for g in ['Meeting documents','Governance &amp; Core Documents','Board sign-offs','Committee pages']:
    check('section group shown: '+g, g in r.text)
check('each group has a mini portal map', r.text.count('class="mm')>=4)
check('cards say where they show', 'Shows on:' in r.text)
check('group maps show each section spot on the page', 'data-spot="bylaws"' in r.text and 'Board Policies folder' in r.text)
check('maps can be zoomed', 'mm-dialog' in r.text and r.text.count('mm-dialog')>=1)
check('live "where this file will appear" panel', 'id="bdaci-shows"' in r.text and 'Where this file will appear' in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); check('wp-admin uploader has grouped picker and panel', 'secgroup' in r.text and 'id="bdaci-shows"' in r.text)

# ======================= v2.5 sign-in page layout =======================
r=requests.get(B+'/portal-login/'); check('sign-in page has brand panel with illustration', 'bdaci-art' in r.text and 'signin-photo.jpg' in r.text and 'We all have value.' in r.text)
# v2.17 sign-in redesign
check('2.17 sign-in heading and wording', 'Welcome back.' in r.text and 'class="bdaci-welcome"' in r.text and 'Building inclusive communities, together.' in r.text and '>Board &amp; Committee Portal<' in r.text)
check('2.17 password show/hide button', 'class="bdaci-eye"' in r.text and 'aria-controls="bdaci-password"' in r.text)
check('2.17 SSO buttons below the password form', r.text.index('Forgot your password?') < r.text.index('Sign in with Microsoft 365') and 'or sign in with your work account' in r.text)
check('2.17 access note and back link', 'Only authorized board and committee members can sign in.' in r.text and 'bdaci-back' in r.text)
check('sign-in page uses bundled logo when none set', 'logo-full.png' in r.text or 'bdaci-logo' in r.text)
r=s4.get(B+'/portal-login/?preview=1', allow_redirects=False); check('admin can preview sign-in page while signed in', r.status_code==200 and 'bdaci-previewbar' in r.text)
r=sb.get(B+'/portal-login/?preview=1', allow_redirects=False); check('non-admin preview request still redirects', r.status_code in (301,302))

# ======================= v2.6 QA Testing page =======================
AP=B+'/wp-admin/admin-post.php'
r=s4.get(P+'/?manage=qa'); check('QA page loads in portal for admin', 'QA Testing' in r.text and 'qa-groups' in r.text and 'SIGN-01' in r.text and 'Progress by group' in r.text)
check('admin sidebar links QA Testing', 'manage=qa' in s4.get(P+'/').text)
r=s4.get(P+'/?manage=qa&group=sign'); check('group tab shows only that group', 'SIGN-01' in r.text and 'ACC-01' not in r.text)
n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-01"'); rid=re.search(r'name="round" value="(\d+)"',r.text).group(1)
r=s4.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-01','round':rid,'status':'pass','note':'Looks good','group':'sign','show':''})
check('mark pass returns to QA group in portal', 'manage=qa' in r.url and 'group=sign' in r.url and 'SIGN-01 marked Passed' in r.text and 'Passed by' in r.text, r.url)
r=sb.get(P+'/?manage=qa'); check('board member without access cannot open QA', 'qa-case' not in r.text and '>QA Testing<' not in r.text)
rb=sb.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'scenario':'SIGN-02','round':rid,'status':'pass'}); check('board member cannot post a mark', rb.status_code in (403,) or 'SIGN-02' not in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT scenario FROM {$wpdb->prefix}bdaci_pa_qa_log"));'))
buid=php('echo get_user_by("email","board@example.org")->ID;').strip()
r=s4.get(P+'/?manage=qa&view=access'); check('access view lists members', 'Who can see this page' in r.text and 'board@example.org' in r.text)
n=fnonce(r.text,'bdaci_pa_qa_access'); r=s4.post(AP,data={'action':'bdaci_pa_qa_access','_wpnonce':n,'_bdaci_front':'1','users[]':[buid]})
check('save QA access', 'view=access' in r.url and 'Saved. 1 member' in r.text, r.url)
r=sb.get(P+'/'); check('allowed member sees QA Testing in side menu', '>QA Testing<' in r.text)
r=sb.get(P+'/?manage=qa&group=sign'); check('allowed member opens QA but not admin tabs', 'SIGN-01' in r.text and 'view=access' not in r.text)
n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-02"')
r=sb.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-02','round':rid,'status':'fail','note':'Code email slow','group':'sign'})
check('allowed member marks fail with note', 'SIGN-02 marked Failed' in r.text and 'Code email slow' in r.text)
r=s4.get(P+'/?manage=qa&view=record'); check('QA record lists both checks with testers', 'SIGN-01' in r.text and 'SIGN-02' in r.text and 'Code email slow' in r.text)
r=s4.get(P+f'/?manage=qa&view=record&round={rid}&tester={buid}'); check('QA record filters by tester', 'SIGN-02' in r.text and 'Looks good' not in r.text)
r=s4.get(P+'/?manage=qa'); csvu=re.search(r'href="([^"]*bdaci_pa_qa_csv[^"]*)"',r.text).group(1).replace('&amp;','&').replace('&#038;','&')
c=s4.get(csvu); check('CSV export has results', c.status_code==200 and 'SIGN-01' in c.text and 'Passed' in c.text and 'Code email slow' in c.text)
n=fnonce(r.text,'bdaci_pa_qa_round'); r=s4.post(AP,data={'action':'bdaci_pa_qa_round','_wpnonce':n,'_bdaci_front':'1','name':'Round 2 - retest'})
check('start a new round resets progress', 'Started Round 2 - retest' in r.text and '<b>0</b>/' in r.text)
nb=fnonce(sb.get(P+'/?manage=qa&view=access').text or '','bdaci_pa_qa_round')
check('member cannot start rounds', nb is None)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-qa'); check('QA page in wp-admin', 'QA Testing' in r.text and 'qa-groups' in r.text)
php('update_option("bdaci_pa_qa_users", array());')

# ======================= v2.7 notes, screenshots, breadcrumbs =======================
import struct, zlib
def tiny_png():
    raw=b'\x00\xff\x00\x00'
    def ch(k,d): return struct.pack('>I',len(d))+k+d+struct.pack('>I',zlib.crc32(k+d)&0xffffffff)
    return b'\x89PNG\r\n\x1a\n'+ch(b'IHDR',struct.pack('>IIBBBBB',1,1,8,2,0,0,0))+ch(b'IDAT',zlib.compress(raw))+ch(b'IEND',b'')
r=s4.get(P+'/?manage=qa&group=sign')
check('scenario shows where to find it', 'Where to find it:' in r.text and 'class="qa-where"' in r.text and 'Sign-in page' in r.text)
r=s4.get(P+'/?manage=qa&group=access')
check('where link opens the Finance Committee page', re.search(r'qa-where.*?Finance Committee</li></ol><a class="btn btn-sm" href="[^"]*finance', r.text, re.S) is not None)
r=s4.get(P+'/?manage=qa'); check('QA page breadcrumb: Home > Portal admin > QA Testing', 'crumbs-bar' in r.text and re.search(r'crumbs-bar.*?Home</a></li><li>Portal admin</li><li aria-current="page">QA Testing</li>', r.text, re.S) is not None)
gov=[m for m in re.findall(r'href="([^"]+)"', sb.get(P+'/').text) if 'governance' in m]
r=sb.get(gov[0]) if gov else None
check('member page breadcrumb shows its menu group', r is not None and re.search(r'crumbs-bar.*?Home</a></li><li>Board</li><li aria-current="page">Governance', r.text, re.S) is not None)
check('home page has no breadcrumb', 'crumbs-bar' not in sb.get(P+'/').text)
r=s4.get(P+'/?manage=qa&group=sign'); rid=re.search(r'name="round" value="(\d+)"',r.text).group(1)
check('Skipped button is not hidden by the skip-link style', 'qa-mark st-skip' in r.text and 'class="qa-mark skip"' not in r.text)
check('card has screenshot upload and note-only button', 'name="shots[]"' in r.text and 'value="note"' in r.text and 'enctype="multipart/form-data"' in r.text)
n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-03"')
r=s4.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-03','round':rid,'status':'note','note':'Error text is small on phones','group':'sign'},files=[('shots[]',('shot.png',tiny_png(),'image/png'))])
check('save note only with a screenshot', 'Note saved on SIGN-03' in r.text and '1 screenshot added' in r.text and 'Error text is small on phones' in r.text, r.url)
card=re.search(r'id="qa-SIGN-03".*?</article>', r.text, re.S).group(0)
check('note only does not change the result', 'Not tested yet' in card and 'bdaci_pa_qa_shot' in card)
shot=re.search(r'<img src="([^"]*bdaci_pa_qa_shot[^"]*)"', card).group(1).replace('&amp;','&').replace('&#038;','&')
g=s4.get(shot); check('screenshot opens for QA viewers', g.status_code==200 and g.headers.get('Content-Type','').startswith('image/png') and g.content[:4]==b'\x89PNG')
g=requests.get(shot, allow_redirects=False); check('screenshot hidden when signed out', not g.content.startswith(b'\x89PNG'))
g=sb.get(shot); check('screenshot hidden from members without QA access', g.status_code==403 and not g.content.startswith(b'\x89PNG'))
d=php('echo BDACI_PA_QA::shot_dir();').strip(); check('screenshots stored in the protected folder', os.path.isdir(d) and 'bdaci-portal-private-' in d and any(f.endswith('.png') for f in os.listdir(d)))
r=s4.get(P+'/?manage=qa&group=sign'); n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-04"')
r=s4.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-04','round':rid,'status':'note','note':'','group':'sign'})
check('empty note is refused', 'Type a note or add a screenshot first' in r.text)
r=s4.get(P+'/?manage=qa&group=sign'); n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-04"')
r=s4.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-04','round':rid,'status':'fail','note':'Old code still accepted','group':'sign'},files=[('shots[]',('a.png',tiny_png(),'image/png')),('shots[]',('evil.png',b'<?php echo 1; ?>','image/png'))])
check('fail with screenshot; non-picture refused', 'SIGN-04 marked Failed' in r.text and '1 screenshot added' in r.text and 'is not a picture' in r.text)
r=s4.get(P+'/?manage=qa&view=record'); check('QA record shows screenshots and notes', 'Note and screenshots' in r.text and 'bdaci_pa_qa_shot' in r.text and 'Note added' in r.text)
r=s4.get(P+'/?manage=qa&view=record&result=note'); check('QA record filters notes', 'SIGN-03' in r.text and 'Old code still accepted' not in r.text)
r=s4.get(P+'/?manage=qa'); csvu=re.search(r'href="([^"]*bdaci_pa_qa_csv[^"]*)"',r.text).group(1).replace('&amp;','&').replace('&#038;','&')
c=s4.get(csvu); check('CSV has where-to-find and screenshot links', 'Where to find it' in c.text and 'Sign-in page' in c.text and 'bdaci_pa_qa_shot' in c.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-qa'); check('wp-admin screen shows breadcrumb', 'bdaci-wp-crumbs' in r.text and 'BDACI Portal ›' in r.text)

# ======================= v2.8 section search, default date, times =======================
r=s4.get(P+'/?manage=docs')
import datetime as _dt
today=php('echo current_time("Y-m-d");').strip()
check('section search bar on Sections & Uploads', 'class="sec-q"' in r.text and 'Search sections' in r.text and 'sec-none' in r.text)
check('document date defaults to today', f'id="bdaci-date" name="doc_date" value="{today}"' in r.text)
check('admin document list shows upload date and time', re.search(r'uploaded by [^<]+ on [A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M', r.text) is not None)
dw=php('$d=get_posts(array("post_type"=>"attachment","post_status"=>"inherit","numberposts"=>1,"bdaci_pa_all"=>true,"suppress_filters"=>true)); echo $d ? BDACI_PA_Portal::doc_when($d[0]) : "none";').strip()
check('member document lists show upload time', re.search(r'^[A-Z][a-z]{2} \d{1,2}, \d{4} · Uploaded (\d{1,2}:\d{2} [AP]M|[A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M)$', dw) is not None, dw)
h=sb.get(P+'/'); check('home recent documents show posted time', re.search(r'Posted [A-Z][a-z]{2} \d{1,2}, \d{1,2}:\d{2} [AP]M', h.text) is not None)
w=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); check('wp-admin upload form also has search and today', 'class="sec-q"' in w.text and f'value="{today}"' in w.text)

# ======================= v2.9 rename and move documents =======================
# upload a fresh document to rename/move
r=s4.get(P+'/?manage=docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
r=s4.post(AP,data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'_bdaci_front':'1','title':'Rename me','doc_date':today,'sections[]':['bylaws'],'sections_sent':'1','who[]':['board']},files=[('bdaci_file[]',('orig-name.pdf',b'%PDF-1.4\n%rename test\n','application/pdf'))])
did=php('$d=get_posts(array("post_type"=>"attachment","post_status"=>"inherit","numberposts"=>1,"orderby"=>"ID","order"=>"DESC","bdaci_pa_all"=>true,"suppress_filters"=>true)); echo $d[0]->ID;').strip()
fname=lambda: php(f'echo basename(get_attached_file({did}));').strip()
check('uploaded test document', fname().startswith('orig-name'), fname())
r=s4.get(P+'/?manage=docs')
check('edit form offers file name and move', f'id="bdaci-fn-{did}"' in r.text and 'Section (move it here)' in r.text and 'Edit, rename or move' in r.text)
def doc_edit(data):
    h=s4.get(P+'/?manage=docs').text; n=fnonce(h,'bdaci_pa_doc_edit') if False else fnonce_with(h,'bdaci_pa_doc_edit',f'name="id" value="{did}"')
    base={'action':'bdaci_pa_doc_edit','_wpnonce':n,'_bdaci_front':'1','id':did,'do':'save','title':'Rename me','doc_date':today,'sections_sent':'1','who[]':['board']}
    base.update(data); return s4.post(AP,data=base)
r=doc_edit({'file_name':'Board Agenda Dec 2026','sections[]':['bylaws']})
check('rename file keeps extension', fname()=='Board-Agenda-Dec-2026.pdf' and 'Renamed to Board-Agenda-Dec-2026.pdf' in r.text, fname())
g=sb.get(B+f'/?bdaci_doc={did}'); check('download uses new file name, link unchanged', g.status_code==200 and 'Board-Agenda-Dec-2026.pdf' in g.headers.get('Content-Disposition',''), g.headers.get('Content-Disposition'))
r=doc_edit({'file_name':'../../evil.php','sections[]':['bylaws']})
check('rename cannot escape folder or change type', fname().endswith('.pdf') and '/' not in fname() and os.path.dirname(php(f'echo get_attached_file({did});').strip()).find('bdaci-portal-private-')!=-1, fname())
r=doc_edit({'file_name':'','sections[]':['minutes','policies']})
check('move to other sections', 'Moved to' in r.text and php(f'echo implode(",",BDACI_PA_Sections::doc_sections({did}));').strip() in ('minutes,policies','policies,minutes'))
r=s4.get(P+'/?manage=docs'); check('rename and move history shown with time', re.search(r'Last moved [A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M', r.text) is not None and 'Moved <span class="muted">Bylaws</span>' in r.text and 'Renamed <span class="muted">orig-name' in r.text)
check('moves logged in activity log', 'document_moved' in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 10"));'))
h=s4.get(P+'/?manage=docs').text; n=fnonce_with(h,'bdaci_pa_doc_edit',f'name="id" value="{did}"'); s4.post(AP,data={'action':'bdaci_pa_doc_edit','_wpnonce':n,'_bdaci_front':'1','id':did,'do':'delete'})

# ======================= v2.9.1 hardening found by break testing =======================
r=s4.get(P+'/?manage=qa&group=sign'); rid=re.search(r'name="round" value="(\d+)"',r.text).group(1); n=fnonce_with(r.text,'bdaci_pa_qa_mark','value="SIGN-07"')
check('QA forms post to an address that names the action', 'admin-post.php?action=bdaci_pa_qa_mark' in r.text.replace('&#038;','&').replace('&amp;','&'))
s4.post(AP,data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-07','round':rid,'status':'fail','note':'=HYPERLINK("http://evil.example","x")','group':'sign'})
r=s4.get(P+'/?manage=qa'); csvu=re.search(r'href="([^"]*bdaci_pa_qa_csv[^"]*)"',r.text).group(1).replace('&amp;','&').replace('&#038;','&')
c=s4.get(csvu); check('QA CSV neutralises spreadsheet formulas', "'=HYPERLINK" in c.text and '",=HYPERLINK' not in c.text and '"=HYPERLINK' not in c.text)
big=tiny_png()+b'\x00'*(9*1024*1024)
r=s4.post(AP+'?action=bdaci_pa_qa_mark',headers={'Referer':P+'/?manage=qa&group=sign'},data={'action':'bdaci_pa_qa_mark','_wpnonce':n,'_bdaci_front':'1','scenario':'SIGN-07','round':rid,'status':'note','group':'sign'},files=[('shots[]',('huge.png',big,'image/png'))])
check('too-large upload explains itself instead of a blank page', 'too large to send together' in r.text, r.url)

# ======================= v2.11 document viewer and document sign-offs =======================
import base64
def png_b64(w=300,h=80):
    raw=b''.join(b'\x00'+bytes([(x*7+y*3)%256 for x in range(w) for _ in range(4)]) for y in range(h))
    def ch(k,d): return struct.pack('>I',len(d))+k+d+struct.pack('>I',zlib.crc32(k+d)&0xffffffff)
    return 'data:image/png;base64,'+base64.b64encode(b'\x89PNG\r\n\x1a\n'+ch(b'IHDR',struct.pack('>IIBBBBB',w,h,8,6,0,0,0))+ch(b'IDAT',zlib.compress(raw))+ch(b'IEND',b'')).decode()
bid=php('echo get_user_by("email","board@example.org")->ID;').strip()
r=s4.get(P+'/?manage=docs'); n=fnonce(r.text,'bdaci_pa_doc_upload')
check('upload form offers ask-for-sign-off', 'name="ask_sign"' in r.text and 'name="sign_statement"' in r.text)
s4.post(AP,data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'_bdaci_front':'1','title':'Code of Conduct 2027','doc_date':today,'sections[]':['policies'],'sections_sent':'1','who[]':['board'],'ask_sign':'1','sign_statement':'I have read the <b>Code of Conduct</b> and agree to follow it.'},files=[('bdaci_file[]',('conduct.pdf',b'%PDF-1.4\n%code of conduct\n','application/pdf'))])
sd=php('$d=get_posts(array("post_type"=>"attachment","post_status"=>"inherit","numberposts"=>1,"orderby"=>"ID","order"=>"DESC","bdaci_pa_all"=>true,"suppress_filters"=>true)); echo $d[0]->ID;').strip()
check('upload saved the sign-off request and statement (tags stripped)', php(f'echo (int) BDACI_PA_Signoffs::doc_needs({sd}), "|", BDACI_PA_Signoffs::doc_statement({sd});').strip()=='1|I have read the Code of Conduct and agree to follow it.')
r=s4.get(P+'/?manage=docs'); check('document list shows sign-off count', re.search(r'Sign-off: 0 of \d+ signed', r.text) is not None)
r=sb.get(P+'/')
check('Home to-do lists the document to sign', 'Code of Conduct 2027' in r.text and 'Read the document and sign off' in r.text)
m=re.search(r'<a [^>]*data-view="'+sd+r'"[^>]*>', r.text); tag=m.group(0) if m else ''
check('document link opens in the viewer with sign-off details', 'data-type="pdf"' in tag and 'data-sign="1"' in tag and 'data-statement="I have read the Code of Conduct' in tag and 'download=1' in tag and 'target="_blank"' in tag, tag)
check('viewer data and signature fields on the page', 'window.bpView=' in r.text and '"docsign"' in r.text and 'sig-pad' in r.text)
def docsign(ses, data):
    h=ses.get(P+'/').text; d={'action':'bdaci_pa_portal','do':'docsign','_bdaci_nonce':re.search(r'"docsign":"([0-9a-f]+)"',h).group(1),'doc':sd}; d.update(data)
    return ses.post(AP,data=d,headers={'Referer':P+'/'})
signed=lambda: php(f'echo BDACI_PA_Signoffs::doc_status({sd},{bid})["signed"] ? "y":"n";').strip()
r=docsign(sb,{'ack':'1','sig_how':'typed','sig_name':'Bea Board'}); check('cannot sign before opening the document', 'Open the document before signing off' in r.text and signed()=='n')
sb.get(B+f'/?bdaci_doc={sd}')
check('opening it is recorded for the sign-off', php(f'echo BDACI_PA_Signoffs::doc_status({sd},{bid})["opened"] ? "y":"n";').strip()=='y')
r=docsign(sb,{'sig_how':'typed','sig_name':'Bea Board'}); check('confirm box required', 'Tick the box to confirm' in r.text and signed()=='n')
r=docsign(sb,{'ack':'1','sig_how':'typed','sig_name':'B'}); check('typed signature needs a name', 'Type your full name as your signature' in r.text and signed()=='n')
r=docsign(sb,{'ack':'1','sig_how':'drawn','sig_img':'data:image/png;base64,'+base64.b64encode(b'<svg onload=alert(1)>'*20).decode()}); check('fake drawn signature refused', 'Draw your signature' in r.text and signed()=='n')
r=docsign(sb,{'ack':'1','sig_how':'drawn','sig_img':'data:image/svg+xml;base64,PHN2Zz4='}); check('non-PNG signature refused', 'Draw your signature' in r.text and signed()=='n')
r=docsign(s2,{'ack':'1','sig_how':'typed','sig_name':'Eddie Edu'}); check('someone who cannot open it cannot sign it', 'does not need your sign-off' in r.text)
pngsig=png_b64()
r=docsign(sb,{'ack':'1','sig_how':'drawn','sig_img':pngsig,'sig_name':'<script>alert(1)</script>Bea'})
check('drawn signature accepted', 'Signed off on &quot;Code of Conduct 2027&quot;' in r.text or 'Signed off on "Code of Conduct 2027"' in r.text, re.findall(r'notice-bar[^>]*>([^<]*)', r.text))
det=json.loads(php(f'echo wp_json_encode(BDACI_PA_Signoffs::doc_status({sd},{bid})["detail"]);').strip())
check('signature stored with statement, time and IP', det.get('how')=='drawn' and det.get('img','').startswith('data:image/png;base64,') and det.get('statement','').startswith('I have read the Code of Conduct') and det.get('ip') and '<script' not in det.get('name',''), {k:(v[:40] if isinstance(v,str) else v) for k,v in det.items()})
r=docsign(sb,{'ack':'1','sig_how':'typed','sig_name':'Bea Board'}); check('cannot sign twice', 'already signed off' in r.text)
ml=[json.loads(l) for l in open(WP+'/wp-content/mail.log')]
check('confirmation emailed with signature line', any(l['to']=='board@example.org' and 'Code of Conduct 2027' in l['subject'] and 'Signature: drawn by' in l['message'] for l in ml[-3:]))
r=sb.get(P+'/')
todo=(re.search(r'<ul class="list todo">.*?</ul>', r.text, re.S) or re.search('x','x')).group(0)
check('Home to-do cleared after signing', 'Code of Conduct 2027' not in todo)
m=re.search(r'<a [^>]*data-view="'+sd+r'"[^>]*>', sb.get(P+'/board-policies/').text if sb.get(P+'/board-policies/').status_code==200 else r.text)
tag=m.group(0) if m else ''
check('signed document shows Signed and a receipt link in the viewer', 'data-signed=' in tag and 'data-receipt=' in tag and 'data-sign="1"' not in tag, tag[:300])
rc=re.search(r'data-receipt="([^"]+)"', tag)
r=sb.get(rc.group(1).replace('&amp;','&').replace('&#038;','&')) if rc else None
check('receipt shows the drawn signature and statement', r is not None and 'class="sig-img' in r.text and 'Code of Conduct 2027' in r.text and 'I have read the Code of Conduct' in r.text)
r=s4.get(P+'/?manage=signoffs&pack=doc')
check('audit trail Document sign-offs tab', 'Document sign-offs' in r.text and f'id="doc-{sd}"' in r.text and 'Bea Board' in r.text and 'class="sig-img sig-sm"' in r.text and 'Not signed' in r.text and '<script>alert' not in r.text)
check('audit trail document link opens in the viewer', f'data-view="{sd}"' in r.text)
n=fnonce_with(r.text,'bdaci_pa_signoff_admin','value="doc_remind"')
before=len(open(WP+'/wp-content/mail.log').read().splitlines())
r=s4.post(AP,data={'action':'bdaci_pa_signoff_admin','_wpnonce':n,'_bdaci_front':'1','pack':'doc','doc':sd,'do':'doc_remind'})
after=open(WP+'/wp-content/mail.log').read().splitlines()[before:]
check('reminder emails only people who have not signed', 'Reminder' in r.text and after and all('board@example.org' not in l for l in after) and all('Code of Conduct 2027' in l for l in after), len(after))
r=sb.post(AP,data={'action':'bdaci_pa_signoff_admin','_wpnonce':n,'pack':'doc','doc':sd,'do':'doc_remind'}); check('members cannot send reminders', 'Reminder' not in r.text or r.status_code==403)
h=s4.get(P+'/?manage=signoffs&pack=doc').text.replace('&amp;','&').replace('&#038;','&')
c=s4.get(re.search(r'href="([^"]*bdaci_pa_signoff_export&format=csv&pack=doc[^"]*)"',h).group(1))
check('document sign-off CSV has signature column', 'Signature' in c.text and 'drawn by Bea Board' in c.text and 'Not signed' in c.text, c.text[:400])
p=s4.get(re.search(r'href="([^"]*bdaci_pa_signoff_export&format=print&pack=doc[^"]*)"',h).group(1))
check('document sign-off printable page', 'Document sign-offs' in p.text and 'class="sig-img' in p.text)
c=s4.get(B+'/wp-admin/admin-post.php?action=bdaci_pa_signoff_export&pack=orientation&format=csv&_wpnonce='+re.search(r'_wpnonce=([0-9a-f]+)',re.search(r'bdaci_pa_signoff_export&format=csv&pack=doc[^"]*',h).group(0)).group(1))
check('pack CSV has a signature column', c.text.lstrip('\ufeff').startswith('Sign-off,Date,Time,Name,Email,Event,Document,Signature'), c.text[:200])
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-docs'); check('wp-admin screens load the viewer too', 'assets/portal.js' in r.text and 'window.bpView=' in r.text)
def doc_edit2(data):
    h=s4.get(P+'/?manage=docs').text; n=fnonce_with(h,'bdaci_pa_doc_edit',f'name="id" value="{sd}"')
    base={'action':'bdaci_pa_doc_edit','_wpnonce':n,'_bdaci_front':'1','id':sd,'do':'save','title':'Code of Conduct 2027','doc_date':today,'sections_sent':'1','sections[]':['policies'],'who[]':['board']}
    base.update(data); return s4.post(AP,data=base)
r=doc_edit2({'ask_sign':'1','sign_statement':''}); check('edit keeps sign-off and resets statement to default', php(f'echo (int) BDACI_PA_Signoffs::doc_needs({sd}), "|", BDACI_PA_Signoffs::doc_statement({sd});').strip()=='1|I have read and understood "Code of Conduct 2027".')
r=doc_edit2({}); check('edit can turn the sign-off request off', 'Sign-off no longer asked for' in r.text and php(f'echo (int) BDACI_PA_Signoffs::doc_needs({sd});').strip()=='0')
check('signatures kept after turning it off (audit)', signed()=='y')
r=sb.get(P+'/'); m=re.search(r'<a [^>]*data-view="'+sd+r'"[^>]*>', r.text)
check('no sign-off asked once turned off', not m or 'data-sign=' not in m.group(0))
r=sb.get(P+'/new-director-orientation/'); check('viewer on sign-off page lists pack documents', 'data-so-open' in r.text and 'data-view=' in r.text)
h=s4.get(P+'/?manage=docs').text; n=fnonce_with(h,'bdaci_pa_doc_edit',f'name="id" value="{sd}"'); s4.post(AP,data={'action':'bdaci_pa_doc_edit','_wpnonce':n,'_bdaci_front':'1','id':sd,'do':'delete'})

# ======================= v2.12 remember browser, saved signature, Activity Log page, upload titles =======================
import time as _t
TE='trust@example.org'; TP='TessPass!2345xyz'
php('$e="'+TE+'"; $u=get_user_by("email",$e); if(!$u){ $uid=wp_insert_user(array("user_login"=>"tess","user_email"=>$e,"user_pass"=>"'+TP+'","display_name"=>"Tess Trust","first_name"=>"Tess","last_name"=>"Trust","role"=>"")); } else { $uid=$u->ID; wp_set_password("'+TP+'",$uid); } $r=BDACI_PA_Members::get_by_email($e); if(!$r){ $id=BDACI_PA_Members::add($e,"Tess Trust",array("board")); } else { $id=$r->id; } BDACI_PA_Members::update($id,array("user_id"=>$uid,"status"=>"active","roles"=>array("board"))); delete_user_meta($uid,"_bdaci_pa_trusted"); delete_user_meta($uid,"_bdaci_pa_saved_sig"); delete_option("bdaci_pa_log_roles"); $s=BDACI_PA_Settings::all(); $s["trust_days"]=30; update_option("bdaci_pa_settings",$s);')
tid=php('echo get_user_by("email","'+TE+'")->ID;').strip()
def codes_sent(to): return sum(1 for l in open(WP+'/wp-content/mail.log') if json.loads(l)['to']==to and 'verification code' in json.loads(l)['subject'])
def tlogin(ses, trust=None):
    r=login_pw(ses, TE, TP)
    if 'name="code"' not in r.text: return r, False
    d={'code':last_code(TE),'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')}
    if trust: d['trust_device']='1'
    return ses.post(L,data=d,allow_redirects=False), True
def browser_with(cookie):
    n=requests.Session()
    if cookie: n.cookies.set('bdaci_pa_trust', cookie)
    return n
ta=requests.Session(); r=login_pw(ta, TE, TP)
check('code step offers "Remember this browser for 30 days", ticked', re.search(r'<input type="checkbox" name="trust_device" value="1" checked>', r.text) is not None and 'Remember this browser for 30 days' in r.text and 'shared or public computer' in r.text)
r=ta.post(L,data={'code':last_code(TE),'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code'),'trust_device':'1'},allow_redirects=False)
ck=ta.cookies.get('bdaci_pa_trust') or ''
check('correct code + Remember sets the signed browser cookie', r.status_code==302 and len(ck.split('.'))==4 and ck.split('.')[0]==tid, ck[:30])
check('remembered for 30 days', ck and abs(int(ck.split('.')[2])-(_t.time()+30*86400))<300)
check('cookie is HttpOnly', any(c.name=='bdaci_pa_trust' and c.has_nonstandard_attr('HttpOnly') for c in ta.cookies))
check('remembered browser listed for the person', php('echo count(BDACI_PA_Trust::devices('+tid+'));').strip()=='1')
check('device_trusted logged', 'device_trusted' in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 3"));'))
n0=codes_sent(TE); tb=browser_with(ck); r,asked=tlogin(tb)
check('same browser later: signed in without a code', not asked and r.status_code==302 and codes_sent(TE)==n0, (r.status_code, asked))
check('...and lands in the portal', 'Tess Trust' in tb.get(P+'/').text)
check('skipped code logged as remembered browser', 'code_skipped_trusted' in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 3"));'))
r,asked=tlogin(requests.Session()); check('another browser still asks for the code', asked)
parts=ck.split("."); bb=browser_with('.'.join([parts[0],parts[1],str(int(parts[2])+86400*60),parts[3]])); r,asked=tlogin(bb); check('tampered expiry ignored (code asked)', asked)
bb=browser_with('.'.join([parts[0],'A'*32,parts[2],parts[3]])); r,asked=tlogin(bb); check('tampered device ignored (code asked)', asked)
r=login_pw(browser_with(ck),'board@example.org','BoardPass!2345xyz'); check("one person's remembered browser does not skip the code for someone else", 'name="code"' in r.text)
r=login_pw(browser_with(ck),TE,'wrong-password'); check('remembered browser still needs the right password', 'incorrect' in r.text)
r=login_pw(ta,TE,TP); r=ta.post(L,data={'code':last_code(TE),'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')},allow_redirects=False) if 'name="code"' in r.text else r
# Password change ends it.
php('wp_set_password("'+TP+'",'+tid+');'); r,asked=tlogin(browser_with(ck)); check('password change ends remembered browsers', asked)
r,asked=tlogin(tc:=requests.Session(), trust=True); ck=tc.cookies.get('bdaci_pa_trust') or ''
php('$r=BDACI_PA_Members::get_by_email("'+TE+'"); BDACI_PA_Members::update($r->id,array("status"=>"revoked")); BDACI_PA_Members::update($r->id,array("status"=>"active"));')
check('revoking access clears remembered browsers', php('echo count(BDACI_PA_Trust::devices('+tid+'));').strip()=='0')
r,asked=tlogin(browser_with(ck)); check('...so the code is asked again after access is restored', asked)
# Trust turned off in Settings.
php('$s=BDACI_PA_Settings::all(); $s["trust_days"]=0; update_option("bdaci_pa_settings",$s);')
r=login_pw(requests.Session(), TE, TP); check('Settings 0 days: no Remember box', 'name="code"' in r.text and 'trust_device' not in r.text)
php('$s=BDACI_PA_Settings::all(); $s["trust_days"]=30; update_option("bdaci_pa_settings",$s);')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings'); check('Settings has "Remember a browser for (days)"', 'name="trust_days"' in r.text and 'value="30"' in r.text)
# Sign out of all devices (from My profile).
t1=requests.Session(); tlogin(t1, trust=True); t2=requests.Session(); tlogin(t2)
r=t1.get(P+'/my-profile/')
check('My profile shows Sign-in & security with this browser remembered', 'Sign-in &amp; security' in r.text and 'Remembered' in r.text and 'Forget this browser' in r.text and 'Sign out of all devices' in r.text, r.status_code)
r=portal_post(t1, r.text, 'security', {'mode':'everywhere'})
check('Sign out of all devices returns to sign-in with a message', 'signed out on all your devices' in r.text, r.url)
check('...other sessions are signed out', t2.get(P+'/', allow_redirects=False).status_code==302)
check('...this session is signed out', t1.get(P+'/', allow_redirects=False).status_code==302)
check('...remembered browsers cleared and logged', php('echo count(BDACI_PA_Trust::devices('+tid+'));').strip()=='0' and 'signed_out_everywhere' in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 4"));'))
# Forget this browser.
t1=requests.Session(); tlogin(t1, trust=True); h=t1.get(P+'/my-profile/').text
fn=re.search(r'name="mode" value="forget"', h) is not None
r=t1.post(AP,data={'action':'bdaci_pa_portal','do':'security','mode':'forget','_bdaci_nonce':nonce(h,'security')},headers={'Referer':P+'/my-profile/'})
check('Forget this browser', fn and 'no longer remembered' in r.text and php('echo count(BDACI_PA_Trust::devices('+tid+'));').strip()=='0')
# Admin: Sign out of all devices on Authorized Users.
t1=requests.Session(); tlogin(t1, trust=True)
h=s4.get(P+'/?manage=users').text; rid=php('echo BDACI_PA_Members::get_by_email("'+TE+'")->id;').strip()
check('Authorized Users offers Sign out of all devices', 'Sign out of all devices' in h)
n=fnonce_with(h,'bdaci_pa_member_action',f'name="id" value="{rid}"><input type="hidden" name="do" value="signout_all"')
r=s4.post(AP,data={'action':'bdaci_pa_member_action','_wpnonce':n,'_bdaci_front':'1','id':rid,'do':'signout_all'})
check('admin signs a person out everywhere', 'signed out on every device' in r.text and t1.get(P+'/', allow_redirects=False).status_code==302 and php('echo count(BDACI_PA_Trust::devices('+tid+'));').strip()=='0', re.findall(r'notice-bar[^>]*>([^<]*)', r.text))
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal'); check('wp-admin Authorized Users has it too', 'value="signout_all"' in r.text)
r=sb.post(AP,data={'action':'bdaci_pa_member_action','_wpnonce':n,'id':rid,'do':'signout_all'}); check('members cannot sign others out', r.status_code==403 or 'permission' in r.text)

# --- Saved signature
tt=requests.Session(); tlogin(tt)
def mkdoc(title):
    h=s4.get(P+'/?manage=docs').text; n=fnonce(h,'bdaci_pa_doc_upload')
    s4.post(AP,data={'action':'bdaci_pa_doc_upload','_wpnonce':n,'_bdaci_front':'1','title':title,'doc_date':today,'sections[]':['policies'],'sections_sent':'1','who[]':['board'],'ask_sign':'1','sign_statement':''},files=[('bdaci_file[]',(title.replace(' ','-')+'.pdf',b'%PDF-1.4\n%'+title.encode()+b'\n','application/pdf'))])
    return php('$d=get_posts(array("post_type"=>"attachment","post_status"=>"inherit","numberposts"=>1,"orderby"=>"ID","order"=>"DESC","bdaci_pa_all"=>true,"suppress_filters"=>true)); echo $d[0]->ID;').strip()
def tsign(doc, data):
    h=tt.get(P+'/').text; tt.get(B+f'/?bdaci_doc={doc}')
    d={'action':'bdaci_pa_portal','do':'docsign','_bdaci_nonce':re.search(r'"docsign":"([0-9a-f]+)"',h).group(1),'doc':doc,'ack':'1'}; d.update(data)
    return tt.post(AP,data=d,headers={'Referer':P+'/'})
d1=mkdoc('Saved Sig Policy A'); d2=mkdoc('Saved Sig Policy B'); d3=mkdoc('Saved Sig Policy C'); d4=mkdoc('Saved Sig Policy D')
h=tt.get(P+'/').text.replace('\\"','"')
check('sign-off form offers "Save this signature for next time"', 'name="sig_save"' in h and 'Save this signature for next time' in h and 'data-sig-mode="saved"' not in h)
r=tsign(d1,{'sig_how':'typed','sig_name':'Tess T. Trust','sig_save':'1'})
sv=json.loads(php('echo wp_json_encode(get_user_meta('+tid+',"_bdaci_pa_saved_sig",true));').strip() or 'null')
check('typed signature saved for next time', sv and sv.get('how')=='typed' and sv.get('name')=='Tess T. Trust', sv)
h=tt.get(P+'/').text
check('next time the saved signature is ready (default tab)', 'data-sig-mode=\\"saved\\" aria-pressed=\\"true\\"' in h or 'data-sig-mode="saved" aria-pressed="true"' in h, re.findall(r'data-sig-mode[^ ]* aria-pressed[^ >]*', h)[:3])
check('...with Change and Delete', 'data-sig-change' in h and 'data-sig-forget' in h and 'Tess T. Trust' in h)
check('...and the save box offers to replace it', 'Replace my saved signature with this one' in h)
r=tsign(d2,{'sig_how':'saved'})
det=json.loads(php(f'echo wp_json_encode(BDACI_PA_Signoffs::doc_status({d2},{tid})["detail"]);').strip())
check('signing with the saved signature is recorded in full in the audit trail', det.get('how')=='typed' and det.get('name')=='Tess T. Trust' and det.get('saved')==1 and det.get('statement') and det.get('ip'), det)
r=s4.get(P+'/?manage=signoffs&pack=doc'); check('audit trail shows it', f'id="doc-{d2}"' in r.text and 'Tess T. Trust' in r.text)
r=tsign(d3,{'sig_how':'drawn','sig_img':pngsig,'sig_save':'1'})
sv=json.loads(php('echo wp_json_encode(get_user_meta('+tid+',"_bdaci_pa_saved_sig",true));').strip() or 'null')
check('drawn signature can replace the saved one', sv and sv.get('how')=='drawn' and sv.get('img','').startswith('data:image/png;base64,'))
h=tt.get(P+'/my-profile/').text; check('My profile shows the saved signature', 'My saved signature' in h and 'class="sig-img' in h and 'Delete saved signature' in h)
check('saved signature is private (not on another member\'s pages)', sv.get('img','')[:200] not in sb.get(P+'/').text)
r=tt.post(AP,data={'action':'bdaci_pa_portal','do':'sigdelete','_bdaci_nonce':re.search(r'name="do" value="sigdelete"><input type="hidden" name="_bdaci_nonce"[^>]*value="([^"]+)"',h).group(1) if re.search(r'name="do" value="sigdelete"><input type="hidden" name="_bdaci_nonce"[^>]*value="([^"]+)"',h) else nonce(h,'sigdelete')},headers={'Referer':P+'/my-profile/'})
check('saved signature can be deleted', 'saved signature was deleted' in r.text and php('echo get_user_meta('+tid+',"_bdaci_pa_saved_sig",true) ? "y":"n";').strip()=='n')
check('past sign-offs kept after deleting it', php(f'echo BDACI_PA_Signoffs::doc_status({d3},{tid})["signed"] ? "y":"n";').strip()=='y')
r=tsign(d4,{'sig_how':'saved'}); check('saved signature cannot be used after deleting it', 'saved signature was deleted' in r.text and php(f'echo BDACI_PA_Signoffs::doc_status({d4},{tid})["signed"] ? "y":"n";').strip()=='n')
check('saving and deleting are logged', all(e in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 12"));') for e in ['signature_saved','signature_deleted']))
r=requests.post(AP,data={'action':'bdaci_pa_portal','do':'sigdelete','_bdaci_nonce':'x'}); check('signed-out visitors cannot touch signatures', r.status_code in (400,403,302,200) and 'deleted' not in r.text)

# --- Activity Log page in the portal
r=s4.get(P+'/?manage=log')
check('Activity Log opens inside the portal', r.status_code==200 and 'class="log-table' in r.text and '<h1>Activity Log</h1>' in r.text)
side=(re.search(r'<nav class="side".*?</nav>', r.text, re.S) or re.search('x','x')).group(0)
check('side menu links to the portal Activity Log, not wp-admin', 'manage=log' in side and 'page=bdaci-portal-log' not in side and 'aria-current="page">Activity Log' in side)
check('no link to wp-admin on the page', 'page=bdaci-portal-log' not in r.text and '/wp-admin/admin.php' not in re.sub(r'<script.*?</script>','',r.text,flags=re.S))
check('breadcrumb and location shown', 'Where this page is' in r.text and re.search(r'Portal admin</[^>]+>\s*(<[^>]+>\s*)*Activity Log', r.text) is not None)
check('filters: search, dates, type tabs and CSV', 'name="q"' in r.text and 'name="from"' in r.text and 'name="to"' in r.text and 'data-type="signin"' in r.text and 'data-log-export' in r.text)
check('plain-language events with times', 'Signed in on a remembered browser' in r.text and re.search(r'\d{1,2}:\d{2} [AP]M', r.text) is not None)
r=s4.get(P+'/?manage=log&type=signin'); evs=set(re.findall(r'<tr data-event="([a-z_]+)"', r.text))
check('type tab filters (Sign-ins)', evs and evs <= {'login_success','code_sent','code_skipped_trusted','device_trusted','device_forgotten'}, evs)
r=s4.get(P+'/?manage=log&q='+TE); rows=re.findall(r'<tr data-event=.*?</tr>', r.text, re.S)
check('search by email', rows and all(TE in x or 'Tess Trust' in x for x in rows), len(rows))
r=s4.get(P+'/?manage=log&q=remembered+browser'); evs=set(re.findall(r'<tr data-event="([a-z_]+)"', r.text)); check('search matches plain-language names', 'code_skipped_trusted' in evs, evs)
r=s4.get(P+'/?manage=log&from=2099-01-01'); check('date range filters', 'Nothing matches these filters' in r.text)
r=s4.get(P+'/?manage=log&q=%3Cscript%3Ealert(1)%3C/script%3E'); check('search text is escaped', '<script>alert(1)</script>' not in r.text)
php('BDACI_PA_Log::add("support_message","x@example.org",0,"=HYPERLINK(\\"http://evil\\")");')
r=s4.get(P+'/?manage=log&type=signin&q='+TE); lk=re.search(r'href="([^"]*export=csv[^"]*)"', r.text).group(1).replace('&amp;','&').replace('&#038;','&')
c=s4.get(lk)
check('CSV export of the filtered list', c.headers.get('Content-Type','').startswith('text/csv') and c.text.lstrip('\ufeff').splitlines()[0].replace('"','')=='Date,Time,What happened,Event code,Person,Email,Details,IP address' and TE in c.text and 'support_message' not in c.text, c.text[:200])
c=s4.get(P+'/?manage=log&export=csv&_lognonce='+re.search(r'_lognonce=([0-9a-f]+)',lk).group(1)+'&q=HYPERLINK'); check('CSV neutralises spreadsheet formulas', "'=HYPERLINK" in c.text, c.text[-200:])
c=s4.get(P+'/?manage=log&export=csv'); check('CSV needs a valid link', c.status_code==403)
r=s4.get(P+'/?manage=log'); nn=re.findall(r'class="tabnum">(\d+)</span>', r.text)
php('global $wpdb; for($i=0;$i<60;$i++){ BDACI_PA_Log::add("rsvp","pager@example.org",0,"p".$i); }')
r=s4.get(P+'/?manage=log&q=pager@example.org'); check('pages of 50 with Older link', len(re.findall(r'<tr data-event=', r.text))==50 and 'Older' in r.text and 'Page 1 of 2' in r.text)
r=s4.get(P+'/?manage=log&q=pager@example.org&pg=2'); check('page 2', len(re.findall(r'<tr data-event=', r.text))==10 and 'Newer' in r.text)
# Who can see it
r=sb.get(P+'/?manage=log'); side=(re.search(r'<nav class="side".*?</nav>', r.text, re.S) or re.search('x','x')).group(0)
check('Board Member cannot see it by default', 'class="log-table' not in r.text and 'Activity Log' not in side)
r=s4.get(P+'/?manage=log'); check('admins see Who can see this page', 'id="log-access"' in r.text and 'name="log_roles[]" value="board"' in r.text)
ln=re.search(r'name="_lognonce" value="([^"]+)"', r.text).group(1)
r=sb.post(P+'/?manage=log',data={'bdaci_log_access':'1','_lognonce':ln,'log_roles[]':['board']}); check('members cannot change who sees it', r.status_code==403 and php('echo implode(",",BDACI_PA_Activity::allowed_roles());').strip()=='')
r=s4.post(P+'/?manage=log',data={'bdaci_log_access':'1','_lognonce':ln,'log_roles[]':['board','admin','x']})
check('admin allows Board Members', 'Saved who can see the Activity Log' in r.text and php('echo implode(",",BDACI_PA_Activity::allowed_roles());').strip()=='board')
r=sb.get(P+'/?manage=log'); side=(re.search(r'<nav class="side".*?</nav>', r.text, re.S) or re.search('x','x')).group(0)
check('allowed Board Member sees it under Records', 'class="log-table' in r.text and 'Records' in side and 'manage=log' in side and 'id="log-access"' not in r.text)
r=s2.get(P+'/?manage=log'); check('Education member still cannot', 'class="log-table' not in r.text)
r=s4.post(P+'/?manage=log',data={'bdaci_log_access':'1','_lognonce':ln}); check('back to admins only', php('echo implode(",",BDACI_PA_Activity::allowed_roles());').strip()=='')
r=sb.get(P+'/?manage=log&export=csv&_lognonce=x'); check('Board Member cannot export once removed', r.status_code==403)
r=requests.get(P+'/?manage=log', allow_redirects=False); check('signed-out visitors are sent to sign in', r.status_code==302 and 'portal-login' in r.headers.get('Location',''))
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-log'); check('wp-admin Activity Log uses the same page and points to the portal', 'class="log-table' in r.text and 'Open it in the portal' in r.text)

# --- Upload titles from file names
h=s4.get(P+'/?manage=docs').text; n=fnonce(h,'bdaci_pa_doc_upload')
check('upload help explains titles come from file names', 'Filled in from the file name' in h)
def up(files, data=None):
    h=s4.get(P+'/?manage=docs').text; n=fnonce(h,'bdaci_pa_doc_upload')
    d={'action':'bdaci_pa_doc_upload','_wpnonce':n,'_bdaci_front':'1','doc_date':today,'sections[]':['policies'],'sections_sent':'1','who[]':['board']}; d.update(data or {})
    s4.post(AP,data=d,files=[('bdaci_file[]',(f,b'%PDF-1.4\n%'+f.encode()+b'\n','application/pdf')) for f in files])
    return php('$d=get_posts(array("post_type"=>"attachment","post_status"=>"inherit","numberposts"=>'+str(len(files))+',"orderby"=>"ID","order"=>"DESC","bdaci_pa_all"=>true,"suppress_filters"=>true)); echo wp_json_encode(array_reverse(wp_list_pluck($d,"post_title")));').strip()
t=json.loads(up(['Board-Minutes_Nov-2026.pdf'],{'title':''}))
check('one file, no title typed: "Board-Minutes_Nov-2026.pdf" becomes "Board Minutes Nov 2026"', t==['Board Minutes Nov 2026'], t)
t=json.loads(up(['Board-Minutes_Nov-2026.pdf'],{'title':'My Own Title'})); check('a typed title is kept', t==['My Own Title'], t)
t=json.loads(up(['Agenda_Jan-2027.pdf','Finance-Report_2026-11-30.pdf'],{'titles[]':['January Agenda','']}))
check('several files: each gets its own title (blank ones from the file name, dates kept)', t==['January Agenda','Finance Report 2026-11-30'], t)

# ======================= v2.13 meeting invites by email =======================
def mails():
    return [json.loads(l) for l in open(WP+'/wp-content/mail.log')]
def new_mails(n0):
    return mails()[n0:]
def fresh(email, pw):
    ses=requests.Session(); r=login_pw(ses,email,pw); ses.post(L,data={'code':last_code(email),'bdaci_step':'code','_bdaci_nonce':nonce(r.text,'code')}); return ses
def ics(m): return (m.get('files') or {}).get('invite.ics') or (m.get('files') or {}).get('cancel.ics') or ''
def notice(t): return ' '.join(re.findall(r'class="notice-bar[^"]*"[^>]*>([^<]*)', t))
sbi=fresh('board@example.org','BoardPass!2345xyz'); sfi=fresh('fin@example.org','FinPass!2345xyz')
fin_id=int(php('echo get_user_by("email","fin@example.org")->ID;').strip()); bea_id=int(php('echo get_user_by("email","board@example.org")->ID;').strip())
board_people=json.loads(php('$m=(object)["grp"=>"board","invite_roles"=>"board","invite_users"=>""]; echo wp_json_encode(array_values(array_map(function($u){return $u->user_email;}, BDACI_PA_Invites::recipients($m))));').strip().splitlines()[-1])
check('board members found for invites', 'board@example.org' in board_people and 'fin@example.org' not in board_people, board_people)
di=(datetime.date.today()+datetime.timedelta(days=9)).isoformat()
h=s4.get(P+'/?manage=meetings').text
check('meeting form has Who is invited, roles, people and Send invites now (on)', 'Who is invited' in h and 'name="invite_roles[]" value="board" checked' in h and 'name="invite_roles[]" value="committee"' in h and 'name="invite_roles[]" value="finance"' in h and 'name="invite_users[]" value="%d"'%fin_id in h and re.search(r'name="send_invites" value="1" checked', h) is not None)
n=fnonce(h,'bdaci_pa_meeting_save')
base={'action':'bdaci_pa_meeting_save','_wpnonce':n,'_bdaci_front':'1','grp':'board','title':'E2E Invite Meeting','date':di,'start':'18:00','end':'20:00','location':'BDACI Boardroom, Brockville','video_url':'https://teams.microsoft.com/l/e2e','notes':'1. Welcome\n2. Budget; 2027','invite_form':'1','invite_roles[]':['board'],'invite_users[]':[str(fin_id)],'send_invites':'1'}
n0=len(mails()); r=s4.post(AP,data=base)
imid=int(php('global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title=\'E2E Invite Meeting\' ORDER BY id DESC");').strip())
sent=new_mails(n0); base['id']=str(imid)
check('saving sends one invite per person (board + Fin individually)', sorted(m['to'] for m in sent)==sorted(board_people+['fin@example.org']), [m['to'] for m in sent])
check('admin is told how many invites went out and lands on the meeting page', ('Invites sent to %d people'%(len(board_people)+1)) in notice(r.text) and 'Invites &amp; replies' in r.text and 'replies=%d'%imid in r.url, (notice(r.text), r.url))
bm=[m for m in sent if m['to']=='board@example.org'][0]
check('subject reads like Outlook', bm['subject'].startswith('Invitation: E2E Invite Meeting @ ') and '6:00 PM' in bm['subject'], bm['subject'])
check('HTML email with BDACI blue-to-green header', 'Content-Type: text/html; charset=UTF-8' in bm['headers'] and 'linear-gradient(90deg,#0093CC,#7AC143)' in bm['message'] and 'logo-full.png' in bm['message'])
check('email shows title, date, time with time zone, place, online link, agenda', all(x in bm['message'] for x in ['E2E Invite Meeting','6:00 pm – 8:00 pm UTC','BDACI Boardroom, Brockville','https://teams.microsoft.com/l/e2e','Join the video call','Budget; 2027']), re.findall(r'Time</td><td[^>]*>([^<]*)', bm['message']))
check('email links to the meeting documents in the portal', ('ev=%d'%imid) in bm['message'] and 'Open the meeting documents in the portal' in bm['message'])
check('email has Accept, Maybe and Decline buttons with signed links', len(re.findall(r'\?bdaci_invite=\d+\.[amd]\.\d+\.[a-f0-9]{32}', bm['message']))==3 and all('>%s</a>'%x in bm['message'] for x in ['Accept','Maybe','Decline']))
check('Reply-To is the organizer', any(h_.startswith('Reply-To: BDACI <') for h_ in bm['headers']), bm['headers'])
I=ics(bm); U=re.search(r'UID:(\S+)', I)
check('calendar invite attached: METHOD:REQUEST, UID, SEQUENCE:0, times in UTC', 'METHOD:REQUEST' in I and U and 'SEQUENCE:0' in I and ('DTSTART:'+di.replace('-','')+'T180000Z') in I and ('DTEND:'+di.replace('-','')+'T200000Z') in I, I[:400])
check('calendar invite: organizer, attendee with RSVP, location, agenda escaped', 'ORGANIZER;CN="BDACI":mailto:' in I and 'mailto:board@example.org' in I.replace('\r\n ','') and 'RSVP=TRUE' in I.replace('\r\n ','') and 'LOCATION:BDACI Boardroom\\, Brockville' in I and 'Budget\; 2027' in I.replace('\r\n ',''))
check('calendar file uses CRLF and folds lines at 75 octets', '\r\n' in I and all(len(x.encode())<=75 for x in I.split('\r\n')))
uid0=U.group(1) if U else ''
check('every invite for this meeting has the same UID', all(('UID:'+uid0) in ics(m) for m in sent))
check('Education member was not invited', all(m['to']!='cal@example.org' for m in sent))
mime=php('require_once ABSPATH.WPINC."/PHPMailer/PHPMailer.php"; require_once ABSPATH.WPINC."/PHPMailer/Exception.php"; $m=BDACI_PA_Meetings::get(%d); $u=get_userdata(%d); $rows=BDACI_PA_Invites::rows($m->id); $mail=BDACI_PA_Invites::compose($m,$u,"invite",$rows[$u->ID]); $p=new PHPMailer\\PHPMailer\\PHPMailer(true); $p->setFrom("portal@example.org"); $p->addAddress($u->user_email); $p->Subject=$mail["subject"]; $p->isHTML(true); $p->Body=$mail["html"]; $r=new ReflectionProperty("BDACI_PA_Invites","sending"); $r->setAccessible(true); $r->setValue(null,["ics"=>$mail["ics"],"method"=>"REQUEST","text"=>$mail["text"]]); BDACI_PA_Invites::phpmailer($p); $p->preSend(); echo $p->getSentMIMEMessage();'%(imid,bea_id))
check('real mail (PHPMailer): plain text + HTML + text/calendar;method=REQUEST + invite.ics attachment', 'multipart/alternative' in mime and 'Content-Type: text/plain' in mime and 'Content-Type: text/html' in mime and 'Content-Type: text/calendar; method=REQUEST' in mime and 'filename=invite.ics' in mime)
txt=php('$m=BDACI_PA_Meetings::get(%d); $u=get_userdata(%d); $rows=BDACI_PA_Invites::rows($m->id); echo BDACI_PA_Invites::compose($m,$u,"invite",$rows[$u->ID])["text"];'%(imid,bea_id))
check('plain-text version has the details and the three reply links', 'E2E INVITE MEETING' in txt and 'Time: 6:00 pm – 8:00 pm UTC' in txt and 'Location: BDACI Boardroom, Brockville' in txt and len(re.findall(r'(Accept|Maybe|Decline): http\S+bdaci_invite=',txt))==3, txt[:300])
r=sfi.get(P+'/calendar/?cal='+di[:7]); check('individually invited Finance member sees the Board meeting on the calendar', 'E2E Invite Meeting' in r.text)
# email buttons
links=dict((a, u.replace('&amp;','&').replace('&#038;','&')) for u,a in re.findall(r'href="([^"]*\?bdaci_invite=\d+\.([amd])\.\d+\.[a-f0-9]{32})"', bm['message']))
anon=requests.Session()
r=anon.get(links['a']); check('Accept link opens a confirm page without sign-in (scanners cannot answer)', r.status_code==200 and 'Confirm: Accept' in r.text and 'E2E Invite Meeting' in r.text and not php('echo BDACI_PA_Meetings::rsvp(%d,%d) ? "x":"";'%(imid,bea_id)).strip())
check('confirm page is not indexed or cached', 'noindex' in r.text and 'no-cache' in r.headers.get('Cache-Control','') )
r=anon.post(links['a'],data={'bdaci_invite_go':'1'}); check('confirming records Accepted and shows a confirmation', 'your reply is recorded' in r.text and 'Your reply: Accepted' in r.text)
check('answer stored in the portal, marked as by email', php('$r=BDACI_PA_Meetings::rsvp(%d,%d); echo $r->response,"|",$r->via;'%(imid,bea_id)).strip()=='attending|email')
r=anon.post(links['a'],data={'bdaci_invite_go':'1'}); check('each link works once', 'already used' in r.text and 'Your recorded reply: Accepted' in r.text)
r=anon.post(links['d'],data={'bdaci_invite_go':'1'}); check('Decline link changes the answer', 'Your reply: Declined' in r.text and php('echo BDACI_PA_Meetings::rsvp(%d,%d)->response;'%(imid,bea_id)).strip()=='regrets')
r=anon.get(links['m'][:-4]+'0000'); check('tampered link refused', r.status_code==403 and 'does not work' in r.text)
r=anon.get(B+'/?bdaci_invite=../../etc'); check('junk token refused', r.status_code==403)
check('email answer in the Activity Log', 'invite_response' in php('echo wp_json_encode(wp_list_pluck(BDACI_PA_Log::latest(5),"event"));'))
# admin view
r=s4.get(P+'/?manage=meetings&replies=%d'%imid)
check('admin meeting page lists each invitee with Accepted/Maybe/Declined/No reply', 'Invites &amp; replies' in r.text and 'Declined' in r.text and 'No reply' in r.text and 'by email' in r.text and r.text.count('data-response=')==len(board_people)+1)
check('Resend invite and Send reminder to non-responders buttons', 'Resend invite' in r.text and 'Send reminder to non-responders (%d)'%len(board_people) in r.text)
check('meetings list shows reply counts', ('1 declined · %d no reply'%len(board_people)) in s4.get(P+'/?manage=meetings').text)
r=sbi.get(P+'/calendar/?cal=%s&ev=%d'%(di[:7],imid)); check('members do not see the invite list', 'Send reminder' not in r.text and 'Resend invite' not in r.text)
ni=fnonce(r.text,'bdaci_pa_invite_remind'); r2=sbi.post(AP,data={'action':'bdaci_pa_invite_remind','_wpnonce':'x','id':imid}); check('member cannot send reminders', r2.status_code==403)
h=s4.get(P+'/?manage=meetings&replies=%d'%imid).text
n0=len(mails()); r=s4.post(AP,data={'action':'bdaci_pa_invite_remind','_wpnonce':fnonce(h,'bdaci_pa_invite_remind'),'_bdaci_front':'1','id':imid}); rm=new_mails(n0)
check('reminder goes only to people who have not replied', sorted(m['to'] for m in rm)==sorted([e for e in board_people if e!='board@example.org']+['fin@example.org']) and all(m['subject'].startswith('Reminder, please reply: E2E Invite Meeting') for m in rm), [m['to'] for m in rm])
check('reminder notice', 'Reminders sent to %d people'%len(rm) in notice(r.text), notice(r.text))
h=s4.get(P+'/?manage=meetings&replies=%d'%imid).text
n0=len(mails()); r=s4.post(AP,data={'action':'bdaci_pa_invite_resend','_wpnonce':fnonce(h,'bdaci_pa_invite_resend'),'_bdaci_front':'1','id':imid,'user':fin_id}); rs=new_mails(n0)
check('Resend invite sends one invite again', [m['to'] for m in rs]==['fin@example.org'] and rs[0]['subject'].startswith('Invitation:') and 'SEQUENCE:0' in ics(rs[0]) and 'Invite sent again to Fin Member' in notice(r.text), (notice(r.text), [m['subject'] for m in rs]))
check('send count recorded', php('echo BDACI_PA_Invites::rows(%d)[%d]->sends;'%(imid,fin_id)).strip()=='3')
# saves
n0=len(mails()); r=s4.post(AP,data=base); check('saving with no visible change sends nothing', not new_mails(n0) and 'Nothing that people see changed' in notice(r.text), notice(r.text))
d=dict(base); d['location']='Brockville Library, Room 2'; n0=len(mails()); r=s4.post(AP,data=d); up1=new_mails(n0)
check('changing the place sends an updated invite to everyone', len(up1)==len(board_people)+1 and all(m['subject'].startswith('Updated invitation: E2E Invite Meeting') for m in up1) and 'Updated invites sent to' in notice(r.text), (len(up1), notice(r.text)))
I1=ics([m for m in up1 if m['to']=='board@example.org'][0])
check('updated invite: same UID, SEQUENCE 1, new place', ('UID:'+uid0) in I1 and 'SEQUENCE:1' in I1 and 'Brockville Library' in I1)
check('a new place keeps answers', php('echo BDACI_PA_Meetings::rsvp(%d,%d)->response;'%(imid,bea_id)).strip()=='regrets')
d['start']='17:30'; n0=len(mails()); r=s4.post(AP,data=d); up2=new_mails(n0); I2=ics([m for m in up2 if m['to']=='board@example.org'][0])
check('changing the time sends SEQUENCE 2 with the new time', 'SEQUENCE:2' in I2 and ('DTSTART:'+di.replace('-','')+'T173000Z') in I2 and ('UID:'+uid0) in I2)
check('a new time asks everyone to reply again (like Outlook)', not php('echo BDACI_PA_Meetings::rsvp(%d,%d) ? "x":"";'%(imid,bea_id)).strip())
r=anon.get(links['m']); check('buttons in an out-of-date email say the invite was updated', 'This invite was updated' in r.text)
nl=dict((a, u.replace('&amp;','&').replace('&#038;','&')) for u,a in re.findall(r'href="([^"]*\?bdaci_invite=\d+\.([amd])\.\d+\.[a-f0-9]{32})"', [m for m in up2 if m['to']=='board@example.org'][0]['message']))
r=anon.post(nl['m'],data={'bdaci_invite_go':'1'}); check('buttons in the newest email work', 'Your reply: Maybe' in r.text)
d['invite_users[]']=[]; n0=len(mails()); r=s4.post(AP,data=d); rv=new_mails(n0)
check('taking a person off the list sends them a cancellation', [m['to'] for m in rv]==['fin@example.org'] and rv[0]['subject'].startswith('Cancelled for you:') and 'METHOD:CANCEL' in ics(rv[0]) and 'STATUS:CANCELLED' in ics(rv[0]) and ('UID:'+uid0) in ics(rv[0]), [m['subject'] for m in rv])
r=sfi.get(P+'/calendar/?cal='+di[:7]); check('removed Finance member no longer sees the Board meeting', 'E2E Invite Meeting' not in r.text)
d['title']='E2E Invite Meeting (moved)'; d.pop('send_invites'); n0=len(mails()); r=s4.post(AP,data=d)
check('"Send invites now" off: saved, nothing sent', not new_mails(n0) and 'No invites were sent' in notice(r.text), notice(r.text))
d['send_invites']='1'; d['title']='E2E Invite Meeting'; s4.post(AP,data=d)
# portal RSVP still works and is marked
r=sbi.get(P+'/'); r=portal_post(sbi, sbi.get(P+'/calendar/?cal=%s&ev=%d'%(di[:7],imid)).text, 'rsvp', {'meeting':imid,'response':'attending'})
check('portal RSVP shows as Accepted, in the portal', php('$r=BDACI_PA_Meetings::rsvp(%d,%d); echo $r->response,"|",$r->via;'%(imid,bea_id)).strip()=='attending|portal' and 'in the portal' in s4.get(P+'/?manage=meetings&replies=%d'%imid).text)
# cancel
h=s4.get(P+'/?manage=meetings').text; n0=len(mails())
r=s4.post(AP,data={'action':'bdaci_pa_meeting_cancel','_wpnonce':fnonce(h,'bdaci_pa_meeting_cancel'),'_bdaci_front':'1','id':imid}); cx=new_mails(n0)
check('Cancel meeting sends METHOD:CANCEL to everyone invited', len(cx)==len(board_people) and all(m['subject'].startswith('Cancelled: E2E Invite Meeting') and 'METHOD:CANCEL' in ics(m) and ('UID:'+uid0) in ics(m) for m in cx) and 'cancel.ics' in cx[0]['files'], [m['subject'] for m in cx])
check('cancellation has a higher SEQUENCE', 'SEQUENCE:4' in ics(cx[0]) or 'SEQUENCE:5' in ics(cx[0]), re.findall(r'SEQUENCE:\d+', ics(cx[0])))
check('cancelled email has no reply buttons', 'bdaci_invite=' not in cx[0]['message'] and 'cancelled' in cx[0]['message'])
check('cancel notice', 'Meeting cancelled' in notice(r.text) and 'Cancellations were sent to %d people'%len(board_people) in notice(r.text), notice(r.text))
r=sbi.get(P+'/calendar/?cal='+di[:7]); check('cancelled meeting leaves the calendar', 'E2E Invite Meeting' not in r.text)
r=anon.get(nl['a']); check('reply links after cancelling say so', 'was cancelled' in r.text)
h=s4.get(P+'/?manage=meetings').text; check('admin list marks it Cancelled', 'Cancelled</span>' in h)
r=s4.post(AP,data=d); check('a cancelled meeting cannot be edited', 'can no longer be changed' in notice(r.text), notice(r.text))
# delete an upcoming invited meeting
d=dict(base); d['id']='0'; d['title']='E2E Delete Me'; d['invite_users[]']=[]; s4.post(AP,data=d)
did=int(php('global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title=\'E2E Delete Me\'");').strip())
h=s4.get(P+'/?manage=meetings').text; n0=len(mails())
r=s4.post(AP,data={'action':'bdaci_pa_meeting_delete','_wpnonce':re.search(r'name="action" value="bdaci_pa_meeting_delete">.{0,40}name="_wpnonce" value="([^"]+)"[^<]*<input[^>]*>(?:<input[^>]*>)?<input type="hidden" name="id" value="%d"'%did, h, re.S).group(1),'_bdaci_front':'1','id':did}); dl=new_mails(n0)
check('deleting an upcoming meeting sends cancellations', len(dl)==len(board_people) and all('METHOD:CANCEL' in ics(m) for m in dl) and 'Cancellations were sent' in notice(r.text), notice(r.text))
check('invite rows removed with the meeting', php('echo count(BDACI_PA_Invites::rows(%d));'%did).strip()=='0')
ev=php('global $wpdb; echo wp_json_encode($wpdb->get_col("SELECT DISTINCT event FROM {$wpdb->prefix}bdaci_pa_log WHERE event LIKE \'invite_%\' OR event=\'meeting_cancelled\'"));')
check('Activity Log records invites sent, updates, reminders, resends, cancellations and replies', all(x in ev for x in ['invite_sent','invite_updated','invite_reminded','invite_resent','invite_cancelled','invite_response','meeting_cancelled']), ev)
r=s4.get(P+'/?manage=log&t=meetings'); check('Activity Log page shows invites under Meetings', 'Meeting invite sent' in r.text and 'Replied to a meeting invite by email' in r.text)
# revoked person: links stop working
d=dict(base); d['id']='0'; d['title']='E2E Revoke Check'; d['invite_users[]']=[str(fin_id)]; n0=len(mails()); s4.post(AP,data=d)
fm=[m for m in new_mails(n0) if m['to']=='fin@example.org'][0]; fl=re.search(r'href="([^"]*\?bdaci_invite=\d+\.a\.\d+\.[a-f0-9]{32})"', fm['message']).group(1).replace('&#038;','&')
php('$r=BDACI_PA_Members::get_by_email("fin@example.org"); BDACI_PA_Members::update($r->id,["status"=>"revoked"]);')
r=anon.post(fl,data={'bdaci_invite_go':'1'}); check('revoked person cannot answer from an old email', r.status_code==403)
php('$r=BDACI_PA_Members::get_by_email("fin@example.org"); BDACI_PA_Members::update($r->id,["status"=>"active"]);')
r=anon.get(fl); check('restored person can answer again', 'Confirm: Accept' in r.text)
php('global $wpdb; foreach($wpdb->get_col("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title LIKE \'E2E %\'") as $i){ $wpdb->delete(BDACI_PA_Meetings::table(),["id"=>$i]); $wpdb->delete(BDACI_PA_Meetings::rsvp_table(),["meeting_id"=>$i]); BDACI_PA_Invites::delete_for($i);}')
h=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-qa').text
check('QA Testing page has the invite scenarios', all(x in h for x in ['INV-01','INV-05','INV-10']))

# ======================= v2.10 updates from GitHub =======================
BN='bdaci-portal-access/bdaci-portal-access.php'
def ghlog(): 
    p=WP+'/wp-content/gh-req.log'; return open(p).read() if os.path.exists(p) else ''
def reset_upd(fake):
    php('delete_site_transient("bdaci_pa_update_info"); delete_site_transient("update_plugins"); delete_site_option("bdaci_pa_update_error");' + (f'update_option("test_fake_gh", {fake});' if fake else 'delete_option("test_fake_gh");'))
    if os.path.exists(WP+'/wp-content/gh-req.log'): os.remove(WP+'/wp-content/gh-req.log')
cur=php('echo BDACI_PA_VERSION;').strip()
check('default update source is the BDACI repo, auto-update on', php('echo BDACI_PA_Updater::repo(), "|", (int) BDACI_PA_Settings::get("update_auto");').strip()=='ericmdizon/bdaci-portal|1')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings')
check('settings has Updates section', 'id="bdaci-updates"' in r.text and 'GitHub access key' in r.text and 'Check for updates now' in r.text and 'Installed version: '+cur in r.text)
n=fnonce(r.text,'bdaci_pa_settings')
def save_settings(extra):
    h=s4.get(B+"/wp-admin/admin.php?page=bdaci-portal-settings").text; d={}
    for k,v in json.loads(php('echo wp_json_encode(BDACI_PA_Settings::all());')).items():
        if 'secret' in k or k=='update_token' or isinstance(v,(list,dict)): continue
        if k.startswith(('mfa_','board_','allow_','ms_enabled','google_enabled','remove_','portal_layout','portal_fonts','portal_keep','update_auto')):
            if int(v or 0): d[k]='1'
        else: d[k]=str(v)
    d.update({'action':'bdaci_pa_settings','_wpnonce':fnonce(h,'bdaci_pa_settings')}); d.update(extra)
    d={k:v for k,v in d.items() if v is not None}
    return s4.post(B+'/wp-admin/admin-post.php',data=d)
save_settings({'update_repo':'https://github.com/ericmdizon/bdaci-portal.git','update_token':'ghp_testkey123'})
check('repo URL is tidied to owner/name and key stored', php('echo BDACI_PA_Updater::repo(), "|", BDACI_PA_Updater::token();').strip()=='ericmdizon/bdaci-portal|ghp_testkey123')
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings'); check('access key never shown back', 'ghp_testkey123' not in r.text and 'Saved — leave blank to keep' in r.text)
save_settings({'update_repo':'bad repo; rm -rf'}); check('invalid repo rejected', php('echo "[",BDACI_PA_Updater::repo(),"]";').strip()=='[]')
save_settings({'update_repo':'ericmdizon/bdaci-portal'}); check('blank key field keeps stored key', php('echo BDACI_PA_Updater::token();').strip()=='ghp_testkey123')

reset_upd('array("code"=>200,"version"=>"2.99.0")')
r=s4.get(B+'/wp-admin/plugins.php')
check('Plugins screen shows Check for updates link', 'action=bdaci_pa_check_updates' in r.text and 'Check for updates</a>' in r.text)
lk=re.search(r'href="([^"]*action=bdaci_pa_check_updates[^"]*)"', r.text).group(1).replace('&amp;','&').replace('&#038;','&')
r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'})
check('Check for updates finds newer release', 'BDACI Portal Access 2.99.0 is available' in r.text and r.url.endswith('plugins.php'), r.url)
check('update appears on the Plugins list', 'There is a new version of BDACI Portal Access available' in r.text and 'update now' in r.text.lower(), re.findall(r'new version[^<]{0,80}', r.text)[:2])
check('GitHub asked with the access key', 'Bearer ghp_testkey123' in ghlog() and '/releases?per_page=20' in ghlog())
check('drafts, pre-releases, assetless and non-version tags ignored', php('$i=BDACI_PA_Updater::latest(); echo $i["version"];').strip()=='2.99.0')
cnt=ghlog().count('/releases?'); s4.get(B+'/wp-admin/plugins.php'); s4.get(B+'/wp-admin/'); check('release list is cached between page loads', ghlog().count('/releases?')==cnt)
r=s4.get(B+'/wp-admin/plugin-install.php?tab=plugin-information&plugin=bdaci-portal-access&section=changelog')
check('View details shows release notes and changelog', "What&#039;s new in 2.99.0" in r.text and 'Test release' in r.text and '<script>x</script>' not in r.text and '= '+cur+' =' not in r.text and cur in r.text, r.status_code)
check('auto-update filter on when setting on', php('echo (int) apply_filters("auto_update_plugin", false, (object) array("plugin"=>"'+BN+'"));').strip()=='1')
check('auto-update leaves other plugins alone', php('echo (int) apply_filters("auto_update_plugin", false, (object) array("plugin"=>"hello.php"));').strip()=='0')
save_settings({'update_auto':None}); check('auto-update off when unticked', php('echo (int) apply_filters("auto_update_plugin", false, (object) array("plugin"=>"'+BN+'"));').strip()=='0')
save_settings({'update_auto':'1'})
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings'); check('settings shows the available version and last check time', 'Version 2.99.0 is available' in r.text and re.search(r'Last checked [A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M', r.text) is not None)
r=sb.get(lk, allow_redirects=False); check('board member cannot trigger update check', r.status_code in (403,302) and 'is available' not in r.text, r.status_code)
r=s4.get(B+'/wp-admin/admin-post.php?action=bdaci_pa_check_updates&_wpnonce=bad'); check('check needs a valid nonce', 'is available' not in r.text and r.status_code in (403,200))

reset_upd('array("code"=>401,"version"=>"2.99.0")')
r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'}); check('bad access key explained', 'GitHub refused the access key' in r.text)
r=s4.get(B+'/wp-admin/admin.php?page=bdaci-portal-settings'); check('error shown in Settings › Updates', 'GitHub refused the access key' in r.text)
cnt=ghlog().count('/releases?'); s4.get(B+'/wp-admin/plugins.php'); s4.get(B+'/wp-admin/plugins.php'); check('failed check not retried on every page load', ghlog().count('/releases?')==cnt, ghlog().count('/releases?')-cnt)
reset_upd('array("code"=>404,"version"=>"2.99.0")'); r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'}); check('missing repo explained', 'could not find the repository' in r.text)
reset_upd(None); r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'}); check('GitHub offline does not break Plugins screen', r.status_code==200 and 'Plugins' in r.text and 'offline' in r.text)
reset_upd('array("code"=>200,"version"=>"'+cur+'")'); r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'}); check('same version reports up to date', 'is up to date ('+cur+')' in r.text and 'There is a new version of BDACI Portal Access' not in r.text)
reset_upd('array("code"=>200,"version"=>"1.0.0")'); r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'}); check('older release never offered', 'is up to date' in r.text)

# Real "update now" from the Plugins screen, only on a copy where the plugin is a real folder (not the dev symlink).
pdir=WP+'/wp-content/plugins/bdaci-portal-access'
if not os.path.islink(pdir):
    import zipfile
    with zipfile.ZipFile(WP+'/wp-content/fake-update.zip','w') as z:
        for root,_,files in os.walk(pdir):
            for f in files:
                full=os.path.join(root,f); arc=os.path.relpath(full, os.path.dirname(pdir)); data=open(full,'rb').read()
                if f=='bdaci-portal-access.php': data=data.replace(cur.encode(),b'2.99.0')
                z.writestr(arc,data)
    reset_upd('array("code"=>200,"version"=>"2.99.0")')
    r=s4.get(lk, headers={'Referer':B+'/wp-admin/plugins.php'})
    m=re.search(r'href="([^"]*update\.php\?action=upgrade-plugin[^"]*bdaci-portal-access[^"]*)"', r.text)
    check('update now link present', m is not None)
    u=m.group(1).replace('&amp;','&').replace('&#038;','&'); u=u if u.startswith('http') else B+'/wp-admin/'+u
    r=s4.get(u, timeout=120)
    check('update installs from GitHub release', 'Plugin updated successfully' in r.text, re.sub(r'<[^>]+>',' ',r.text)[-600:])
    m=re.search(r'src="([^"]*update\.php\?action=activate-plugin[^"]*)"', r.text)
    if m:  # WordPress reactivates the plugin in a small frame on the result page; a browser loads it, so do the same.
        u=m.group(1).replace('&amp;','&').replace('&#038;','&'); s4.get(u if u.startswith('http') else B+'/wp-admin/'+u)
    check('download followed the signed link without sending the key', ['https://objects.githubusercontent.com/fake/bdaci-portal-access.zip?sig=abc',''] in [json.loads(l) for l in ghlog().splitlines()], ghlog()[-400:])
    check('new version active and portal still works', php('echo BDACI_PA_VERSION, "|", (int) is_plugin_active("'+BN+'");').strip()=='2.99.0|1' and s.get(B+'/portal-login/').status_code==200)
    check('update logged', 'plugin_updated' in php('global $wpdb; echo implode(",", $wpdb->get_col("SELECT event FROM {$wpdb->prefix}bdaci_pa_log ORDER BY id DESC LIMIT 5"));'))
    check('automatic updater would install it', php('require_once ABSPATH."wp-admin/includes/class-wp-upgrader.php"; $u=new WP_Automatic_Updater(); echo (int) apply_filters("auto_update_plugin", false, (object) array("plugin"=>"'+BN+'"));').strip()=='1')
else:
    print('SKIP real update install (plugin folder is a symlink to the source)')
reset_upd(None)

print(f'\n{ok} passed, {bad} failed')
