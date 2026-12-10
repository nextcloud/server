<!--
SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Fork CI

The automatic suite targets `cjh-stable35`, PHP 8.5, MariaDB 12.3.3, and local
primary storage. It runs on pull requests targeting that branch and pushes to
that branch. Each entry-point workflow also supports manual dispatch.

Workflows with a change-detection job skip unrelated checks. Pull requests use
the changed-files API; pushes compare against the pre-push commit, including
multi-commit pushes. Manual dispatch runs the checks without path filtering.
Superseded runs on the same branch are cancelled.

Application filters select PHP, frontend, and browser inputs separately.
Changing a workflow YAML file selects that workflow, not every application
suite; changes to the reusable PHPUnit workflow also select its caller.
PHP checks no longer match entire `tests/` directories, and frontend/browser
checks no longer match all of `build/`.

## Tooling checks

The lightweight workflow-routing policy job runs on every pull request and push
to `cjh-stable35`, and on manual dispatch, independently of changed-file
selection. A successful tooling job with no selected suites is not evidence that
the full tooling suite passed.

The repository tooling workflow routes root/build Python and shell changes,
root Python test changes, and `Makefile` changes to dedicated tests:

| Changed tool | Dedicated tests |
| --- | --- |
| `build/pack-apps.sh`, `build/has-appstore-target.py` | `build/tests/test-pack-apps.py` |
| `build/pack-support-app.py`, `build/make-nextcloud-dist.sh`, `Makefile` | `build/tests/test-pack-support-app.py` |
| `build/generate-file-commits` | `tests/test_generate_file_commits.py` |
| `build/update-configured-apps.sh` | `tests/test_update_apps.py`, when present |
| `build/integration/install-dependencies.py` | `build/integration/tests/test_install_dependencies.py` |
| `build/run-tool-tests.py` | All available tooling tests |
| Workflow YAML | `.github/tests/workflow-filters.test.mjs` |

Changing a registered test also runs that test. Python and shell changes get
syntax checks; tools without an available dedicated test produce an explicit
CI notice rather than starting unrelated application suites. The Makefile
tests cover the official component targets and app exclusions, not every
aspect of every target. Extend the mapping in `build/run-tool-tests.py` when
adding dedicated tests.

Run `make distribution-skeleton` to create
`skeleton-nextcloud-VERSION.tar.xz` and its SHA256 checksum in `DISTDIR`. The
archive contains `nextcloud/core/skeleton/` from the official release selected
for this checkout. Like `distribution-support`, it uses `SUPPORT_CACHE` for
the verified server archive; set `SUPPORT_CACHE=` to disable caching.

Run `make distribution-recommendations` to create
`recommendations-nextcloud-VERSION.tar.xz` and its SHA256 checksum in `DISTDIR`.
Like `distribution-support`, it extracts the app from the selected official
release and uses `SUPPORT_CACHE`.

`make distribution` packages apps found in the selected official release as
`apps-nextcloud-VERSION.tar.xz`, except apps tracked by this repository and apps
configured with a non-`origin` reset branch in `build/update-configured-apps.sh`.
Tracked apps remain in the server archive. Forked apps come from the local
checkout, including when disabled, and must be present there. Check their
branches and build assets before packaging. Official apps are excluded from
the other distribution archives. The archive and skeleton use `SUPPORT_CACHE`
and its checksum checks. Use a fresh `DISTDIR` to avoid stale archives from
earlier distribution runs.

Direct consumers still run: `build/demi.sh` and `build/npm-post-build.sh`
select the frontend build and browser checks, `build/integration/run.sh`
selects Behat, and the autoloader, Psalm-checker, and OpenAPI shell scripts
select their own checkers.
License checks and applicable CodeQL scans remain independent of test routing.
The tooling workflow fails if its change detection fails. Manual dispatch
runs all available tooling tests, including the real Composer HTTP fixtures.
Selected suites run independently: a failing suite or missing executable is
reported without preventing later suites from running. Any suite failure makes
the runner exit unsuccessfully with a summary of the failed suites.

