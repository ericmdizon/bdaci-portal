// Browser QA for 2.15: Meetings and Meeting Records on their own pages, with pop-up windows for every form.
// node v215_qa.js <kit folder> [screenshot folder]   (run e2e.py first, or add Test data, so there are meetings)
const { chromium } = require('playwright');
const { execSync } = require('child_process');
const [S, SHOTS] = process.argv.slice(2);
const B = 'http://localhost:8089', P = B + '/board-portal';
let ok = 0, bad = 0;
function check(n, c, x) { if (c) { ok++; console.log('PASS', n); } else { bad++; console.log('FAIL', n, x === undefined ? '' : JSON.stringify(x).slice(0, 300)); } }
const php = code => execSync(`php ${S}/wpcli.php ${S}/wp '${code.replace(/'/g, "'\\''")}'`, { cwd: S + '/wp' }).toString().trim();
const shot = async (pg, name, full = true) => { if (!SHOTS) return; await pg.addStyleTag({ content: 'body:not(.wp-admin) #wpadminbar{display:none!important}html{margin-top:0!important}' }); await pg.waitForTimeout(250); await pg.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: full }); };
const noSideScroll = pg => pg.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const isOpen = (pg, id) => pg.evaluate(i => { const d = document.getElementById(i); return !!(d && d.open); }, id);

