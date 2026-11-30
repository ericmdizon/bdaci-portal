// Browser QA for 2.12: titles from file names, saved signature in the viewer, Activity Log page, Sign-in & security.
// node v212_qa.js <kit folder> [screenshot folder]   (run e2e.py first: it creates the test person trust@example.org)
const { chromium } = require('playwright');
const fs = require('fs');
const { execSync } = require('child_process');
const [S, SHOTS] = process.argv.slice(2);
const B = 'http://localhost:8089', P = B + '/board-portal';
let ok = 0, bad = 0;
function check(n, c, x) { if (c) { ok++; console.log('PASS', n); } else { bad++; console.log('FAIL', n, x === undefined ? '' : JSON.stringify(x).slice(0, 300)); } }
const php = code => execSync(`php ${S}/wpcli.php ${S}/wp '${code.replace(/'/g, "'\\''")}'`, { cwd: S + '/wp' }).toString().trim();
function lastCode(to) {
  const lines = fs.readFileSync(S + '/wp/wp-content/mail.log', 'utf8').trim().split('\n').map(l => JSON.parse(l)).reverse();
  for (const l of lines) if (l.to === to && /verification code/.test(l.subject)) return /code is: (\d{6})/.exec(l.message)[1];
}
const shot = async (pg, name, sel) => { if (!SHOTS) return; if (sel) await pg.locator(sel).first().screenshot({ path: `${SHOTS}/${name}.png` }); else await pg.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: false }); };
const noSideScroll = pg => pg.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const b = await chromium.launch();
  const tid = php('echo get_user_by("email","trust@example.org")->ID;');
  php(`global $wpdb; delete_user_meta(${tid},"_bdaci_pa_saved_sig"); delete_user_meta(${tid},"_bdaci_pa_trusted"); $wpdb->query("DELETE FROM {$wpdb->prefix}bdaci_pa_signoff_events WHERE pack=\\"doc\\" AND user_id=${tid}");`);
  const todo = JSON.parse(php(`echo wp_json_encode(array_values(wp_list_pluck(BDACI_PA_Signoffs::docs_to_sign(${tid}),"ID")));`));
  check('test person has documents to sign', todo.length >= 3, todo);

  for (const vp of [{ width: 1280, height: 900, name: 'desktop' }, { width: 390, height: 844, name: 'phone' }]) {
    // ---------- Admin: titles from file names ----------
    const actx = await b.newContext({ viewport: vp, deviceScaleFactor: 2 });
    const ap = await actx.newPage(); const errs = []; ap.on('pageerror', e => errs.push(String(e)));
    await ap.goto(B + '/wp-login.php');
    await ap.fill('#user_login', 'admin'); await ap.fill('#user_pass', 'AdminPass!2345'); await ap.click('#wp-submit');
    await ap.goto(P + '/?manage=docs');
    const title = ap.locator('#bdaci-title');
    const pdf = n => ({ name: n, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%' + n + '\n') });
    await ap.setInputFiles('#bdaci-file', [pdf('Board-Minutes_Nov-2026.pdf')]);
    check(`${vp.name}: one file fills the Title from its name`, await title.inputValue() === 'Board Minutes Nov 2026', await title.inputValue());
    await title.fill('Board Minutes November 2026');
    await ap.setInputFiles('#bdaci-file', [pdf('Finance-Report_2026-11-30.pdf')]);
    const rows = ap.locator('#bdaci-queue input[name="titles[]"]');
    check(`${vp.name}: two files get a title each (edit kept, date kept)`, await rows.count() === 2 && await rows.nth(0).inputValue() === 'Board Minutes November 2026' && await rows.nth(1).inputValue() === 'Finance Report 2026-11-30', [await rows.count()]);
    check(`${vp.name}: main Title steps aside for several files`, await title.isDisabled());
    await shot(ap, `${vp.name}-upload-titles`, '#bdaci-queue');
    await ap.locator('#bdaci-queue li').nth(0).locator('button').click();
    check(`${vp.name}: back to one file: its title moves to the Title field`, !(await title.isDisabled()) && await title.inputValue() === 'Finance Report 2026-11-30', await title.inputValue());
    await ap.locator('#bdaci-queue li').nth(0).locator('button').click();
    await title.fill('Typed first');
    await ap.setInputFiles('#bdaci-file', [pdf('Some_Other-File.pdf')]);
    check(`${vp.name}: a title typed before adding the file is not replaced`, await title.inputValue() === 'Typed first');
    check(`${vp.name}: upload screen fits the phone`, vp.name !== 'phone' || await noSideScroll(ap));

    // ---------- Admin: Activity Log page ----------
    await ap.goto(P + '/?manage=log');
    check(`${vp.name}: Activity Log page in the portal`, await ap.locator('table.log-table').count() === 1 && /Activity Log/.test(await ap.locator('h1').innerText()));
    check(`${vp.name}: Activity Log fits the screen`, await noSideScroll(ap));
    await shot(ap, `${vp.name}-activity-log`, '#bp-main');
    await ap.locator('.log-tabs a[data-type="signin"]').click();
    check(`${vp.name}: Sign-ins tab works`, /type=signin/.test(ap.url()) && await ap.locator('.log-tabs a[data-type="signin"][aria-current="true"]').count() === 1);
    await ap.fill('#log-q', 'trust@example.org'); await ap.locator('form.log-filters button[type=submit]').click();
    check(`${vp.name}: search keeps the tab`, /q=trust/.test(ap.url()) && /type=signin/.test(ap.url()), ap.url());
    check(`${vp.name}: no page errors on admin screens`, errs.filter(e => !/Unexpected token '<'|wp is not defined/.test(e)).length === 0, errs.filter(e => !/Unexpected token '<'|wp is not defined/.test(e)));
    await actx.close();

    // ---------- Member: remember browser, saved signature ----------
    const ctx = await b.newContext({ viewport: vp, deviceScaleFactor: 2 });
    const pg = await ctx.newPage(); const merrs = []; pg.on('pageerror', e => merrs.push(String(e)));
    pg.on('dialog', d => d.accept());
    await pg.goto(B + '/portal-login/');
    await pg.fill('#bdaci-email', 'trust@example.org'); await pg.fill('#bdaci-password', 'TessPass!2345xyz'); await pg.click('form.bdaci-form button[type=submit]');
    await pg.waitForSelector('#bdaci-code');
    check(`${vp.name}: Remember this browser is ticked on the code step`, await pg.isChecked('input[name=trust_device]'));
    check(`${vp.name}: code step fits the screen`, await noSideScroll(pg));
    await shot(pg, `${vp.name}-code-remember`);
    await pg.fill('#bdaci-code', lastCode('trust@example.org')); await pg.click('form.bdaci-form button[type=submit]');
    await pg.waitForURL(/board-portal/);
    check(`${vp.name}: remembered cookie set`, (await ctx.cookies()).some(c => c.name === 'bdaci_pa_trust' && c.httpOnly));

    const openDoc = async id => {
      await pg.goto(P + '/');
      if (vp.name === 'phone') await pg.evaluate(() => window.scrollTo(0, 0));
      await pg.locator(`.todo a[data-view="${id}"]`).first().click();
      const dlg = pg.locator('dialog.bp-viewer'); await dlg.waitFor({ state: 'visible' });
      await pg.waitForTimeout(400);
      await dlg.locator('.vw-open-sign').first().click();
      return dlg;
    };
    let dlg = await openDoc(todo[vp.name === 'desktop' ? 0 : 3] || todo[0]);
    check(`${vp.name}: first time: no saved signature yet, save box shown`, await dlg.locator('[data-sig-mode="saved"]').count() === 0 && await dlg.locator('[data-sig-savebox]').isVisible());
    await dlg.locator('input[name=ack]').check();
    await dlg.locator('input[name=sig_save]').check();
    await shot(pg, `${vp.name}-sign-save`);
    await Promise.all([pg.waitForNavigation(), dlg.locator('form button[type=submit]').click()]);
    check(`${vp.name}: signature saved`, php(`echo get_user_meta(${tid},"_bdaci_pa_saved_sig",true) ? "y":"n";`) === 'y');

    dlg = await openDoc(todo[vp.name === 'desktop' ? 1 : 4] || todo[1]);
    const savedTab = dlg.locator('[data-sig-mode="saved"]');
    check(`${vp.name}: next time "My saved signature" is selected and shown`, await savedTab.getAttribute('aria-pressed') === 'true' && await dlg.locator('[data-sig-pane="saved"]').isVisible() && /Tess Trust/.test(await dlg.locator('.sig-saved-box').innerText()));
    check(`${vp.name}: save box hidden while using the saved one`, !(await dlg.locator('[data-sig-savebox]').isVisible()));
    check(`${vp.name}: sign-off box fits the screen`, await noSideScroll(pg));
    await shot(pg, `${vp.name}-sign-saved`);
    await dlg.locator('[data-sig-change]').click();
    check(`${vp.name}: Change switches to Type with "Replace my saved signature"`, await dlg.locator('[data-sig-pane="typed"]').isVisible() && /Replace my saved signature/.test(await dlg.locator('[data-sig-savebox]').innerText()));
    await savedTab.click();
    await dlg.locator('input[name=ack]').check();
    await Promise.all([pg.waitForNavigation(), dlg.locator('form button[type=submit]').click()]);
    const det = JSON.parse(php(`echo wp_json_encode(BDACI_PA_Signoffs::doc_status(${todo[vp.name === 'desktop' ? 1 : 4] || todo[1]},${tid})["detail"]);`));
    check(`${vp.name}: signed with the saved signature (audit has it)`, det.saved === 1 && det.how === 'typed', det);

    dlg = await openDoc(todo[vp.name === 'desktop' ? 2 : 5] || todo[2]);
    await dlg.locator('[data-sig-forget]').click();
    await pg.waitForFunction(() => !document.querySelector('dialog.bp-viewer [data-sig-mode="saved"]'), null, { timeout: 5000 }).catch(() => {});
    check(`${vp.name}: Delete saved signature removes it here and on the server`, await dlg.locator('[data-sig-mode="saved"]').count() === 0 && await dlg.locator('[data-sig-pane="typed"]').isVisible() && php(`echo get_user_meta(${tid},"_bdaci_pa_saved_sig",true) ? "y":"n";`) === 'n');
    check(`${vp.name}: save box back to "Save this signature for next time"`, /Save this signature for next time/.test(await dlg.locator('[data-sig-savebox]').innerText()));
    await pg.keyboard.press('Escape');

    await pg.goto(P + '/my-profile/#bp-security');
    check(`${vp.name}: My profile shows this browser remembered`, /Remembered/.test(await pg.locator('#bp-security').innerText()));
    check(`${vp.name}: profile fits the screen`, await noSideScroll(pg));
    await pg.locator('#bp-security').scrollIntoViewIfNeeded();
    await shot(pg, `${vp.name}-profile-security`);
    check(`${vp.name}: no page errors for the member`, merrs.length === 0, merrs);
    php(`delete_user_meta(${tid},"_bdaci_pa_saved_sig");`);
    await ctx.close();
  }
  await b.close();
  console.log(`\n${ok} passed, ${bad} failed`);
  process.exit(bad ? 1 : 0);
})();
