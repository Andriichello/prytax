# PryTax — Builds: Docker, SQLite and the desktop app (v1)

Companion to `docs/specs/design.md` (v5.2). How PryTax runs besides a PHP server on MySQL: as a container image for
the web (§2), on SQLite (§3), and as a desktop app for Linux, Windows and macOS, made with NativePHP (§4). The
commands that run each are in `README.md`, and the starter, `./prytax`, runs them (§6). Claude reads the books over a
local MCP server, which an owner turns on (§7). A full-screen terminal overview runs inside the Docker local app (§8).

**State:** as built on 2026-10-29/30, on the branches `feat/docker`, `feat/sqlite` and `feat/desktop`, merged into
`dev`. **History:** this document was the plan `APP-BUILDS-PLAN.md`, kept in the repository's root while it was built
(the owner chose NativePHP, a first-run setup and the order Docker → SQLite → desktop, and asked for a required
recovery kit, rates retried when offline, FrankenPHP in classic mode and native save dialogs). Its history is in git;
what was built differently from it is said where it applies.

---

## 1. The shape

### 1.1 One process

PryTax is one process. Vite builds the Vue SPA into `public/build`, Laravel's catch-all `Route::view('/{path?}',
'app')` (`routes/web.php`) serves it, and the API answers on the same origin under `/api`. The SPA calls relative URLs
only (`resources/js/api/client.ts`) and signs in with Sanctum's session cookie. So:
- **Web:** one image runs as three processes (the app, the queue worker and the scheduler), against MySQL in a
  container, any external MySQL, or a SQLite file (§2).
- **Desktop:** NativePHP's bundled PHP 8.5 serves the same app on `127.0.0.1:<port>` against a SQLite file in the
  user's application data, and an Electron window loads that address (§4).

What the audits before the build found, and where each is handled:
- **MySQL-only SQL** in 7 migrations, 4 runtime queries and the backup engine (§3). api-core needed nothing: its own
  tests already ran on SQLite.
- **api-core's path repository**, whose symlink broke any build made outside the development machine (§1.2; replaced by
  its GitHub repository on 2026-10-31).
- **A queue worker and a scheduler are required.** Backups, bundles and period exports run only on a worker; rates,
  tax periods, alerts, backups and retention are scheduled (§2.2, §4.1).
- **No sign-up.** A fresh installation had no way to create its first user (§1.3).
- **Sanctum's stateful list must match the window's origin, port included.** Otherwise signing in falls back to
  tokens, and the SPA gets a 401 on every call (§4.2).
- **`APP_KEY` encrypts the tax IDs, IBANs and invoice snapshots.** It must be unique per installation and never lost
  (§4.4).

### 1.2 api-core in builds

Since 2026-10-31 `composer.json` takes `andriichello/api-core:dev-dev` from its VCS repository,
`https://github.com/Andriichello/api-core.git`, which is private, and `composer.lock` pins the commit (a zip of
GitHub's API). Every Composer needs a token, which may read it:
- **Development:** Composer's own (`composer config -g github-oauth.github.com "$(gh auth token)"`). Unpushed api-core
  changes are tried through a temporary path repository, never committed (README, "api-core").
- **Docker:** `COMPOSER_AUTH` in the shell, passed as the build secret `composer_auth`
  (`RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH composer install`), so it stays out of the image's
  layers and history; compose.yaml declares it, and loads without it, so only a build needs it (§2.1).
- **CI:** the `API_CORE_TOKEN` secret as the job's `COMPOSER_AUTH` (§4.9).

Until then it was the path repository `../api-core` (`symlink: true`), which every build had to work around: Docker
took api-core from a second build context and replaced the link with a copy, the CI checked it out beside PryTax
(`COMPOSER_MIRROR_PATH_REPOS=1` couldn't help, as `composer.lock` pinned the link). The package's `config/` ships with
it (`CoreServiceProvider` loads it); GitHub's zip leaves out what api-core's `.gitattributes` exports out.

### 1.3 The first owner and registration

`PryTax\Services\Setup\OrganizationRegistrar` creates an organization (active) and its owner (verified, with
`password_updated_at`, role `owner`), who signs in right away and invites the others. Two ways lead to it:
- **`php artisan prytax:create-owner`**, through `InstallationSetup`, which refuses once any user exists (deleted ones
  included). The organization, name and email come from options or prompts; the password is always prompted, so it
  stays out of the shell's history, and the command needs a terminal. That's how a server gets its first owner.
  `--from=<zip>` (repeatable, 2026-10-31) starts the organization with the ФОПs of backup archives, a ФОП's or a
  run's bundle (an AES archive's password is prompted), all of them or nothing created (`backups.md` v1.9): moving
  from the desktop app to a server goes this way.
- **Registration from the sign-in page** (`RegistrationController`): `GET /api/registration` answers `{ enabled,
  first_owner }`, and `POST /api/registration` creates the organization and its owner and signs the SPA in, as
  api-core's login does. Both are under api-core's auth rate limit. `PRYTAX_REGISTRATION` (`prytax.registration`)
  turns it on: off by default and in `.env.docker.example` (anyone reaching a server could create organizations), on
  in `.env.example` for development, and always under NativePHP (§4.2). One person's installation registers its only
  organization whatever it says (§1.4).

On an installation without any user, Вхід opens Реєстрація at once, with a first-launch hint: that's the desktop app's
first launch. Otherwise Вхід links to it («Ще не працюєте в PryTax? Зареєструвати організацію»).

### 1.4 One person's installation

`PRYTAX_SINGLE_ORGANIZATION` (`prytax.single_organization`, 2026-10-31) makes the installation one person's: the
desktop app always is (§4.2); a web app on this computer or a server kept for one person may be; off by default and in
`.env.example`, on in `.env.docker.example` and by default in Docker (§2.2, 2026-10-31). `PryTax\Services\Setup\SingleOrganization` holds its rules:
- **One organization.** Registration (§1.3) is open while there's none, deleted ones included, even with
  `PRYTAX_REGISTRATION` off (2026-10-31, the owner's request: a new installation opens empty and asks to choose the
  password, Docker's too, without seeding or `prytax:create-owner`); afterwards `GET /api/registration` answers
  `enabled: false` and `POST` is a 404. So on a server, whoever opens it first chooses the password.
- **A password alone registers it.** Реєстрація asks only the password: a made-up id (`k3x-9qa-w7m`, nine random
  characters in lower case, as e-mails are kept so) is the organization's name and the owner's e-mail
  (`k3x-9qa-w7m@prytax.invalid`, a domain reserved never to resolve, so nothing is ever delivered). `prytax:create-owner` asks only the password too, and prints the e-mail
  and the recovery code.
- **A password alone signs in** while the installation has one organization and one user
  (`SingleOrganization::account()`): the status adds `single_organization` and `password_only`, Вхід asks only the
  password, and `POST /api/single/login` checks it against that account, as api-core's login does (the throttle, a
  suspended account, the `Failed` event). With more users (an invited accountant, a restored installation with several
  organizations) it's a 404, and Вхід asks the e-mail again.
- **A recovery code** (`recovery_codes`, one per user, encrypted; four groups of five characters without look-alikes,
  such as `K7Q2M-9XTRA-4HWPE-LD3VN`) is made at registration, or the first time the kit is read for an account that had
  none. The recovery kit (§4.5) carries it, and outside the desktop app only it (no key, no database path): a browser
  downloads the kit as a file, and the time it was kept is recorded on the code (`kept_at`). The router sends the owner
  to the kit until they keep it, as in the desktop app.
- **A forgotten password** is set again on «Забули пароль?», since such an installation sends no mail: the recovery
  code (any case, spaces or dashes) or the installation's `APP_KEY` (`POST /api/single/password`, under the same
  throttle), then a new password, which signs in and ends the other sessions' "remember me". Nothing else could prove
  the installation is theirs.

The code is personal data of the `credentials` family: removing the user deletes it, and a full backup (§4.11)
re-encrypts it into the restoring installation's key.

---

## 2. Docker (web)

### 2.1 The image

`Dockerfile`, in three stages:
1. **Assets:** `node:24-alpine` runs `npm ci` and `npm run build`.
2. **Vendor:** `composer install --no-dev` (Composer copied from `composer:2` into the PHP 8.5 stage, so the platform
   check passes), with the GitHub token of the build secret `composer_auth` for api-core (§1.2), then `composer
   dump-autoload --optimize`.
3. **App:** `dunglas/frankenphp` on PHP 8.5, with `pdo_mysql pdo_sqlite zip gd pcntl bcmath opcache`
   (`install-php-extensions`) and `docker/php.ini` over `php.ini-production` (uploads of 32 MB, which a backup's
   import doesn't hit, as it goes up in pieces: `backups.md` v1.10). zip is for backups and exports, gd for
   dompdf's images, pcntl for the worker's job timeouts; bcmath isn't needed by the app, but brick/math uses it for
   speed and `DemoSeeder` calls `bcdiv()`. It runs as `www-data` on port 8080, with a healthcheck on `/up`.

**FrankenPHP runs in classic mode** (`docker/Caddyfile`: `php_server` without a `worker` directive, as the Dockerfile
says). It boots Laravel on every request, as `php -S` and PHP-FPM do. Worker mode and Octane are left out: Octane
isn't installed, and the code (api-core's current organization, request-scoped singletons) was never checked for state
that leaks between requests. Classic mode is fast enough at PryTax's scale; worker mode would need its own audit.

`.dockerignore` keeps out `vendor`, `node_modules`, `storage/*`, `public/hot`, `.env`, `.idea` and `storage/handoff`.
The image is about 710 MB, most of it FrankenPHP's base image.

**`docker/entrypoint.sh`**, for the three services alike:
- creates the `storage/` skeleton the volume starts without: `app/private`, `app/backups`, `database`, `fonts`
  (PdfFonts installs fonts at runtime), `logs` and `framework/{cache/data,sessions,views}`;
- runs a `key:generate` at once, before anything needs a key;
- stops when `APP_KEY` is empty, with a message on how to make one;
- with `RUN_MIGRATIONS=true` (the app service only) runs `migrate --force` and `db:seed --force`: `DatabaseSeeder`
  only syncs the roles, so it's safe to repeat;
- runs `config:cache`, `route:cache`, `view:cache` and `event:cache`, then `exec "$@"`.

### 2.2 The services

`compose.yaml` runs the one image (`prytax:latest`) with `env_file: ${PRYTAX_ENV_FILE:-.env}`, the `storage` volume
and `host.docker.internal` mapped to the host:

| Service | Command | Notes |
|---|---|---|
| `app` | FrankenPHP | Builds the image; port `${APP_PORT:-8080}`; `RUN_MIGRATIONS=true`; waits for `mysql` when it runs |
| `worker` | `php artisan queue:work --queue=backups,retention,default --sleep=3 --max-time=3600` | Starts once `app` is healthy |
| `scheduler` | `php artisan schedule:work` | Starts once `app` is healthy |
| `mysql` | — | `profiles: [mysql]`, `mysql:8.4`, the `mysql` volume, a healthcheck; MySQL 8.0.13+ is required, MariaDB isn't supported |

