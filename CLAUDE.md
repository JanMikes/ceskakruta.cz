# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

CeskaKruta.cz is a Symfony 8.2 e-commerce application for selling turkey meat products. It uses:
- **Backend**: PHP 8.5 on FrankenPHP, Symfony 8.2, PostgreSQL 19 (Doctrine DBAL with plain SQL, ORM only for recurring orders)
- **Frontend**: Symfony UX (Stimulus, Turbo), Bootstrap 5, Webpack Encore
- **Architecture**: Domain-driven design with CQRS pattern (Commands/Queries, Message handlers)

## Development Commands

**All PHP commands must be run inside the Docker container using `docker compose exec web`.**

### PHP/Symfony Commands
```bash
# Install dependencies
docker compose exec web composer install

# Run PHPStan static analysis (max level)
docker compose exec web composer run-script phpstan
# or directly:
docker compose exec web vendor/bin/phpstan --memory-limit=-1 analyse

# Symfony console commands
docker compose exec web bin/console cache:clear
docker compose exec web bin/console cache:warmup --env=dev

# Database migrations (run also at every container start)
docker compose exec web bin/console doctrine:migrations:generate
docker compose exec web bin/console doctrine:migrations:migrate
```

### Database Schema Changes
Every schema change is a Doctrine migration in `migrations/`. The web container runs new migrations at start
(`.docker/on-startup.sh`), locally and in production; a failed migration means that the container does not start.
- Most tables have no entity: write the SQL by hand (`doctrine:migrations:generate`). `doctrine:migrations:diff` sees only the
  tables of the ORM entities (`schema_filter` in `config/packages/doctrine.php`).
- One statement per `addSql()`, PostgreSQL refuses more of them in a prepared statement.
- The first migration is the schema of the old database. It skips itself (and is recorded) when the table `order` exists,
  because the production data were imported together with the schema.
- During a deploy the old version still runs for a moment: prefer additive changes (new nullable column first, drop later).

### PostgreSQL Gotchas
- `"user"` and `"order"` (table and column) must be quoted; `FROM user` is valid SQL and returns the database role.
- Position of NULL: say `NULLS FIRST/LAST` in every `ORDER BY` of a nullable column.
- Text is compared exactly. Seven columns have the collation `ci_ai` (ignores case and accents; `=`, `LIKE` and unique indexes,
  but not `ILIKE`), elsewhere write `COLLATE "ci_ai"`. Names sort in the Czech order (database locale `cs-CZ`),
  computed text needs `COLLATE "cs-x-icu"`.
- Flags are `smallint` 0/1 (PHP int), only `is_sliced`/`is_packed` of recurring orders are `boolean`.
  `numeric` and `SUM()` of `bigint` arrive in PHP as strings.
- Too long text and numbers out of range are errors: every form field needs a `Length`/range constraint matching its column.
- Rounding of prices: `Crowns::round()`, not `round()` (PHP 8.4 changed the result for some prices) and not a cast in SQL.