(async () => {
  // A past Board meeting with an action item, and a clean slate for the meetings this script adds.
  const past = new Date(Date.now() - 20 * 864e5).toISOString().slice(0, 10);
  const day = new Date(Date.now() + 12 * 864e5).toISOString().slice(0, 10);
  const rid = php(`wp_set_current_user(1); global $wpdb; foreach($wpdb->get_col("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title LIKE \\"%(2.15 QA)%\\"") as $i){ BDACI_PA_Records::delete_for($i); BDACI_PA_Invites::delete_for($i); $wpdb->delete(BDACI_PA_Meetings::table(),["id"=>$i]); }
    $id=BDACI_PA_Meetings::save(["grp"=>"board","title"=>"Board of Directors Meeting (2.15 QA)","date"=>"${past}","start"=>"18:00","end"=>"20:00","location"=>"BDACI Boardroom, Brockville","invite_roles"=>["board"]]);
    BDACI_PA_Records::add($id,"action",["body"=>"Share the meeting synthesis with partners (2.15 QA)","who"=>"Bea Board","due"=>"Within two weeks","status"=>"open"]);
    BDACI_PA_Records::add($id,"motion",["body"=>"Motion to approve the agenda (2.15 QA)","who"=>"Bea Board","who2"=>"","status"=>"carried","ref_id"=>0]); echo $id;`).split('\n').pop();
  check('QA meeting with a record was set up', /^\d+$/.test(rid), rid);

  const b = await chromium.launch();
  for (const vp of [{ width: 1280, height: 900, name: 'desktop' }, { width: 390, height: 844, name: 'phone' }]) {
    const ctx = await b.newContext({ viewport: vp, deviceScaleFactor: SHOTS ? 2 : 1 });
    const pg = await ctx.newPage();
    const errs = []; // The dev kit leaves out WordPress core scripts (jQuery etc.), so ignore errors from those missing files.
    pg.on('pageerror', e => { const t = String(e); if (!/Unexpected token '<'|(jQuery|wp|_|\$) is not defined/.test(t)) errs.push(t); });
    pg.on('dialog', d => d.accept());
    await pg.goto(B + '/wp-login.php');
    await pg.fill('#user_login', 'admin'); await pg.fill('#user_pass', 'AdminPass!2345'); await pg.click('#wp-submit');
    errs.length = 0; // The kit's wp-login.php page has unrelated script noise; only count the portal pages.

    // Meetings: a list with a button; the form is not on the page until the button is pressed.
    await pg.goto(P + '/?manage=meetings');
    check(`${vp.name}: Meetings page shows "+ Add meeting"`, await pg.locator('.mt-toolbar button:has-text("+ Add meeting")').isVisible());
    check(`${vp.name}: meeting form is hidden until asked for`, !(await isOpen(pg, 'bp-meeting-modal')) && !(await pg.locator('#mt-title').isVisible()));
    check(`${vp.name}: side menu has Meeting Records under Portal admin`, await pg.locator('nav a[href*="manage=records"]').count() > 0);
    check(`${vp.name}: Meetings list fits the screen`, await noSideScroll(pg));
    await shot(pg, `v215-${vp.name}-meetings-list`);

    await pg.click('.mt-toolbar button:has-text("+ Add meeting")');
    check(`${vp.name}: + Add meeting opens the pop-up`, await isOpen(pg, 'bp-meeting-modal'));
    check(`${vp.name}: pop-up is titled Add a meeting`, (await pg.locator('#bp-meeting-modal-t').innerText()).trim() === 'Add a meeting');
    check(`${vp.name}: pop-up has the agenda upload box`, await pg.locator('#bp-meeting-modal input[name=agenda_file]').count() === 1);
    const box = await pg.locator('#bp-meeting-modal').boundingBox();
    check(`${vp.name}: pop-up fits the screen`, box && box.width <= vp.width + 1 && box.x >= -1, box);
    await shot(pg, `v215-${vp.name}-add-meeting-popup`, false);
    await pg.click('#bp-meeting-modal .bp-modal-f button:has-text("Cancel")');
    check(`${vp.name}: Cancel closes the pop-up`, !(await isOpen(pg, 'bp-meeting-modal')));
    await pg.click('.mt-toolbar button:has-text("+ Add meeting")');
    await pg.click('#bp-meeting-modal .bp-x');
    check(`${vp.name}: the × closes the pop-up`, !(await isOpen(pg, 'bp-meeting-modal')));

    // Add a meeting with an agenda uploaded from the pop-up.
    const title = `Board Planning Session (2.15 QA ${vp.name})`;
    await pg.click('.mt-toolbar button:has-text("+ Add meeting")');
    await pg.fill('#mt-title', title);
    await pg.fill('#mt-date', day);
    await pg.fill('#mt-start', '18:30');
    await pg.fill('#mt-loc', 'BDACI Boardroom, Brockville');
    await pg.setInputFiles('#bp-meeting-modal input[name=agenda_file]', S + '/test.pdf');
    await pg.uncheck('#bp-meeting-modal input[name=send_invites]');
    await Promise.all([pg.waitForNavigation(), pg.click('#bp-meeting-modal button[type=submit]')]);
    check(`${vp.name}: meeting saved from the pop-up`, (await pg.content()).includes('Meeting added'));
    const info = JSON.parse(php(`global $wpdb; $m=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title=%s",${JSON.stringify(title)})); echo json_encode(["id"=>(int)$m->id,"agenda"=>(int)$m->agenda_id,"secs"=>$m->agenda_id?BDACI_PA_Sections::doc_sections($m->agenda_id):[],"level"=>get_post_meta($m->agenda_id,BDACI_PA_Access::META,true),"date"=>get_post_meta($m->agenda_id,"_bdaci_doc_date",true),"title"=>get_the_title($m->agenda_id)]);`));
    check(`${vp.name}: uploaded agenda is attached to the meeting`, info.agenda > 0, info);
    check(`${vp.name}: uploaded agenda is in the Agenda section, Board only, dated the meeting day`, info.secs.join() === 'agenda' && info.level === 'board' && info.date === day, info);
    check(`${vp.name}: list shows the meeting has an agenda`, await pg.locator(`tr:has-text("${title}") >> text=Agenda`).count() > 0);

    // Edit opens the same pop-up filled in; closing it tidies the address.
    await pg.goto(P + `/?manage=meetings&edit=${info.id}`);
    check(`${vp.name}: Edit opens the pop-up filled in`, await isOpen(pg, 'bp-meeting-modal') && (await pg.inputValue('#mt-title')) === title);
    check(`${vp.name}: pop-up is titled Edit meeting`, (await pg.locator('#bp-meeting-modal-t').innerText()).trim() === 'Edit meeting');
    await shot(pg, `v215-${vp.name}-edit-meeting-popup`, false);
    await pg.keyboard.press('Escape'); await pg.waitForTimeout(200);
    check(`${vp.name}: Esc closes it and the address drops edit=`, !(await isOpen(pg, 'bp-meeting-modal')) && !pg.url().includes('edit='), pg.url());
    // Error keeps the pop-up open for another try.
    await pg.click('.mt-toolbar button:has-text("+ Add meeting")');
    await pg.fill('#mt-title', 'Bad link (2.15 QA)'); await pg.fill('#mt-date', day);
    await pg.fill('#mt-video', 'https://x'); await pg.evaluate(() => { document.getElementById('mt-video').type = 'text'; document.getElementById('mt-video').value = 'http://not-secure.example'; });
    await pg.uncheck('#bp-meeting-modal input[name=send_invites]');
    await Promise.all([pg.waitForNavigation(), pg.click('#bp-meeting-modal button[type=submit]')]);
    check(`${vp.name}: an error reopens the add pop-up with the message`, await isOpen(pg, 'bp-meeting-modal') && (await pg.content()).includes('https://'));

    // Meeting Records: own page, list, then a record with buttons that open pop-ups.
    await pg.goto(P + '/?manage=records');
    check(`${vp.name}: Meeting Records page lists the meeting`, await pg.locator(`tr:has-text("Board of Directors Meeting (2.15 QA)")`).count() > 0);
    check(`${vp.name}: Meeting Records page fits the screen`, await noSideScroll(pg));
    await shot(pg, `v215-${vp.name}-records-list`);
    await pg.click(`tr:has-text("Board of Directors Meeting (2.15 QA)") a:has-text("Open record")`);
    check(`${vp.name}: record opens on the Meeting Records page`, pg.url().includes('manage=records') && pg.url().includes('record=' + rid), pg.url());
    for (const id of ['rec-m-att', 'rec-m-motion', 'rec-m-action']) check(`${vp.name}: ${id} closed on load`, !(await isOpen(pg, id)));
    check(`${vp.name}: no add forms on the record page itself`, !(await pg.locator('#rec-mot').isVisible()) && !(await pg.locator('#rec-act').isVisible()));
    await shot(pg, `v215-${vp.name}-record-page`);

    await pg.click('.rec-tools button:has-text("+ Add motion")');
    check(`${vp.name}: + Add motion opens its pop-up`, await isOpen(pg, 'rec-m-motion'));
    await pg.fill('#rec-mot', `Motion to adjourn (2.15 QA ${vp.name})`);
    await pg.fill('#rec-mv', 'Bea Board');
    await shot(pg, `v215-${vp.name}-add-motion-popup`, false);
    await Promise.all([pg.waitForNavigation(), pg.click('#rec-m-motion button:has-text("Add motion")')]);
    check(`${vp.name}: motion saved and listed`, (await pg.locator('#rec-motions').innerText()).includes(`Motion to adjourn (2.15 QA ${vp.name})`));

    await pg.click('.rec-tools button:has-text("+ Add action item")');
    check(`${vp.name}: + Add action item opens its pop-up`, await isOpen(pg, 'rec-m-action'));
    await pg.fill('#rec-act', `Book the venue (2.15 QA ${vp.name})`); await pg.fill('#rec-due', 'Next month');
    await Promise.all([pg.waitForNavigation(), pg.click('#rec-m-action button:has-text("Add action item")')]);
    check(`${vp.name}: action item saved and listed`, (await pg.locator('#rec-actions').innerText()).includes(`Book the venue (2.15 QA ${vp.name})`));

    const li = pg.locator('#rec-actions li', { hasText: `Book the venue (2.15 QA ${vp.name})` });
    await li.locator('button:has-text("Update")').click();
    const upd = await pg.evaluate(() => [...document.querySelectorAll('dialog[id^=rec-m-upd-]')].filter(d => d.open).map(d => d.id)[0]);
    check(`${vp.name}: Update opens the item's pop-up`, !!upd);
    await pg.fill(`#${upd} input[name=update]`, 'Venue booked'); await pg.selectOption(`#${upd} select[name=status]`, 'done');
    await shot(pg, `v215-${vp.name}-update-action-popup`, false);
    await Promise.all([pg.waitForNavigation(), pg.click(`#${upd} button:has-text("Save")`)]);
    check(`${vp.name}: update saved`, (await pg.locator('#rec-actions').innerText()).includes('Venue booked'));

    await pg.click('.rec-tools button:has-text("Record attendance")');
    check(`${vp.name}: Record attendance opens its pop-up`, await isOpen(pg, 'rec-m-att'));
    await pg.fill('#rec-staff', 'Executive Director (2.15 QA)');
    await shot(pg, `v215-${vp.name}-attendance-popup`, false);
    await Promise.all([pg.waitForNavigation(), pg.click('#rec-m-att button:has-text("Save attendance")')]);
    check(`${vp.name}: attendance summary shows on the page`, (await pg.locator('#rec-att').innerText()).includes('Executive Director (2.15 QA)'));
    check(`${vp.name}: record page fits the screen`, await noSideScroll(pg));

    // Old links still open the record.
    await pg.goto(P + `/?manage=meetings&record=${rid}`);
    check(`${vp.name}: old ?manage=meetings&record= link still opens the record`, await pg.locator('.rec-tools').count() === 1);
    check(`${vp.name}: no script errors`, errs.length === 0, errs);
    await ctx.close();
  }

  // WordPress admin: its own menu item, and the pop-up works there too.
  const ctx = await b.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: SHOTS ? 2 : 1 });
  const pg = await ctx.newPage();
  await pg.goto(B + '/wp-login.php');
  await pg.fill('#user_login', 'admin'); await pg.fill('#user_pass', 'AdminPass!2345'); await pg.click('#wp-submit');
  await pg.goto(B + '/wp-admin/admin.php?page=bdaci-portal-meetings');
  const menu = await pg.locator('#toplevel_page_bdaci-portal .wp-submenu a').allInnerTexts();
  check('wp-admin: BDACI Portal menu has Meetings then Meeting Records', menu.indexOf('Meeting Records') === menu.indexOf('Meetings') + 1, menu);
  await pg.click('.mt-toolbar button:has-text("+ Add meeting")');
  check('wp-admin: + Add meeting opens the pop-up', await isOpen(pg, 'bp-meeting-modal'));
  await shot(pg, 'v215-desktop-wpadmin-add-meeting', false);
  await pg.keyboard.press('Escape');
  await pg.goto(B + '/wp-admin/admin.php?page=bdaci-portal-records');
  check('wp-admin: Meeting Records page opens', (await pg.locator('h1').first().innerText()).includes('Meeting Records'));
  await shot(pg, 'v215-desktop-wpadmin-records');
  await b.close();
  php(`global $wpdb; foreach($wpdb->get_col("SELECT id FROM {$wpdb->prefix}bdaci_pa_meetings WHERE title LIKE \\"%(2.15 QA%\\"") as $i){ $m=BDACI_PA_Meetings::get($i); if($m->agenda_id) wp_delete_attachment($m->agenda_id,true); BDACI_PA_Records::delete_for($i); BDACI_PA_Invites::delete_for($i); $wpdb->delete(BDACI_PA_Meetings::table(),["id"=>$i]); }`);
  console.log(`\n${ok} passed, ${bad} failed`);
  process.exit(bad ? 1 : 0);
})();
