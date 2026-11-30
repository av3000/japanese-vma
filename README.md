# Japanese VMA

Japanese VMA is a Japanese learning platform built as a monorepo with a Laravel backend and a React frontend. It combines reading and study workflows: learners can browse Japanese resources, create and save study lists, publish articles, and interact with community content.

![Application demo 1](./docs/assets/images/jpl-short-1.gif)

![Application demo 2](./docs/assets/images/jpl-short-2.gif)

## Repository Layout

- `client/` contains the React frontend.
- `processor-api/` contains the Laravel API, realtime, and queue-backed backend services.
- `docs/` contains screenshots and project planning artifacts.

For implementation details, start here and then continue into [client/README.md](./client/README.md) or [processor-api/README.md](./processor-api/README.md).

## Product Overview

The platform currently supports:

- browsing articles, kanji, radicals, words, sentences, and catalogues
- creating and editing articles and saved study lists
- user authentication and personal dashboards
- comments, likes, hashtags, and related engagement features
- kanji extraction and other Japanese-language processing workflows
- PDF generation and downloadable study material
- component development through Storybook

## Study Data Sources

Japanese reference data in this project comes from the Electronic Dictionary Research and Development Group datasets, including JMdict, KANJIDIC, JMnedict, and Radkfile. Sentence-oriented content in the product also references community-driven Japanese study material such as Tatoeba-linked examples where supported by the application.

## Architecture At A Glance

### Frontend

The frontend is a route-driven React 19 application built with Vite and TypeScript. It uses React Router for navigation, React Query for most server-state fetching and caching, and Redux Toolkit for some remaining client/global state. Shared providers wrap routing, auth, websockets, Sentry error boundaries, and query state at the app root.

### Backend

The backend is a Laravel 11 modular monolith moving toward a layered structure:

- `app/Http` and `app/Http/v1` handle controllers, requests, and API resources
- `app/Domain` holds domain models, DTOs, value objects, factories, enums, and errors
- `app/Application` contains services, actions, policies, jobs, and repository interfaces
- `app/Infrastructure/Persistence` contains Eloquent-backed repositories, mappers, and persistence models

Every HTTP contract lives in `processor-api/routes/api_v1.php`. `processor-api/routes/api.php` holds only the `api/health` probe plus a retirement ledger per legacy route family, recording each route's v1 replacement. The legacy-to-v1 migration closed with #125; the retained operational and compatibility endpoints are listed in `docs/architecture/deployment-and-runtime.md`.

### Deployment And Runtime

- Pull request and `develop` checks: `Backend checks` (`.github/workflows/backend-ci.yml`) and `Frontend checks` (`.github/workflows/frontend-ci.yml`).
- Production deploys on a push to `master`: `Deploy backend` (`.github/workflows/backend-deploy.yml`) and `Deploy frontend` (`.github/workflows/frontend-deploy.yml`). Each deploy is listed on GitHub's Deployments page under `production-backend` or `production-frontend`.
- Manual production tasks: `Backend production tasks` (`.github/workflows/backend-operations.yml`).
- The live backend web service runs on Render from the GHCR image.
- Production queue workers run separately via Docker Compose; no production worker host is deployed yet (#709).
- Upstash Redis coordinates queue and cache behavior in production.

## Getting Started

### 1. Start the backend

The backend is Docker-first. Detailed instructions live in [processor-api/README.md](./processor-api/README.md), but the shortest path is:

```bash
cd processor-api
cp .env.example .env
docker compose up -d --build
docker compose exec laravel-app composer setup:dev
```

`composer setup:dev` migrates, seeds reference data and sample users, installs Passport, and imports the Japanese dictionary. It is idempotent, so re-run it after any failure.

Backend tests use the dedicated PostgreSQL test lane through `docker compose exec test-runner ...`; see [processor-api/README.md](./processor-api/README.md) for the canonical commands.

Useful backend URLs once running:

- App/API: `http://localhost:8080`
- Health check: `http://localhost:8080/api/health`
- Scramble API docs: `http://localhost:8080/docs/api`

### 2. Start the frontend

The frontend can run natively with Node or inside Docker. Detailed instructions live in [client/README.md](./client/README.md).

Native development:

```bash
cd client
npm install
npm run dev
```

Frontend Docker development:

```bash
cd client
docker compose up -d --build
```

Useful frontend URLs once running:

- App: `http://localhost:3000`
- Storybook: `http://localhost:6006`

## Recommended Commands

### Frontend

```bash
cd client
npm run dev
npm run typecheck
npm run test
npm run build
npm run storybook
```

### Backend

```bash
cd processor-api
docker compose up -d --build
docker compose up -d db-test test-runner
docker compose exec test-runner composer test -- tests/Feature/OperationalRoutesTest.php
./format-changed.ps1
docker compose exec laravel-app vendor/bin/phpstan analyse app
docker compose exec laravel-app php artisan route:list
docker compose logs -f webserver
```

`format-changed.ps1` (or `format-changed.sh`) runs Pint over the PHP files your branch changed, matching what CI checks. Run it before pushing; see [processor-api/README.md](./processor-api/README.md) for why `composer format` does not work inside the containers.

## Orval API Client

After making changes on backend related to api, the scramble auto type detection will run and generate new live `api.json`.

Then, to have the latest changes on the frontend run `npm run orval:live`.

## Documentation Map

- [client/README.md](./client/README.md) explains frontend structure, setup, and commands.
- [processor-api/README.md](./processor-api/README.md) explains backend layers, local runtime, and contributor workflows.
- `docs/assets/images/` stores the current product screenshots used in this README.

## Development notes

### Git work trees

Each work tree must have their own branch, and to avoid git tracking folders put them in .worktrees

```bash
git worktree add -b <worktree-branch> .worktrees/<worktree-folder> <start-point-or-current-branch>
```

Open work tree folder in new IDE.

After development is done in the worktree branch, we can either merge it locally

```bash
git switch <source-branch>
git merge <worktree-branch>
```

or the usual, push to origin and create a PR:

```bash
git push -u origin <worktree-branch>
```

And cleanup

```bash
git worktree remove .worktrees/<worktree-folder>
git branch -d <worktree-branch>
```