Run the same selection locally with Node 24+, Python 3, and Composer 2.11.1
(Composer is needed for the dependency installer's HTTP fixtures):

```sh
python3 build/run-tool-tests.py --files-json '["build/pack-apps.sh"]'
python3 build/run-tool-tests.py --all
```

## Retained checks

- PHP syntax, formatting, Rector, Psalm (including taint analysis), and OpenAPI.
- JavaScript/style linting, frontend unit tests, and a production frontend build.
- Autoloader, translation, shipped-file, and licensing checks.
- Database and non-database PHPUnit groups in one PHP 8.5/MariaDB 12.3.3 job.
  Redis remains a test fixture; alternative cache topologies and Memcached are
  not part of this deployment suite.
- Seven Behat suites: capabilities, DAV without S3, general functionality, files
  without large-file tests, file drops, sharees, and sharing. These use MariaDB
  instead of the upstream SQLite installation.
- CalDAV/CardDAV and Litmus tests against PHP 8.5/MariaDB 12.3.3, preserving both
  endpoint variants.
- Login and files Playwright tests on two shards, selecting the upstream
  `default` and `admin-settings` projects. The `sharing` project and installer
  matrix are excluded.
- CodeQL for Actions and JavaScript/TypeScript, with a weekly scheduled scan.
  There are no daily test schedules.

Playwright still uses the upstream `@nextcloud/e2e-test-server` Docker fixture
and its SQLite database, not the production database/PHP matrix. The fixture
does not expose PHP/image or database selection. Its upstream branch is
`stable35` so external apps are not requested from a fork-only branch.
The PHP version in the Litmus client image is unrelated to the tested server,
which runs PHP 8.5 on the runner.

Playwright change detection conservatively selects runtime trees, PHP sources,
Composer and frontend dependencies, frontend build inputs, browser fixtures,
and its own workflow. Tooling-only changes skip browser setup and both shards.
Manual dispatch and path-filter errors run browser checks; the summary accepts
deliberate skips but rejects setup failures and unsuccessful or unexpectedly
skipped shards.

The MariaDB Behat job pins Composer 2.11.1 for native `Retry-After` support
(both seconds and HTTP-date) and limits concurrent HTTP downloads to four.
Dependency installation gets four attempts with 60/120/240-second backoff,
plus 0-15 seconds of jitter. Composer reports requested waits above its native
60-second ceiling in its error output; `build/integration/install-dependencies.py`
preserves those longer waits instead of retrying early. Keep that diagnostic
format in sync when upgrading Composer. The dependency step times out after
20 minutes, so an excessive server-requested wait fails rather than retrying
before the requested time. Test execution itself is not retried.

## Disabled workflows

The original files are preserved in `../disabled-workflows/`, outside GitHub's
workflow discovery directory:

- Upstream release gates, commit-policy checks, AI-policy automation, issue/PR
  administration, and feedback surveys.
- Comment-triggered compilation/submodule updates, automatic dependency
  approval/merging, and automatic Rector/npm changes.
- CA, revocation-list, desktop-version, PR-title, and generated-asset updaters.
- MySQL, PostgreSQL, Oracle, SQLite, 32-bit, sharding, Memcached, alternative
  key-value-store topologies, and separate non-database PHPUnit workflows.
- External/object-storage matrices, S3 primary-storage integration tests, and
  performance benchmarks.

Keep incorporating upstream security and resource updates: disabling the
maintenance bots does not replace CA/revocation-list maintenance.
When restoring a reusable workflow, also restore its caller and review its
versions, triggers, credentials, and upstream-specific assumptions.

## Deployment

These workflows validate changes; they do not deploy or modify the branch.
Build and commit generated assets yourself, or produce them in a separate
deployment build. The frontend build check does not compare the committed
assets with its output.

Deploy only the exact successfully checked commit. Update any branch-protection
rules requiring disabled checks; the Behat summary is now
`integration-mariadb-summary` instead of `integration-sqlite-summary`.
After publishing these changes, re-enable repository Actions if GitHub has
disabled them at repository level.

## Local checks

In a development checkout with initialized submodules, install PHP 8.5 with the
extensions listed in the workflows, Composer, Node 24, and npm 11.3 or later:

```sh
git submodule update --init --recursive
composer install
npm ci
composer run lint
composer run cs:check
composer run psalm
composer run psalm:ocp
composer run psalm:ncu
composer run psalm:strict
composer run psalm:security
npm run lint
npm run stylelint
npm test
npm run build
```

`composer run openapi` regenerates specifications. Autoloader checking also
installs and rewrites generated files; use a clean, disposable checkout.

PHPUnit needs a disposable installed test instance and Redis. Follow the setup
in `phpunit-mariadb.yml`, then run `composer run test:db` and the non-database
test command from that workflow. Never run test-instance setup against live
configuration or data.

For browser tests, start Docker and run:

```sh
npm run playwright:install
BRANCH=stable35 npx playwright test \
  --project=default --project=admin-settings \
  tests/playwright/e2e/login tests/playwright/e2e/files/ \
  tests/playwright/e2e/files_sharing
```

Omit the three test-directory arguments to run all browser tests in the selected projects.
