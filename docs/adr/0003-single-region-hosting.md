# ADR 0003: Production runs in one region

- **Status:** Accepted (2026-11-30)
- **Deciders:** repository owner
- **Source:** live latency analysis of 2026-11-30 under the `[PERF]` epic #558; PR #768 (closed unmerged)
- **Implements via:** #762 (PERF-15, database next to the API). Supersedes #760 (PERF-13, persistent connections).

## Context

The API runs on Render in Frankfurt. The database is a Supabase project in Ireland (`eu-west-1`), about 20–25 ms away. Both were chosen by free-tier defaults, not by design.

Measured on the live API (2026-11-30): a request that runs one query takes about 290–320 ms longer than `GET /api/health`, which runs none. Most of that is opening a new connection across the distance (TCP, TLS and login through the Supabase pooler); every query then adds a further round trip.

PR #768 tried to hide the distance in code: each Apache worker kept its database connection between requests (`PDO::ATTR_PERSISTENT`), with a worker cap to bound the connections. It worked in a local test, but it removes only the connection cost, not the per-query round trips. It also ties the number of database connections to the number of workers, and lets session settings (`SET`) leak from one request to the next. It was closed unmerged.

## Decision

1. **Production runs the API, the database, the cache and the queue workers in one region, on one network.** The region is Frankfurt (`eu-central-1`), because Render has no Ireland region. A round trip between them then costs a few ms, so neither connection setup nor query count is dominated by distance.
2. **A CDN in front serves public, cacheable reads** (for example the static dictionary data, per the `[PERF]` epic's decisions). It brings responses close to users who are far from that region, and a cache hit never reaches the API or the database. It is not used for signed-in or personalised responses, or for writes.
3. **No code-level workarounds for distance between our own services.** Persistent connections, per-request connection tricks, or extra caching added only because the database is far away are not added. The fix for distance is placement.
4. **A connection pooler is used to bound the number of connections, not to hide distance.** It belongs in the same region as the API and the database. It becomes necessary when many workers or instances would exceed the database's connection limit.
5. **The current split across regions is a portfolio cost constraint, not the target.** Free tiers put services where they are cheapest. Until #762 lands, the gap is known and accepted, and the latency it causes is not treated as a bug to work around.

## Consequences

- #762 (move the database to Frankfurt) is the fix for cross-region latency. It may need a paid Supabase plan; #762 records that.
- #760 (persistent connections) is closed without a code change.
- Any new hosted service (worker host, Redis, Reverb, object storage) is placed in the same region as the API, or the deviation is written down with its reason.
- The Upstash Redis region is not recorded in the repository; check it against this decision when #762 lands.
- After the move, the remaining latency comes from compute (Render's free 0.1 CPU) and from query cost. Those are handled by the query and caching work in the `[PERF]` epic, not by placement.

## Alternatives considered

Ranked by how much of the cross-region cost they remove, with when each is the right tool.

- **Same region (chosen).** Removes the cause: both connection and per-query cost. The default for any production system whose users sit in one part of the world.
- **CDN caching of public reads (chosen, complementary).** Removes the whole request for cache hits. Right for shared, cacheable responses. It does not help cache misses, signed-in responses or writes, so the slowest requests (p95 and above) still depend on the API-to-database path.
- **A pooler next to the API (for example PgBouncer), connecting to a remote database.** Removes the connection cost from each request, but every query still crosses the distance. Right in the same region, to bound connections; as a fix for distance, a workaround.
- **Persistent PDO connections in each worker (#760, PR #768).** Removes only the connection cost. Leaks session state between requests and couples the worker count to the database's connection limit. Rejected: a workaround for a placement problem.
- **Supabase's transaction-mode pooler (port 6543).** Bounds connections for serverless or many short-lived clients. The pooler sits next to the database, so each request still pays the cross-region connection. Rejected as a latency fix.
- **CDN-to-origin connection reuse (for example Cloudflare Smart Shield).** Reuses connections between the CDN and the API, not between the API and the database. Not relevant to this problem.
- **Changing language or runtime** (a long-lived process with an in-process pool, as in .NET or async Python). Hides the connection cost the same way persistent connections do, and keeps the per-query round trips. Not a reason to rewrite.

A reference codebase ("Project K") follows the same shape: web servers, database and Redis share one hosting network, and a CDN serves static assets and media.
