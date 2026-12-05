// What browsers write into the form of an edit page they load anew: the measurements behind the rule that the bundle
// never reloads a page (doc/limitations.rst). Not a test of the bundle: it prints what the browsers of
// this Playwright version do, against a plain Node HTTP server (Playwright's request interception and page.reload()
// change the browsers' behavior). Run it with `npm run browser-behavior` when a browser version changes.
//
// The edit page has a typed text field, an untouched one, one a script fills on every load ("scripted": written back
// means the browser restores after the page's scripts ran), a select box the user changes ("chosen"), an untouched
// one, a disabled one, an untouched checkbox and radio group, and a hidden field (the lock id). The user types into the
// first field and changes "chosen", the record changes on the server, then the page is loaded again in one of several
// ways; a redirect answers the first request after the change. "old page" means the browser showed the page from
// before (the lock id old too): consistent, the server refuses its form; it says whether the user's input is still
// there. "new page" means the server rendered it again (new lock id); the fields listed after it carry values of the
// old page. The cases with autocomplete="off" (on all fields but the hidden one, or on the choice fields only: select
// boxes, checkbox, radio buttons) measure what autocomplete="off" would change; the bundle does not use it, because it
// also drops the input of a page whose lock is still valid.

import { createServer } from 'node:http';
import { chromium, firefox, webkit } from '@playwright/test';

const FIELDS = ['typed', 'untouched', 'scripted', 'chosen', 'select', 'disabled', 'checkbox', 'radio', 'lock'];
const INPUT = { typed: 'typed', chosen: 'chosen' };

const page = (v, off) => {
  const all = off === 'all' ? ' autocomplete="off"' : '';
  const choice = off ? ' autocomplete="off"' : '';
  const option = (value) => `<option${v === value ? ' selected' : ''}>${value}</option>`;
  const radio = (value) => `<input type="radio" name="radio" value="${value}"${choice}${v === value ? ' checked' : ''}>`;

  return `<!doctype html><meta charset="utf-8"><title>edit</title><form method="post">
<input name="typed" value="${v}"${all}><input name="untouched" value="${v}"${all}><input name="scripted" value=""${all}>
<select name="chosen"${choice}>${option('old')}${option('new')}${option('chosen')}</select>
<select name="select"${choice}>${option('old')}${option('new')}</select>
<select name="disabled" disabled${choice}>${option('old')}${option('new')}</select>
<input type="checkbox" name="checkbox"${choice}${v === 'old' ? ' checked' : ''}>${radio('old')}${radio('new')}
<input type="hidden" name="lock" value="${v}"></form><a id="other" href="/other">other</a>
<script>
  document.forms[0].scripted.value = '${v}';
  window.result = { type: performance.getEntriesByType('navigation')[0]?.type };
</script>`;
};

const CASES = [
  { name: 'reload', cache: 'private', how: 'reload' },
  { name: 'reload (no-store)', cache: 'no-store', how: 'reload' },
  { name: 'back', cache: 'private', how: 'back' },
  { name: 'back (no-store)', cache: 'no-store', how: 'back' },
  { name: 'back (no-store), 303 to the same URL', cache: 'no-store', how: 'back', redirect: '/edit' },
  { name: 'back (no-store), 303 to another URL', cache: 'no-store', how: 'back', redirect: '/edit?moved' },
  { name: 'reload, 303 to another URL', cache: 'private', how: 'reload', redirect: '/edit?moved' },
  { name: 'link to the page', cache: 'private', how: 'link' },
  { name: 'location.replace()', cache: 'private', how: 'replace' },
  { name: 'reload, autocomplete="off"', cache: 'private', how: 'reload', off: 'all' },
  { name: 'reload, autocomplete="off" on choice fields', cache: 'private', how: 'reload', off: 'choice' },
  { name: 'back, autocomplete="off"', cache: 'private', how: 'back', off: 'all' },
  { name: 'back (no-store), autocomplete="off"', cache: 'no-store', how: 'back', off: 'all' },
  { name: 'back, autocomplete="off" on choice fields', cache: 'private', how: 'back', off: 'choice' },
  { name: 'back (no-store), autocomplete="off" on choice fields', cache: 'no-store', how: 'back', off: 'choice' },
];

