// public/app.js and the server in real browsers: alice and bob each in a browser context of their own, against the
// test app (playwright.config.mjs). The clock of each page is Playwright's, so a test runs the heartbeat when it wants
// (heartbeat()). Each test works with its own article and category, and each browser with its own records.

import { expect, test as base } from '@playwright/test';

const LOCK_FIELD = 'input[data-controller="vivace-admin-lock"]';
const LIST = '/admin/tests/app/article/list';

class User {
  constructor(context) {
    this.context = context;
  }

  /**
   * Opens an edit page, with Playwright's clock and a record of the requests the page sends. Without the clock for
   * the tests of the back button: its performance object knows no navigations, the type back_forward among them.
   */
  async open(path, { clock = true } = {}) {
    const page = await this.context.newPage();
    page.sent = [];
    page.on('request', (request) => page.sent.push(new URL(request.url()).pathname));
    // The admin asks before leaving a changed form
    page.on('dialog', (dialog) => dialog.accept());
    if (clock) {
      await page.clock.install();
    }
    await page.goto(path);
    await expect(page.locator(LOCK_FIELD)).toHaveCount(1);

    return page;
  }

  /**
   * The state of the lock the user gets on the edit page of the given path, as the server renders it. The request
   * takes the lock if it is free.
   */
  async lockState(path) {
    return /data-vivace-admin-lock-state-value="([a-z]+)"/.exec(await this.html(path))?.[1] ?? null;
  }

  /**
   * The user opens the edit page and leaves it again, in a browser tab of theirs that is not part of the test.
   */
  async takeAndLeave(path) {
    const html = await this.html(path);
    const token = /data-vivace-admin-lock-token-value="([^"]+)"/.exec(html)[1];
    const lock = /\[_vivace_admin_lock\]"[^>]*value="([0-9a-f]+)"/.exec(html)[1];
    const release = /data-vivace-admin-lock-release-url-value="([^"]+)"/.exec(html)[1];
    expect((await this.context.request.post(release, { form: { _token: token, lock } })).status()).toBe(204);
  }

  async html(path) {
    return (await this.context.request.get(path)).text();
  }
}

const test = base.extend({
  // records of their own for each browser: tests/App/prepare.mjs creates 100 articles, article n with category n
  n: async ({}, use, testInfo) => {
    await use((number) => number + (testInfo.project.name === 'firefox' ? 50 : 0));
  },
  alice: async ({ browser }, use) => {
    const context = await browser.newContext({ httpCredentials: { username: 'alice', password: 'alice' } });
    await use(new User(context));
    await context.close();
  },
  bob: async ({ browser }, use) => {
    const context = await browser.newContext({ httpCredentials: { username: 'bob', password: 'bob' } });
    await use(new User(context));
    await context.close();
  },
  // alice in a second browser, with a session of her own
  alicesLaptop: async ({ browser }, use) => {
    const context = await browser.newContext({ httpCredentials: { username: 'alice', password: 'alice' } });
    await use(new User(context));
    await context.close();
  },
});

const article = (n, action = 'edit') => `/admin/tests/app/article/${n}/${action}`;
const category = (n, action = 'edit') => `/admin/tests/app/category/${n}/${action}`;

/**
 * Runs the page's intervals for a heartbeat and returns the answer to it.
 */
async function heartbeat(page) {
  const response = page.waitForResponse((r) => r.url().endsWith('/lock/heartbeat'));
  await page.clock.runFor(61_000);

  return response;
}

/**
 * The submit buttons of the edit form (of the page, or of the modal).
 */
function submitButtons(within) {
  return within.locator(`form:has(${LOCK_FIELD}) button[type="submit"]`);
}

async function expectAllDisabled(buttons) {
  await expect(buttons.first()).toBeVisible();
  for (const button of await buttons.all()) {
    await expect(button).toBeDisabled();
  }
}

/**
 * Releases the page's lock the way another tab of the same user would, when it is closed.
 */
async function releaseLikeAnotherTab(page) {
  const field = page.locator(LOCK_FIELD);
  const response = await page.request.post(await field.getAttribute('data-vivace-admin-lock-release-url-value'), {
    form: { _token: await field.getAttribute('data-vivace-admin-lock-token-value'), lock: await field.inputValue() },
  });
  expect(response.status()).toBe(204);
}

/**
 * The browser's back button, from the list back to the edit page, and the heartbeat the page sends right away. Chromium
 * restores the page from its back/forward cache (pageshow), Firefox under Playwright loads it from its HTTP cache, with
 * the input the user had typed (a navigation of the type back_forward): either way it is the page the user left.
 */