The database is one of three:
- **SQLite** (§3; the default since 2026-10-31, the owner's request): `DB_CONNECTION=sqlite`,
  `DB_DATABASE=/app/storage/database/prytax.sqlite`, no profile. The file is made on the first start, and the
  worker's and scheduler's containers share it in WAL mode. For one host.
- **MySQL in a container:** its lines in the settings (`DB_HOST=mysql`) and `docker compose --profile mysql up`; the
  user is created on its first start (`DB_PASSWORD` is required by MySQL's image, not by compose, which loads
  without it on SQLite).
- **An external MySQL** (cloud or local): no profile; `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
  `DB_PASSWORD` and optionally `MYSQL_ATTR_SSL_CA`. The host machine's is `host.docker.internal`, when it listens on
  Docker's bridge rather than only on 127.0.0.1.

Every service's `PRYTAX_SINGLE_ORGANIZATION` (§1.4) is `${PRYTAX_SINGLE_ORGANIZATION:-true}`, from the file compose
reads its variables from (`.env`, or `--env-file`'s, which is the same file as `env_file`): one person's installation
unless that file says `false` (a server shared by several organizations), and `true` whenever the starter runs compose
(§6).

### 2.3 Settings

`.env.docker.example` holds the three database variants (SQLite's lines active, MySQL's commented), `APP_KEY`,
`APP_URL`, `APP_PORT`, `SANCTUM_STATEFUL_DOMAINS` (the public host and port), `SESSION_SECURE_COOKIE` (behind TLS),
`PRYTAX_REGISTRATION=false` and `PRYTAX_SINGLE_ORGANIZATION=true`.
- **The key:** `docker compose run --rm --no-deps app php artisan key:generate --show` prints one for `APP_KEY`; it
  must never change or be lost (§1.1).
- **`PRYTAX_ENV_FILE`** picks the compose file's `env_file`. A server uses `.env`; a development checkout, whose
  `.env` is the local one, uses a git-ignored `.env.docker` and adds `--env-file .env.docker` to every command.
- **`TRUSTED_PROXIES`** (opt-in, read with `env()` in `bootstrap/app.php`, as the middleware is configured before the
  config loads). Behind a TLS proxy it makes the links `https`, so downloads from an `https` page aren't blocked.

### 2.4 Checked

`/up` answers 200; an owner made by `prytax:create-owner` signs in at `http://localhost:8080`; an invoice's PDF
downloads; a manual backup finishes on the worker; `schedule:list` runs in the scheduler's container. With MySQL in a
container, with the host's MySQL, and with SQLite.

---

## 3. SQLite

The full suite passes on MySQL and on SQLite, and on MySQL the generated SQL is byte-identical to what it was, so
existing databases are unaffected. SQLite 3.38 or newer: nothing depends on the functions of 3.44 or 3.48.

### 3.1 Helpers

- **`PryTax\Helpers\Sql`** writes what the two say differently: `year()`, `quarter()` and `month()` (`YEAR(x)` and
  `CAST(strftime('%Y', x) AS INTEGER)`), `when()` (`CASE`, never `IF`) and `concat()` (`CONCAT` and `||`). Its error
  checks replace the MySQL-only ones in `InvoiceFreezer`, `InvoiceWriter` and `TenantRepository`:
  `violatesUnique()` (MySQL names the index, SQLite lists its columns) and `restrictsDelete()` (MySQL's 1451,
  SQLite's `FOREIGN KEY constraint failed`).
- **`PryTax\Helpers\CheckConstraint::add()` / `drop()`**: on MySQL `ALTER TABLE … ADD CONSTRAINT … CHECK`, on SQLite
  `BEFORE INSERT` and `BEFORE UPDATE` triggers that `RAISE(ABORT, '<name>')`.

### 3.2 Migrations

Seven: `create_invoices` (`IF` became `CASE`), `create_payments`, `create_refunds`, `create_account_transfers`,
`create_transfer_allocations`, `create_tax_payments`, `add_virtual_invoices` and
`add_original_amount_and_one_payment_per_receipt_tax`. The last uses `virtualAs` on SQLite, which can't add a STORED
column to an existing table.

### 3.3 Queries

- `InvoiceController`'s facets and `AccountingArchiveChecks` use `Sql::year/quarter/concat`.
- The backups' `Selection` reads a JSON path with a switch of its own (`CAST(json_extract(…) AS INTEGER)` on SQLite,
  `JSON_UNQUOTE(JSON_EXTRACT(…))` on MySQL), and limits a quarter's or a month's rows by comparing their year and
  quarter (or month) columns with the period's first and last, instead of `MAKEDATE`/`INTERVAL`.
- The accounting view's invoices are ordered by id: MySQL returned them in that order by chance, SQLite doesn't.
- Dates are stored as `Y-m-d` on SQLite too, so date comparisons behave as on MySQL.

### 3.4 The backup engine

DataLifecycle stays self-contained: its driver switches are its own, not `PryTax\Helpers\Sql` (`backups.md`).
- `SchemaInspector` keeps its single `information_schema` query on MySQL and uses the schema builder
  (`Schema::getTables/getColumns/getForeignKeys`) on SQLite; generated columns come from a column's `generation`.
- `BackupRunner`'s snapshot is a `BEGIN DEFERRED` read transaction on SQLite (consistent under WAL), and
  `UTC_TIMESTAMP()` becomes `datetime('now')`. `TenantPurger`'s `SET SESSION` runs on MySQL only.
- `Column` tells JSON and dates by the declared type the inspector reads. SQLite declares JSON columns as `text`, so
  its archives keep JSON as stored, without compacting it.
- Values are exported as stored (decimals unformatted), but the manifest's checks are sums with two decimals on both
  drivers (`AccountingArchiveChecks`: MySQL sums to `1234.50`, SQLite to `1234.5`). That's meant to let an archive
  move between the drivers (desktop ↔ cloud); no test covers it yet (§5).

### 3.5 The connection

`config/database.php`'s `sqlite`, from the environment: `journal_mode=wal`, `busy_timeout=5000`,
`synchronous=normal` and `transaction_mode=IMMEDIATE`. The app, its worker and its scheduler share the file: WAL lets
them read while one writes, and a writer waits its turn instead of failing with "database is locked" halfway through,
which stands in for the row locks SQLite ignores.

### 3.6 Ukrainian text

A connector bound in `AppServiceProvider` registers `LOWER`, `UPPER` and `LIKE` on every SQLite PDO, reconnections
included (`SqliteFunctions`, on `mb_strtolower`/`mb_strtoupper`, `Pdo\Sqlite::createFunction`). api-core's plain
`like` filters ignore case on MySQL, so they now do on SQLite too, Cyrillic included. Sorting is byte order on SQLite
(`PracticeOverview`'s `orderBy('full_name')`), a known difference left until it shows.

### 3.7 Numbers

SQLite returns decimals and raw `SUM`s as floats.
- Model casts return strings; every raw sum goes through `Decimal::of((string) …)`, and PHP's 14-digit float-to-string
  conversion gives the exact kopeck below 10¹².
- PHP coerces a float passed to an `int|string` parameter into an int (`3892.5` became `3892`), so
  `Invoice::$paid_amount`, client stats and alerts lost their kopecks: `Decimal` and `MoneyFormatter` take floats
  now, read to six places.

### 3.8 Tests and checks

- `composer test:sqlite` runs the suite on `:memory:`; both it and the MySQL run must pass. `VerifyDatabaseTest` uses
  `Schema::disableForeignKeyConstraints()` instead of `SET FOREIGN_KEY_CHECKS`. `SqlTest` covers `Sql`'s date parts
  and strings, the case of Ukrainian letters, and `CheckConstraint` (a negative amount is refused), on whichever
  driver the suite runs.
- The demo practice seeded into both databases gives 76 identical report responses (Облік, Податки, the books, ЄСВ,
  fees, declarations, invoices, payments, accounts, clients; four ФОП).
- On SQLite the screens render in uk and en, an invoice's PDF downloads, a manual backup and a period export complete
  on a queue worker, and Cyrillic `like` filters ignore case.

---

## 4. The desktop app (NativePHP)

### 4.1 NativePHP's runtime

`nativephp/desktop` `^2.4`. `native:install` added the `native:dev` script, a `post-update-cmd` hook,
`config/nativephp.php` and the provider, which is `PryTax\Providers\NativeAppServiceProvider`.

| Question | Answer |
|---|---|
| The bundled PHP | 8.5, static musl, with zip (AES-256), gd, mbstring, dom, iconv, fileinfo, intl, bcmath and pdo_sqlite (`Pdo\Sqlite`, SQLite 3.45). No pcntl, so the worker can't enforce job timeouts; no xmlwriter or xmlreader, so PHPUnit can't run on it and openspout (XLSX) must be checked before it ships. |
| PryTax on it | Migrations, `DemoSeeder`, a PDF, a backup and a period export work; the 76 report responses are identical to MySQL's. |
| Port | The first free one from 8100. localStorage stays between launches. |
| Storage and database | Production: `<userData>/storage` and `<userData>/database/database.sqlite`, where userData is `~/.config/<app>`, `%APPDATA%\<app>` or `~/Library/Application Support/<app>`. Development: `~/.config/prytax-dev/storage` and the project's `database/nativephp.sqlite` (`PryTax\Helpers\Desktop`). |
| `.env` | The build copies it, removes `cleanup_env_keys` and forces the log settings. NativePHP never makes a key per installation (§4.4). |
| Scheduler | Electron runs `artisan schedule:run` every minute, and stops during sleep: no `schedule:work`. |
| Migrations | `artisan migrate --force` on the first launch of each new version (production only), after a full boot. |

What NativePHP overrides when it runs (`NativeServiceProvider`):
- **The database:** `database.default` becomes its own `nativephp` connection, with WAL and `busy_timeout=5000` but
  not our `transaction_mode` (§4.2).
- **Sessions** go to files, the **queue** to the database, and its **workers** come from `queue_workers`.
- **`PreventRegularBrowserAccess`** answers 403 without the `_php_native` cookie or secret header (§4.3).

### 4.2 The window and its settings

- **`config/nativephp.php`:** `app_id` `com.prytax.desktop`, version `0.1.0`; one queue worker on `backups`,
  `retention` and `default` (timeout 1800 s, 512 MB, as a backup may take half an hour); `npm run build` before a
  build; `cleanup_env_keys` drops `APP_KEY`, `DB_*`, `MAIL_*`, `SANCTUM_*`, `CORS_*`, `TRUSTED_PROXIES`, passwords,
  secrets and the cloud and signing keys; `cleanup_exclude_files` drops `docs`, `docker`, `tests`, development data
  and notes, the development key files and api-core's own `vendor/`, `.git`, `node_modules` and `storage`.
- **`NativeAppServiceProvider`:** the window, 1280 × 800, at least 600 × 640 px, so the desktop layout always applies
  (`design.md` §17.1: a rail of icons below 1024 px), with its state remembered and Chromium's PDF viewer
  (`plugins`) for the invoice's preview. Its `phpIni()` gives every PHP process 512 MB and 200 MB uploads (as large
  as a backup's import takes; 32 MB until 2026-10-31), without a time limit. It also starts the launch's catching up (§4.7).
- **Under NativePHP** (`AppServiceProvider`, when `Desktop::isRunning()`): the installation's key (§4.4); registration
  on (§1.3); full backups (§4.11); one person's installation (§1.4); the file cache, as a `database` store would bind to the configured MySQL connection before NativePHP
  replaces it, and NativePHP's PHP has no driver for it; mail to the log; `sanctum.stateful` with the request's host,
  so whatever port NativePHP picks signs in with the session; `busy_timeout`, `journal_mode`, `synchronous` and
  `transaction_mode` copied onto the `nativephp` connection, which is then purged; the guard of §4.3.
- **Roles:** nobody seeds them by hand, so `SyncRolesAfterMigrations` syncs them after NativePHP's migrations
  (`MigrationsEnded`, `NoPendingMigrations`). Without it the first owner couldn't register, and an update's new
  permissions wouldn't reach the existing roles.
- **`GET /api/environment`** tells the SPA it runs in the window (`useDesktopApp`).

### 4.3 Only the window

`PreventRegularBrowserAccess` keeps other programs and web pages away from `127.0.0.1:<port>`. NativePHP pushes it
onto a kernel it makes itself (`make(Foundation\Http\Kernel::class)`), never the app's, so it let everything through
(200 without the secret). The app's kernel now prepends it under NativePHP: 403 without the secret, 200 with its
header (which Electron adds to the window's every request) or cookie, and a cross-site form POST to registration is a
403. In development the window's own server answers 403 to other browsers too.

### 4.4 The installation's key

The bundle carries no `APP_KEY`, so `InstallationKey` makes one on the first launch, before anything is encrypted with
it, and keeps it beside the database in `database.sqlite.key` (mode 0600). The bundled key is kept only while
developing (`native:run` with the `.env`'s key), or for a database with data but no key file, which the bundled key
encrypted.

**The trap it guards against:** someone moves to a new laptop and copies the database but not the key; every tax ID,
IBAN and invoice snapshot is lost for good. Hence the recovery kit (§4.5) and the restore (§4.6).

### 4.5 The first launch and the recovery kit

The first launch opens Реєстрація (§1.3), with a link to Відновлення (§4.6). After registering, the owner keeps
**Набір відновлення** before working: the router's guard sends them to it until they do.
- **The kit** (`RecoveryKit`): a text file with the key, the date it was made, the database's path, the organizations,
  the recovery code of one person's installation (§1.4) and how to restore on another computer. It's never sent
  anywhere.
- **`GET`, `POST save` and `POST confirm` on `desktop/recovery-kit`** (`RecoveryKitController`, owners only, 404
  outside the desktop app): the text; saving it through a native save dialog (`Dialog::new()->save()`); the owner's
  word that they copied it somewhere safe. The time it was kept is recorded beside the database
  (`database.sqlite.recovery`) and shown on the page.
- Резервні копії shows it on its Застосунок tab (2026-10-31; `RecoveryKitPanel`, which the setup's page frames too), so it
  can be kept again at any time without leaving Налаштування.

### 4.6 Restore on a new computer

From the first screen, before anyone registered (`DesktopRestoreController`, `POST desktop/restore/kit`,
`desktop/restore/database` and `desktop/restore`; `RestorePage`): the kit and the old computer's database, each chosen
in a native dialog. `DatabaseRestore` reads the kit's key and checks that it decrypts the database's tax IDs; a wrong
key or a file that isn't PryTax's is refused before anything is touched. Then the worker is stopped, NativePHP's
connection closed, the file swapped in (the new installation's WAL removed), the key replaced, and the app relaunched.

The whole installation, documents and in-app backups too, moves with a full backup instead (§4.11), which this restore
predates: it carries no documents. Its ФОПs alone can be restored too (2026-10-31): register, then Новий ФОП →
«Відновити з архіву» takes a ФОП's archive or a bundle of every ФОП (`backups.md` v1.9).

### 4.7 Catching up on launch

The desktop app is rarely open at 01:00, when a server fetches the day's rates and builds tax periods and
notifications. `LaunchCatchUp` (from the window's provider) queues them on every launch, without delaying the window:
- **`FetchRatesJob`** wraps the same service as `prytax:fetch-rates`. A day that can't be fetched (offline, an outage)
  puts the job back after 1, 5 and 15 minutes, then every 30, for up to 12 hours (`retryUntil`), instead of failing
  it; one at a time, so a second launch doesn't queue another. Meanwhile a receipt takes a manual rate, as it always
  may. The boot itself never calls the network.
- **`prytax:schedule-tax-periods`** and **`prytax:sync-alerts`**, queued.
- **Backups** need nothing: a policy's missed window is due at the dispatcher's next run (every five minutes). The
  backups' pruning (05:30), the rolling cleanup (03:40) and the weekly check (Sunday 06:00) aren't caught up: they run
  only when the app is open at that time (§5).

### 4.8 Files and downloads

Electron's own download handling saves every file through its native save dialog, with no code of ours. Checked in the
development window on 2026-10-30 (driven over DevTools, downloads sent to a folder instead of the dialog): Облік's CSV,
Книги's PDF, an invoice's PDF, a backup's zip and Облік's period archive (a queued export, then `window.location`)
arrive whole; the style preview renders, and «Відкрити PDF» opens a window of its own in Chromium's viewer. So the
planned `useDownload()` composable and a desktop-only save endpoint aren't needed and weren't built. pdf.js runs on its
legacy build (Electron 40's Chromium lacks `Map.prototype.getOrInsertComputed`).

### 4.9 Builds

- **Local:** `php artisan native:build linux x64`, with Node 22+ (24 is used) and PHP 8.5 as `php` on the PATH for the
  build's own `composer install --no-dev`. It makes `nativephp/electron/dist/PryTax-0.1.0.AppImage` (161 MB) and
  `prytax_0.1.0_amd64.deb` (123 MB). The build copies the app (api-core is a folder in vendor/, §1.2), and runs
  `npm run build` first.
- **The bundle, checked:** its `.env` has no `APP_KEY`, `DB_*`, `MAIL_*` or `SANCTUM_*`; no database, key, kit record
  or `storage/app` is shipped, only the storage skeleton and the PDF fonts. Its first launch (the bundle's PHP with
  Electron's production variables) ran 61 migrations, synced the roles and made a fresh key (0600).
- **The AppImage on Ubuntu 24.04+** needs `--no-sandbox` (its `chrome-sandbox` can't be setuid inside the image); the
  `.deb` installs it properly.
- **CI:** `.github/workflows/desktop.yml` builds Linux (AppImage, deb), Windows (NSIS) and macOS (dmg, arm64), unsigned,
  by hand (Actions → Desktop builds) or on a pushed `desktop-v*` tag, and uploads them as artifacts. Its Composer takes
  api-core from GitHub with the `API_CORE_TOKEN` secret (a fine-grained token that may read `Andriichello/api-core`,
  which is private) as the job's `COMPOSER_AUTH` (§1.2). `workflow_dispatch` only shows once the workflow is on `main`, the default branch; a tag runs it
  from any commit.
- **Signing is left out** (the owner, 2026-10-30: no certificates). Unsigned builds make macOS Gatekeeper and Windows
  SmartScreen warn on the first launch. NativePHP's builder signs when its variables are set: Apple's
  `NATIVEPHP_APPLE_ID`, `NATIVEPHP_APPLE_ID_PASS` and `NATIVEPHP_APPLE_TEAM_ID` with a Developer ID certificate, and
  `NATIVEPHP_AZURE_*` for Azure Trusted Signing on Windows.
- NativePHP migrates on each new version, so the SQLite suite (§3.8) guards upgrades.

### 4.10 Development

- **`chrome-sandbox`** (`vendor/nativephp/desktop/resources/electron/node_modules/electron/dist/`) must be owned by root
  with mode 4755 on Linux, again after every `native:install` or `npm install` of NativePHP's Electron.
- **`php artisan native:run`** opens the window on `database/nativephp.sqlite` (`composer native:dev` adds Vite's
  hot reload). `REMOTE_DEBUGGING_PORT=9333` lets scripts drive it over DevTools. After SPA changes, `npm run build` and
  Ctrl+R; changes to providers or jobs need a restart (the queue worker keeps its code).
- **Migrate once after the first `native:run`, and after new migrations:** NativePHP's automatic migration runs while
  its provider boots, before DataLifecycle registers its five migrations. `native:migrate`, `native:seed` and
  `native:migrate:fresh` run outside NativePHP's runtime, so they need `CACHE_STORE=file`, plus
  `LARAVEL_STORAGE_PATH=~/.config/prytax-dev/storage` for seeders that store files.

---

### 4.11 A full backup of the whole app, and restoring it

Added on 2026-10-31 at the owner's request: move the whole app from one computer to another, and bring an older
computer to another's state, seeing first what changes. Only where `prytax.full_backups` (`PRYTAX_FULL_BACKUPS`)
allows it: always in the desktop app, on in `.env.example` for a web app run on this computer, off in
`.env.docker.example` (a restore replaces every organization). It needs PryTax on a SQLite file (the owner chose
SQLite only); elsewhere Резервні копії says so. Owners only, or anyone before the first user registered (a new
computer's first launch: Реєстрація links to it, `/restore/full`). `InstallationBackupController`, `api/installation`.
- **The backup** (`InstallationBackup`): one zip, every entry AES-256 with a password (required, 8+, as the key opens
  everything): `manifest.json` (format `prytax-installation` v1, `made_at`, the data's `last_change_at`, the latest
  migration, the organizations with their ФОП, the documents' and archives' count and size), `key`, `database.sqlite`
  (`VACUUM INTO`, consistent with its WAL), `documents/` (the files disk's `files/`) and `archives/` (the backups
  disk but `tmp/`: the in-app backups go along, as the owner chose). Saved through a native dialog in the desktop app,
  else through a signed link (30 min), removed after it.
- **Choosing a backup:** the desktop app's native dialog (a path, so no upload limit); a browser uploads it in 1 MB
  pieces (`installation/uploads`, each appended at its offset, a wrong one is a 409), as PHP takes 2 MB uploads by
  default. Work files live in `storage/framework/installation/` (outside the disks a backup carries), removed after a
  day.
- **The comparison** (`InstallationComparison`): every table of both databases, row by row (by `id`, else by the whole
  row), encrypted values decrypted with each side's key, the keyed hash (`tax_id_hash`) skipped, and what signing in
  writes (`last_login_at`, `remember_token`; a row only touched) taken for no change. Rows only in the backup come;
  rows only here, or changed here later than the backup's (by `updated_at`), are lost. No loss: **fast-forward**;
  losses: **rewrite**, with their count; no difference: **identical**. Sessions, caches, the queue and one-time tokens
  aren't compared; history, derived rows, caches and seeded rows (audit log, alerts, notifications, NBU rates, in-app
  backups, retention runs, roles and permissions, tax rules, holidays) are shown apart and don't decide it. The
  schema: the same, older (fewer migrations: migrated after the restore) or newer (refused: update the app first).
  The screen shows when the backup was made, the last change in it and here, both sides' organizations, and each
  table's rows (100 at most, those lost first) with their changed values.
- **The restore** (`InstallationRestore`): only after this computer's state was saved (a full backup for that
  restore's token, saved or downloaded), unless nobody registered here. The backup's database is prepared on a copy:
  its encrypted columns (`InstallationTables::ENCRYPTED`, which a test keeps equal to the models' encrypted casts)
  encrypted again with this installation's key, so its key and recovery kit stay; the tax IDs' hashes computed again;
  another computer's sessions, caches and queued jobs emptied. Then the queue worker is stopped (desktop), everyone
  signed out (and file sessions removed), the file swapped in (its WAL removed), the documents and in-app backups
  replaced (the backups disk's `tmp/` kept), the migrations and the roles' sync run; the desktop app relaunches, a
  browser opens the sign-in with a notice, and a web app's queue worker is told to restart (`queue:restart`; the
  starter's group then stops: start it again).
- **Checked live** (two scratch SQLite installations, `php -S` with PHP's 2 MB uploads, headless Chrome): computer 1's
  backup (5 MB, 87 files) uploaded in pieces on computer 2, compared (rewrite: computer 2's renamed organization, its
  owner, four tax periods), this state saved, restored: computer 2 had computer 1's organization, users and ФОПs, and
  signed in with computer 1's account; restoring the same backup again was identical. The desktop's native dialogs
  and relaunch weren't run (the owner's window was open). Tests: `InstallationComparisonTest`, `InstallationRestoreTest`,
  `InstallationTablesTest`, `InstallationBackupControllerTest`.

## 5. Open

- **Signing and notarization** (§4.9), and **the CI**, untested until it's pushed and `API_CORE_TOKEN` is set; so the
  Windows and macOS builds are unchecked.
- **The desktop's full restore** (§4.11) wasn't run in the window (its native dialogs and relaunch); a browser's was.
  The old restore (§4.6: the recovery kit and the database) still carries no documents.
- **XLSX exports:** openspout isn't installed, and the bundled PHP has no xmlwriter or xmlreader (§4.1).
- **Job timeouts on the desktop:** the bundled PHP has no pcntl, so a stuck job isn't stopped.
- **Mail on the desktop** goes to the log (§4.2), so its invitations, password resets («Забули пароль?») and the
  backups' e-mails reach nobody. A desktop with one user sets a forgotten password with the recovery code or the key
  (§1.4); one with several users (an older installation, or a restored one with several organizations) still can't.
- **The desktop's daily backup jobs:** pruning, the rolling cleanup and the weekly check aren't caught up on launch
  (§4.7), so a desktop that is closed at night never prunes its archives to the owner's policy.
- **Updates:** NativePHP's updater has no provider set up, so a new version is installed by hand.
- **Sorting on SQLite** is byte order (§3.6).
- **An archive moved between MySQL and SQLite** isn't tested (§3.4).
- **FrankenPHP's worker mode** would need an audit of state between requests (§2.1).

---

## 6. The starter (`./prytax`), and `./start`

Added on 2026-10-30, at the owner's request: one program that starts PryTax either way, with the chores around it.
- **`./prytax`** (a bash script in the root) finds PHP 8.5 (`PRYTAX_PHP`, `php8.5`, or `php` if it's 8.5) and runs
  `php artisan prytax:start` (`PryTax\Console\Commands\Start`), a Laravel Prompts menu, or the action named:
  `./prytax web`.
- **Without PHP 8.5 on the machine** (2026-10-31, the owner's request: who fetches PryTax needn't install PHP), or
  with `PRYTAX_PHP=docker`, `./prytax` runs the starter in a container: the Dockerfile's `starter` stage (the `php`
  stage's extensions plus intl, `php.ini-development` and `docker/starter.ini`: no memory limit, no opcache, which
  would keep serving old code to `artisan serve`; Composer with git and unzip, Node 24, `ss`, `pdftoppm`), tagged
  `prytax-starter:<cksum of the Dockerfile and starter.ini>` and built when that tag is missing. `docker run --rm -i
  [-t] --network host --pid host --user <uid>:<gid>` with the checkout mounted at its own path, `HOME=/tmp`, and
  `PRYTAX_STARTER_CONTAINER=1` (`Toolchain::inContainer()`): its ports, MySQL and Vite are the machine's, and `ss`
  sees, and SIGTERM stops, the processes of other runs. A fresh checkout gets `composer install` (`COMPOSER_AUTH`, else
  `gh auth token`), `.env` with its key, and `npm ci` there first. In it the menu offers what runs there: no Desktop,
  Web goes straight to the web app here, no **n**, Build without the installers, Status doesn't stop Docker, Doctor
  checks the container's, the db tool has no desktop database, and a SQLite file outside the checkout is refused (the
  container sees nothing else); `desktop`, `docker` and `phone` are refused with what to use (`./start` for Docker). Docker
  Desktop (macOS, Windows) needs its host networking turned on.
- **`./start`** (2026-10-31, the owner's request: a simpler `./prytax`) is bash with nothing but Docker: Web, In
  Docker and SQLite, never asked. It runs **your local app, apart from development** (the owner's request, later the
  same night, so `./prytax`'s work never rewrites it): its own settings, `.env.docker.local` (git-ignored), made from the
  example when missing (0600, a key of its own, `DB_DATABASE=…/prytax.local.sqlite`, port 8090 in `APP_URL`,
  `APP_PORT` and the stateful domain, and `COMPOSE_PROJECT_NAME=prytax-local`, which compose reads from `--env-file`,
  so every `docker compose --env-file .env.docker.local` command names its own containers and storage volume). A
  file on another database is refused. It builds with `gh auth token` when `COMPOSER_AUTH` is unset, runs `docker
  compose --env-file .env.docker.local up -d --build` as one person's installation unless `app` runs already, prints `prytax:summary` from the app's container, and records the
  run; without a terminal it ends there. Its menu (numbers, q): the tunnel as `docker`'s (the same override file,
  ngrok in the foreground), the logs, stopping it; no first owner (the first visit chooses the password). Ctrl+C
  stops ngrok or the logs, not it (`trap ':' INT`); `exec` gets `/dev/null` as input, or it swallows what's typed
  ahead for the menu. Its runs are recorded as the `local` choice. `./prytax` knows it as the «Local app (./start)»
  (`Listeners::localPort()`/`localSettings()`): its status and stopping (`down` with its settings), Web → «Your local
  app» and `./prytax local` (`LocalAction`: `./start` in the foreground), Again, its overview, and Tools → Claude,
  whose connection in its container names its settings (`PRYTAX_ENV_FILE`) and project (`COMPOSE_PROJECT_NAME`).
  Checked live with a scratch project (`prytax-local-check`, 8093): the settings, the containers and volume, the file
  in it, 200, the record, the second run's last-run line.
- **Back, everywhere** (2026-10-31, the owner's request): each action asks its questions in a flow (`Action::ask()`;
  `choose()`, `decide()` for yes or no as two options of their own words, `typed()` where Esc goes back), before the
  work they decide (a new file's demo data, pending migrations, the SPA's build, Electron, Docker's settings). Back
  goes to the question asked before it, past those an option answered or nothing asked, and from the first one to the
  menu it was chosen in, which Web and Desktop show again (`Action::WENT_BACK`). The multi-selects (tests, builds,
  stopping) are one choice with All.
- **The overview and the last run** (2026-10-31, the owner's request): `prytax:summary` (`InstallationSummary`,
  `SummaryTable`) prints the database (size, when it was created: the `installations` row, which its migration writes
  with the first organization's or user's date on an older database), each organization with its ФОПs, the documents
  (`files.size`: invoices' files and signatures) and completed backup archives each keeps, and its latest backup (not
  an export), without intl, which the image lacks; `--json` on one line. Both starters record a run that started an
  app in `storage/framework/prytax-starter.env` (git-ignored dotenv lines, `StarterState`; `./start` writes them in
  bash): `LAST_RUN_AT`, `LAST_RUN_BY`, `LAST_CHOICE` (desktop, web-here-mysql, web-here-sqlite with `LAST_SQLITE`,
  web-docker-sqlite, web-docker-mysql) and, per choice, `<CHOICE>_SET_UP_AT` (its first run, anew with new Docker
  settings, a new database or another SQLite file) and `<CHOICE>_DATABASE_CREATED_AT` (as its overview told).
  `./prytax`'s menu shows the last choice's overview (`Summaries`: artisan with its database's variables, or `docker
  compose exec` while Docker runs) with its last run, and offers it first as «Again — …», its hint the two dates (short
  enough for 80 columns); the questions not recorded (Vite, DevTools) are asked as usual. `./start` prints the last run with its dates.
- **One person's installation, always** (2026-10-31, the owner's request): every app the starter runs gets
  `PRYTAX_SINGLE_ORGANIZATION=true` (`Action::SINGLE_ORGANIZATION`, §1.4), whatever its settings say: the web app's
  processes, the phone server, the desktop window, `prytax:create-owner` from the database tools, and compose, which
  hands it to Docker's containers (§2.2). Tests and builds don't get it.
- **The menu** (reshaped on 2026-10-31 at the owner's request: too many options at once) first lists the apps (web,
  Docker, desktop) as running or not, and Vite, the phone server and ngrok when they run. Then the platform: Web
  (in Docker, the first option since 2026-10-31, or here) or Desktop (the development window, with DevTools or
  without); the labels say what runs.
  `Menu` (a `SelectPrompt` with its own `MenuRenderer`) draws the lines that lead out below the box, aligned with
  its options and reached by the same arrows: Tools (status, doctor, tests, builds, databases) on the first menu,
  Back on the others, Quit last with Esc beside it. Esc chooses Quit in a menu; in any other question it cancels as
  Ctrl+C does (`EscapeTerminal`, the prompts' terminal while the starter runs). After an action the menu comes back
  (a tool's to its tools), until Quit; a Ctrl+C that stops a child (tests, logs) doesn't stop the starter. The actions are classes in `app/Console/Starter/` (`WebAction`, `DockerAction`, `DesktopAction`,
  `PhoneAction`, `StatusAction`, `DoctorAction`, `TestAction`, `BuildAction`, `DatabaseAction`), with what they share:
  - `Toolchain`: this PHP linked as `php` in `<tmp>/prytax-<uid>/bin`, first on every child's PATH (`native:run`
    and `native:build` call `php`), and nvm's newest Node of 22 or later when the PATH's is older.
  - `Listeners`: what listens on PryTax's ports (`ss -ltnpH`, else `lsof`): the web app (APP_URL's port, 8010), Vite
    5173, the desktop app 8100 (DevTools 9333), the phone 8012, ngrok 4040, Docker (`.env.docker`'s APP_PORT, 8080),
    MySQL 3306; and stopping them (SIGTERM; the desktop app by its Electron's main process, as closing its window).
  - `ProcessGroup`: several processes in the foreground with their names before their lines, until Ctrl+C or until
    one of those it started with ends, which stops the rest (SIGTERM, SIGKILL after 5 s). Meanwhile it reads keys
    from the terminal (`-icanon -echo`, so Ctrl+C still interrupts) and starts or stops more processes, a tunnel,
    whose end stops nothing else.
  - `Tunnel`: `ngrok http 127.0.0.1:<port> --log=stdout --log-format=json` as the group's `ngrok`, which prints
    `Open <url> on the phone…` once the log's `started tunnel` has the address, and ngrok's errors.
  - `Database`: the web app's (`.env`), the desktop app's (`database/nativephp.sqlite`, with `CACHE_STORE=file` and
    its storage as `LARAVEL_STORAGE_PATH`, as in §4.10) or a SQLite file, as the variables of a child process; its
    pending migrations; a copy of a SQLite file beside it (`VACUUM INTO`, so with its WAL), before it's changed.
  - `Doctor`: the checks of `./prytax doctor`, which the actions reuse (the desktop's, the SPA's build).
- **Before starting**, an action offers what it needs: a new SQLite file is migrated and seeded (the roles, then the
  demo data if wanted), pending migrations run after a copy (then `db:seed`, which syncs the roles, as the Docker
  entrypoint does), a stale or missing SPA build is built. A port in use is refused, with `./prytax status` to see it.
- **A tunnel's address signs in** because the server behind it runs with the requests' own host stateful (Sanctum's
  current-host placeholder after the configured domains) and ngrok's agent trusted as a proxy (`TRUSTED_PROXIES=
  127.0.0.1`, so the pages and their assets are https); APP_URL and ASSET_URL stay as they are. Checked with
  requests carrying ngrok's headers (Host, X-Forwarded-Proto/Host/For): assets on `https://<host>/build/…`, sign-in
  and `auth/me` answered; the cookies are `secure`, as https wants.
- **web** runs `artisan serve --no-reload` on 127.0.0.1, `queue:work --queue=backups,retention,default` (not
  `queue:listen`, whose worker would outlive it) and `schedule:work`, and Vite with `--vite`, always ready for a
  tunnel, which **n** opens (not with Vite, whose SPA a phone couldn't load). Another port than APP_URL's gets its
  own APP_URL. When its port is in use, it offers to restart or stop what's there (stopped by its port), and refuses
  without interaction.
- **docker** makes `.env.docker` from the example when it's missing (`DockerSettings`: PRYTAX_ENV_FILE set, a new
  APP_KEY, and the database asked, SQLite by default: MySQL in a container gets its lines and a random password, an
  external MySQL `host.docker.internal` and a note to fill it in; `--mysql` or `--db` answer it; mode 0600). Existing
  settings keep their database: SQLite runs without the MySQL profile, MySQL asks whether it's the container's. It
  runs `docker compose --env-file … [--profile mysql] up -d --build` unless it runs already, then a menu: a tunnel, the first owner, the logs, stopping it (`down` with the MySQL profile). New settings start
  its record's dates over. The tunnel
  makes the `app` container again (`up -d app` with `storage/framework/prytax-tunnel.compose.yaml`, which adds the
  current-host placeholder to its stateful domains and `TRUSTED_PROXIES=PRIVATE_SUBNETS`, as Docker's network is
  between), opens ngrok until Ctrl+C, then makes it again without the file, which it removes. Checked live on SQLite
  (2026-10-31, a scratch compose project): the image built, the three containers up, the file and its WAL in the
  storage volume, `single_organization: true`. Its first visit chooses the password (§1.4); the menu's first owner
  does it from the terminal instead.
- **desktop** checks Node, Electron (offering `native:install`) and its sandbox (§4.10; the fix needs sudo, so it's
  shown, not run), then runs `native:run --no-dependencies --no-interaction -v` in a group (without interaction its
  dev script doesn't take the terminal; `-v` shows its log) with `PRYTAX_DEVTOOLS` and `REMOTE_DEBUGGING_PORT=9333`.
  **n** starts the phone server on its data and a tunnel to it (the window's own server refuses browsers). When it
  runs already, it offers that tunnel (`phone --source=desktop`) or closing it.
  `prytax.desktop_devtools` (`PRYTAX_DEVTOOLS`) decides the window's DevTools; unset, they follow APP_DEBUG.
- **phone** serves PryTax on 8012 (PHP's own server from `public/`, `variables_order=EGPCS`, so LARAVEL_STORAGE_PATH
  reaches it), with registration off and the tunnel's address signing in, and a tunnel to it; the desktop's **n**
  does the same while its window runs.
- **stop** without names asks, or refuses when it can't ask (`--no-interaction`), so it never stops what wasn't meant;
  the system's MySQL is only shown.
- **db: starting over** (`migrate:fresh --seed` and the demo data) waits for the app on that database to close, asks
  for its name to be typed, and keeps a copy of a SQLite file first.
- **Tests:** `StartTest` (processes faked; the record in a file of its own): the menu from the platforms to the tools
  and back, then Quit, with what runs told first; the last app's overview, dates and «Again», which starts it the same
  way; the web app's run recorded with its database's date; the container's menu and its refused actions; the web app on a new SQLite file, ready for a tunnel; a port in use refused without interaction,
  or the web app there stopped when chosen; the desktop window's PHP and DevTools; Docker's settings made on SQLite by
  default and with `--mysql`, each compose run as one person's installation, and its tunnel's container made again
  and back (`DockerSettingsTest`: the example's text made into each database's settings); the phone's server and its tunnel's address from ngrok's log; starting
  over only once the name is typed and after a copy; the parsing of `ss` and `lsof`. `MenuTest`: Esc chooses Quit,
  the arrows reach the lines below the box, which are drawn under it with Esc at its edge. `StarterStateTest`: the
  set-up date kept across runs until forgotten, another SQLite file set up anew, `./start`'s lines read. `SummaryTest`:
  each ФОП's documents and archives, its latest backup, the table. The bash scripts were checked live (2026-10-31, a
  scratch worktree on port 8091): `./start`'s first run (settings, build, overview, record), its second (the last
  run), the logs and a stub ngrok stopped by Ctrl+C with the app's environment made and restored, a MySQL file
  refused, stopping; `./prytax` through its container on the fresh checkout.
- **Laravel PAO** (`laravel/pao`, a dev dependency) strips decoration from artisan's output when an AI agent runs it
  (`CLAUDECODE` and the like): colours, box drawing, some symbols (⚠, →, ●) and runs of spaces. That, not Laravel,
  is why an agent sees the menu without its box; a person's terminal shows it whole. To see it as a person does,
  run without those variables (`env -u CLAUDECODE -u AI_AGENT …`), or set `PAO_DISABLE=1`.

## 7. Claude, over MCP (local, read-only)

Added on 2026-10-31, at the owner's request: Claude (Claude Code, Claude Desktop) reads an organization's books
through PryTax's own MCP server, **off until an owner turns it on** in Налаштування → Інтеграції (the owner's
correction of the first plan, which worked once a config was pasted). Built on `laravel/mcp` (^1.0, now a dependency of
the app, no longer only Boost's).
- **The integration** (`integrations`, `Integration`, one per organization and kind, `claude`; `terminal` since round
  2 of §8, which shares the service, `IntegrationLifecycle`, and the page's Доступ): who turned it on
  (`enabled_at`, `enabled_by_user_id`) or off (`disabled_*`), the acting user (null: the one who turned it on), the
  ФОП it sees (`profile_ids`, null: all), its key (`key`, encrypted, `prytax_` + 40 characters; `key_hash`, SHA-256,
  which finds it), and what Claude last did (`last_connected_at`, `last_client` {name, version}, `last_used_at`,
  `last_tool`), which the audit log and the full copies' comparison leave out. Only owners hold `viewAny` and
  `configure` on `models.integrations`.
- **API** (`organization/integrations/claude`, `IntegrationController`): its state (`IntegrationResource`: users as
  {id, name, email}, the key's last 4 characters, `context`, `probe_available`); `PUT` turns it on (a key the first
  time) or off and sets the acting user and ФОП, within the organization; `POST …/key` a new key; `GET …/connection`
  (only while on) the connection; `POST …/probe` the probe.
- **The connection** (`ClaudeConnection`) depends on where PryTax runs: the desktop app (NativePHP's PHP,
  `base_path('artisan')`, and its SQLite file, storage, `CACHE_STORE=file` and one person's installation), a web app
  here (`PHP_BINARY`, and its SQLite file and storage when they aren't `.env`'s), Docker (`docker compose … exec -T -e
  PRYTAX_MCP_KEY app php artisan mcp:start prytax`, from PryTax's folder, `/path/to/prytax` to fill in), or a server
  (the same command, run on its computer). Each as `claude mcp add --scope user <name> -e … -- <command>` and as
  Claude Desktop's `mcpServers` JSON. An AppImage's path changes with each launch: a note says so.
- **The probe** (`ClaudeProbe`), on the person's own computer only (the desktop app, a web app here; `HOME` known):
  Claude Code's `~/.claude.json` (`mcpServers` and each project's) and Claude Desktop's `claude_desktop_config.json`
  (Linux `~/.config/Claude`, macOS `~/Library/Application Support/Claude`, Windows `%APPDATA%\Claude`): a server is
  PryTax's when it runs `mcp:start prytax` or carries `PRYTAX_MCP_KEY`, and the key is compared by its hash (`current`,
  `other_key`, `no_key`, `none`, `no_config`); keys are never returned. Also whether `claude` is found.
- **The server** (`routes/ai.php`: `Mcp::local('prytax', PryTaxServer::class)`; `php artisan mcp:start prytax`):
  stdout is the protocol's (`display_errors` to stderr); a SQLite file with its own key beside it is read with it
  (`DatabaseKey`, `InstallationKey::stored()`); the first request, which names its client, records the connection
  (`PryTaxServer::handleMessage()`, once per process) on the key's integration, even while it's off: MCP 2026-07-28,
  the only version laravel/mcp 1.1 serves, has no `initialize` (Claude Code 2.1.316 sends `server/discover`, then
  `tools/list`) and names the client in every request's `_meta.io.modelcontextprotocol/clientInfo`; an older client
  names it in `initialize`. Each call (`ReadTool`): the session (`McpSession`: the key's integration,
  on, its acting user signed in; else a refusal saying what to do), the arguments validated, the read authorized as
  the API's (`$user->can($ability, $model)`), the ФОП named by id or part of its name (Ukrainian, short or English) among the allowed
  ones (the only one may be left out; ambiguous or outside: the candidates), then the read in the organization and
  the ФОП, **in a transaction always rolled back** (the reads, which ensure tax periods and ЄСВ months as they go,
  keep nothing), its result turned into plain data there (a nested resource, such as a receipt's invoice with its
  paid amount, resolved inside the ФОП, not when the answer is encoded), the call recorded, structured content
  returned. The tools, read-only, idempotent, closed-world: `list-profiles`,
  `get-profile`, `get-practice-overview`, `list-invoices`, `get-invoice`, `list-clients`, `list-receipts`,
  `get-accounting`, `get-income-book`, `get-tax-ledger`, `get-declaration`, `list-alerts`, `get-backup-status` (the
  backups' state, extracted as `BackupState`), through the API's services, repositories (a synthetic GET request
  carries the filters) and resources. A ФОП's full tax ID isn't returned; NBU isn't fetched. Two «to pay» figures, told
  apart in the tools' descriptions and the server's instructions: the profiles' `taxes_to_pay` (this year's unpaid
  accruals, before opening balances) and `get-declaration`'s `remaining.<tax>.to_pay` (net of payments and opening
  balances, the one to quote as owed); `list-receipts` refuses a month outside the quarter given.
- **Changes** (the owner's request, later the same night: Claude records a spreadsheet's entries, uploads invoices'
  PDFs, "access to everything the user has", with a toggle): `writes_enabled_at`/`writes_enabled_by_user_id`, off by
  default, `PUT … {writes}`. Chosen (AskUserQuestion): the app's own API rather than tools per operation; any read
  while Claude is on; a spreadsheet reader. `ApiDispatcher` sends a request to `/api/…` through the HTTP kernel
  (`app()->handle()`) as the acting user, whom `McpSession` signed in (Sanctum's guard takes the default guard's
  user), JSON or, with files, a form with `UploadedFile`s of local paths (50 MB at most), user agent «Claude (PryTax
  MCP)», with the headers `api-write` takes (`idempotency_key`; `if_unmodified_since`, the `updated_at` Claude read,
  which an invoice's PATCH requires: without it a 428, which gets a `hint`, since the API's message is the SPA's
  «reload the page»); an error's `exception`, `file`, `line` and `trace` are dropped at any status (a
  debug 404 was ~25 KB), a server error keeps only its message, an answer over 200 000 characters cut; a file
  (streamed, named by `Content-Disposition`, or not UTF-8: a download, an invoice's PDF or preview) comes as its
  name, type and size, not its bytes. An invoice's upload validates and so lists `primary`
  (`StoreInvoiceFileRequest`). Blocked (`BLOCKED`):
  `organization/integrations` (Claude would allow itself writes or take a key), `auth/`, `installation`, `desktop/`,
  `registration`, `single/`, `environment`; while `profile_ids` limits the ФОП, only `profiles/{allowed}/…`. Tools
  (`SessionTool`): `api-endpoints` (the open routes, only GETs without changes, the fields of a `CrudController`
  operation's request with their rules, where its `rules()` builds without a route), `api-read` (GET, rolled back),
  `api-write` (POST/PUT/PATCH/DELETE, offered by `shouldRegister()` only while changes are allowed, refused
  otherwise, destructive), `read-spreadsheet` (only `.csv`, `.tsv` and `.xlsx`, by the extension, so no other
  file the PHP process can read, such as `.env` or a key, reaches the conversation; CSV by its delimiter, a TSV by
  tabs, without a byte order mark; XLSX from `ZipArchive` and SimpleXML: sheets by name, shared and inline strings;
  rows keyed by the first row, empty cells null, 200 a page). The
  server lists all its tools at once (`$defaultPaginationLength = 50`; laravel/mcp's 15 left two out). Checked live:
  the page's switch and its question; over stdio a CSV read, the clients' endpoint with its rules, a client created
  (201) and read back. A later session ran every tool on the owner's real data (read-only) and found `api-endpoints`
  failing without `search`, receipts' invoices paid «0.00», the debug traces, the spreadsheet reader's reach and
  the two «to pay» figures: fixed on `fix/claude-tools` (2026-11-01). The writes, run on the web app's SQLite data
  with test records (removed after), found every invoice PATCH a 428, `primary` unlisted, and files answered empty:
  fixed on `fix/claude-writes` (2026-11-01).
- **The page** (`IntegrationsPage`, `/integrations`, a «Керування» row with «Claude увімкнено/вимкнено»): the switch
  (turning it off asks), who and when, «Дозволити зміни» (asks when turned on; who and when); Доступ (the acting user, the ФОП); Підключення (Claude Code / Claude Desktop
  to copy, the key's hint, a new key, which asks); Стан (the last connection and call; «Перевірити»).
- **`./prytax` → Tools → Claude** (`McpAction`, `prytax:claude-connection [--desktop] [--folder=] [--json]`): the
  connection of each integration on, for the data of the app started last first (the web app here on its SQLite file),
  then the desktop app's, `.env`'s, Docker's while it runs (asked in its container, with the host's folder, so the
  connection needs nothing filled in), or another SQLite file; each says when its app runs now. Then the server is
  asked as Claude would (client `prytax-starter`). Refused in the starter's container.
- **Checked live** (2026-10-31, a scratch SQLite with the demo data and its own storage): the 13 tools over stdio
  (Коваленко's 2026 Q3 income 503 118.73; the tax periods', ЄСВ months' and audit rows' counts unchanged; stdout
  only JSON); the page at 1440 and 390 px (on, Доступ, Claude Code and Desktop configs, the probe with fixture
  configs, off with its question, Ще's row); the server refusing once off; the starter's Tools → Claude. Found: a
  `\R` split, which without `/u` cuts UTF-8 letters such as «х» (D1 85), so the starter's check read nothing;
  `artisan serve` under `php.ini-development` (`variables_order` without E) ignores `LARAVEL_STORAGE_PATH`.
- **Tests:** `IntegrationControllerTest` (9), `McpSessionTest` (8), `PryTaxServerTest` (8), `ClaudeConnectionTest`
  (2), `StartTest` (Tools → Claude; refused in the container); SPA `integrations.test.ts`.

## 8. The terminal (`prytax:terminal`)

Added on 2026-12-05, at the owner's request: a full-screen overview of a ФОП's quarters and taxes in the terminal, like
[quarterback](https://github.com/boatri/quarterback), for the Docker local app (`./start`). It is part of the app's
image: artisan commands in PHP, reading through the app's own services in-process, as the MCP server's read tools do
(§7). Round 1 (read-only) was built on branch `feat/terminal` in two sessions (the data and the commands; the
full-screen app). Round 2 (`storage/handoff/terminal-round-2.md`, the design; `terminal-round-2-build.md`, the plan
with its rules R1–R7) made it an integration of its own and added invoices and quick records, the terminal's first
writes, in four sessions: the gate and the way to write; invoices to read; invoices to write and the PDF with the
launcher; receipts, taxes paid and the declaration filed. **Every write goes through the app's own API, in-process,
as the integration's user, only while an owner allows changes, and asks first.**
- **The commands** (`app/Console/Commands`, on `TerminalCommand`): reads `prytax:terminal {--user=} {--profile=}
  {--locale=} {--theme=auto} {--ascii} {--open=} {--resume} {--json}`, `prytax:declaration {period?} {--json}`
  (`2026Q3`; the last completed quarter by default, the one normally declared) and `prytax:invoices {--status=}
  {--year=} {--json}`; writes `prytax:invoice:new {--client=} {--contract=} {--period=} {--as-last} {--hours=*} {--amount=*}
  {--description=*} {--freeze} {--pdf} {--yes} {--json}`, `prytax:receipt:add {--invoice=}|({--client=} {--contract=} {--period=}) {--date=}
  {--amount=} {--account=} {--yes} {--json}`, `prytax:tax:pay {period?} {--tax=} {--date=} {--account=} {--yes}
  {--json}` and `prytax:declaration:filed {period?} {--date=} {--clear} {--yes}`; and `prytax:invoice:pdf {invoice}
  {--output=}` (a read, which saves a file). Each takes `--user`, `--profile`, `--locale`. On a terminal (stdin and
  stdout TTYs, interaction allowed) `prytax:terminal` is the full-screen app; piped or with `--no-interaction`, the
  overview printed once as a plain aligned table (`PlainOverview`, `PlainTable`: columns by display width), or with
  `--json` the same data on one line; no escape codes off a terminal. `prytax:declaration` prints a quarter as the form
  reads (`PlainDeclaration`) or JSON (`QuarterData`, its tax lines too); `prytax:invoices` a table (`PlainInvoices`) or
  JSON. Errors go to stderr with a failure and say what to do (`TerminalException`); one raised before the session is
  open is said in `--locale` when it is valid, else in the language of the integration's acting user where one can be
  found (`TerminalSession::earlyLocale()`), else the app's. Each write command checks the role first
  (`TerminalSession::mayWrite()`, the policy's ability) and refuses before anything is read or shown, naming the role
  («Роль користувача термінала (перегляд) не дозволяє записувати надходження.», `TerminalText::roleRefuses()`); a
  policy's bare 403 that still comes back from the API is shown as that message too (`apiWrite()`), never as the
  English line. A `--date` after today is refused (a receipt's, a tax paid, a declaration filed), though the API
  takes a receipt a day ahead; `prytax:invoices --year` takes any year (one without invoices lists none).
- **The gate** (round 2, `storage/handoff/terminal-round-2-build.md` R1; built 2026-12-05): the terminal is an
  integration of its own, `Integration::TERMINAL` beside Claude's, one per organization: off until an owner turns it on
  in Налаштування → Інтеграції (who, when), «Дозволити зміни» apart (who, when), an acting user (chosen, else the one
  who turned it on), the ФОП it sees (all, unless some); no key, since it runs inside the app. `IntegrationLifecycle`
  (Claude's `ClaudeIntegration` renamed) turns either kind on and off, allows changes and configures it, a key only
  for Claude's; `GET`/`PUT organization/integrations/terminal` (owners only, `configure models.integrations`, as
  Claude's), whose `IntegrationResource` leaves out Claude's key, connection and probe. The page's «Термінал» card
  (`TerminalIntegrationCard`, under Claude's, not in the desktop app by `context`): what it is, the switch (off asks),
  who and when, «Дозволити зміни» (asks), Доступ (`IntegrationAccess`, which Claude's card now shares), how to run it
  (`./start terminal` beside the Docker app, `php artisan prytax:terminal` elsewhere) and the last run.
- **Who it reads as** (`TerminalSession::open`): only through a terminal integration that is on, in whichever
  organization; none on: exit 1 with where an owner turns it on. It acts as the integration's actor (the chosen user,
  else the one who turned it on, as `McpSession`); `--user=<e-mail>` only chooses among the actors when several
  organizations have it on (a select on a terminal; without one an error listing them and naming `--user`), and
  naming anyone else is refused with whom it acts as; an actor who is gone or can't sign in is refused with what the
  owner does. Each read is authorized by the user's policies as the API's is. **The ФОП:** those the user may see and
  the integration allows (`profiles()`; `read()` refuses another), `--profile` (an id or part of a name, matched as
  `ReadTool` does); else the only (or only active) one; else the app's ФОП picker, and in plain output an error listing
  them. Each run is recorded on the integration (`recordUse()`: `last_used_at`, `last_tool` = the command's name),
  at the start, outside any read, not audited. The integration is read afresh (`refresh()`) on each overview load
  (the start, `r`, another ФОП) and before each write: turned off, acting as another user or its user unable to sign in
  meanwhile, it throws `SessionEnded`, which the full-screen app doesn't catch (it leaves, the terminal restored, and the
  command prints the message on stderr, exit 1). `allowsWrites()` is the state as last read. **The
  language:** `--locale`, else the user's; `lang/{uk,en}/terminal.php` through `trans()` (not `__()`, which
  `LocalizationTest` holds to `uk.json`); English keeps ФОП, ЄП, ВЗ and ЄСВ. Each read runs in the organization and the
  ФОП **in a transaction always rolled back** (the services ensure tax periods and ЄСВ months as they go).
- **The way to write** (R3): `InProcessApi` (`app/Services/Api`), the part of Claude's
  `ApiDispatcher` that builds a request to `/api/…` and hands it to `app()->handle()` as a user, now shared: JSON or a
  form with uploads, the user agent given, the guards made afresh with the user signed in, and after it the locale, the
  signed-in user and default guard, the container's request, the current organization and ФОП as before; while it runs,
  every audit entry it makes carries `metadata.user_agent` (`AuditLog::creating`, `InProcessApi::tag`), since the API's
  routes have no request audit and a model's entry otherwise names no client: so Claude's writes now say «Claude
  (PryTax MCP)» there too. Its helpers tell a file (`isFile`), its name, size and bytes (a streamed one through its
  callback). `ApiDispatcher` keeps its blocked paths, its ФОП check and its answers (a file described, never its
  bytes). `TerminalApi` sends as `PryTax Terminal` with `Accept-Language` of the locale set (the session's), and answers
  an `ApiAnswer` (status; the JSON without a debug trace, a server error's message only: `data()`, `message()`,
  `errors()`; or a file's name, type and bytes). `TerminalSession::apiRead($path, $query, $method = 'GET', $body)`: what
  only the API computes (`invoices/defaults`; `payments/preview`, a POST), in a transaction always rolled back, no
  changes needed. `TerminalSession::apiWrite($method, $path, $body, $query, $headers)`: POST/PUT/PATCH/DELETE, after
  `refresh()`, refused (`terminal.errors.read_only`, nothing sent) while changes aren't allowed; the API's refusals
  (403, 409 a locked quarter, 422) come back as the answer, with their messages in the session's language. Both refuse
  a path of a ФОП the integration doesn't allow; `organization/integrations` is never reached.
- **Asking** (R4). Every write says what it will do and asks first. In the full-screen app one question is asked on
  the footer (`FooterQuestion`: yes or no, or a date with today filled in, typed in the language's date format;
  `Enter`/`y` does it, `Esc`/`n` leaves it; `D`, which can't be taken back, only by `y`, and Enter says so; a date
  which isn't one, or is after today, is refused in place; a question or message wider than the footer wraps onto up
  to four lines, more where the body keeps five beside them (`TerminalApp::footerLines()`), and a word wider than a
  line, a file's path, is broken at its `/`, never cut (`Style::flow`)). A form of several fields (a new invoice, a receipt)
  leaves the full screen for Laravel Prompts on the normal screen (`TerminalApp::inForm()`, `FormPrompts::run()`,
  `FormTerminal`, `FormText`, `FormSelect`): the tty in its normal mode meanwhile but for its signal keys and echo
  (`-isig -echo`, kept between the prompts too), so the Ctrl+C key and Esc cancel the form only (`FormCancelled`), while a SIGINT signal, as
  SIGTERM and SIGHUP, cancels it at once and ends the app (130, nothing written); drawn as the screens are
  (`FormOutput`: no colour codes where the app has no colour, bold and reverse kept; Prompts' box and bullet characters
  ASCII with `--ascii`, and the `…` Prompts cuts a long field's text with a `~`, never read as a full stop; with colour
  and Unicode Prompts' own); the terminal is watched as on a screen (below, "The terminal gone"; `FormTerminal` asks
  `AppTerminal::alive()` after each read), so a form left behind is cancelled, nothing written, and the app ends with
  129, while a live terminal's form is never ended however long it stays open; a resize is
  picked up on return, and the app comes back to the same place however the form ended. A 422 puts its messages under the form's fields and asks again with what was
  typed; any other refusal is one line on the footer («Не зроблено: …»), nothing changed. After a write the data it
  changes is read again. Without changes allowed the write keys are left out of the footer and the help says where an
  owner allows them; pressing one says so (`terminal.errors.read_only`). An invoice's write key pressed where its
  status doesn't allow it says in one line why not, as the API's rules are (`TerminalApp::whyNot()`; `x` on one with
  receipts: delete them, or cancel it in the web app); keys of no meaning on the screen stay silent. In plain commands, as `InvoiceNew::readAs()`
  does: refused without changes allowed; on a terminal the same summary and question (a Prompts confirm, or the form);
  without one, or to skip it, `--yes`, without which nothing is written and the command fails saying so; `--json`
  prints the API's answer (its `data`) on one line; a refusal exits 1 with the API's message on stderr.
- **Invoices** (tab `2`). `InvoicesData` (a ФОП's invoices, newest first by year: number or the freeze's preview,
  client, period, total and currency, status, due date, received and outstanding, overdue since; counts per filter;
  `find()` by number in any case or id) and `InvoiceData` (one invoice: its fields, items, totals, receipts, file name
  (none for a draft), and `actions`, those its status and the API's policy allow the user: freeze, unfreeze, send,
  receipt, pdf, cancel (not while money of its receipts is kept, which `InvoiceLifecycle::cancel` refuses), delete;
  and `status_actions`, those the status allows whatever the role, so that a key the role refuses says so), plain
  arrays from the queries and resources the web app's list and page use. A draft's preview number stands as it is in a
  table (its status beside it, dim in the list) and is written out in a title or a message: «чернетка, наступний номер
  BL-2026-10-31-14» ("a draft, next number …"). `InvoicesScreen` gives up the
  due date, then the period, where narrow (a number is never cut), with year headings and a side panel when wide
  (`InvoicePanel`: items, totals, received, outstanding, file name); `InvoiceScreen` scrolls whole when short, at most
  72 columns wide (`InvoiceScreen::WIDTH`), its items' amounts and totals in one column. `tab`
  cycles the filter (усі / неоплачені / чернетки). An overdue invoice shows its due date itself, as the overview does.
  Writes: `n` on the list, a new invoice (`NewInvoice`, `NewInvoiceForm`): client, contract (only the client's), the
  way where both are possible, month (as the last one, the month after the one the template's period ends in, never
  later than today's; else the one before today's: `NewInvoice::defaultMonth()`), then the lines, the summary (every
  line, total, «Наступний номер» (the number the freeze would give), due date, account; notes, the first of them the
  client's invoices under the contract whose period overlaps the month, drafts too, not cancelled or deleted:
  «за 11.2026 вже є інвойс …», `NewInvoice::overlapping()`, which doesn't refuse) and a draft through `POST invoices` with everything else from
  `invoices/defaults`, the body the web app's form sends for those lines. **As the last one** (fix plan 1, session
  1b; `NewInvoice::AS_LAST`): the template is the contract's latest invoice with lines by period end, then issue date,
  then id, not a draft, cancelled or deleted, generated or uploaded, never a virtual record (`template()`); its lines
  are repeated in order with their project, work type, unit and description (`lines()`): an hour line asks only its
  hours, nothing filled in (only `0` leaves it out, an empty field is refused in place, so a stray Enter never drops a
  line; one must stay), at the contract's rate for the new period for
  its work type (`charge_type_rates`, else `hourly_rate`), never the old price; a fixed line asks its amount, the last
  one filled in (emptied, refused the same way). The form first says which invoice it repeats and lists its lines, wrapped; a description naming the
  template's month as `August 2026` / `серпень 2026` names the new one (a note says so), and a template that wasn't
  for one whole month gets a note to check the descriptions (the contract's own description, `Contract::describe()`,
  doesn't depend on the period, so a line with it stays the same). The summary's question offers create / change the
  descriptions (each kept line's asked, filled with the present one, then the summary again) / cancel; a 422 of a line
  goes under that line's question. Refused to the web app, saying why: a client with work types and no template under
  any active contract (as soon as it is chosen), or a contract of such a client without one (as soon as it is chosen);
  as soon as the template is known, before the month is asked (`NewInvoice::assertRepeatable()`): a line whose project
  or work type is no longer active or gone, a line in pieces, a fixed line of another quantity than one, a template
  with an adjustment; once the month is known: a work type without a rate for the period, a contract now in another
  currency than the template's (a discount or surcharge is usually particular to an invoice: not carried over).
  **One line** (design decision 4; `ONE_LINE`), offered while the client has no active work types: hours at the
  contract's rate for the month or an amount, its summary showing the description that will stand on the invoice; a
  contract without a description is refused once its defaults are read.
  Where both are possible the form asks, as the last one first. In `prytax:invoice:new`, `--as-last` takes the lines
  (the default when it is the only way); `--hours` and `--amount` are repeated, one per template line of that kind in
  the lines' order (`--hours=0` leaves a line out), `--description` one per line of any kind in the lines' order
  (empty keeps a line's own); without a terminal every line needs its value; without `--as-last`, where one line can
  be made, the values are one line's; the summary printed numbers the lines and names each one's option
  (`(--hours #2)`), and a 422 of a line is said after that option. A client without an active contract is refused as
  soon as it is chosen or named (`NewInvoice::assertInvoiceable()`); a month before the contract's start, beginning
  after its end date (`ends_at`) or more than twelve months ahead is refused in place (and as `--period`), and one not ended yet is allowed, the summary saying so. On an invoice, `z` freeze, `Z` unfreeze
  (while it has no receipts), `s` sent (a date), `x` cancel, Backspace/Delete a draft deleted: each asks naming the
  invoice, and only the keys its `actions` allow are shown and answer; a key the status allows and the role doesn't
  says so, naming the role, as `n`, `p` and `+` do.
- **A file for the person** (R5, the PDF). `d` on a frozen invoice (a draft says to freeze it first), and
  `prytax:invoice:pdf`, read the API's PDF (`TerminalSession::invoicePdf()`: not rolled back, as the web app's GET
  regenerates and attaches a missing file) and save it under the invoice's own file name (`InvoiceFileNamer`), never
  over a file (`name (2).pdf`), through `TerminalFiles`: run by the launcher (`PRYTAX_TERMINAL_HANDOVER=1` beside
  `PRYTAX_TERMINAL_RUN`) into the run's outbox, `storage/app/terminal/outbox/<run>/`, which the launcher moves into
  the folder it was started from (`Saved: ./<name>` on stderr); the full-screen app, which can't end there, **hands
  over**: it writes where it is (`place()`) as `<run>.resume.json` and exits 75 (`TerminalFiles::HANDOVER`), the
  launcher moves the files and starts it again with the same options and `--resume`, passing the names saved
  (`PRYTAX_TERMINAL_SAVED`), and it comes back to the same screen, selection and filter saying what was saved (a blink
  of about a second); a file the launcher couldn't put into that folder it keeps in a temporary folder and hands back
  by its full path, which the footer says with why (`Terminal::savedNotice()`). Run any other way: into the folder it runs in when writable, else `storage/app/terminal/saved/`,
  its full path said, and that the folder couldn't be written (`TerminalFiles::$fellBack`). `--output=<path>` (or `-`, stdout) chooses. Outboxes older than a day go whenever one is made;
  an exit 75 with nothing to move ends the launcher's loop with a failure. `--open=<place>` (`Terminal::placeOf()`:
  `overview`, `quarter:2026Q3`, `invoices`, `invoices:unpaid|drafts`, `invoice:<number or id>`) starts the app there.
- **Receipts.** `p` on an invoice with something left (the amount filled with it, the invoice's receiving account,
  today), and `+` on the overview, a quarter or the list for one without an invoice (client, contract, month: the
  API's virtual invoice), ask `NewReceiptForm` (`NewReceipt`): only the ФОП's active business accounts of the
  receipt's currency are offered (one in another currency needs the amount that arrived, which the web app asks); the
  summary is the API's own preview (`POST payments/preview` in a rolled-back read: the NBU rate and its date, UAH, ЄП,
  ВЗ, what it leaves of the invoice, and by how much it is more than was left, which the API allows); a date after today
  is refused in place; a preview the API refuses, or one whose quarter is declared (a correction needs a
  note the web app asks for), is said under the date and asked again. The receipt is the web form's body (`POST
  payments` with an `Idempotency-Key`), and an invoice it pays in full is marked paid on its date (`POST
  invoices/{id}/pay`), as the form does by default. After it everything is read again.
- **Taxes paid and the declaration filed** (on a quarter; `QuarterTaxes`). The quarter's tax lines are the tax
  ledger's own items (`TaxLedger::items`, the API's `taxes/{year}/ledger`, the web app's Податки), those which belong to
  the quarter: a receipt's ЄП and ВЗ to the receipt's quarter, ЄСВ's month to its quarter, a payment to the quarter of
  its tax wherever it was made (a payment made in the quarter for an earlier quarter is that quarter's). They are what
  is still owed (`unpaid`: a receipt's tax with no payment that didn't fail; what a month's payments, which didn't
  fail, leave of its ЄСВ, for every month of a quarter once it has started) and the payments (`sent`, `paid`,
  `failed`), the unpaid first, then failed, sent and paid, each oldest first; the app adds what the user's role may
  write (`can`: create, update and delete tax payments, update the tax period). A line reads tax · what for (the
  receipt's date and client, or ЄСВ's month, or the quarter for a payment allocated to a whole quarter) · amount · due
  (of what is owed or sent) · status (не сплачено, надіслано / сплачено / не пройшов with its date). Writes, each the
  request the web app sends: `p` on an unpaid line is the web form's new payment (`POST tax-payments` with an
  `Idempotency-Key`; a receipt's ЄП or ВЗ names `payment_id` and the API takes the amount from the receipt; ЄСВ names
  its year and month and the amount the line still owes, as the web form fills it; status `paid`, the date asked with
  today filled in); `p` on a sent payment is its edit to `paid` on the date asked (its own date filled in), keeping
  its account and amount (`PATCH tax-payments/{id}`); `u` deletes a payment (`DELETE`, the web form's «Видалити
  платіж»), only one the web app opens (a receipt's ЄП or ВЗ, a month's ЄСВ); `P` pays every unpaid line of one quarter
  after a summary (how many, the sums per tax, the account, and what it leaves out: the sent payments, how many and
  their sums, confirmed each with `p`; a failed payment's obligation is an unpaid line again, so nothing failed is
  left out), one by one since the API has no request for several, stopping at the first refusal and saying how many
  were recorded and which line was refused, then what is still to pay for the quarter as its declaration says, the
  quarter read again either way; `D` marks the declaration submitted (`PATCH tax-periods/{id}`: `declaration_status` `submitted`,
  `declaration_submitted_at` the date asked; confirmed only with `y`, the question saying the mark can't be taken
  back), which locks the quarter (`TaxPeriodRepository`): a receipt in it or in an
  earlier quarter of its year then needs a correction note, which the question says; the title then reads «подана
  05.12.2026», and the overview's panel leaves the declaration's deadline out (as the app's alerts do for a submitted,
  accepted or corrected one). The account is one taxes are paid from (Налаштування → Податки й сповіщення → Сплата
  податків): the primary one, which the web form starts with; else the only one listed; else none; where several are
  listed and none is primary, a Prompts select asks. One in a foreign currency is refused with "record it in the web
  app" (the amount that left it is typed there): the terminal never guesses an amount. Opening balances are not netted
  in the lines (as on Податки), while the quarter's «до сплати» is the declaration's, net of them. **A submitted
  declaration can't be taken back**: the API moves it only to accepted or rejected (`assertTransition`), so `D` isn't
  offered on it and says so, and `prytax:declaration:filed --clear` only takes a «filled in» mark back to none. The
  quarter's own cursor is moved by Tab and Shift+Tab (round from the last to the first); the arrows still scroll the
  receipts, or the whole body. `p` and `u` show only where the cursor's line can take them and the role allows it; `P`
  and `D` only on one quarter (a range says to open one), `P` while it has unpaid lines, `D` once the quarter has
  ended and its declaration can be submitted. `prytax:tax:pay` does `P` (`--tax=` some taxes, by name or as ЄП, ВЗ,
  ЄСВ; sent and failed payments left as they are, the sent ones said; after it, what is still to pay; `--json` one
  object: `recorded`, `left_out.sent` (count, sums per tax), `to_pay` (total, per tax, read after the write),
  `refused`; nothing unpaid succeeds writing nothing), `prytax:declaration:filed` does `D` (on a terminal its question's
  default is «no», the summary saying the mark can't be taken back).
- **The data** (plain arrays): `OverviewData` (years from the first with data to the current one, newest first, each
  with its income, cap, taxes, amounts received per currency and its quarters: income, the reconciler's owed, paid,
  balance, deadline and state of each tax, the status and deadlines) and `QuarterData` (the declaration's readings since
  1 January, previously declared and this quarter, ЄСВ, the cap, what is left to pay, deadlines, the receipts). Every
  figure is the services' (`AccountingBooks`, `TaxReconciler`, `DeadlineScheduler`, `DeclarationFigures`,
  `TaxLiabilityCalculator`, `AccountingView`, `TaxLedger`); `QuarterStatus` turns the reconciler's states into in progress, overdue,
  due, paid or none; `ReceivedAmounts` sums receipts less refunds per currency. The overview takes 50–90 ms on the
  demo data, a quarter about 170 ms: the app loads the overview at start and each quarter when it is opened, and keeps
  what it loaded until `r`.
- **The screens** (`TerminalApp`, drawing through `Frame` and a class per screen): a header (`PryTax`, the ФОП's short
  name, «ФОП 3 група»; on the right when the data was loaded, or «Завантаження…», left out where it doesn't fit beside
  the title rather than cut the title), a rule, the body, a footer of keys,
  which drops the least needed where they don't fit. **Overview** (`OverviewScreen`): a row per year (its totals, its
  use of the cap) and its quarters, newest first: period, income, ЄП, ВЗ, ЄСВ, a coloured dot and the status in words
  (shortened in a narrow column: «до 19.11.2026», «борг з 20.04.2026»); where even the short status doesn't fit beside
  every column, ЄСВ is left out, then ВЗ (the amounts stay two spaces apart, as their groups are one), so the period,
  the income, ЄП and the dot with its word remain; a dash for a tax not tracked; the table scrolls to keep the cursor in
  view. From 100 columns, when the table leaves 32, the selection's panel (`SelectionPanel`): a
  column chart of income by quarter or by year (`Chart`, eighths of a cell, the selected bars in the accent), the
  selection's income and taxes, its change against the same span a year earlier («до того ж періоду торік», «vs a year
  earlier») and the span just before («до попереднього періоду», «vs previous period»), the percent and the amount, or
  the percent alone where both don't fit beside the label (only where the overview has every quarter of it and the
  selection has none in progress), the cursor's year's cap (a bar, the
  percent, what is left), the amounts received per currency, the deadlines ahead and overdue (at most four, then «і ще
  2», "and 2 more"). Where the panel is taller than the window, it fits on purpose: the chart gets lower first (from 7
  or 5 rows down to 2), then what was received is left out, then the cap, the chart and the comparisons, and at last
  the deadlines are cut, with the line saying how many more there are (never part of a list without it). **Quarter**
  (`QuarterScreen`; a range lists every quarter's receipts, the declaration is the last one's): the period, the
  status, what is left to pay, its dates; the declaration as the form has it (the last column in bold), ЄСВ, the cap,
  what is left of each tax, the deadlines; the receipts (date, amount, currency, NBU rate, UAH, from whom), scrolled,
  saying which are in view («Надходження 1–5 / 10», counting receipts, not a range's quarter headings); between them,
  where the quarter has tax lines, those lines in a window of their own (at least three rows, more where the receipts
  leave room), which keeps the cursor in view and says which lines it shows («Податки 3–6 / 11»), the cursor's row
  marked by `›` (`>` in ASCII) and the selection's background (reverse video without colour); narrow, a tax line gives
  up its deadline first, then its client's room shrinks, then the client is left out; the amount, the status and the
  dates stay; a quarter without tax lines draws as round 1 did. It fits from
  60 columns without cutting a number, a date or a heading: the declaration takes short headings («З поч. року»,
  «Попередньо», «Since 1 Jan», «Previously»; `terminal.declaration.columns_short`) where the full ones don't fit, and
  puts them on two lines where even those don't; the running text (the heading line, a range's note, ЄСВ, the cap,
  left to pay, the deadlines) wraps at words (`Style::flow`: never before a number or after a dash, nor inside a
  quarter's name or a span of dates; first at a ` · `, which is left out there), the following lines indented; the
  receipts give up the NBU rate, then the currency's column (put beside the amount), where «from whom» wouldn't get 12
  columns, and only the name is cut with `…`, in a column at least as wide as its heading or left out. Where fewer
  than five receipts (or three tax lines) would show under the declaration (a short window), the whole body scrolls as
  one (header and footer fixed), the tax lines in it; Tab scrolls it to the cursor, and scrolling away takes the cursor
  to the nearest tax line in view; without the blank lines between its blocks, its last line saying which receipts are in view and
  whether it goes on below the window («Надходження 1–8 / 10 · далі нижче», «Далі нижче · надходжень: 10», «Далі
  нижче»; "More below"), and empty once its end is in view without receipts («Надходжень немає.» is said once).
  The panel's deadlines wrap under their label the same way, and the help wraps a description under its own column. **ФОП picker** (`PickerScreen`): the active first, the closed marked. **Help**
  (`HelpScreen`): every key below, by screen (the picker's when there are several ФОП), scrolled with ↑/↓, k/j,
  PgUp/PgDn, Space, Home/End or g/G where it is taller than the window. **Too small** (under 60×15): a centred message asking for a larger window;
  meanwhile only quitting (and a resize) does anything, every other key is ignored.
- **The keys:** overview: ↑/↓ or k/j (Ctrl+P/N), PgUp/PgDn, Home/End (g/G); J/K or Shift+↑/↓ extend the selection to a
  range, Esc drops it; Enter, → or l open; `c` the chart by quarter or year (shown while the panel is); `f` the picker
  (several ФОП); `+` a receipt. Quarter: ↑/↓ or k/j (Ctrl+P/N), PgUp/PgDn or Space, Home/End (g/G) scroll the
  receipts; Tab/Shift+Tab the tax line; `p`, `P`, `u`, `D`, `+`; Esc, ←, h or Backspace back. Invoices: the same moves,
  `tab` the filter, Enter, `n`, `+`, `f`. An invoice: scroll, `z`, `Z`, `s`, `p`, `x`, Backspace/Delete, `d`; Esc, ← or
  h back. The footer's question: Enter or `y`, Esc or `n`. Picker: ↑/↓ or k/j, Home/End; Enter, → or l open; Esc, ← or h back once a ФОП is open. Overview
  and quarter: `r` reload. On a ФОП's screens `1` and `2` the tabs. Everywhere: `?` help (Esc, `?`, Enter, ← or h close it), `q`, Ctrl+C or Ctrl+D quit.
- **Drawing** (`Cells`, `Glyphs`, `Theme`, `Style`): each frame is exactly the terminal's rows of at most its columns,
  built by pure functions, written from the top with each line placed and cleared to its end (not after a full-width
  line), inside synchronized output, with the line wrap off; the alternate screen and a hidden cursor while it runs.
  Width is `mb_strwidth` without escape codes (U+202F, the money format's group separator, is one cell); cells are
  padded and cut by width with `…`. **Colour depth:** none with `NO_COLOR`, output not decorated or `TERM=dumb`; 24-bit
  with `COLORTERM=truecolor|24bit`; 256 when `TERM` has `256color`; else the 16 (the nearest hue, bright on dark).
  **Theme:** text keeps the terminal's own foreground, secondary text is dim, colour is for the accent, the selection
  (the accent's soft shade as a background) and the statuses, from the app's tokens (`app.css`, `theme-dark.css`).
  Light or dark: `--theme`, else `PRYTAX_TERMINAL_THEME`, else the terminal's background asked by OSC 11 followed by a
  device-attributes request (every terminal answers it, so a silent one costs at most 0.3 s, and late answers are
  dropped as keys), else `COLORFGBG`, else dark. Without colour the selection is reverse video and the cursor's `›`, a
  range's rows `│`, the chart's selected bars marked under them, statuses readable by their words. **`--ascii`** (or
  `PRYTAX_TERMINAL_ASCII=1`): `#` bars, `>` cursor, `*` dots, `...`, `-` and `|` lines, and every frame in ASCII and
  Cyrillic letters alone: the rest (the texts' `—`, `–`, `·`, `×`, quotes and `…`, the money's U+202F) by one-cell
  stand-ins as the frame is finished (`Glyphs::asciiOf`), so no layout changes.
- **Resize and restoring** (`AppTerminal`, on Laravel Prompts' `Terminal`): the size by `stty size` each time (Symfony
  keeps the `COLUMNS`/`LINES` the console put at start); with `pcntl`, `SIGWINCH` re-measures and redraws, and a read
  waits a second; without it, a read waits 0.25 s and the size is re-measured on every key and idle moment. Keys read
  together are split (`Keys`). The terminal is always restored (colours, line wrap, cursor, the screen before, the
  tty's mode, the signals' handlers): on `q`/Ctrl+C (exit 0), `SIGTERM` (143), `SIGHUP` (129), `SIGINT` (130; during a form too), an
  exception (rethrown) and a fatal error (a shutdown function), as far as the terminal is still there. The tty's mode
  is `-icanon -isig -echo -ixon` (Ctrl+S doesn't stop the output). **The terminal gone:** the app ends by itself (129)
  when its input ends or fails, and, when the terminal answered the device attributes (`ESC [ c`) at start, when it
  stops answering them: after 10 s without any input it is asked (`AppTerminal::PROBE_AFTER`; an idle app asks about
  every 10 s), and asked again every 10 s while nothing comes, so one lost answer is made up for by the next; the ask
  made after 30 s of silence (`GIVE_UP_AFTER`) is the last, and 5 s more without an answer (`ANSWER_WITHIN`) end it,
  about 35 s after the terminal was last heard. A slow link or a busy machine is never taken for a terminal gone (it
  was 1 s and 2 s, and answers 2–2.5 s late ended the app; then one ask and 30 s, and one lost answer ended a live
  app). Any answer, also one later than the 0.3 s start-up wait, marks the terminal as one that answers. It is the last resort, for a run
  left without its window outside `./start terminal`, which stops its own run at once on a signal. That is what notices
  a `docker exec` whose client was killed or whose window was closed (the README's one-line command, or `./start`
  itself killed): Docker keeps the container's pseudo-terminal open, so neither an end of input nor a hangup comes,
  and `docker exec` passes no signal on. A terminal that never answered (some test harnesses) is never asked again
  nor given up on. The same watch runs during a form (fix plan 2; it was paused there, so a form left behind stayed in
  the container for good): the form is cancelled, nothing written, and the app ends with 129, about 30–45 s after the
  terminal was last heard; and a plain command's form on a terminal (`prytax:invoice:new` asking its questions, which
  a killed `docker exec` would otherwise leave waiting for ever) reads through an `AppTerminal` that asks the device
  attributes once before it (`AppTerminal::watching()`), and is cancelled the same way (exit 1, «нічого не записано»).
  The answers arrive on the same input as the typing, so `AppTerminal::read()` takes them out: also one glued to a
  typed key, or split across two reads (its start held back until its rest comes), and an Esc read while an answer is
  awaited (within `probeAfter` of an ask) is given 0.5 s (`REST_WITHIN`) for the answer's rest, so it is never taken
  for the Esc that cancels a form; between a form's prompts the tty's echo stays off, so an answer arriving there is
  never shown.
- **`./start terminal [options]`** and the other words (bash; R7): `invoices`, `invoice new`, `invoice pdf`,
  `receipt add`, `tax pay`, `declaration` and `declaration filed` run the matching artisan command with the rest of the
  line as its options, through the same guarded run, valid for bash 3.2 (macOS). After each run it moves what the run's
  outbox holds (R5); it hands over only for `terminal` on a tty, `invoice pdf`, and `invoice new` with `--pdf`. For
  `terminal`: when the local app runs, `docker compose --env-file .env.docker.local exec`
  with `-e TERM -e COLORTERM -e NO_COLOR -e PRYTAX_TERMINAL_THEME -e PRYTAX_TERMINAL_ASCII`, `-T` when stdin or stdout
  isn't a terminal, `app php artisan prytax:terminal "$@"`; when it doesn't run, it says to run `./start` first. Not
  `exec`'d: the client runs in the background with the terminal's input, in the same process group (keys, Ctrl+C and
  resizes reach it as before), and the run is marked in its environment (`PRYTAX_TERMINAL_RUN`, a fresh id). On
  `SIGTERM`, `SIGHUP` or `SIGINT` `./start` sends the same signal to the processes in the container with its mark
  (found through `/proc/*/environ`; the image has no `ps`; another terminal's run in the same container is never
  touched), `SIGKILL` to any still there 2 s later, removes the run's outbox and resume state in the container (a
  hand-over cut short would leave them until the one-day sweep), waits a second for the client, then restores the
  terminal itself
  (the screen, the cursor, `stty` as it was) and exits 143, 129 or 130; when the client ends by a signal (it was
  killed: 137), the same with `SIGTERM`. Seen: each takes about 0.2 s, and nothing is left in the container.
- **Not covered:** editing an invoice's items, invoice settings, clients, contracts, accounts, transfers, refunds,
  uploads, statement import and backups (the web app's); a new invoice's lines beyond repeating the last invoice's
  (adding or reordering lines, other projects or work types, an adjustment, items in pieces); a receipt
  landing on an account of another currency, a correction note for a declared quarter, a tax payment from a
  foreign-currency account (the amount that left it), opening balances, a tax payment allocated to a whole quarter, and
  taking a submitted declaration back (which the API doesn't allow at all): each is refused or shown read-only, saying
  so; the desktop app; a hosted server; a native Windows launcher (the README gives the one-line `docker compose …
  exec` command instead).
- **Checked** in a pseudo-terminal (a harness on `pyte`) on the scratch demo data at 120×40, 80×24, 200×50 and 50×12,
  in uk and en, 24-bit, 256, `NO_COLOR` and `--ascii`, a light and a dark answer and none, after resizes, and quitting by
  `q`, Ctrl+C, `SIGTERM` and `SIGHUP` (the screen, cursor and tty mode restored each time). After the test run, the
  overview at 60×15, 66×20, 72×20 and 80×24 in both languages, and `./start terminal` against a scratch Docker app (not
  the owner's): `q`, Ctrl+C, a resize, piped, `SIGTERM`/`SIGHUP`/`SIGINT` to `./start`, its client killed, its window
  closed, another run in the same container left alone; the README's command with its client killed or hung up (the
  app gone about 2.7 s later, with the first constants). After the second test run, the quarter (one, a range of two
  and of three) and the help at 60×15, 60×20, 66×20, 72×20, 80×24, 100×30 and 120×40 in both languages and in ASCII,
  no text cut but a name; with the patient constants an idle app asked the device attributes every ~10 s, and ended
  32 s after its terminal stopped answering. After the third test run, the panel at 100×20, 110×24, 110×30, 120×30
  and 120×40 in both languages, one quarter and a range of three, ФОП 1 and 4 (every deadline listed, or the line
  saying how many more); the short quarter at 60×15 and 60×20 (ASCII too); and the terminal gone: a terminal silent
  for 20 s and answering again stays (asked 5, answered 3), one silent for good ends with 129 about 35 s after it was
  last heard (asked 4), one answering 1.5 s late is asked every ~11 s and stays, one that never answers is asked once
  and stays. `./start` itself killed by `SIGKILL` can't restore the terminal; its run ends by the
  silence as above where the terminal answers the device attributes. Round 2 (invoices, forms, the PDF's hand-over,
  receipts, taxes and the declaration) is checked by its tests and by hand only through the plain commands on a copy
  of the scratch demo database; not yet in a pseudo-terminal, a real terminal emulator, on macOS or Windows, or with
  the launcher's hand-over through real Docker. Round 2's first fixes (2026-12-05, after three testers' run) were
  checked in a pseudo-terminal on a copy of the demo database: SIGINT, SIGTERM and SIGHUP during a new invoice's form
  end the app within 0.1 s (130, 143, 129; nothing written, the tty restored), the Ctrl+C key there cancels the form
  only; the form with 24-bit colour is cell for cell and attribute for attribute as before, without colour under
  `NO_COLOR` and in ASCII with `--ascii`; keys do nothing at 50×12; an invoice at 120×40 in one column; and the
  launcher's clean-up on a signal during a hand-over against a stub `docker`.
- **Tests:** `TerminalSessionTest` (round 2: off, the actor, another user named, an actor who can't sign in, several
  organizations, the ФОП allowed, the use recorded, read afresh), `TerminalApiTest` (a write through the API with the
  terminal's user agent in its audit entry, a viewer refused by the API, a locked quarter's message in both languages,
  a file's bytes, the process as it was, nothing sent without changes allowed or once off), `TerminalIntegrationTest`
  (the endpoints), `OverviewDataTest`, `QuarterDataTest`, `TerminalTest`, `DeclarationTest` (session 1; the integration
  turned on through `TerminalFixtures::turnTerminalOn()`, off refused, the run recorded); `CellsTest`, `ThemeTest` (unit), `ScreensTest` (every screen at 120×40, 80×24, 200×50 and 60×15, Unicode and
  ASCII: exactly the rows, no line wider; only ASCII and Cyrillic in ASCII on every screen in both languages; the
  panel, the comparisons and their narrowest fit, the panel at every height from 15 to 40 rows, the columns given up at 60×15, the help's keys and scroll and its
  wrapping, the quarter at 60 columns and scrolled whole in a short window (saying it goes on below, without blank
  lines, «no receipts» once), the scroll, too small, without colour),
  `NothingCutTest` (every screen, at each cursor and scroll, at 60×15, 66×20, 72×20, 80×24, 100×30, 120×40, 160×15
  and 160×40, uk and en, Unicode and ASCII: no `…`/`...` but at the end of a name; every write key, question, refusal
  and what a write did; a quarter's tax lines of every kind with the cursor on each, its question, and `P`'s and
  `D`'s), round 2's `FooterQuestionTest`, `InvoicesDataTest`, `InvoiceScreensTest`, `TerminalWritesTest` (the
  invoice's writes as the web app's; the lines of the last invoice re-rated for the new period, the rows equal to the
  API's for the web form's body, a line left out, a line's 422 under it, fixed lines and descriptions changed, nothing
  written when left at any step), `TerminalFilesTest`, `TerminalPdfTest` (the outbox, the hand-over, `--resume`),
  `TerminalReceiptsTest`, `TerminalTaxesTest` (a line paid, an ЄСВ month, a sent payment confirmed, a payment undone,
  each the row the web app's request leaves and audited as the terminal's; `P` with the quarter's and the overview's
  figures then the API's and `prytax:declaration --json`'s; `P` stopped at a refusal; `D` and the lock; the account
  chosen; a foreign-currency account, a range and changes not allowed refused), `QuarterDataTest` (the tax lines are the
  API ledger's items of the quarter and add up to its summary), and the commands' `InvoicesTest`, `InvoiceNewTest` (also the template chosen, the repeated options, each
  refusal of what can't be repeated), `NothingCutTest`'s lines form at 60×15 with long descriptions,
  `InvoicePdfTest`, `ReceiptAddTest`, `TaxPayTest`, `DeclarationFiledTest`, `WriteRefusalsTest` (a role refused
  first, naming it; an early refusal in the acting user's language), `FormOutputTest` (the forms without colour and in
  ASCII), `TerminalSignalsTest` (a signal during a form ends the app, the Ctrl+C key cancels the form only, the tty's
  signal keys off between prompts; keys ignored while too small), `StyleTest` (unit: wrapping running text, a path
  broken at its `/`),
  `AppTerminalTest` (unit: the input ended, a lost answer made up for by the next ask, a terminal that stops
  answering asked three times before it is gone, a first answer later than the start-up wait, one that never
  answered, the patient defaults), `TerminalAppTest` (`Prompt::fake()`: moving, a range, opening and back, quarters kept until
  `r`, the chart, the picker, the help, quitting, the terminal restored, an exception, leaving once turned off); SPA
  `integrations.test.ts` (the terminal's card).
