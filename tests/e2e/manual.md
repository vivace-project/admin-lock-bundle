# Browser test by hand

Checks the lock bundle in a browser that the Playwright tests do not cover (Safari, a mobile browser, a browser with
special settings). The cases are the same as in `tests/e2e/lock.spec.mjs`. Duration: about 20 minutes.

alice and bob each need a session of their own. In Safari, alice is a normal window and bob a private window (⇧⌘N): a
private window has cookies of its own and asks for the password separately. Log in with HTTP basic, password as the
name (`alice`/`alice`, `bob`/`bob`).

## Preparation

In the root directory of the bundle, with PHP 8.4, Composer and Node 22:

```bash
composer install
npm ci
node -e "import('./tests/App/prepare.mjs').then((app) => app.prepare('manual'))"
APP_ENV=manual php -S 127.0.0.1:8000 -t tests/App/public tests/App/public/index.php
```

The environment `manual` has 100 articles (article n with category n), a heartbeat every 5 seconds and a `ttl` of 20
seconds, instead of 60 and 300. Each case takes its own article. For a new run, stop the server and repeat the `node`
line.

In Safari, turn on the "Develop" menu (Settings → Advanced → "Show features for web developers"). In alice's window,
open the Web Inspector (⌥⌘I), tab "Network": `heartbeat` and `release` appear there with their status.

The URLs:

- Edit page of article n: `http://127.0.0.1:8000/admin/tests/app/article/n/edit`
- Edit page of category n: `http://127.0.0.1:8000/admin/tests/app/category/n/edit`

## Cases

### 1. Locked for the second user, opens by itself (article 1)

1. alice opens article 1.
2. bob opens article 1.
3. alice changes "Status" to "Published" and clicks "Update and close".
4. bob waits at most 5 seconds without doing anything.

**Expected:** In step 2, bob's form is greyed out, the buttons are disabled, and at the top it says "alice has been
editing this item since ... the form opens for editing as soon as they are done." In step 4, bob's page loads itself
anew: the form is editable and shows "Published". **A bug would be:** "Draft" (Safari would have written the old value
of the select box into the new page).

### 2. Heartbeat and release on leaving (article 2)

1. alice opens article 2 and waits 15 seconds.
2. alice clicks "Articles" in the menu on the left.
3. bob opens article 2.

**Expected:** In alice's Network tab, a `heartbeat` with status 200 every 5 seconds; on leaving, a `release` (204).
bob can edit article 2.

### 3. Reloading keeps the lock (article 3)

1. alice opens article 3 and reloads the page with ⌘R.
2. bob opens article 3.

**Expected:** bob sees the form locked.

### 4. Back button, nobody came in between (article 4)

1. alice opens article 4, types something into "Title", does not save.
2. alice clicks "Articles", then the browser's back button.
3. bob opens article 4.

**Expected:** For alice, right after coming back, a `heartbeat` with status 200, no warning, buttons active. bob sees
the form locked. **Note down:** Is alice's typed text still in the field? (Yes: Safari took the page from the
back/forward cache. No: loaded anew.)

### 5. Back button, someone else saved in the meantime (article 5): the most important case

1. alice opens article 5, types "Alice" into "Title", does not save, clicks "Articles".
2. bob opens article 5, changes "Title" to "Bob", clicks "Update and close".
3. alice clicks the back button.
4. If alice sees an active save button: click "Update".
5. bob opens article 5.

**Expected:** For alice either (a) a yellow warning "Someone else may have changed this item since this page was
loaded ..." with disabled buttons (`heartbeat` with status 409) and the link "Load the current version", which opens a
page with "Bob", or (b) the page shows "Bob", that is the current version. In step 5, bob then sees "Bob" in the title.
**A bug would be:** alice's "Alice" is saved although the page shows the warning or showed "Bob" before. If Safari
loaded the page anew and wrote "Alice" back into the field itself (no `heartbeat` with 409, but "Alice" in the field),
that is the known limitation from `doc/limitations.rst`: note it down.

### 6. Two tabs (article 7)

