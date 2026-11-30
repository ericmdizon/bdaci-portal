// Browser QA for 2.13 meeting invites: the invite email (desktop and phone), the Accept / Maybe / Decline
// confirm page, the "Who is invited" part of the meeting form and the admin Invites & replies list.
// node v213_qa.js <kit folder> [screenshot folder]   (run e2e.py first)
const { chromium } = require('playwright');
const fs = require('fs');
const { execSync } = require('child_process');
const [S, SHOTS] = process.argv.slice(2);
const B = 'http://localhost:8089', P = B + '/board-portal';
let ok = 0, bad = 0;
function check(n, c, x) { if (c) { ok++; console.log('PASS', n); } else { bad++; console.log('FAIL', n, x === undefined ? '' : JSON.stringify(x).slice(0, 300)); } }
const php = code => execSync(`php ${S}/wpcli.php ${S}/wp '${code.replace(/'/g, "'\\''")}'`, { cwd: S + '/wp' }).toString().trim();
const mails = () => fs.readFileSync(S + '/wp/wp-content/mail.log', 'utf8').trim().split('\n').map(l => JSON.parse(l));
const shot = async (pg, name, sel) => { if (!SHOTS) return; if (sel) await pg.locator(sel).first().screenshot({ path: `${SHOTS}/${name}.png` }); else await pg.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true }); };
const noSideScroll = pg => pg.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const day = new Date(Date.now() + 9 * 864e5).toISOString().slice(0, 10);
  const n0 = mails().length;
  const mid = php(`wp_set_current_user(1); global $wpdb; foreach($wpdb->get_col("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title=\\"Board of Directors Meeting (QA)\\"") as $i){ BDACI_PA_Invites::delete_for($i); $wpdb->delete(BDACI_PA_Meetings::table(),["id"=>$i]); }
    $id=BDACI_PA_Meetings::save(["grp"=>"board","title"=>"Board of Directors Meeting (QA)","date"=>"${day}","start"=>"18:00","end"=>"20:00","location"=>"BDACI Boardroom, 2495 Parkedale Ave, Brockville","video_url"=>"https://teams.microsoft.com/l/meetup-join/bdaci","notes"=>"1. Call to order and land acknowledgement\\n2. Approval of the agenda and minutes\\n3. Executive Director report\\n4. Finance: Q3 statements\\n5. Policy review: GOV-04 Conflict of interest\\n6. In camera","invite_roles"=>["board"],"invite_users"=>[get_user_by("email","fin@example.org")->ID]]);
    BDACI_PA_Invites::after_save(null, BDACI_PA_Meetings::get($id), true); echo $id;`).split('\n').pop();
  const sent = mails().slice(n0);
  const bm = sent.find(m => m.to === 'board@example.org');
  check('invites were written for the QA meeting', !!bm && sent.length >= 2, sent.map(m => m.to));
  fs.writeFileSync('/tmp/bdaci-invite-email.html', bm.message);
  const links = {}; for (const [, u, a] of bm.message.matchAll(/href="([^"]*\?bdaci_invite=\d+\.([amd])\.\d+\.[a-f0-9]{32})"/g)) links[a] = u.replace(/&#038;|&amp;/g, '&');
  check('three reply links in the email', Object.keys(links).length === 3, Object.keys(links));

  const b = await chromium.launch();
  for (const vp of [{ width: 1280, height: 900, name: 'desktop' }, { width: 390, height: 844, name: 'phone' }]) {
    const ctx = await b.newContext({ viewport: vp, deviceScaleFactor: 2 });
    const pg = await ctx.newPage();
    await pg.goto('file:///tmp/bdaci-invite-email.html');
    check(`${vp.name}: email fits the screen (no sideways scroll)`, await noSideScroll(pg));
    for (const t of ['Accept', 'Maybe', 'Decline']) check(`${vp.name}: email ${t} button visible`, await pg.locator(`a:text-is("${t}")`).isVisible());
    const head = await pg.evaluate(() => getComputedStyle(document.querySelector('td[bgcolor]')).backgroundImage);
    check(`${vp.name}: header uses the blue-to-green gradient`, /linear-gradient/.test(head) && /0, 147, 204/.test(head), head);
    await shot(pg, `v213-${vp.name}-email`);

    // Confirm page (signed out)
    const anon = await b.newContext({ viewport: vp, deviceScaleFactor: 2 });
    const ap = await anon.newPage();
    await ap.goto(links[vp.name === 'desktop' ? 'a' : 'm']);
    const want = vp.name === 'desktop' ? 'Accept' : 'Maybe';
    check(`${vp.name}: confirm page asks to confirm ${want}`, await ap.locator(`button:has-text("Confirm: ${want}")`).isVisible());
    check(`${vp.name}: confirm page fits`, await noSideScroll(ap));
    await shot(ap, `v213-${vp.name}-confirm`);
    await ap.click('button.go');
    const done = await ap.textContent('main');
    check(`${vp.name}: confirmation shows the recorded answer`, done.includes('your reply is recorded') && done.includes(vp.name === 'desktop' ? 'Accepted' : 'Maybe'), done.slice(0, 200));
    await shot(ap, `v213-${vp.name}-recorded`);
    await anon.close();

    // Admin: meeting form and Invites & replies
    const actx = await b.newContext({ viewport: vp, deviceScaleFactor: 2 });
    const adm = await actx.newPage();
    await adm.goto(B + '/wp-login.php');
    await adm.fill('#user_login', 'admin'); await adm.fill('#user_pass', 'AdminPass!2345'); await adm.click('#wp-submit');
    await adm.goto(P + '/?manage=meetings');
    const role = v => adm.locator(`#inv-roles input[value="${v}"]`);
    check(`${vp.name}: new meeting invites Board by default, Send invites now on`, await role('board').isChecked() && !(await role('committee').isChecked()) && await adm.locator('input[name="send_invites"]').isChecked());
    await adm.locator('input[name="grp"][value="edu"]').check({ force: true });
    check(`${vp.name}: choosing the Education group ticks Education Committee`, await role('committee').isChecked() && !(await role('board').isChecked()));
    await role('finance').check();
    await adm.locator('input[name="grp"][value="fin"]').check({ force: true });
    check(`${vp.name}: after ticking roles by hand, changing the group leaves them`, await role('committee').isChecked() && await role('finance').isChecked());
    await adm.locator('fieldset.invite-box summary').click();
    await adm.fill('.inv-filter', 'fin');
    const shown = await adm.locator('.inv-person:visible').count();
    check(`${vp.name}: people search filters the list`, shown >= 1 && shown < await adm.locator('.inv-person').count(), shown);
    await adm.fill('.inv-filter', '');
    check(`${vp.name}: meeting form fits`, await noSideScroll(adm));
    await shot(adm, `v213-${vp.name}-who-is-invited`, 'fieldset.invite-box');
    await adm.goto(P + `/?manage=meetings&replies=${mid}`);
    const txt = await adm.textContent('main');
    check(`${vp.name}: Invites & replies lists answers`, txt.includes('Invites & replies') && txt.includes('No reply') && txt.includes('Resend invite') && txt.includes('Send reminder to non-responders'));
    check(`${vp.name}: Invites & replies fits`, await noSideScroll(adm));
    await shot(adm, `v213-${vp.name}-invites-replies`, 'section.panel');
    await actx.close(); await ctx.close();
  }
  await b.close();
  console.log(`\n${ok} passed, ${bad} failed`);
  process.exit(bad ? 1 : 0);
})();
