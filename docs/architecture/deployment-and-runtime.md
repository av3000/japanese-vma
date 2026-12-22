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
| Website requests to the API | The frontend service's nginx forwards `/api/` to the backend web service, so the browser sees one origin (ADR 0004) |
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

### Sign-in and session

The website signs in with an `HttpOnly` session cookie, and every website request reaches the API through the frontend's nginx (ADR 0004). Non-browser callers use Passport Bearer tokens on the backend's own host.

| Where | Variables |
|---|---|
| Render frontend service | `API_UPSTREAM=<backend origin>`, for example `https://<backend>.onrender.com`. The container refuses to start without it. |
| Render API web service | `SESSION_DRIVER=redis`, `SANCTUM_STATEFUL_DOMAINS=japanese-vma-client-latest.onrender.com`. `SESSION_SECURE_COOKIE` defaults to `true`; set it to `false` only for plain-HTTP local runs. |
| Render API web service, session lifetime | `SESSION_LIFETIME=43200` (minutes, so 30 days of inactivity), which keeps sign-in lasting about as long as the old token did. The config default stays at 120. |
| Render API web service, proxy trust | `TRUSTED_PROXIES=<the frontend service's outbound IP ranges from its Render dashboard>`, comma-separated. Required for per-visitor rate limits: without it every website guest resolves to nginx's egress address and shares one bucket. |
| GitHub repository variables (frontend) | `CLIENT_VITE_API_URL` is no longer read: the client calls `/api` on its own origin. |
| Render Reverb service | `REVERB_ALLOWED_ORIGINS` is unchanged, because the website's origin is unchanged. |

The frontend deploy fails unless `<website>/api/health` answers through nginx and an anonymous `<website>/api/v1/me` call comes back with the `XSRF-TOKEN` cookie, which only a stateful request receives. The backend and the frontend change their sign-in contract together, so a release deploys both.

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

## Local Runtime

Backend Compose commands run from `processor-api/`; frontend Compose commands run from `client/`. There is no assumed repository-root Compose file.

The backend Compose topology provides the application/web services plus dedicated database and test-runner services. Backend database tests must use the isolated `db-test` and `test-runner` lane rather than host PHP, the development database, or SQLite substitutes.

## Study MCP Server

The Laravel web service can also serve a public, read-only MCP endpoint at `/mcp/study` (ADR 0003). It runs inside the same service as the REST API: no extra process, host or data store.

| Setting | Default | Effect |
|---|---|---|
| `STUDY_MCP_ENABLED` | on unless `APP_ENV=production` | Registers the route. Production stays off until a maintainer sets it to `true`. |
| `STUDY_MCP_RATE_PER_MINUTE` | `30` | Requests per minute per client IP address, through the `mcp` rate limiter next to `api`, `public` and `search-counts` in `RouteServiceProvider`. |

- The limiter's counters live in the default cache store (`CACHE_DRIVER`). With a per-instance store such as `file`, each web instance counts on its own; only a shared store such as Redis gives one bucket across instances.
- The key is `$request->ip()`. Whether that is the caller's real address behind Render's proxy depends on the trusted-proxy setting, which is not configured yet (#648); until it is, callers may share one bucket. That is why switching the route on in production is a separate, human step (#716).
- Hosted assistants (claude.ai, ChatGPT) call from their vendor's servers, so all of their users share one bucket.
- Setup steps for clients are in the "Study MCP server" section of `processor-api/README.md`.

### Signed-in server (`/mcp/my-study`)

The same service also serves a second server for signed-in learners (ADR 0003, MCP-LISTS-03). It is registered by the same `STUDY_MCP_ENABLED`, so production stays off until #716.

| Setting | Default | Effect |
|---|---|---|
| `APP_URL` | `http://localhost:8080` in `.env.example` (the port Compose publishes) | The backend's own public address. "Connected assistants" shows `<APP_URL>/mcp/my-study` as the address to paste into an assistant, because the request's host behind the website's proxy is not the one an assistant can reach. In production it must be the backend's public address, since learners are told to connect to it. `composer openapi` is run with its own `APP_URL=http://localhost`, so this value does not touch `api.json`. |
| `FRONTEND_URL` | `http://localhost:3000` | The website's address. It is the issuer and the base of every sign-in address in the discovery documents, and the login page a signed-out visitor is sent to. In production it must be the website's real address. |
| `APP_NAME` | `JPLearning` | The app's name where a learner or a mail reader sees it: the Allow page ("on JPLearning") and the mail sender name. Changing an `APP_NAME` that is already set also changes the session cookie name and the cache, Redis and Horizon prefixes (each slugs it, with its own fallback when it is unset), so every signed-in website user is signed out once. Export `api.json` with `APP_NAME=Laravel`, as backend CI does. |
| `STUDY_MCP_USER_RATE_PER_MINUTE` | `60` | Calls per minute per learner, through the `mcp-user` limiter. |
| `STUDY_MCP_REGISTER_PER_HOUR` | `20` | Assistant registrations per hour per IP address, through the `mcp-register` limiter. A hosted assistant such as claude.ai registers from its vendor's servers, so all of its learners share a few addresses and one bucket: past the limit a learner gets 429 and cannot connect until the hour is over. Raise it before #716 switches the server on in production. |

- **The website forwards the sign-in paths.** The learner's session cookie belongs to the website's host (ADR 0004), so the frontend's nginx forwards `/oauth/` and `/.well-known/oauth-` to the backend with the same rule as `/api/` (and the Vite dev server does the same locally). MCP clients keep calling `/mcp/my-study` on the backend's own host. The frontend image's smoke test checks that those paths reach the upstream and are not answered by the SPA fallback.
- **Addresses.** Every address in the authorization server document is built from `FRONTEND_URL`, whichever host answered. The protected resource document names the backend's host, as it is the one the assistant calls. Both are public addresses only if `FRONTEND_URL` and the backend's public host are set right; the hosted check is part of #716.
- **Cache.** The limiters and the `api` guard's client check use the default cache store. The guard's key is versioned (`auth.api-client.v3.<id>`), so a release that is running while another deploys does not read a shape it does not know.

## Retained Operational Endpoints

Session authentication is served only by `api/v1/*` (`register`, `login`, `logout`, `me`). The
unversioned legacy session routes were retired in RET-AUTH-01, and `api/testing` went with them — it
pointed at a controller method that never existed and answered 500 on every request.

Two endpoints remain registered under the unversioned `api` prefix. Neither is a session endpoint,
neither has a v1 successor, and both are retained deliberately rather than pending migration:

| Endpoint | Defined in | Role | Owner | Revisit when |
| --- | --- | --- | --- | --- |
| `GET api/health` | `processor-api/routes/api.php` | Container and orchestrator liveness probe. Consumed by the Compose healthchecks and the Render runtime, not by the frontend. | Deployment/runtime | The hosting platform stops polling it, or a versioned health contract is introduced for it. Changing its path or payload is a deploy-configuration change, not an API change. |
| `POST api/broadcasting/auth` | `processor-api/app/Providers/BroadcastServiceProvider.php` | Laravel Echo private-channel authorization for the `App.User.{id}` and `last_operations.{uuid}` channels in `routes/channels.php`. Authorizes channel subscriptions, not sessions. | Async processing/broadcasting | Broadcasting is removed, or the channel authorization moves behind a versioned route. It accepts the website's session cookie or a Passport Bearer token (`auth:sanctum,api`, like the rest of the API), and starts the session itself because it sits outside the `api` middleware group, so guard changes must consider it. |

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