async function back(page, testInfo) {
  await page.evaluate(() => { window.keptByTheBrowser = true; });
  await page.goto(LIST);
  const answered = page.waitForResponse((r) => r.url().endsWith('/lock/heartbeat'));
  // a page restored from the cache fires no load event
  await page.goBack({ waitUntil: 'commit' });
  const response = await answered;

  const restored = await page.evaluate(() => true === window.keptByTheBrowser);
  expect(restored, 'restored from the back/forward cache').toBe('chromium' === testInfo.project.name);

  return response;
}

/**
 * Reloads the page the way the user does (F5) and returns the answer to its request. Playwright's page.reload() is a
 * new navigation in Firefox, where the browser writes none of the old page's values into the new one.
 */
async function reload(page) {
  const response = page.waitForResponse((r) => r.request().isNavigationRequest());
  await page.evaluate(() => window.location.reload());

  return response;
}

/**
 * The page navigates to the given edit page by itself; returns the answer to its request.
 */
function navigatesTo(page, path) {
  return page.waitForResponse((r) => r.request().isNavigationRequest() && new URL(r.url()).pathname === path);
}

/**
 * Leaves the page for the list and waits until its release went out. Chromium reports no requests of a page that goes
 * into its back/forward cache: there the test waits a while (that the release arrives at all, the tests that wait for
 * its effect show).
 */
async function leave(page, testInfo) {
  if ('chromium' === testInfo.project.name) {
    await page.goto(LIST);
    await page.waitForTimeout(1500);

    return;
  }

  const sent = page.waitForRequest((r) => r.url().endsWith('/lock/release'));
  await page.goto(LIST);
  await sent;
}

/**
 * The user opens the edit page, changes the title and saves it with "Update and close".
 */
async function saveAs(user, path, newTitle) {
  const page = await user.open(path);
  await page.locator('input[name$="[title]"]').fill(newTitle);
  await page.locator('button[name="btn_update_and_list"]').click();
  await page.waitForURL(/\/list/);
  await page.close();
}

async function title(user, n) {
  const html = await user.html(article(n, 'show'));

  return /<th[^>]*>\s*Title\s*<\/th>\s*<td[^>]*>\s*([^<]*?)\s*<\/td>/.exec(html)?.[1] ?? null;
}

test('another user sees the form disabled and who is editing it', async ({ alice, bob, n }) => {
  await alice.open(article(n(1)));

  const page = await bob.open(article(n(1)));

  await expect(page.locator('.alert')).toContainText('alice has been editing this item since');
  await expect(page.locator('input[name$="[title]"]')).toBeDisabled();
  await expectAllDisabled(submitButtons(page));
});

test('the heartbeat keeps the lock with the id of the page, leaving the page releases it', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(2)));

  const response = await heartbeat(page);
  expect(response.status()).toBe(200);
  expect(response.request().postData()).toContain(await page.locator(LOCK_FIELD).inputValue());
  expect(await bob.lockState(article(n(2)))).toBe('foreign');

  await page.goto(LIST);
  await expect.poll(() => bob.lockState(article(n(2)))).toBe('own');
});

test('back button: the page resumes its lock if nobody took the record in between', async ({ alice, bob, n }, testInfo) => {
  const page = await alice.open(article(n(3)), { clock: false });

  expect((await back(page, testInfo)).status()).toBe(200);

  await expect(page.locator('.alert-warning')).toHaveCount(0);
  for (const button of await submitButtons(page).all()) {
    await expect(button).toBeEnabled();
  }
  expect(await bob.lockState(article(n(3)))).toBe('foreign');
});

test('back button after someone else changed the record: the page cannot save over it', async ({ alice, bob, n }, testInfo) => {
  const page = await alice.open(article(n(4)), { clock: false });
  await page.locator('input[name$="[title]"]').fill('Changed by alice');
  // what back() does, but bob edits the record while alice is on the list
  await page.evaluate(() => { window.keptByTheBrowser = true; });
  await page.goto(LIST);
  await saveAs(bob, article(n(4)), 'Changed by bob');

  const answered = page.waitForResponse((r) => r.url().endsWith('/lock/heartbeat'));
  await page.goBack({ waitUntil: 'commit' });
  expect((await answered).status()).toBe(409);
  expect(await page.evaluate(() => true === window.keptByTheBrowser)).toBe('chromium' === testInfo.project.name);

  // the page alice left: with her input in Chromium (back/forward cache), as it was loaded in Firefox (HTTP cache)
  await expect(page.locator('input[name$="[title]"]')).not.toHaveValue('Changed by bob');
  await expect(page.locator('.alert-warning')).toContainText('Someone else may have changed this item since this page was loaded;');
  await expectAllDisabled(submitButtons(page));
  expect(await title(bob, n(4))).toBe('Changed by bob');
});