const BROWSERS = [
  ['Firefox', () => firefox.launch()],
  ['Chromium without back/forward cache', () => chromium.launch({ channel: 'chromium' })],
  ['Chromium with back/forward cache', () => chromium.launch({ channel: 'chromium', ignoreDefaultArgs: ['--disable-back-forward-cache'] })],
  ['WebKit', () => webkit.launch()],
];

const state = { version: 'old', cache: 'private', redirect: null, off: null };
const server = createServer((request, response) => {
  const url = new URL(request.url, 'http://localhost');
  if (url.pathname !== '/edit') {
    response.setHeader('content-type', 'text/html');
    response.end('<title>other</title><p>other</p>');

    return;
  }
  if (state.redirect) {
    response.statusCode = 303;
    response.setHeader('location', state.redirect);
    response.end();
    state.redirect = null;

    return;
  }
  response.setHeader('content-type', 'text/html');
  response.setHeader('cache-control', state.cache === 'no-store' ? 'no-store' : 'max-age=0, must-revalidate, private');
  response.end(page(state.version, state.off));
});

async function measure(browser, base, { cache, how, redirect, off }) {
  const tab = await browser.newPage();
  try {
    Object.assign(state, { version: 'old', cache, redirect: null, off: off ?? null });
    await tab.goto(`${base}/other`);
    await tab.goto(`${base}/edit`);
    await tab.fill('input[name=typed]', 'typed');
    await tab.selectOption('select[name=chosen]', 'chosen');
    if (how === 'back') {
      await tab.click('#other');
      await tab.waitForURL('**/other');
    }
    Object.assign(state, { version: 'new', redirect: redirect ?? null });
    await tab.evaluate(() => { window.marker = true; });
    if (how === 'reload') {
      await tab.evaluate(() => window.location.reload());
    } else if (how === 'back') {
      await tab.goBack({ waitUntil: 'commit' }).catch(() => {});
    } else if (how === 'link') {
      await tab.evaluate(() => { window.location.href = '/edit'; });
    } else {
      await tab.evaluate(() => window.location.replace('/edit'));
    }
    try {
      await tab.waitForFunction(() => window.result && !window.marker && document.readyState === 'complete', null, { timeout: 8000 });
    }
    catch {
      return `no edit page (${tab.url()})`;
    }
    await tab.waitForTimeout(300);
    // A checked checkbox stands for "old", as the page renders it; a radio group for the value of its checked button.
    const values = await tab.evaluate(() => Object.fromEntries([...document.forms[0].elements]
      .filter((e) => 'radio' !== e.type || e.checked)
      .map((e) => [e.name, 'checkbox' === e.type ? (e.checked ? 'old' : 'new') : e.value])));
    if (values.lock === 'old') {
      const lost = Object.keys(INPUT).filter((field) => values[field] !== INPUT[field]);

      return lost.length ? `old page, input lost: ${lost.join(', ')}` : 'old page, input kept';
    }
    const written = FIELDS.filter((field) => field !== 'lock' && values[field] !== 'new');

    return written.length ? `new page, written back: ${written.join(', ')}` : 'new page, nothing written back';
  }
  finally {
    await tab.close();
  }
}

await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}`;
for (const [name, launch] of BROWSERS) {
  let browser;
  try {
    browser = await launch();
  }
  catch {
    console.log(`${name}: does not start here (npx playwright install)\n`);
    continue;
  }
  console.log(`${name} ${browser.version()}`);
  for (const testCase of CASES) {
    console.log(`  ${testCase.name.padEnd(52)} ${await measure(browser, base, testCase)}`);
  }
  console.log();
  await browser.close();
}
server.close();
