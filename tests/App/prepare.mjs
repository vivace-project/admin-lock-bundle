// Prepares the test app (tests/App) for the browser tests (tests/e2e) in an environment of its own: a fresh
// cache (the admin's route cache only watches the admin classes, not their services), a database with RECORDS articles,
// article n with category n, the assets, and no locks.

import { execFileSync } from 'node:child_process';
import { rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const ROOT = fileURLToPath(new URL('../..', import.meta.url));

export const RECORDS = 100;

export function prepare(env) {
  const console = (...args) => {
    execFileSync('php', ['tests/App/bin/console', ...args], { cwd: ROOT, env: { ...process.env, APP_ENV: env }, stdio: 'pipe' });
  };

  rmSync(`${ROOT}tests/App/var/cache/${env}`, { recursive: true, force: true });
  console('doctrine:schema:drop', '--force', '--full-database');
  console('doctrine:schema:create');
  const values = (row) => Array.from({ length: RECORDS }, (_, i) => row(i + 1)).join(', ');
  console('dbal:run-sql', `INSERT INTO category (id, name) VALUES ${values((n) => `(${n}, 'Category ${n}')`)}`);
  console('dbal:run-sql', `INSERT INTO article (id, title, category_id) VALUES ${values((n) => `(${n}, 'Article ${n}', ${n})`)}`);
  console('assets:install', 'tests/App/public', '--symlink', '--relative');
  console('cache:pool:clear', 'app.locks');
}