test('the page says so when someone else holds the lock now', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(5)));
  await releaseLikeAnotherTab(page);
  expect(await bob.lockState(article(n(5)))).toBe('own');

  const response = await heartbeat(page);

  expect(response.status()).toBe(409);
  await expect(page.locator('.alert-warning')).toContainText('bob is editing this item now.');
  await expectAllDisabled(submitButtons(page));
});

test('the same user in another browser sees the form disabled and takes the record over from there', async ({ alice, alicesLaptop, n }) => {
  const office = await alice.open(article(n(20)));
  const officeTab = await alice.open(article(n(20)));

  const laptop = await alicesLaptop.open(article(n(20)));
  await expect(laptop.locator('.alert')).toContainText('You have been editing this item in another browser since');
  await expect(laptop.locator('input[name$="[title]"]')).toBeDisabled();

  await laptop.getByRole('link', { name: 'Edit it here instead' }).click();
  await expect(laptop.locator(LOCK_FIELD)).toHaveAttribute('data-vivace-admin-lock-state-value', 'own');
  await expect(laptop.locator('input[name$="[title]"]')).toBeEnabled();
  expect(new URL(laptop.url()).search, 'the address takes nothing over when loaded again').toBe('');

  // in the office: the form of one tab is refused before the heartbeat came, then the heartbeat of the other tab says
  // so (the clock is the browser's, it runs the heartbeat of both)
  await officeTab.locator('input[name$="[title]"]').fill('Changed in the office');
  const submitted = officeTab.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/edit'));
  await officeTab.locator('button[name="btn_update_and_edit"]').click();
  await submitted;
  const reason = officeTab.locator('.alert-danger').filter({ hasText: 'so your changes here were not saved' });
  await expect(reason).toContainText('You have been editing this item in another browser since');
  await expect(reason.locator('a')).toHaveText('Edit it here instead (the other browser can then no longer save it)');
  await expect(officeTab.locator('.alert-danger')).toHaveCount(1);
  await expect(officeTab.locator('.alert-warning')).toHaveCount(0);
  await expect(officeTab.locator('input[name$="[title]"]')).toHaveValue('Changed in the office');

  const response = await heartbeat(office);
  expect(response.status()).toBe(409);
  await expect(office.locator('.alert-warning')).toContainText('You are editing this item in another browser now.');
  await expectAllDisabled(submitButtons(office));

  // its link takes the record back, with the current version
  await office.locator('.alert-warning a', { hasText: 'Edit it here instead' }).click();
  await expect(office.locator(LOCK_FIELD)).toHaveAttribute('data-vivace-admin-lock-state-value', 'own');
  expect(new URL(office.url()).search).toBe('');
});

test('a page that lost its lock cannot save; the form keeps the input and gives the reason', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(6)));
  await releaseLikeAnotherTab(page);
  await bob.takeAndLeave(article(n(6)));

  await page.locator('input[name$="[title]"]').fill('Changed by alice');
  const submitted = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/edit'));
  await page.locator('button[name="btn_update_and_edit"]').click();
  await submitted;

  await expect(page.locator('.alert-danger').filter({ hasText: 'so your changes were not saved' })).toContainText('Someone else may have changed this item since this page was loaded, so your changes were not saved.');
  await expect(page.locator('body')).not.toContainText('Another user has modified');
  await expect(page.locator('input[name$="[title]"]')).toHaveValue('Changed by alice');
  await expectAllDisabled(submitButtons(page));
  const reason = page.locator('.alert-danger').filter({ hasText: 'so your changes were not saved' });
  await expect(page.locator('.alert-danger'), 'without the admin\'s general message').toHaveCount(1);
  await expect(reason.locator('a')).toHaveText('Load the current version');
  await expect(reason.locator('a')).toHaveAttribute('href', new RegExp(`${article(n(6))}$`));
  await expect(page.locator('.alert-warning'), 'the link is next to the reason, not one more message').toHaveCount(0);
  expect(await title(bob, n(6))).toBe(`Article ${n(6)}`);
});

