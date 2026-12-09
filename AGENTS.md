# AGENTS.md

This file provides **repository-wide** guidance for AI agents and contributors working in `japanese-vma`.

## 1) Repository Purpose & Shape

- **Product goal:** Japanese learning platform with content, community, and Japanese language study resources.
- **Main applications:**
  - `processor-api/` → Laravel API.
  - `client/` → React application.
  - `docs/` → documentation assets.
- **Scoped instructions:**
  - Use this root file for cross-cutting repo rules.
  - Use `processor-api/AGENTS.md` for backend-specific implementation rules.
  - Use `client/AGENTS.md` for frontend-specific implementation rules.

### Current Live Environment

- **Frontend live hosting:** on a push to `master`, `Deploy frontend` (`.github/workflows/frontend-deploy.yml`) builds the frontend image and triggers the Render deploy; see `docs/architecture/deployment-and-runtime.md` for the whole runtime.
- **Backend live hosting:** Render hosts the live Laravel API/web service, pulling the backend image from GHCR.
- **Queue / worker runtime:** The queue worker runs from Docker Compose (`processor-api/.deploy/worker/`), not on Render. No production worker host is deployed yet (#709).
- **Queue backend:** Upstash Redis is used for live Redis-backed queue/cache coordination.
- **Backend deployment flow:** On a push to `master`, `Deploy backend` (`.github/workflows/backend-deploy.yml`) builds and smoke-tests the backend image, pushes it to GHCR, runs migrations behind the `production` environment's approval when the release changes them, triggers the Render backend deploy, then verifies the live service. One-off production tasks (migrate, data import, Passport client) run from `Backend production tasks` (`.github/workflows/backend-operations.yml`). Each deploy is listed on GitHub's Deployments page under `production-backend` or `production-frontend`; `Backend checks` and `Frontend checks` only check pull requests and `develop`.
- **Rule for agents:** Treat live environment changes as cross-system work. Check backend config, worker compose/runtime, CI/CD, and docs together before proposing or implementing production changes.

## 2) Developer Experience (DX) Baseline

- **Recommended local tooling:**
  - Git + conventional commit hygiene.
  - Node/npm for frontend workflows.
  - PHP/Composer for Laravel workflows.
  - Docker/docker-compose for full-stack local environment when needed.
  - Docker Compose files are app-scoped in this repo:
    - run backend compose commands from `processor-api/`
    - run frontend compose commands from `client/`
    - do not assume a repo-root compose file exists
- **Editor quality-of-life plugins (recommended):**
  - ESLint + Prettier extensions for frontend lint/format feedback.
  - EditorConfig support.
  - PHP Intelephense (or equivalent) for Laravel navigation.
- **Before opening PRs:**
  - Run targeted checks for touched surface area first.
  - Run broader checks when practical.
  - Keep outputs and assumptions explicit in summaries.
- **Generated API contract workflow:** the rules live in the standards skills, with examples.
  - Backend source, then `composer openapi`, then `npm run orval:file`, one after the other: `CONTRACT-api-json-orval-workflow` (`backend-standards`).
  - Contract drift is fixed at the backend schema, never in generated files or client coercion: `repo-contract-drift-backend-first` (`frontend-standards`).
  - A documented v1 endpoint is called through its generated client: `repo-generated-client-first` (`frontend-standards`).

## 3) How to Work in This Repository

- **Change strategy:**
  - Keep diffs focused; avoid unrelated refactors.
  - Prefer incremental, reviewable changes.
  - Reuse existing local patterns before introducing new abstractions.
- **Architecture strategy:**
  - Maintain separation of concerns and avoid cross-layer leakage.
  - Prefer consistency with neighboring code over inventing parallel styles.
- **Migration strategy:**
  - Legacy and v1 paths may coexist; migrate intentionally and incrementally.
  - Preserve behavior unless change is intentional and documented.

## 4) Cross-Cutting Quality Standards

- **Clarity:**
  - State assumptions and constraints explicitly.
- **Traceability:**
  - Include file-level summaries and commands used for validation.
- **Reliability:**
  - Validate changed behavior with tests/checks where feasible.
  - If environment blocks a check, report the limitation clearly.
  - For backend verification, use the isolated Docker test lane: `TEST-docker-lane` in `backend-standards` holds the commands and what never to run tests against.
  - Setting up a fresh worktree, sandbox limits (`spawn EPERM`, a Vitest browser run that exits 0 after one file) and the other known local traps: `docs/agents/local-environment.md`. Treat those as environment limitations to report, not product bugs to "fix" inside unrelated work.
- **Safety:**
  - Do not silently alter contracts or conventions.
  - Highlight behavior-impacting changes and rollout implications.

## 5) Prompting Guidance (All Domains)

- **For planning tasks:**
  - Include scope, non-goals, required format, and acceptance criteria.
  - Request discovery summary before proposed implementation steps.
- **For implementation tasks:**
  - Specify target modules/files, constraints, and validation expectations.
  - Ask for “must-do now” vs “follow-up” recommendations when refactoring.

## 6) Domain-Specific Instruction Files

- Backend rules live in: `processor-api/AGENTS.md`
- Frontend rules live in: `client/AGENTS.md`
- Live backend deployment and worker behavior may involve Render, GitHub Actions, the worker runtime, and Upstash Redis together; keep root deployment context in mind when editing backend infrastructure or queue-related code.

When touching files under either subtree, treat the scoped AGENTS file there as the primary implementation guide.

## 7) Agent Workflow

The full map (which skill to use when, the other ways in, context hygiene) is `docs/agents/workflow.md`. The rules:

- **Path:** issue with numbered acceptance criteria (`write-issue`) → build one slice at a time (`tdd`) → self-review (`review-branch`) → PR into `develop` (`create-pull-request`) → optional review record on the PR (`post-review-to-pr`) → answer review comments (`address-pr-review`).
- **Acceptance criteria are mandatory.** Every PR references at least one issue (`Refs #N`), and every referenced issue has an `## Acceptance criteria` checklist. CI enforces both.
- **Review findings** are labelled `[Type · Criticality]`:
  - Type: `Spec` (measured against an acceptance criterion), `Standards` (measured against a documented repo rule), `Judgement` (no written rule; the reasoning is stated).
  - Criticality: `Critical` (blocks the merge), `Warning` (fix now, or defer with a linked issue), `Suggestion` (optional).
- **Commits:** one per sub-issue.
  - First line: `<Stable ID>: <outcome>`, for example `HARNESS-03: remove finished migration skills`.
  - Body: `Refs #N`. Never `Closes`: PRs into `develop` do not auto-close issues, so close them by hand after merge.
  - No attribution trailers or footers.
- **Follow-ups** found mid-work become separate `needs-triage` issues, never extra changes on the current branch.
- **Skills live in `.claude/skills/`** for Claude Code. `.codex/skills/` is a generated mirror for Codex: edit `.claude/skills/`, then run `scripts/sync-agent-skills.sh`.
- **Precedence:**
  - These `AGENTS.md` files win over vendor and plugin skills (Laravel Boost, Matt Pocock's skills, Vercel's).
  - A skill's `SKILL.md` is canonical for that skill's behaviour.
- **Backend conventions:**
  - Always-on Laravel conventions live in `processor-api/.ai/guidelines/`.
  - Laravel Boost copies them into `processor-api/AGENTS.md`.

## Agent skills

### Issue tracker

GitHub is the main issue tracker for this repo. See `docs/agents/issue-tracker.md`.

### Triage labels

Use the default triage label vocabulary unless the repo's GitHub labels are changed later. See `docs/agents/triage-labels.md`.

### Domain docs

Use a single-context repo layout. Read the root and scoped `AGENTS.md` files for rules, `CONTEXT.md` for domain vocabulary, and `docs/adr/` for recorded decisions. See `docs/agents/domain.md`.
