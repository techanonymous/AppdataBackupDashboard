// Regenerates docs/screenshots from the test fixture: php tests/preview.php light > /tmp/pl.html; php tests/preview.php > /tmp/pd.html; node tools/screenshots.js
const { chromium } = require('playwright');
(async () => { const b = await chromium.launch();
 for (const [html, tag] of [['/tmp/pl.html','light'],['/tmp/pd.html','dark']]) {
  const p = await b.newPage({ viewport: { width: 1400, height: 900 }, deviceScaleFactor: 2 });
  await p.goto('file://' + html); await p.addStyleTag({content:'#abd-root{padding:20px} table:has(.abd-tile){padding:0 12px}'}); await p.evaluate(() => { document.getElementById('abd-info-coverage').hidden = false; document.querySelector('[data-abd-pane=coverage]').setAttribute('aria-expanded', 'true'); });
  await p.locator('#abd-root').screenshot({ path: `docs/screenshots/page-${tag}.png` });
  await p.locator('.abd-tile').locator('xpath=ancestor::table').screenshot({ path: `docs/screenshots/tile-${tag}.png` });
  await p.close(); }
 await b.close(); })();