test('closing a modal without saving releases the lock of its record and stops its heartbeat', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(7)));
  await page.locator('a[onclick*="start_field_dialog_form_edit_"]').click();
  const modal = page.locator('.modal').filter({ has: page.locator(LOCK_FIELD) });
  await expect(modal).toBeVisible();
  expect(await bob.lockState(category(n(7)))).toBe('foreign');

  await modal.locator('[data-dismiss="modal"]').first().click();
  await expect(modal).toBeHidden();
  await expect.poll(() => page.sent.filter((path) => path === category(n(7), 'lock/release')).length).toBe(1);
  expect((await heartbeat(page)).url()).toContain(article(n(7), 'lock/heartbeat'));

  expect(page.sent.filter((path) => path === category(n(7), 'lock/heartbeat'))).toEqual([]);
  expect(await bob.lockState(category(n(7)))).toBe('own');
  expect(await bob.lockState(article(n(7)))).toBe('foreign');
});

test('saving in a modal releases the lock of its record, and the closed modal does not take it back', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(8)));
  await page.locator('a[onclick*="start_field_dialog_form_edit_"]').click();
  const modal = page.locator('.modal').filter({ has: page.locator(LOCK_FIELD) });
  await expect(modal).toBeVisible();

  await modal.locator('input[name$="[name]"]').fill('Changed by alice');
  await modal.locator('button[type="submit"]').first().click();
  await expect(modal).toBeHidden();
  await heartbeat(page);
  await heartbeat(page);

  expect(page.sent.filter((path) => path === category(n(8), 'lock/heartbeat'))).toEqual([]);
  expect(await bob.html(category(n(8)))).toContain('value="Changed by alice"');
  expect(await bob.lockState(category(n(8)))).toBe('own');
});

test('a modal of a record someone else edits says so and cannot be saved', async ({ alice, bob, n }) => {
  expect(await bob.lockState(category(n(9)))).toBe('own');

  const page = await alice.open(article(n(9)));
  await page.locator('a[onclick*="start_field_dialog_form_edit_"]').click();
  const modal = page.locator('.modal').filter({ has: page.locator(LOCK_FIELD) });
  await expect(modal).toBeVisible();

  await expect(modal.locator('.alert-warning')).toContainText(/bob has been editing this item since \d\d:\d\d\./);
  await expectAllDisabled(submitButtons(modal));

  await modal.locator('[data-dismiss="modal"]').first().click();
  await expect(modal).toBeHidden();
  expect(page.sent.filter((path) => path === category(n(9), 'lock/release'))).toEqual([]);
});

test('a reload after the lock changed keeps the new lock; the browser restores no older id into the field', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(10)));
  const before = await page.locator(LOCK_FIELD).inputValue();
  await releaseLikeAnotherTab(page);
  await bob.takeAndLeave(article(n(10)));

  const response = await reload(page);
  const rendered = /\[_vivace_admin_lock\]"[^>]*value="([0-9a-f]+)"/.exec(await response.text())[1];

  expect(rendered).not.toBe(before);
  await expect(page.locator(LOCK_FIELD)).toHaveValue(rendered);
  expect((await heartbeat(page)).status()).toBe(200);
});

test('reloading the edit page keeps its lock', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(13)));

  await reload(page);
  await expect(page.locator(LOCK_FIELD)).toHaveCount(1);
  // whatever the browser sent when it left the old page has arrived
  await page.waitForTimeout(1000);

  expect(await bob.lockState(article(n(13)))).toBe('foreign');
});

test('leaving the older of two tabs keeps the lock for the newer one', async ({ alice, bob, n }, testInfo) => {
  const olderTab = await alice.open(article(n(14)));
  const newerTab = await alice.open(article(n(14)));

  await leave(olderTab, testInfo);
  expect(await bob.lockState(article(n(14)))).toBe('foreign');

  await leave(newerTab, testInfo);
  await expect.poll(() => bob.lockState(article(n(14)))).toBe('own');
});

test('saving and staying on the edit page keeps the lock', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(15)));
  await page.locator('input[name$="[title]"]').fill('Changed by alice');

  await page.locator('button[name="btn_update_and_edit"]').click();
  await expect(page.locator('.alert-success')).toBeVisible();
  await expect(page.locator(LOCK_FIELD)).toHaveCount(1);
  await page.waitForTimeout(1000);

  expect(await title(bob, n(15))).toBe('Changed by alice');
  expect(await bob.lockState(article(n(15)))).toBe('foreign');
  expect((await heartbeat(page)).status()).toBe(200);
});