### Frontend Asset Commands
Frontend assets are automatically built by the `js-watch` service in docker-compose.
```bash
# Manual commands (if needed, run inside container)
docker compose exec web npm install
docker compose exec web npm run dev
docker compose exec web npm run build
```
`package.json` has `overrides` of version limits that our packages did not raise yet. After every update of the package try
to remove its override (`npm install` and `npm audit` must then pass without it):
- `@symfony/webpack-encore` → `webpack-cli`: Encore 7.2 allows only 6 and 7. Remove when it allows 8 (symfony/webpack-encore#1588).
- `renderkid` → `css-select`, `htmlparser2`: old versions with security advisories, used only to print build errors
  (`pretty-error` of Encore). Remove when `npm audit` is clean without it.

Bootstrap 5.3 has two independent themes, `assets/styles/_variables.scss` (shop, CSS variables `--cz-*`) and
`assets/styles/admin.scss` (admin, `--bs-*`), both without dark mode. 5.3 takes most colours from CSS variables; the values in
the themes that only repeat what 5.2 calculated (`$body-secondary-*`, `$table-*`, `$card-title-color`, ...) and
`_bootstrap-alert-colors.scss` keep the look from before the upgrade. Variables the theme calculates with (`$input-border-width`,
`$accordion-border-width`) must be numbers, not `var(--…)`.

## Architecture Overview

### Directory Structure
- `src/Controller/` - HTTP controllers handling web requests
- `src/ConsoleCommands/` - Console commands (crons), they only dispatch a message and print its result
- `src/Entity/` - Doctrine entities (RecurringOrder, RecurringOrderItem, etc.)
- `src/Message/` - Command and Query objects (CQRS pattern)
- `src/MessageHandler/` - Handlers for commands and queries
- `src/Repository/` - Doctrine repositories for data access
- `src/Services/` - Business logic services (Cart, Security, Twig extensions)
- `src/FormData/` - Form data transfer objects
- `src/FormType/` - Symfony form types
- `src/Value/` - Value objects and DTOs
- `src/Exceptions/` - Custom exception classes
- `src/Components/` - Symfony UX Live Components

### Key Patterns
- **CQRS**: Commands and queries are separated into distinct message classes with dedicated handlers
- **Message buses**: `command_bus` (default) runs every message in one transaction. `batch_bus` has none, for handlers that
  dispatch many commands. A mail that must not go out when the transaction is rolled back is an `AfterCommitEmail`
- **Orders do not depend on the mail server**: an order is saved first, its two mails follow (`SendOrderEmails`). When they fail, the customer is told that the order
  is valid and Sentry gets an error with its number; the mails are not sent again
- **Domain Services**: Business logic is encapsulated in service classes
- **Value Objects**: Complex data structures are represented as immutable value objects
- **Form Handling**: Dedicated FormData objects for form processing
- **Buttons that change something** are POST forms with `_action_token.html.twig`, the controller asks `SentForm::isValid()` and redirects
  to the page when it is not. CSRF tokens of forms are stateless (origin of the request): never `Referrer-Policy: no-referrer`

### Configuration
- Standard Symfony configuration in `config/` directory
- Environment variables defined in `.env` files
- PHPStan configuration in `phpstan.neon` with max strictness level
- Webpack Encore configuration in `webpack.config.js`

## Testing and Quality

### Tests
```bash
# PHPUnit; tests/bootstrap.php recreates the `ceskakruta_test` database: migrations, then tests/database/fixtures*.sql
docker compose exec web composer run-script test

# Parts in parallel: each needs its own database (name ends with _test). Never two runs of tests/Shop at once, they share a cache
docker compose exec -e DATABASE_URL='postgresql://postgres:postgres@postgres:5432/<name>_test?serverVersion=19&charset=utf8' web bin/phpunit tests/Admin
```
- Extend `tests/Support/IntegrationTestCase` / `tests/Support/WebTestCase`; each test runs in a rolled-back transaction (DAMA)

### Static Analysis
```bash
# Run PHPStan (required before commits)
docker compose exec web composer run-script phpstan
```

### Environment Setup
- Uses Docker for development (see `docker-compose.yml`)
- Host ports are configurable when defaults are taken by another project:
  `WEB_PORT` (8080), `DB_PORT` (5432), `ADMINER_PORT` (8000), `MAILER_SMTP_PORT` (1025), `MAILER_UI_PORT` (8025),
  e.g. `WEB_PORT=8180 ADMINER_PORT=8100 docker compose up -d`. Containers always talk to each other on the internal ports.
- PostgreSQL 19 on port 5432
- Mailer service for development on port 1025

### Production
- Docker image from `Dockerfile` (target `prod`), FrankenPHP on port 80 behind a reverse proxy that terminates HTTPS.
- A page ends after 90 seconds, waiting for a partner or the mail server counts too (`.docker/php.ini`)
- FrankenPHP worker mode stays off: services remember data of a request (`GetProducts`, `CoolBalikDelivery`, …).
- Health check `GET /-/health-check/liveness`: no database, no session.
- Limits of forms are in `config/packages/rate_limiter_*.php`, their state is in the container (a deploy resets it). They count per
  client address, so `TRUSTED_PROXIES` must be right, otherwise all customers share one limit.
- `APP_SECRET` signs the unsubscribe links in newsletters: a change breaks the links that were already sent.
- Sessions are in the table `sessions` (a visitor gets one with the first thing to remember, pages must not need it), uploads in `/app/public/upload` (volume). Nothing else in the container is kept.
- `TRACKING_ENABLED=1` only in production: Google, Facebook and Seznam scripts report to the real ad accounts.
- Links in e-mails start with `DEFAULT_URI`. Settings are described in `.env`; without the Boxxi or Pohoda settings
  nothing is sent there.

### Logs
Everything goes to stderr of the container as JSON lines, from there to Loki (`app="ceskakruta"`, 30 days).
- The application log is written only when a request logs a warning or worse, then with the last 50 records.
- Requests to partners (Boxxi, Pohoda) go through `LoggedApiRequest`: channel `partner_api` has the request and the response
  with a common `request_id`, written at once, never sent to Sentry. Contact data are masked (`PersonalDataMask`), headers with
  the keys are not logged. Channel `http_client` has one line for every outgoing request, also of ARES.
- Pohoda answers HTTP 200 also when it refuses a document, the result is in the XML (`PohodaResponse`). Error 109 = it already
  has the order, that counts as sent.

### Crons
Fired by the crontab of the server (repo lily.srv), there are no public cron URLs. Exit code other than 0 = alert.
Run them with `docker compose exec` in the running web container: `run` starts the entrypoint with the migrations, and its empty
`cache.app` forgets which problems were already reported.
- `app:recurring-orders:process` (every 2 minutes, hours 2-20): creates orders from the recurring ones within 24 hours after
  the ordering deadline, at most 5 per run, each in its own transaction. A second run at the same time does nothing (advisory lock).
  - Broken customer record (deactivated, no place, day without delivery, no address, invalid e-mail) = skipped, exit code 0, warning in Sentry once a week
    (and after a deploy).
  - Unexpected error = exit code 1 in every run until the order succeeds or its 24 hours end, error in Sentry once an hour.
  - Order created but its mail failed = exit code 1 once, the mail is not sent again.
  - Logs only with ids and the class of the exception, its message can contain personal data.
- `app:newsletter:send`: sends 10 mails per run, only with `NEWSLETTER_ENABLED=1` and `NEWSLETTER_ARTICLES_SINCE=YYYY-MM-DD` (the day
  of switching on; older articles and their queue are never sent). Switched off = nothing is queued either, exit code 0.
- There is no session in a console: `CartStorage` and everything that uses it (`GetProducts::all()`) throws there.

### Passwords
- Three formats in `user.password`, described in `PasswordHasher`: bcrypt (all new ones), `bcrypt-md5:` + bcrypt of the old salted MD5,
  bare MD5. MD5 is wrapped at sign-in. `app:passwords:wrap-md5` (by hand, once; `--dry-run` prints counts and duration) wraps
  the rest, it can be interrupted and repeated. `SECURITY_SALT_1/2` are needed as long as wrapped hashes exist.
- Never replace a hash without a change of the password: `User::isEqualTo()` recognises only the wrapped form of an MD5, any other new
  hash signs the user out everywhere. `User` is serialized in the sessions, do not add properties to it.
- The cost is the parameter `password_hash_cost`, 4 in tests.
- The link for a new password only puts the hash of its token into the session, the form has an address without it.
- Pages with passwords and personal data (`PrivatePages::PATTERN`) are without tracking scripts. Coming from a page that has
  them, the browser opens a private page without Turbo (`cookie_panel_controller.js`).
- Limits of sign-in and of mails with a link for a new password: `config/packages/rate_limiter_auth.php`. Their state is in files of the container, a deploy resets it.

## Important Notes
- PHPStan runs at maximum level with Symfony and Doctrine extensions
- The application uses Symfony Messenger for command/query handling
- Frontend uses Symfony UX components with Bootstrap 5 styling
- Sentry integration available for error tracking
- The domain appears to be focused on turkey meat sales and recurring orders