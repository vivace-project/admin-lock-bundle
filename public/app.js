/*
 * vivace-project/admin-lock-bundle: the Stimulus controller "vivace-admin-lock" on the hidden field of the edit form.
 * The field holds the id of the page's lock. The controller keeps that lock with a heartbeat and releases it when the
 * page or its modal is left; the server answers 409 once the page lost its lock. A read-only page (someone else is
 * editing the record) loads itself anew once the record is free.
 *
 * A page that needs the current version is loaded as a page of its own (location.replace(), a link), never reloaded:
 * Firefox writes the values of the old page into the form of a reloaded one, select boxes the user never touched
 * among them, next to the new page's lock.
 *
 * No build: it registers on the Stimulus application of the admin's app.js (window.vivaceApplication), like the date
 * picker of vivace-project/form-extensions. Themes that replace the admin's scripts provide it under the same name.
 */
(() => {
  const { stimulus, vivaceApplication } = window;
  if (!stimulus || !vivaceApplication) {
    // eslint-disable-next-line no-console
    console.warn('vivace-project/admin-lock-bundle: no Stimulus application (window.vivaceApplication). The locks of edit pages are not kept alive and expire after their time.');

    return;
  }

  const MODAL_HIDDEN = 'hidden.bs.modal';

  // the page came back with the browser's back button without its back/forward cache (from its HTTP cache, maybe)
  const backForward = () => window.performance?.getEntriesByType?.('navigation')[0]?.type === 'back_forward';


  class LockController extends stimulus.Controller {
    static values = {
      // "own": the page holds the lock; "foreign": someone else does (the form is read-only, the page waits for the
      // lock); "lapsed": the page lost its lock (its submitted form was refused)
      state: String,
      heartbeatUrl: String,
      releaseUrl: String,
      token: String,
      // the token of the page: only the page that took or resumed the lock last releases it
      page: String,
      // seconds between two heartbeats
      interval: Number,
      // the message about the other user's lock, for a form in a modal (no flash messages there)
      message: String,
      // the link to the edit page in the messages of a page that lost its lock (not in a modal)
      currentUrl: String,
      currentLabel: String,
      // why the submitted form was refused, as the error at the form says it: the link goes next to it
      reason: String,
    };

    connect() {
      this.form = this.element.form;
      if (!this.form) {
        return;
      }

      // someone else is editing the record: nothing to keep alive, and saving is refused
      if (this.stateValue === 'foreign') {
        this.disableSubmit();
        if (this.messageValue) {
          this.notice(this.messageValue);
        }
        this.wait();

        return;
      }

      // the submitted form was refused (the reason is at the form): the way to the current version
      if (this.stateValue !== 'own') {
        this.disableSubmit();
        this.linkFromTheReason();

        return;
      }

      // connected again after it was moved, but the page keeps no lock alive any more (see end())
      if (this.ended) {
        return;
      }

      // a submitted form decides on the server (saved and left, or shown again with a new field)
      this.active = true;
      this.submitting = false;
      this.released = false;
      this.onSubmit = () => {
        this.submitting = true;
      };
      this.onPageHide = () => this.release();
      // back from the browser's back/forward cache: the page released its lock when it was left, resume it right away
      this.onPageShow = (event) => {
        if (event.persisted) {
          this.heartbeat();
        }
      };
      this.onModalHidden = () => this.close();
      this.form.addEventListener('submit', this.onSubmit);
      window.addEventListener('pagehide', this.onPageHide);
      window.addEventListener('pageshow', this.onPageShow);

      // A modal keeps its content when it is closed (the admin empties it only when it opens again). Bootstrap 3 (the admin's
      // theme) triggers its events through jQuery only, Bootstrap 5 as DOM events (and through jQuery if there is one).
      this.modal = this.element.closest('.modal');
      if (this.modal) {
        this.modal.addEventListener(MODAL_HIDDEN, this.onModalHidden);
        window.jQuery?.(this.modal).on(MODAL_HIDDEN, this.onModalHidden);
      }

      this.timer = window.setInterval(() => this.heartbeat(), this.intervalValue * 1000);
      // a page the browser loaded again from its cache may have lost its lock since: ask right away
      if (backForward()) {
        this.heartbeat();
      }
    }

    disconnect() {
      window.clearInterval(this.timer);
      if (this.onVisible) {
        document.removeEventListener('visibilitychange', this.onVisible);
        window.removeEventListener('pageshow', this.onPageShow);
      }

      // a page that kept no lock alive (see connect())
      if (!this.onSubmit) {
        return;
      }

      this.form.removeEventListener('submit', this.onSubmit);
      window.removeEventListener('pagehide', this.onPageHide);
      window.removeEventListener('pageshow', this.onPageShow);
      if (this.modal) {
        this.modal.removeEventListener(MODAL_HIDDEN, this.onModalHidden);
        window.jQuery?.(this.modal).off(MODAL_HIDDEN, this.onModalHidden);
      }

      // removed with its modal: released; only moved within the page: it is connected again right away
      window.setTimeout(() => {
        if (!this.element.isConnected) {
          this.release();
        }
      });
    }

    async heartbeat() {
      if (!this.active) {
        return;
      }

      try {
        const response = await fetch(this.heartbeatUrlValue, {
          method: 'POST',
          body: this.formData(),
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!this.active) {
          return;
        }

        if (response.status === 409) {
          // someone else holds the lock now, or the page lost it: saving would be refused
          this.end();
          this.released = true;
          this.disableSubmit();
          const answer = await response.json();
          this.notice(answer.message, answer.link);
        } else if (response.ok) {
          // resumed after the page came back from the browser's cache
          this.released = false;
        }
      } catch {
        // no connection: the next heartbeat tries again, the lock lasts a few of them
      }
    }

    // Someone else is editing the record: the page asks with the heartbeat (without a lock) whether the record is free,
    // and then loads itself anew to get the lock and the current version. Only while it is visible, so nobody takes a
    // lock in a tab they are not looking at; a page in a modal does not (it would load the page into the modal).
    wait() {
      if (this.element.closest('.modal')) {
        return;
      }

      // back in view, or back from the browser's back/forward cache
      this.onVisible = () => this.check();
      this.onPageShow = (event) => {
        if (event.persisted) {
          this.check();
        }
      };
      document.addEventListener('visibilitychange', this.onVisible);
      window.addEventListener('pageshow', this.onPageShow);
      this.timer = window.setInterval(() => this.check(), this.intervalValue * 1000);
    }

    async check() {
      if (this.opening || document.visibilityState !== 'visible') {
        return;
      }

      try {
        const response = await fetch(this.heartbeatUrlValue, {
          method: 'POST',
          body: this.formData(),
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (response.status === 409 && (await response.json()).free && !this.opening) {
          this.opening = true;
          window.clearInterval(this.timer);
          window.location.replace(window.location.href);
        }
      } catch {
        // no connection: the next interval asks again
      }
    }

    // The modal was closed: after saving, the server released the lock already; closing it without saving releases it
    // here, also while a form was submitted (its request resumes the lock if it arrives later).
    close() {
      this.end();
      this.submitting = false;
      this.release();
    }

    // for good: the page lost its lock, or its modal was closed
    end() {
      this.active = false;
      this.ended = true;
      window.clearInterval(this.timer);
    }

    release() {
      if (this.stateValue !== 'own' || this.submitting || this.released) {
        return;
      }

      this.released = true;
      navigator.sendBeacon(this.releaseUrlValue, this.formData());
    }

    // the token against CSRF, the id of the page's lock and the token of the page
    formData() {
      const body = new FormData();
      body.append('_token', this.tokenValue);
      body.append('lock', this.element.value);
      body.append('page', this.pageValue);

      return body;
    }

    // links (delete) stay, the server refuses them with a message
    disableSubmit() {
      this.form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
        button.disabled = true;
      });
    }

    // with the link to the current version, or the one the server gives instead, if the page has one (not in a modal)
    notice(text, link = null) {
      if (!text && !this.currentUrlValue) {
        return;
      }

      const alert = document.createElement('div');
      alert.className = 'alert alert-warning';
      alert.setAttribute('role', 'alert');
      alert.textContent = text;
      if (this.currentUrlValue) {
        alert.append(text ? ' ' : '', this.currentLink(link));
      }
      this.form.prepend(alert);
    }

    // The link to the current version goes into the alert of the form's error that gives the reason (the admin renders the
    // errors of the form as alerts), not into one more message; into a notice of its own if the theme has no such alert.
    linkFromTheReason() {
      if (!this.currentUrlValue) {
        return;
      }

      const reason = this.reasonValue
        && [...this.form.querySelectorAll('.alert')].find((alert) => alert.textContent.includes(this.reasonValue));
      if (reason) {
        reason.append(' ', this.currentLink());

        return;
      }
      this.notice('');
    }

    // The edit page as a page of its own. The server may give another link ({url, label}): the edit page that takes the
    // record over, if the user holds the lock in another browser.
    currentLink(given = null) {
      const link = document.createElement('a');
      link.className = 'alert-link';
      link.href = given?.url ?? this.currentUrlValue;
      link.textContent = given?.label ?? this.currentLabelValue;

      return link;
    }
  }

  vivaceApplication.register('vivace-admin-lock', LockController);
})();