test('a field that is only moved within the page keeps the lock, and a page that lost it stays without', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(16)));
  // Stimulus disconnects the controller and connects it again
  const move = () => page.evaluate((selector) => {
    const field = document.querySelector(selector);
    const [parent, next] = [field.parentNode, field.nextSibling];
    field.remove();
    parent.insertBefore(field, next);
  }, LOCK_FIELD);

  await move();
  expect((await heartbeat(page)).status()).toBe(200);
  expect(page.sent.filter((path) => path.endsWith('/lock/release'))).toEqual([]);

  await releaseLikeAnotherTab(page);
  expect(await bob.lockState(article(n(16)))).toBe('own');
  expect((await heartbeat(page)).status()).toBe(409);

  await move();
  await page.clock.runFor(180_000);
  expect(page.sent.filter((path) => path.endsWith('/lock/heartbeat'))).toHaveLength(2);
  await expect(page.locator('.alert-warning')).toHaveCount(1);
});

test('a read-only page opens the form by itself once the other user is done, with the current version', async ({ alice, bob, n }) => {
  const alicesPage = await alice.open(article(n(17)));
  const page = await bob.open(article(n(17)));
  await expect(page.locator('select[name$="[status]"]')).toBeDisabled();
  expect((await heartbeat(page)).status()).toBe(409);
  await expect(page.locator('input[name$="[title]"]')).toBeDisabled();

  await alicesPage.locator('input[name$="[title]"]').fill('Changed by alice');
  await alicesPage.locator('select[name$="[status]"]').selectOption('published');
  await alicesPage.locator('button[name="btn_update_and_list"]').click();
  await alicesPage.waitForURL(/\/list/);

  const opened = navigatesTo(page, article(n(17)));
  await heartbeat(page);
  await opened;

  await expect(page.locator(LOCK_FIELD)).toHaveAttribute('data-vivace-admin-lock-state-value', 'own');
  // a page of its own: Firefox writes the values of the read-only page into a reloaded one, the select box among them
  await expect(page.locator('select[name$="[status]"]')).toHaveValue('published');
  await expect(page.locator('input[name$="[title]"]')).toHaveValue('Changed by alice');
  for (const button of await submitButtons(page).all()) {
    await expect(button).toBeEnabled();
  }
  expect(await alice.lockState(article(n(17)))).toBe('foreign');
});

test('a read-only page in a tab the user does not look at waits until they do', async ({ alice, bob, n }) => {
  const alicesPage = await alice.open(article(n(18)));
  const page = await bob.open(article(n(18)));
  const show = (state) => page.evaluate((visibility) => {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
    document.dispatchEvent(new Event('visibilitychange'));
  }, state);
  await show('hidden');
  await releaseLikeAnotherTab(alicesPage);

  await page.clock.runFor(181_000);
  expect(page.sent.filter((path) => path.endsWith('/lock/heartbeat'))).toEqual([]);

  const opened = navigatesTo(page, article(n(18)));
  await show('visible');
  await opened;
  await expect(page.locator(LOCK_FIELD)).toHaveAttribute('data-vivace-admin-lock-state-value', 'own');
});

test('a page that lost its lock links to the current version, which shows none of the old input', async ({ alice, bob, n }) => {
  const page = await alice.open(article(n(19)));
  await page.locator('input[name$="[title]"]').fill('Changed by alice');
  await page.locator('select[name$="[status]"]').selectOption('published');
  await releaseLikeAnotherTab(page);
  await saveAs(bob, article(n(19)), 'Changed by bob');

  expect((await heartbeat(page)).status()).toBe(409);
  const opened = navigatesTo(page, article(n(19)));
  await page.locator('.alert-warning a', { hasText: 'Load the current version' }).click();
  await opened;

  // a page of its own: Firefox writes the input of the old page into a reloaded one, next to its new lock
  await expect(page.locator(LOCK_FIELD)).toHaveAttribute('data-vivace-admin-lock-state-value', 'own');
  await expect(page.locator('input[name$="[title]"]')).toHaveValue('Changed by bob');
  await expect(page.locator('select[name$="[status]"]')).toHaveValue('draft');
});

test('the same article through the child admin of its category has one lock', async ({ alice, bob, n }) => {
  const page = await alice.open(`/admin/tests/app/category/${n(11)}/article/${n(11)}/edit`);

  const response = await heartbeat(page);

  expect(response.status()).toBe(200);
  expect(response.url()).toContain(`/category/${n(11)}/article/${n(11)}/lock/heartbeat`);
  expect(await bob.lockState(article(n(11)))).toBe('foreign');
});

test('an edit page with an embedded admin form has one lock, the one of its record', async ({ alice, n }) => {
  const page = await alice.open(article(n(12)));

  await expect(page.locator('input[name$="[author][name]"]')).toHaveCount(1);
  await expect(page.locator(LOCK_FIELD)).toHaveCount(1);
  expect((await heartbeat(page)).url()).toContain(article(n(12), 'lock/heartbeat'));
});
