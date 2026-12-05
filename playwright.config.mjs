// Browser tests of the lock bundle (tests/e2e) against the test app behind PHP's built-in web server, environment
// "e2e" (tests/App/prepare.mjs prepares it). The tests run one after the other: alice and bob share the test app's
// locks, and each test works with its own article.

import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.E2E_PORT ?? 8765);

export default defineConfig({
  testDir: 'tests/e2e',
  globalSetup: './tests/e2e/global-setup.mjs',
  fullyParallel: false,
  workers: 1,
  forbidOnly: Boolean(process.env.CI),
  reporter: process.env.CI ? [['list'], ['junit', { outputFile: 'playwright-report.xml' }]] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    trace: 'retain-on-failure',
  },
  webServer: {
    command: `php -S 127.0.0.1:${port} -t tests/App/public tests/App/public/index.php`,
    // the admin asks for HTTP basic: the server answers
    url: `http://127.0.0.1:${port}/admin/dashboard`,
    env: { APP_ENV: 'e2e' },
    reuseExistingServer: false,
    stdout: 'ignore',
    stderr: 'ignore',
  },
  projects: [
    {
      name: 'chromium',
      use: {
        ...devices['Desktop Chrome'],
        // the full Chromium (its new headless mode) has the back/forward cache, the headless shell does not; Playwright
        // turns the cache off, the tests of the back button need it
        channel: 'chromium',
        launchOptions: { ignoreDefaultArgs: ['--disable-back-forward-cache'] },
      },
    },
    {
      name: 'firefox',
      use: { ...devices['Desktop Firefox'] },
    },
  ],
});
