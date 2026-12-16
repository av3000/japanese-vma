# MCP sign-in: implementation plan

Epic [#715](https://github.com/av3000/japanese-vma/issues/715), branch `feature/issue-715-mcp-sign-in`. The issues hold the acceptance criteria. This file holds what they leave out: the order, the shared technical choices and what each story touches. It is removed once the epic is merged and the code speaks for itself.

**Goal:** a learner connects their assistant once, signs in on the website, clicks "Allow", and the assistant can then read and change that learner's own lists and save a quiz.

## Stories and order

| # | Story | Issue | Areas | Waits for |
|---|---|---|---|---|
| 1 | MCP-LISTS-02: Passport 13 | #812 | backend | none |
| 2 | MCP-LISTS-03: sign in, "Allow", `my_lists` | #813 | backend, client, nginx | #812 |
| | **Checkpoint: the maintainer connects a real assistant** | | | #813 |
| 3 | MCP-LISTS-04: connected assistants page | #814 | backend, client | #813 |
| 4 | MCP-LISTS-05: add to and remove from a list | #815 | backend | #814 |
| 5 | MCP-LISTS-06: save a finished quiz | #816 | backend | #814, and after #815 |

Stories run one at a time. #815 and #816 do not block each other, but both register tools on the same server, and #816 reuses the item lookup #815 adds.

## How a connection works

```
assistant -> backend   POST /mcp/my-study                        401, points at the resource metadata
assistant -> backend   /.well-known/oauth-protected-resource/... names the website as authorization server
assistant -> website   /.well-known/oauth-authorization-server   the sign-in addresses
assistant -> website   POST /oauth/register                      gets a client id
browser   -> website   /oauth/authorize                          signed out: /login, then back here
browser   -> website   "Allow"                                   returns a code to the assistant
assistant -> website   POST /oauth/token                         access token (1 h), refresh token (30 d)
assistant -> backend   POST /mcp/my-study + Bearer token         tools run as the learner
```

"Website" means the website's address. nginx, or Vite locally, passes those paths to the backend, because the session cookie belongs to the website's host (ADR 0004).

## Choices every story follows

1. **Two guards keep the tokens apart.** The `api` guard refuses a token that carries the `mcp:use` scope. A new `mcp` guard accepts only such a token. Every v1 route and broadcast authorisation is covered at once, because they all use `api`. The scope is matched exactly: a wildcard token passes Passport's own scope check.
2. **The admin flag is dropped at the edge.** A user resolved through the `mcp` guard becomes an `AuthenticatedUser` with `isAdmin: false`, so every policy behind the services treats staff as ordinary learners. No tool checks roles itself.
3. **Two servers, shared tools.** `MyStudyServer` registers the public tools next to the personal ones. `/mcp/study` keeps its tools, output and limits, and never looks at a token.
4. **The layering of ADR 0003 stays.** `App\Mcp` calls `*ServiceInterface` methods, never repositories, Eloquent or `App\Http`. Tool output carries uuids, never integer ids.
5. **`FRONTEND_URL` is the website's address** for the issuer, the sign-in addresses and the login redirect. No new setting.
6. **Someone else's private list looks like a missing one** in every tool, as `get_flashcards` does today.

## Story 1: Passport 13 (#812)

**Changes**
- `composer.json`, `composer.lock`: `laravel/passport` ^13, `league/oauth2-server` 9 and what they require. `laravel/mcp` stays on its locked version.
- `ApiTokenGuard`: adapted to the new constructor. Only the cached client check is still ours.
- `LookupMemoisingTokenRepository`: expected to go, with its binding. Passport 13 reads the token row once and attaches it without a second query. `ApiAuthQueryBudgetTest` decides.
- `PassportCurrentUserProvider::currentAccessTokenId()`: the token is now an `AccessToken` object, not a model with `getKey()`.
- Both user models implement `OAuthenticatable`; integer client ids are kept.
- `SetupApplication`, `config/passport.php` and the personal access client test helper.

**Tests first:** a token and client stored in the old row shape still sign in; revoked, expired and revoked-client cases; the query budget; a public authorization-code client can be created; the old `oauth/*` JSON routes are gone.

**Watch for:** Passport 13 still reads and writes the old client columns, so no client-table migration is expected. Add one only if a test shows it is needed.

## Story 2: sign in, "Allow", `my_lists` (#813)

The largest story. Parts A to D build on each other; E can run beside C and D.

| Part | Changes | Criteria |
|---|---|---|
| A. Token boundary | `mcp` guard in `config/auth.php`; `ApiTokenGuard` refuses `mcp:use`; the current-user provider resolves the `mcp` guard without the admin flag | AC-4, AC-5 |
| B. OAuth server | `Mcp::oauthRoutes()` in `routes/ai.php`; published `config/mcp.php` with the allowed redirect addresses; token lifetimes; a limit on registration; sign-in addresses built from `FRONTEND_URL` | AC-3, AC-6 |
| C. "Allow" page | A Blade view in the website's style with our own fonts; a signed-out visitor is sent to `<website>/login?returnTo=...` | AC-1, AC-2 |
| D. Signed-in server | `MyStudyServer` at `/mcp/my-study` behind the `mcp` guard and a per-learner limit; `MyListsTool`; a `get_flashcards` that passes the learner as the viewer | AC-1, AC-5, AC-7 |
| E. Website | `resolveReturnTo` also reads `returnTo`, on the register link too; the OAuth paths in `nginx.conf.template` and the Vite proxy | AC-2 |

**Return address rule:** accept only a path on our own site that starts with `/oauth/authorize?`, and leave the app with a full page load, because the React router does not know that page.

**Tests first:** the whole flow over HTTP (register, authorize with PKCE, approve, exchange, call `my_lists`, refresh); every refusal in AC-3 to AC-6; each address in the metadata; the public server unchanged. In the client: `resolveReturnTo` with good, foreign and malformed addresses. The "Allow" page and the login page need screenshots.

**By hand:** AC-1 asks for a real assistant and a browser. An unattended session cannot do that, so it reports the HTTP flow test as its proof, and the maintainer does the real connection at the checkpoint.

**Docs:** ADR 0003 (access is no longer public only), the connect instructions in `processor-api/README.md`, and the forwarded paths in `docs/architecture/deployment-and-runtime.md`.

## Checkpoint after #813

The run stops here. On the local stack the maintainer:

1. connects Claude Code to `/mcp/my-study`, signs in and clicks "Allow";
2. asks for their lists, and sees a private one;
3. asks for another learner's private list by its uuid, and is told it does not exist;
4. checks that `/mcp/study` still answers without sign-in.

A problem in sign-in is cheaper to fix here than under three more stories.

## Story 3: connected assistants (#814)

**Changes**
- Backend: a service interface in `App\Application\Auth` with its Passport-based implementation in `App\Infrastructure\Auth`; `GET` and `DELETE /api/v1/me/assistants`. One row per client, built from the learner's `mcp:use` tokens. Removing revokes the learner's access and refresh tokens, not the client, because another learner may use it.
- Contract: `composer openapi`, then `npm run orval:file`.
- Client: the page at `/settings/assistants` behind `PrivateRoute`, a link in `AccountMenu`, a confirmation dialog, stories for the filled, empty, loading, error and confirming states.

**Tests first:** one row after several renewals; the next call after removal answers 401 and the refresh token fails; the other learner keeps access; 404 for someone else's connection.

## Story 4: add and remove (#815)

**Changes**
- `AddToListTool` and `RemoveFromListTool` on `MyStudyServer`, annotated as changing data.
- A lookup from an item's kind and uuid to its id, behind a service interface in the dictionary modules.
- "Already on the list" and "not on the list" from the catalogue service become normal answers, not errors.
- The server's instructions no longer say read-only.

**Tests first:** add, add again, remove, remove again; another learner's public and private list, also as an admin; the wrong kind; an unknown uuid; neither tool on the public server.

## Story 5: save a quiz (#816)

**Changes**
- `RecordStudySessionTool` on `MyStudyServer`.
- One new method on `StudySessionServiceInterface` that stores a finished session and all its attempts in one transaction. The website's three-step endpoints stay as they are.
- Migration: a nullable key on `study_sessions`, unique per user, so a repeated call returns the first session.
- `get_flashcards` on the signed-in server adds each item's uuid. The public output is unchanged.

**Tests first:** a saved quiz with its attempts and score; the same key twice; one wrong item stores nothing; another learner's private list; the public output unchanged.

**Watch for:** a unique violation aborts a PostgreSQL transaction, so check the key before inserting and treat a violation as "already saved" outside the transaction.

## How the run works

`start-epic-workflow 715 feature/issue-715-mcp-sign-in parallel=1`, in two batches:

| Batch | `stories=` | Ends with |
|---|---|---|
| 1 | `812,813` | a check of both together, then the checkpoint |
| 2 | `814,815,816` | a check of the whole epic, then one PR into `develop` |

Each story gets its own session and Docker test lane (`jvma715-<nn>`), one PR into the epic branch, a separate review session, one fix commit and a squash merge. Nothing reaches `develop` until the maintainer merges the epic PR.

**Checks per story:** targeted backend tests in the lane, Pint, the regenerated contract when it changes, and for `client/` the type check, ESLint, targeted Vitest and the Storybook build. CI runs the full suites.

## Risks

| Risk | What limits it |
|---|---|
| The upgrade breaks sign-in for everyone | Its own story and PR, with tests on old rows, before anything builds on it |
| An assistant's token reaches the rest of the API | The refusal sits in the guard, not in each route, and is tested both ways |
| An app with a trusted-looking name asks for access | Only Claude and the learner's own computer can be sent the code, and the page shows where it goes |
| The sign-in addresses point at the backend's host in production | A test on every address in the metadata; the hosted check is part of #716 |
| Claude changes how it registers | Its documented default today; the newer method waits for `laravel/mcp` |

## After the merge

Turning the server on for the live site stays in #716 and waits for #648. It needs `STUDY_MCP_ENABLED`, a correct `FRONTEND_URL` on the backend, and one real connection from claude.ai.
