# ADR 0004: The website signs in with a session cookie

- **Status:** Accepted (2026-12-02)
- **Deciders:** repository owner
- **Source:** issue #775 (MCP-LISTS-01), the first slice of epic #715

## Context

The React website signed in through `POST /api/v1/login`, kept the returned Passport access token in `localStorage` and sent it as `Authorization: Bearer` on every request. Any script running on the page can read `localStorage`, so one XSS bug would let an attacker copy the token and use it elsewhere until it expires.

Epic #715 also needs the learner to be signed in to the backend with a browser session, because the OAuth "Allow" screen that MCP clients open has to know who the learner is.

A cookie the page cannot read only reaches the API when the website and the API are the same site. The website (`japanese-vma-client-latest.onrender.com`) and the API are separate Render services. `onrender.com` is on the public suffix list, so each `*.onrender.com` host is its own site, and a `SameSite=Lax` cookie is never sent from one to the other. CORS does not change that: it decides whether the page may read a response, not whether the browser sends the cookie.

## Decision

1. **Laravel's `web` session signs the website in.** Sanctum is installed only for its SPA middleware (`EnsureFrontendRequestsAreStateful`, first in the `api` middleware group) and its `sanctum` guard. Its own API tokens are switched off and its `HasApiTokens` trait is not used, because they clash with Passport's.
2. **Passport issues every token**: personal tokens now, OAuth tokens for MCP clients in #715.
3. **Protected routes accept either**, the cookie first and a Bearer token second (`auth:sanctum,api`). A Bearer request needs no CSRF token; a cookie request that changes data does.
4. **The website's nginx forwards `/api/` to the backend**, so the browser talks to one origin. The client calls relative `/api/...` URLs, and the session cookie is host-only on the website's host. Sanctum's CSRF cookie route lives under `/api/sanctum/csrf-cookie` so the same rule covers it.
5. **Session storage is shared by every API instance**: Redis in production (`SESSION_DRIVER=redis`).

The cookie is `HttpOnly`, `Secure` and `SameSite=Lax`. Signing out invalidates the session on the server.

## Consequences

- Every website request to the API makes one extra hop through the frontend service. On Render's free plan that hop goes through Render's public edge, because free services cannot receive private-network traffic.
- Same-origin requests need no CORS preflight, which removes a round trip that every token-authenticated request paid before. CORS for `/api` no longer admits other origins.
- The frontend service is now in the API's request path. When both services have spun down, the first request waits for both to wake.
- Every request from the website starts a session, so API responses to it carry `Set-Cookie`, including public ones. A CDN caching public reads (ADR 0003) has to account for that.
- With Redis sessions, every website API request costs about two Redis commands.
- The session's idle timeout (`SESSION_LIFETIME`, 30 days in production) replaces the one-year token; signing out or a session-store flush ends the sign-in at once.
- Signing out in one tab ends the others only on their next request.
- The backend and the frontend change their contract together: a release deploys both, and everyone signs in once more.
- For #715: the session cookie belongs to the website's host, so the OAuth "Allow" screen and its `/.well-known/oauth-*` metadata must be reached through the website too, with nginx forwarding those paths. MCP clients keep calling `/mcp/study` on the backend's own host.
- Non-browser callers can no longer get a token from `POST /api/v1/login`; they use Passport personal tokens and, after #715, OAuth.

## Alternatives considered

- **A custom domain, with the website and the API on subdomains.** Same-site, so the cookie works, with no extra hop. It needs a paid domain and keeps CORS with credentials and a preflight on every write. Revisit when a CDN needs a domain (ADR 0003); the `/api` forwarding keeps working under a custom domain.
- **A `SameSite=None` cookie sent cross-site.** It is a third-party cookie: Safari blocks it, Firefox partitions it, and Chrome blocks it for users who opt out. Rejected.
- **Laravel serving the built React app.** One origin with no hop. It ties frontend releases to the backend image and makes the API's small CPU serve static files. Rejected.
- **Render rewrite rules.** They exist only for static sites, and the website is a Docker web service.
- **Passport's own cookie (`CreateFreshApiToken`).** It needs the same session sign-in first, and its cookie holds a JWT the server cannot revoke. Rejected.
- **Keeping the token in `localStorage`.** The problem this decision removes.

Two reference codebases ("Project K" and "Project B") have the same shape: each serves its website and its API from one origin with an `HttpOnly`, `SameSite=Lax` session cookie, and authenticates machine callers separately.