1. alice opens article 7 in a tab, then in a second tab (⌘T, same URL).
2. alice closes the first (older) tab.
3. bob opens article 7: locked?
4. alice closes the second tab. bob reloads (⌘R).

**Expected:** Locked in step 3, editable in step 4.

### 7. The page loses the lock while it is open (article 8)

1. alice opens article 8 in tab A, then in tab B; closes tab B.
2. bob opens article 8 (he gets it, because tab B released the lock).
3. alice switches back to tab A and waits at most 5 seconds.

**Expected:** In tab A, "bob is editing this item now. Your changes can no longer be saved." appears with the link
"Load the current version", the buttons are disabled. The link opens the locked page (bob holds the lock); it opens by
itself as soon as bob leaves article 8.

### 8. Closing the modal releases the lock (article 9)

1. alice opens article 9, clicks the pencil (edit) of the field "Category": a modal with the category opens.
2. bob opens category 9: locked?
3. alice closes the modal with "×". bob reloads.

**Expected:** Locked in step 2, editable in step 3. In alice's Network tab, a `release` for `/category/9/`, after that
no more `heartbeat` for the category (only for the article).

### 9. Saving in the modal (article 10)

1. alice opens article 10, opens the modal of the category, changes "Name", clicks "Update" in the modal.
2. Wait 15 seconds.
3. bob opens category 10.

**Expected:** The modal closes, bob can edit the category and sees the new name. No more `heartbeat` for
`/category/10/` from alice.

### 10. Tab in the background (article 11)

1. alice opens article 11, then switches to another tab or application for a minute.
2. bob opens article 11 and **notes down** whether it is locked.
3. alice comes back and waits 5 seconds.

**Expected:** If it was free for bob (Safari paused the heartbeat in the background, the lock expired after 20
seconds), alice's page shows "bob is editing this item now" after she comes back. If it was locked, alice goes on
working normally. Either is fine; it would not be fine if both could save.

### 11. Reloading after the page lost the lock (article 12): observe only

1. alice opens article 12 in tab A, types "Alice" into "Title", selects "Published" for "Status", does not save.
2. alice opens article 12 in tab B and closes tab B (that releases the lock).
3. bob opens article 12, changes "Title" to "Bob", clicks "Update and close".
4. In tab A, alice waits for the yellow warning and then presses ⌘R (not the link).

**Note down:** What does tab A show afterwards, "Alice" and "Published" (Safari writes the old values back, like
Firefox) or "Bob" and "Draft" (like Chromium)? Either is the known limitation from `doc/limitations.rst`, not a bug of the bundle;
the note shows whether it affects Safari as well.

### 12. The same user in a second browser (article 13)

This needs a second browser (or a private window) in which alice logs in as well.

1. alice opens article 13 in the first browser.
2. alice opens article 13 in the second browser: locked, with "You have been editing this item in another browser
   since ..." and the link "Edit it here instead"?
3. In the second browser, click the link: is the form editable, the URL without `?_vivace_admin_lock_take_over`?
4. In the first browser, change "Title" and click "Update" (or wait 5 seconds for the yellow warning).

**Expected:** In step 4, nothing is saved. Above the form there is only one message: "You have been editing this item
in another browser since ..., so your changes here were not saved." with the link "Edit it here instead" (after the
yellow warning: "You are editing this item in another browser now ..." with the same link). The input is still in the
field. The link opens the form editable with the current version, and the second browser loses the lock.

## Feedback

For each case "OK" or the deviation, plus the Safari version (Safari → About Safari) and, for cases 4, 10 and 11, the
note. For a deviation, a screenshot of the Network tab with the `heartbeat` and `release` requests helps.

| Case | Result | Note |
|---|---|---|
| 1 Locked, opens by itself | | |
| 2 Heartbeat, release on leaving | | |
| 3 Reloading | | |
| 4 Back, nobody in between | | Text still there? |
| 5 Back, someone saved | | |
| 6 Two tabs | | |
| 7 Lock lost, page open | | |
| 8 Closing the modal | | |
| 9 Saving in the modal | | |
| 10 Tab in the background | | Locked for bob? |
| 11 Reloading after a lost lock | | Alice/Published or Bob/Draft? |
| 12 Second browser, taking over | | |
