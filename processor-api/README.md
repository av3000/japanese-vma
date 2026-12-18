# Japanese VMA Processor API

`processor-api/` contains the Laravel backend for Japanese VMA. It serves HTTP APIs, background job processing, realtime services, and the persistence layer used by the frontend and supporting workflows.

## Stack

-   PHP 8.3
-   Laravel 12
-   Laravel Passport
-   Laravel Horizon
-   Laravel Reverb
-   Laravel Telescope
-   Laravel Boost
-   Laravel PHPStan(https://larastan.org/)
-   Laravel Pint
-   Dedoc Scramble
-   Sentry Laravel
-   Spatie Laravel Permission
-   Barryvdh Laravel Dompdf
-   PostgreSQL for local development
-   Redis for queue and cache coordination

## Backend Architecture

The backend is a modular monolith with a layered direction, not a fully completed clean-architecture rewrite.

### Main layers

-   `app/Http/` and `app/Http/v1/`
    -   controllers, form requests, middleware, and API resources
-   `app/Domain/`
    -   domain models, DTOs, value objects, enums, factories, errors, and query criteria
-   `app/Application/`
    -   services, actions, policies, jobs, and repository interfaces
-   `app/Infrastructure/Persistence/`
    -   Eloquent-backed repositories, mappers, and persistence models
-   `app/Providers/`
    -   service and repository bindings for the application container

### Typical request flow

For newer `v1` endpoints, the current request flow is generally:

1. Route entry in `routes/api_v1.php`
2. Controller in `app/Http/v1/.../Controllers`
3. Form request validation
4. DTO or value-object construction
5. Application service and composed actions
6. Repository interface call into persistence implementation
7. Resource or typed result returned as the HTTP response

This is the only request flow. The legacy controllers under `app/Http/Controllers` were removed with their routes in the RET-* retirement slices (#147 to #152); the ledger comments in `routes/api.php` record each route's v1 replacement. The Eloquent models under `app/Http/Models` remain because Article actions and helpers still use them, which is persistence debt rather than a second HTTP surface.

### Current patterns in use

-   DTOs and value objects are used heavily in newer modules.
-   Repository interfaces are bound in providers and implemented in `Infrastructure/Persistence/Repositories`.
-   Services coordinate business workflows and authorization checks.
-   Eloquent is still the underlying persistence mechanism.
-   Queue-backed jobs are used for longer-running processing, including article kanji processing.

## Routing And API Surface

-   `routes/api_v1.php` contains the newer versioned API surface under `/api/v1`.
-   `routes/api.php` contains the `/api/health` endpoint and the retirement ledger comments; no legacy endpoints remain.
-   Scramble generates API docs for the `api/v1` path at `http://localhost:8080/docs/api`.

## Local Setup

Run the backend through Docker. Three steps from a fresh clone.

```bash
cd processor-api
cp .env.example .env
docker compose up -d --build
docker compose exec laravel-app composer setup:dev
```

That is the whole setup. `composer setup:dev` runs `php artisan app:setup --with-dev-users`, which does, in order:

| Step | What happens | Skipped when |
|---|---|---|
| Application key | `key:generate` writes `APP_KEY` into `.env` | key already set |
| Migrations | `migrate --force` creates every table, including the Japanese dictionary tables | nothing pending |
| Reference data | seeds permissions, roles, and `objecttemplates` | rows already exist |
| Passport keys | `passport:keys` writes `storage/oauth-*.key` | files exist, or keys come from `PASSPORT_*_KEY` env |
| Personal access client | creates the OAuth client that login tokens use | a client that can issue personal access tokens already exists |
| Dev users | `admin@me.com` and `johndoe@me.com`, password `secret123` | only with `--with-dev-users` |
| Japanese data | imports kanji, words, radicals and sentences from `database/japanese-data/*.sql` (about 130 MB, several minutes) | sentinel row in `environment_bootstrap_runs` says it already ran |

Every step is idempotent. If a step fails, fix the cause and run the same command again; finished steps are skipped.

Use `composer setup` instead of `setup:dev` when you do not want the sample users. The same command runs in deployment pipelines, where `.env` values come from the platform instead of the file.

Useful flags on `php artisan app:setup`:

- `--skip-import` leaves the Japanese tables empty. Handy for a quick schema-only database.
- `--environment=name` overrides the sentinel name for the import. Defaults to `APP_ENV`.
- Re-importing on purpose: `php artisan app:import-japanese-data --environment=local --allow-rerun`. This truncates the dictionary tables first.

Do not run `migrate:fresh` against `laravel-app`. It drops the imported dictionary. The test lane uses its own `db-test` database, so `composer test:prepare` inside `test-runner` is safe.

Coming from the old MySQL setup: update the `DB_*` block in your existing `.env` to match `.env.example`, remove `DB_COLLATION`, then run `docker compose up -d --build` and `composer setup:dev` as above. Your MySQL data stays in the old `processor-api_dbdata` volume; nothing is migrated automatically.

If configuration or autoload state gets stale during local work:

```bash
docker compose exec laravel-app composer dump-autoload
docker compose exec laravel-app php artisan config:clear
docker compose exec laravel-app php artisan cache:clear
```

`processor-api/.env.testing` is committed for the dedicated Docker test lane. The `test-runner` service always boots Laravel in `APP_ENV=testing` against the isolated `db-test` PostgreSQL service, so backend verification no longer depends on SQLite fallbacks or the main dev database.

PDF generation uses Laravel Dompdf through the project PDF renderer. If PDF features fail locally, verify Dompdf config and installed Japanese fonts in the backend container.

Useful local URLs:

-   App/API: `http://localhost:8080`
-   Health check: `http://localhost:8080/api/health`
-   Scramble docs: `http://localhost:8080/docs/api`
-   Telescope: `http://localhost:8080/telescope`

## Local Runtime Services

The local Docker Compose setup includes:

-   `laravel-app` for runtime PHP and Artisan/Composer commands against the dev database
-   `webserver` for the HTTP entrypoint on port `8080`
-   `db` for the main local PostgreSQL development database
-   `db-test` for the isolated PostgreSQL test database
-   `redis` for local Redis-backed behavior
-   `reverb` for websocket/realtime support
-   `queue` for local queue worker execution
-   `test-runner` for backend Composer/PHPUnit verification commands in `APP_ENV=testing`
-   `redisinsight` for Redis inspection

## Recommended Commands

### Runtime and maintenance

```bash
cd processor-api
docker compose up -d --build
./format-changed.ps1                       # Pint on changed files (see Pint section)
docker compose exec laravel-app composer stan
docker compose exec laravel-app php artisan route:list
docker compose exec laravel-app php artisan horizon
docker compose logs -f queue
docker compose logs -f webserver
```

`composer format` and `composer format:check` rely on Pint's `--dirty` flag and silently match nothing inside the containers. Use the `format-changed` helper instead; see [Pint - code style fixer](#pint---code-style-fixer).

### Backend test lane

Bring up the dedicated PostgreSQL test lane once per session:

```bash
cd processor-api
docker compose up -d --build db-test test-runner
```

Optional reset when you want to recreate the test schema explicitly before a run:

```bash
docker compose exec test-runner composer test:prepare
```

Canonical backend verification commands:

```bash
docker compose exec test-runner composer test -- tests/Feature/OperationalRoutesTest.php
docker compose exec test-runner composer test -- tests/Feature/Comments/GetListCommentsTest.php
docker compose exec test-runner composer test -- --filter=test_guest_can_fetch_list_comments_by_catalogue_uuid
docker compose exec test-runner composer test
```

Use `docker compose exec test-runner composer test -- ...` as the default backend verification interface. Do not run DB-backed backend tests through host PHP, `laravel-app`, or SQLite fallbacks.

Use `docker compose exec test-runner composer test` for the PHPUnit suite, then run the Pint and Larastan checks below through `laravel-app` before handing off a backend change.

### Larastan - static analysis

Use `composer stan` for Larastan(Laravel phpstan static ),
looks for type errors, missing classes, bad method calls, impossible conditions, wrong array shapes, nullable mistakes, and similar problems.

`phpstan.neon` has levels of strictness and other configurations.
`phpstan-baseline.neon` is the current debt list, and is included in phpstan to avoid reruning known files issues. After making fixes from debt list, do not manually edit it, use `composer stan --generate-baseline`.

```bash
composer stan -- app/Application/Articles/Services/ArticleKanjiProcessingService.php
composer stan -- app/Application/Articles
composer stan -- app/Foo.php app/Bar.php
```

### Pint - code style fixer

**Run this before you push.** CI fails the build on any style drift in the PHP files your branch touched, so this is the single most common avoidable red build.

From `processor-api/` on the host:

```bash
./format-changed.ps1          # Windows: fix changed files
./format-changed.ps1 -Test    # Windows: check only, non-zero exit on drift
./format-changed.sh           # macOS/Linux: fix changed files
./format-changed.sh --test    # macOS/Linux: check only
```

These helpers run exactly the check CI runs: every added, changed or untracked `.php` file under `processor-api/` between the merge-base with `origin/develop` and your working tree. Override the comparison point with `-Base origin/master` or `BASE_REF=origin/master`.

Why a helper instead of `composer format`: that script uses Pint's `--dirty` flag, which needs Git metadata. Compose mounts only `processor-api/` into the containers while `.git` lives at the repository root, so inside a container `--dirty` matches nothing and reports `PASS 0 files`. That silent pass is why style drift reaches CI. The helpers run Git on the host and pass the resulting file list into the container, so nothing is skipped.

For one-off work you can still target paths explicitly:

```bash
docker compose exec laravel-app vendor/bin/pint app/Path/To/File.php
docker compose exec laravel-app vendor/bin/pint --test app/Path/To/File.php
```

Avoid `composer format:all` and `composer quality:ci` on a feature branch. The repository still carries legacy style drift, so a whole-repository pass produces a large unrelated diff. Reserve those for dedicated cleanup branches.

Larastan uses `phpstan-baseline.neon` to ignore the current backlog of existing findings. When fixing static-analysis issues, regenerate the baseline only after confirming the reduction is intentional.

research what do you know about @property-read

## Study MCP server

The backend runs two [MCP](https://modelcontextprotocol.io) servers for AI assistants. `/mcp/study` needs no login; `/mcp/my-study` needs the learner to sign in (see "Signed-in server" below). The public server is read-only and has six tools: `lookup_word`, `lookup_kanji`, `find_articles`, `read_article`, `find_decks` and `get_flashcards`. Design and rules: [ADR 0003](../docs/adr/0003-mcp-as-a-second-delivery-adapter.md).

| | Address |
|---|---|
| Local (Docker Compose, port 8080) | `http://localhost:8080/mcp/study` |
| Hosted | `https://<your-backend-host>/mcp/study`, once a maintainer has switched it on |

| Variable | Default | Effect |
|---|---|---|
| `STUDY_MCP_ENABLED` | on unless `APP_ENV=production` | Registers the route. Unset in production, `/mcp/study` answers 404. |
| `STUDY_MCP_RATE_PER_MINUTE` | `30` | Requests per minute from one IP address. Over the limit the server answers 429 with a `Retry-After` header. A value that is not a whole number of at least 1 falls back to 30. |

The limit is per IP address, not per session or per user. Clients on one address share one bucket, and hosted assistants such as claude.ai or ChatGPT call from their vendor's servers, so every user of such a connector shares a single bucket. Locally run clients each have their own.

Connect a client:

```bash
# Claude Code
claude mcp add --transport http jvma-study http://localhost:8080/mcp/study
```

```json
{
  "mcpServers": {
    "jvma-study": { "type": "http", "url": "http://localhost:8080/mcp/study" }
  }
}
```

The JSON above is for clients that read an `mcpServers` file and speak HTTP (Claude Code's `.mcp.json`, Cursor). Claude Desktop only starts local commands, so bridge it with `mcp-remote`:

```json
{
  "mcpServers": {
    "jvma-study": { "command": "npx", "args": ["mcp-remote", "http://localhost:8080/mcp/study"] }
  }
}
```

To try the tools without an assistant, run the MCP Inspector in the Laravel container: `php artisan mcp:inspector mcp/study`. The articles, kanji and word lists the tools return come from the database; `DatabaseSeeder` seeds only the dictionary, so load a few public articles and lists first.

### Signed-in server

`/mcp/my-study` is a second server for a learner who signs in. It has the six public tools, so one connection is enough, and `my_lists`, which returns the learner's own kanji, word and radical lists, private ones included. `add_to_list` and `remove_from_list` put a kanji, word or radical on one of those lists or take it off; they change data, so a client may ask the learner first. `record_study_session` saves a finished quiz as one completed study session with one attempt per answer; the assistant sends a key it makes up, so repeating the call saves the quiz once. `get_flashcards` on it also takes the learner's own private lists, and each card carries its item's uuid so an answer can name it. A learner connects an assistant once: it opens the browser, the learner signs in on the website and clicks "Allow".

| | Address |
|---|---|
| Local (backend on 8080, website on 3000) | `http://localhost:8080/mcp/my-study` |
| Hosted | `https://<your-backend-host>/mcp/my-study`, once a maintainer has switched it on (same `STUDY_MCP_ENABLED` as the public server) |

How it differs from the public server:

- **Two kinds of token.** The token an assistant is given carries the scope `mcp:use`. The `mcp` guard accepts only such tokens and the `api` guard (every v1 route and broadcast authorisation) refuses them, so a token given to an assistant does not open the rest of the API and a personal access token does not open this server.
- **Staff are ordinary learners here.** The admin flag is always off for an assistant.
- **The sign-in is served by the website.** The session cookie belongs to the website's host (ADR 0004), so the website's nginx (and Vite locally) forwards `/oauth/` and `/.well-known/oauth-` to the backend, and every address in the discovery documents is built from `FRONTEND_URL`. `FRONTEND_URL` must be the website's real address.
- **Registration is limited** to redirect addresses on `https://claude.ai` and on the learner's own computer (`localhost`, `127.0.0.1`, `[::1]`), set in `config/mcp.php`, and to `STUDY_MCP_REGISTER_PER_HOUR` per IP address (default 20). Adding another hosted assistant later is one more entry in `redirect_domains`.
- **Lifetimes.** Access tokens last 1 hour. Refresh tokens last 30 days and are replaced each time they are used.
- **Limits.** `STUDY_MCP_USER_RATE_PER_MINUTE` calls per learner (default 60), through the `mcp-user` limiter.

Connect Claude Code on the local stack (backend through Docker Compose from `processor-api/`, website with `npm run dev` from `client/`; `.env` as in `.env.example`, which already has `FRONTEND_URL=http://localhost:3000`):

```bash
claude mcp add --transport http jvma-my-study http://localhost:8080/mcp/my-study
```

Then run `/mcp` in Claude Code, pick `jvma-my-study` and choose to authenticate. The browser opens the website's login page (`http://localhost:3000/login`); sign in, click "Allow", and ask Claude Code for your lists. The first time on a database without keys, run `php artisan passport:keys` in the Laravel container.

The "Allow" page is skipped when the same learner has already allowed the same assistant (Passport remembers the grant), so to see it again, remove the server with `claude mcp remove jvma-my-study` and add it again, which makes Claude Code register afresh.

## Laravel Boost

Laravel Boost is installed for AI-assisted Laravel development. Run Boost commands inside the Laravel container:

```bash
php artisan list boost
php artisan boost:install
php artisan boost:mcp
php artisan boost:update
```

-   `boost:install` installs Boost support files. Use `--ignore-guidelines` or `--ignore-mcp` when only one part should be skipped.
-   `boost:mcp` starts the Boost MCP server; this is usually called from `mcp.json` rather than run manually.
-   `boost:update` refreshes the Laravel Boost guidelines to the latest installed guidance.

## Deployment Summary

Production behavior spans more than just Render:

-   `Deploy backend` (`.github/workflows/backend-deploy.yml`) builds, verifies and publishes the backend image to GHCR, then deploys it; `Backend checks` (`.github/workflows/backend-ci.yml`) runs the tests on pull requests
-   the worker runtime is deployed separately; no production worker host is deployed yet (#709)
-   Render serves the live backend web application
-   Upstash Redis is used for live queue and cache coordination

When changing backend infrastructure, queue behavior, or environment-sensitive code, check the CI pipeline, worker runtime, and Redis assumptions together.

## Other notes

-   Preserve legacy behavior intentionally; do not silently rewrite contracts.
-   Run runtime Composer and Artisan commands inside `laravel-app`, and run backend tests inside `test-runner` instead of a local Windows PHP install.
-   Reuse the existing service, repository, DTO, and resource patterns in the touched module before introducing new abstractions.
