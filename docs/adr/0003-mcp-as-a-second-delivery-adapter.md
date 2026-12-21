# ADR 0003: MCP as a second delivery adapter

- **Status:** Accepted (2026-11-24)
- **Deciders:** repository owner
- **Source:** epic [#693](https://github.com/av3000/japanese-vma/issues/693), first slice [#694](https://github.com/av3000/japanese-vma/issues/694)

## Context

The platform's study data is only reachable through the website. A learner who uses an AI assistant cannot ask it to look up a word, find reading at their level or run a drill from our lists, although the backend already has the services for all of it. The Model Context Protocol (MCP) is how assistants such as Claude Desktop and Claude Code call tools on a server.

## Decision

MCP is a second delivery adapter next to `app/Http/v1`. A tool in `App\Mcp` validates its input, calls the existing `*ServiceInterface` methods as a guest, and shapes the result through a presenter. There is no HTTP hop, no new persistence and no change to the v1 REST contract.

| Decision | Choice | Rejected | Cost |
|---|---|---|---|
| Where it lives | Inside `processor-api` on `laravel/mcp` | Standalone Node server over the REST API | The library hides the wire protocol |
| Data access | Application services directly | HTTP calls to our own v1 API | MCP must respect the same visibility rules itself |
| Output shape | Dedicated presenters | Reuse v1 JsonResources | A second shape to maintain; v1 resources are sized for the React app, not a model's context |
| Transport | One web route, used on localhost first | A separate command-line registration | The inspector and clients need the HTTP server running |
| Access | Public; throttled from MCP-07 (#700). Updated by MCP-LISTS-03: a second server at `/mcp/my-study` for a signed-in learner, see "Signed-in server" below | OAuth through Passport for everything | The public server has no personal data. Its first version had no learner web login for Passport's consent screen; ADR 0004 and #715 added one |
| Rate-limit key | Client IP address | The MCP session id | Hosted connectors (claude.ai, ChatGPT) call from their vendor's servers and share one bucket; a session id is minted by the client's own `initialize` call, so keying on it can be bypassed. Locally run clients are the target; #716 revisits the limit before production |
| Tool shape | Six task-shaped tools | One tool per endpoint | Hand-written descriptions and schemas |
| Level filter | Passed through, plus a computed `main_level`: the easiest level whose kanji, with every easier level, cover at least 90% of the article's kanji | Server-side filtering by a derived level; `main_level` as the level with the most kanji, which labels most hard articles N4 | "N4" also returns harder articles; the assistant picks by `main_level` |

## Rules every tool follows

- **Layering:** `App\Mcp` may import `App\Application`, `App\Domain` and `App\Shared`. It never imports `App\Infrastructure`, `App\Http` or an Eloquent model, and only calls `*ServiceInterface` (`ARCH-cross-module-service-interface`). `tests/Unit/Architecture/McpLayerDependencyTest` enforces it.
- **Read-only, no login (the public server):** every tool is annotated read-only and runs as a guest. The signed-in server is not read-only: from MCP-LISTS-05 it has tools that change the learner's data (see "Changing lists" below), and each of those is annotated as changing data. Nothing a guest cannot see on the website is returned. The public server never looks at a token, even when a caller sends one.
- **Output:** items carry `uuid`, never integer ids, engagement counts, viewer state, author details or processing status. Levels are `N5` to `N1`, and `null` for unassigned or uncommon (`App\Mcp\Support\StudyLevel`).
- **Lists:** `limit` defaults to 5 with a maximum of 20; results include `total` and `has_more`; a tool that can answer `has_more: true` also takes `page`.
- **Failures:** a tool never throws to the client. Validation and `Result` failures become an error response through `App\Mcp\Support\ToolFailure`.
- **Route:** the public web server at `/mcp/study` (and the signed-in one at `/mcp/my-study`), registered only when `study_mcp.enabled` (`STUDY_MCP_ENABLED`) is true. The setting is on unless `APP_ENV` is `production`, so production stays off until a maintainer sets it.

## Signed-in server (MCP-LISTS-03, epic #715)

Access is no longer public only. `/mcp/my-study` carries the six public tools plus the ones that need to know who is asking (`my_lists` first), so one connection is enough. `/mcp/study` keeps its tools, output and limits.

| Decision | Choice | Rejected | Cost |
|---|---|---|---|
| Sign-in | Passport's authorization-code flow with PKCE and dynamic client registration, through `laravel/mcp`'s `Mcp::oauthRoutes()` | A personal access token pasted into the assistant | The "Allow" page and the registration endpoint are new public surface |
| Where the pages live | The website's host: nginx (Vite locally) forwards `/oauth/` and `/.well-known/oauth-` to the backend; every address in the discovery documents is built from `FRONTEND_URL` | Serving them from the backend's own host | The session cookie belongs to the website's host (ADR 0004), so the learner signs in there. The documents are our own route, because the package builds addresses from the request's host, which behind nginx is the backend's |
| Keeping tokens apart | Two guards on one guard class. `api` refuses a token carrying exactly `mcp:use` and a token of an assistant's public client; `mcp` accepts only a token carrying exactly `mcp:use` | Per-route checks; binding a token to one server by its `resource` (RFC 8707) | Passport does not read `resource`. The scope covers the same risk while there is one signed-in server. Matching must be exact: a wildcard token passes Passport's own scope check |
| Roles | An assistant acts as the learner with the admin flag off | Letting staff keep their powers through an assistant | Staff cannot moderate through an assistant; every policy treats them as ordinary learners |
| Registration | Redirect addresses on `https://claude.ai` and on the learner's own computer only; a limit per IP address | The package's default of every domain | Another hosted assistant is a later change to `config/mcp.php` |
| Lifetimes | Access tokens 1 hour; refresh tokens 30 days, replaced on each use | Passport's defaults (a year) | An assistant that is idle for a month signs in again |

Rules that follow: the signed-in tools take the learner from `CurrentUserProviderInterface` and pass them to the services as the viewer; someone else's private list answers exactly like a list that does not exist; calls are limited per learner, not per address. Client ID metadata documents (the newer registration method) wait for `laravel/mcp` to support them.

## Connected assistants (MCP-LISTS-04, epic #715)

A learner sees the assistants they approved at `/settings/assistants` and removes one. Two v1 endpoints back it, `GET /api/v1/me/assistants` and `DELETE /api/v1/me/assistants/{uuid}`. An assistant's own token cannot call them, because v1 routes use the `api` guard.

| Decision | Choice | Rejected | Cost |
|---|---|---|---|
| Where the dates come from | A table, `assistant_connections`, one row per learner and assistant. A listener on Passport's `AccessTokenCreated` event sets `connected_at` the first time and `last_renewed_at` on every renewal | Reading the dates from Passport's token rows | Passport replaces the access token on each renewal and `passport:purge` deletes the revoked ones, so the first date would be lost. The table is ours to keep |
| What counts as an assistant | A token that carries `mcp:use` and belongs to a public client with the authorization-code grant (`AssistantClient`, shared with the `api` guard) | Any token with `mcp:use` | A personal access token with that scope is not an assistant and never gets a row |
| When a row is listed | While the learner still has a live token for it: an unrevoked access token that has not expired, or one with an unrevoked refresh token that has not expired | Listing every row | After 30 idle days the row drops off the list, because the assistant could no longer renew. When it connects again the old row is reset, so "Connected" starts over |
| Removing | In one transaction: revoke the learner's refresh tokens and access tokens for that client, revoke their unexchanged authorization codes, delete the row. The client stays | Deleting the client | Other learners keep their access. Connecting again shows the "Allow" page, because Passport skips it only while an unrevoked token exists |
| Identifier | The row's uuid | The client's integer id | Integer ids are never put in a URL. Someone else's row, an unknown uuid and a malformed one all answer 404 |

The assistant chooses its own name at registration, so the page shows it as plain text next to the address it redirects to; the learner judges both.

The list answer also carries `connect_url`, the backend's own address for `/mcp/my-study` built from `APP_URL` (the request's host is the website proxy's), or `null` where `STUDY_MCP_ENABLED` is off. The empty state shows it with a copy button, so a learner can connect a first assistant from the page.

The listener that fills the table runs inside token issuing. It checks the client first (a cached answer), writes inside a savepoint, and reports a failed write instead of throwing, so bookkeeping can never refuse a learner's sign-in. A renewal that races a removal can leave a fresh connection behind: the learner then really has live access, so it is listed and can be removed again.

## Changing lists (MCP-LISTS-05, epic #715)

The signed-in server gets `add_to_list` and `remove_from_list`. Both take a list uuid and the uuid of a kanji, word or radical. The "Allow" page and the connected-assistants page say that an assistant can change lists, so a learner who clicks "Allow" is told.

| Decision | Choice | Rejected | Cost |
|---|---|---|---|
| Whose lists | Only the learner's own. Another learner's list, public or private, a missing list and an unknown uuid answer with the same message | A different message for "not yours" | The assistant cannot tell a typo from someone else's list. That is the point: nothing leaks about which lists exist |
| Item kind | The item's kind must match the list's kind, checked in the tool before the service is called | Trusting the service | The services take integer ids, and a kanji and a word can have the same number. Without the check, a kanji could be added to a word list under a word that has that number |
| Annotations | `add_to_list`: not destructive, idempotent. `remove_from_list`: destructive, idempotent. Neither reaches outside the platform (not open-world) | Marking both read-write without a destructive flag | Remove deletes the learner's entry from their list, so a client that asks before destructive tools asks here. The entry can be added again |
| Repeating a call | "Already on the list" and "not on the list" are normal answers (`already_on_list`, `not_on_list`), not errors | Errors | An assistant that retries after a timeout is not told it failed |
| Two adds at once | The list's row is locked inside the transaction and the check for the item is repeated after the lock | A unique key on (list, item) | The table has no such key today, and adding one means cleaning up any duplicate rows first. The lock needs no change to the data |
| Messages | Each failure has a message written in the tool. The service's own messages name integer item ids and are not passed on | `ToolFailure::fromResult` | Another small mapping to keep in step with the service's error codes |

`App\Application\JapaneseMaterial\Services\DictionaryItemLookupServiceInterface` finds an item by uuid across the three dictionaries, so a tool in `App\Mcp` never touches a repository.

## Saving a quiz (MCP-LISTS-06, epic #715)

`record_study_session` saves a finished quiz as one completed study session with one attempt per answer. It is on the signed-in server only, and the "Allow" page says so.

| Decision | Choice | Rejected | Cost |
|---|---|---|---|
| Steps | One service method, `recordFinishedSession`, writes the session and all attempts in one transaction | Calling the website's three steps (create, record each answer, complete) in turn | A quiz with a bad answer leaves nothing behind. The service has a second entry point next to the three the website uses |
| Grading | The assistant says which answers were right; the server stores that and the accepted answers beside it | Grading on the server | The same trust as the website, where the browser grades. A wrong `correct` is the assistant's mistake |
| Repeating a call | The assistant sends a key. The learner's key is unique (new nullable columns `client_key` and `client_fingerprint`, unique on user and key). The same key and the same content returns the first session, `already_saved` | No key, trusting the assistant not to repeat | A repeat after a timeout is the normal case for a network tool. Two nullable columns on `study_sessions` |
| Same key, other content | An error. The fingerprint is a hash of the list, the question and every answer, whatever the order | Returning the first session | Returning it would tell the assistant its different quiz was saved |
| Two calls at once | The session is written with `INSERT … ON CONFLICT DO NOTHING` on the key. The call that wrote nothing reads the first session and treats it as a repeat | Catching the unique violation | PostgreSQL aborts the transaction on a failed statement, so a caught violation leaves the caller's transaction unusable |
| Limit | 1 to 30 answers, each card once (the most `get_flashcards` gives) | No limit | A quiz of more than 30 cards is saved as more than one session |
| Wrong answers for the list | An item that is not a kanji, word or radical, is the wrong kind, or is not on the list saves nothing and is named by label and uuid | Skipping it | The learner's quiz is stored whole or not at all |
| Deploys | Additive: nullable columns, a unique index in which NULLs never clash. The previous release writes sessions without a key and never reads the new columns | A new table | After a rollback the columns stay and do nothing; `down()` drops them |
| Items | `get_flashcards` on the signed-in server adds `item` (the uuid) to each card. The public server's output is unchanged, byte for byte | Adding it to both | The two servers' output schemas differ by one field |

## Consequences

- `laravel/mcp` loads `routes/ai.php` outside the `web` and `api` route groups, so the route has no CSRF check and no throttle. That suits a stateless public JSON-RPC endpoint, and it means the rate limit (MCP-07) has to be added on the route itself.
- `laravel/mcp` moves from a transitive dev dependency of Laravel Boost (0.6.7) to a `require` entry (^1.2). Boost 2.4.4 pins `laravel/mcp` below 1.0, so Boost moves to ^2.10 in the same change.
- Every item MCP returns is shaped twice, once for the website and once for the assistant. A change to what a module exposes has two places to land.
