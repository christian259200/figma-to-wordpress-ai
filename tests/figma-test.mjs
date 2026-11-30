// End-to-end test of the Figma import against the local mock.
// Usage: node tests/figma-test.mjs http://127.0.0.1:9620
const base = (process.argv[2] || 'http://127.0.0.1:9620').replace(/\/$/, '');
const TOKEN = 'figd_TEST_local_only_not_a_real_token_0000';

let failed = 0;
const check = (name, ok, detail) => {
  if (!ok) failed++;
  console.log(`${ok ? 'ok   ' : 'FAIL '}${name}${ok || detail === undefined ? '' : ' :: ' + String(detail).slice(0, 300)}`);
};

async function waitForSite() {
  for (let i = 0; i < 90; i++) {
    try {
      const res = await fetch(base + '/wp-json/');
      if (res.ok) return;
    } catch {}
    await new Promise((r) => setTimeout(r, 2000));
  }
  throw new Error('WordPress did not start');
}

await waitForSite();
const res = await fetch(base + '/wp-json/pageport-test/v1/figma');
const report = await res.json();
if (!report.lines) {
  console.log(JSON.stringify(report).slice(0, 2000));
  process.exit(1);
}
for (const line of report.lines) {
  console.log(line);
  if (line.startsWith('FAIL')) failed++;
}

const page = await fetch(report.url);
const html = await page.text();
check('front end answers 200', page.status === 200, page.status);
check('front end renders Elementor widgets', /elementor-widget-heading/.test(html) && /elementor-widget-button/.test(html) && /elementor-widget-image/.test(html), html.slice(0, 200));
check('front end has no PagePort section widget', !/elementor-widget-pageport-section/.test(html));
check('front end keeps the copy', html.includes('Qué hacemos') && html.includes('Reservar llamada'));
check('token absent from the front end', !html.includes(TOKEN));

console.log(`\n${failed ? failed + ' failed' : 'all passed'}  (page: ${report.url})`);
process.exit(failed ? 1 : 0);
