# Deployment and Runtime

> **Status:** Baseline; repository configuration verified, provider state unverified
> **Last reviewed:** 2026-11-23
> **Evidence baseline:** Repository working tree and `.github/workflows/backend-ci.yml` inspected on 2026-11-23 (#708); provider dashboards not inspected
> **Audience:** Engineers, operators, incident responders, and reviewers

## Runtime Topology

The production topology is intentionally cross-system:

| Concern | Configured owner |
|---|---|
| Pull request and `develop` checks | GitHub Actions: `Backend checks` (`backend-ci.yml`), `Frontend checks` (`frontend-ci.yml`) |
| Frontend deploy | GitHub Actions: `Deploy frontend` (`frontend-deploy.yml`), image in GHCR, `production-frontend` environment |
| Backend deploy and orchestration | GitHub Actions: `Deploy backend` (`backend-deploy.yml`), image in GHCR, `production-backend` environment |
| One-off production tasks (migrate, data import, Passport client) | GitHub Actions: `Backend production tasks` (`backend-operations.yml`), `production` environment |
| Backend web service | Render, pulling `ghcr.io/av3000/japanese-vma-processor-api` |
| Real-time transport (Laravel Reverb) | Render, always-on web service `japanese-vma-reverb` running the backend image with `php artisan reverb:start --host=0.0.0.0 --port=$PORT` (ADR 0002) |
| Queue worker | Docker Compose (`processor-api/.deploy/worker/`); no production host deployed yet (#709) |
| Shared Redis queue/cache coordination | Upstash Redis |
| Primary application persistence | PostgreSQL database configuration |

This review verified repository configuration and contributor guidance. It did not inspect provider dashboards or make live requests.

**The Reverb row is a target, not a verified deployment.** The application code and the channel
authorisation are in the repository, but the
Render service and the platform variables it needs have not been created yet (issue #262). Until
they are, every client falls back to polling.

## Deployment Flow

```mermaid
sequenceDiagram
    participant Git as Source repository
    participant GHA as GitHub Actions
    participant Registry as GHCR
    participant Render as Render web service
    participant Reverb as Render Reverb service
    participant Redis as Upstash Redis

    Git->>GHA: push to master (release)
    GHA->>GHA: build frontend image, smoke test
    GHA->>Registry: push japanese-vma-client
    GHA->>Render: trigger frontend deploy

    GHA->>GHA: build backend image, smoke test
    GHA->>Registry: push japanese-vma-processor-api:sha-<sha>
    GHA->>GHA: migrate (only when migrations changed since the last successful release, after approval)
    GHA->>Registry: tag sha-<sha> as latest
    GHA->>Render: trigger backend web deploy
    Render->>Registry: pull latest image
    GHA->>Render: verify health, root page, kanji data
    Render->>Redis: use shared cache/queue configuration
    Render-->>Reverb: broadcast pending status (web)
    Reverb-->>Browser: private channel events
```

### Real-time transport

Processing status reaches the browser over Laravel Reverb (ADR 0002). Producers are the queue worker (every status transition) and the web service (`pending`, written in the create/update transaction). The browser subscribes to `private-processing_states.{article uuid}` on the detail page and to `private-App.User.{user uuid}` on the owner dashboard; public lists poll. Polling remains the correctness baseline, so a Reverb outage degrades to the 5 s / 15 s polling cadence rather than breaking the UI.

Configuration lives in platform variables, never in the repository:

| Where | Variables |
|---|---|
| Render Reverb service | `APP_KEY`, `APP_ENV=production`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_SERVER_HOST=0.0.0.0`, `REVERB_SERVER_PORT=$PORT`, `REVERB_ALLOWED_ORIGINS=<frontend origin>`, `REVERB_SCALING_ENABLED=false` |
| Render API web service | `BROADCAST_DRIVER=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST=<reverb hostname>`, `REVERB_PORT=443`, `REVERB_SCHEME=https`, and `QUEUE_CONNECTION=redis` |
| Worker host (#709) | the same `REVERB_*` values |
| GitHub repository variables (frontend) | `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https`; when the first two are missing, the release builds anyway and shows a warning that the build polls only |

In production `allowed_origins` defaults to an empty list, so a Reverb service without `REVERB_ALLOWED_ORIGINS` refuses every browser rather than admitting all of them.

## Deployment Ordering

Each app deploys from its own workflow, and every deploy is listed on GitHub's Deployments page under `production-frontend` or `production-backend`. Both deploy workflows can also be started by hand from the Actions tab to redeploy the current `master`. The production image build and smoke test are defined once per app (`backend-image.yml`, `frontend-image.yml`) and shared by the checks and the deploy, so the image that ships is the one that passed.

The backend release runs: image build and smoke test, push to GHCR under the commit tag, migrations (only when migrations, seeders or the permission catalogue changed since the last successful `Deploy backend` run, and only after a reviewer of the `production` environment approves), moving `:latest` to the new image, the Render web deploy, then verification. A failed or rejected migration stops the release before `:latest` moves, so new web code never runs against an unmigrated schema, and the next release runs the migrations it left behind.

No production worker is deployed yet, so nothing consumes the production queue. When it is (#709), the worker must be deployed and verified before the web deploy, so new web code never enqueues jobs that no compatible worker can run.

Any production change involving jobs, serialization, queue names, Redis behavior, or environment variables must be reviewed across:

- application configuration;
- the worker Compose/runtime definition;
- the GitHub Actions release and operations workflows;
- Render web configuration;
- operational documentation.

## Backend Container Start

The production image (`processor-api/.docker/Dockerfile.ci`) starts through `processor-api/.docker/start-ci.sh`, not straight through Apache. On every start, with the environment Render has just injected, the script runs `php artisan optimize` (config, events, routes and views) and `php artisan filament:optimize` (Filament components and icons), then hands over to `apache2-foreground`. The caches are built at start, never at image build, because Render supplies its environment variables only at runtime.

What follows from that:

- **An environment change needs a redeploy.** The config cache holds the values from the start. Changing a variable on Render (database host, Redis URL, Passport keys, `TELESCOPE_ENABLED`) takes effect only when the service restarts. This also applies to `QUEUE_BLOCK_FOR`.
- **OPcache no longer checks file timestamps** (`opcache.validate_timestamps=0`, set in `processor-api/.docker/opcache-ci.ini`). The code is baked into the image, so a running container never sees a changed file.
- **A failed cache does not stop the container.** The script logs a warning and starts Apache anyway, slower but serving. Look for `framework caching failed` in the Render log.
- **The Reverb service is not covered.** It overrides the start command (`php artisan reverb:start`), so it runs without these caches.
- **Telescope is disabled in production.** `config/telescope.php` defaults `TELESCOPE_ENABLED` to `true`, so the Render API web service must set `TELESCOPE_ENABLED=false`, otherwise the query watcher records every query in memory on every request. The repository cannot show whether Render sets it; confirm it on the Render dashboard.

The backend CI smoke test starts the image through the same script, so a broken start script fails the build before it is pushed.

### Database connections and worker cap

Each Apache child (prefork, `mod_php`) is one worker. The production image caps them in `processor-api/.docker/mpm-prefork-ci.conf`: `MaxRequestWorkers 8` (also `ServerLimit 8`), 2 to 4 spare children, each child recycled after 1000 requests. Apache's default of 150 would not fit in Render's 512 MB, and the 0.1 CPU gains nothing from more children.

The Render web service sets `DB_PERSISTENT=true`. A child then opens its Postgres connection on its first database request and keeps it for later requests, so a request no longer pays the TCP, TLS and login handshake to the Supabase session pooler (about 250 ms). Locally and in tests the variable is unset, so each process uses one connection as before.

What follows from that:

- **The worker cap is the connection cap.** At most 8 connections stay open through the session pooler, each held by an idle or busy child. Raising `MaxRequestWorkers` raises that number one for one, and it must stay below the pooler's pool size (Supabase, Database, Connection pooling; the default on Nano is 15). The health check opens one extra, non-persistent connection per check, and migrations from CI open one more.
- **Turning it off.** Set `DB_PERSISTENT=false` (or remove it) on Render and redeploy: the config cache holds the value from the start. Requests are slower by the handshake, nothing else changes.
- **A dropped connection recovers.** If the pooler or Postgres closes an idle connection, the next request reconnects and still succeeds (checked locally by terminating every backend with `pg_terminate_backend` mid-run: all following requests returned 200).
- **An open transaction does not leak, a session setting does.** A request that ends with its transaction still open is rolled back before the next request on that child (checked in the built image: 40 requests that exited mid-transaction, then 40 that saw none). A plain `SET` (for example `SET statement_timeout`) is session state and survives into the next request served by the same child. The application issues none today; use `SET LOCAL` inside a transaction, as the health check does.

## Local Runtime

Backend Compose commands run from `processor-api/`; frontend Compose commands run from `client/`. There is no assumed repository-root Compose file.

The backend Compose topology provides the application/web services plus dedicated database and test-runner services. Backend database tests must use the isolated `db-test` and `test-runner` lane rather than host PHP, the development database, or SQLite substitutes.

## Retained Operational Endpoints

Session authentication is served only by `api/v1/*` (`register`, `login`, `logout`, `me`). The
unversioned legacy session routes were retired in RET-AUTH-01, and `api/testing` went with them — it
pointed at a controller method that never existed and answered 500 on every request.

Two endpoints remain registered under the unversioned `api` prefix. Neither is a session endpoint,
neither has a v1 successor, and both are retained deliberately rather than pending migration:

| Endpoint | Defined in | Role | Owner | Revisit when |
| --- | --- | --- | --- | --- |
| `GET api/health` | `processor-api/routes/api.php` | Container and orchestrator liveness probe. Consumed by the Compose healthchecks and the Render runtime, not by the frontend. | Deployment/runtime | The hosting platform stops polling it, or a versioned health contract is introduced for it. Changing its path or payload is a deploy-configuration change, not an API change. |
| `POST api/broadcasting/auth` | `processor-api/app/Providers/BroadcastServiceProvider.php` | Laravel Echo private-channel authorization for the `App.User.{id}` and `last_operations.{uuid}` channels in `routes/channels.php`. Authorizes channel subscriptions, not sessions. | Async processing/broadcasting | Broadcasting is removed, or the channel authorization moves behind a versioned route. Its `auth:api` middleware is shared with the rest of the API, so Passport guard changes must consider it. |

Because `Broadcast::routes()` registers its route from the service provider, edits to
`routes/api.php` cannot remove it — but they also cannot be relied on to reveal it. Both endpoints
are asserted registered by `processor-api/tests/Feature/Routes/LegacyAuthRouteRetirementTest.php`,
and the health payload is asserted by `processor-api/tests/Feature/OperationalRoutesTest.php`.

## Retained Compatibility Paths

Two v1 paths still accept the pre-migration numeric identifiers. They exist so bookmarks and
external links from before the UUID cut-over keep resolving; they are compatibility, not the
canonical identity, and new callers must use UUIDs.

| Path | Defined in | Role | Owner | Revisit when |
| --- | --- | --- | --- | --- |
| `GET api/v1/posts/{identifier}` with a positive integer | `processor-api/routes/api_v1.php`, `App\Http\v1\Community\Posts\Controllers\PostController@show` | Resolves a legacy numeric post id and answers with the canonical UUID payload; the React `/community/:post_id` route rewrites the URL on first render. Comment reads and every write are UUID-only. | Community | The removal condition in `docs/legacy-v1-migration/specs/community-post-reads-backend.md` §13 is already met (#136, #138, #142, #144, #146, #152 are closed). Retire it in its own slice with a redirect audit: RET-POST-02 (#325). |
| `GET api/v1/catalogues/legacy/{id}` and the React paths `/lists`, `/list/:catalogueId`, `/newlist`, `/list/edit/:catalogueId` | `processor-api/routes/api_v1.php`, `App\Http\v1\Catalogues\Controllers\CatalogueController@resolveLegacyId`, `client/src/routes/CatalogueLegacyRedirects` | Lean numeric-to-UUID resolver (no view recorded, private catalogues answer 404) plus the client-side redirect page that consumes it. | Catalogues | No numeric catalogue URL is observed in access logs for one release cycle, or bookmark compatibility for pre-UUID list links is declared unsupported. Retire resolver and redirect page together. |

## Verification Boundaries

Repository evidence supports these checks:

- frontend typecheck, tests, and build through commands in `client/package.json`;
- backend health and route inspection through the Laravel container;
- backend feature tests through the dedicated Docker test lane;
- backend image smoke test and live verification through `backend-image.yml` and `backend-deploy.yml`;
- worker behaviour through backend operational command tests.

Provider-level verification remains an operational action. A documentation review cannot confirm:

- the latest workflow or pipeline succeeded;
- the Render service is serving the expected image;
- a worker is running the expected revision;
- Upstash connectivity or queue depth is healthy;
- rollback credentials and provider retention settings are valid.

## Rollback and Compatibility Risks

- Web and worker releases can disagree on queued payloads if serialization contracts change incompatibly.
- Removing legacy endpoints before callers are migrated creates immediate frontend failures.
- Publishing generated clients from stale OpenAPI can compile while misrepresenting runtime payloads.
- Redis/cache shape changes need a deliberate compatibility and invalidation plan.
- Database migrations must remain compatible with the deploy order and both running revisions during rollout.

## Operational Sources

- `AGENTS.md`
- `.github/workflows/frontend-ci.yml`
- `.github/workflows/frontend-image.yml`
- `.github/workflows/frontend-deploy.yml`
- `.github/workflows/backend-ci.yml`
- `.github/workflows/backend-image.yml`
- `.github/workflows/backend-deploy.yml`
- `.github/workflows/backend-operations.yml`
- `processor-api/.docker/Dockerfile.ci`
- `processor-api/.docker/start-ci.sh`
- `processor-api/docker-compose.yml`
- `client/docker-compose.yml`
- `processor-api/tests/Feature/OperationalRoutesTest.php`
- `processor-api/tests/Feature/Routes/LegacyAuthRouteRetirementTest.php`
- `processor-api/tests/Feature/Console/VerifyQueueWorkerCommandTest.php`
