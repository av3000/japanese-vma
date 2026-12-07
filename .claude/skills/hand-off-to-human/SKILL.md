---
name: hand-off-to-human
description: Hand finished work to the maintainer so they can run and check it themselves: where the code is, what is running on their machine, numbered setup steps, the exact variables and where to set each, and what to check with the expected result. Use at the end of an issue, a slice or a round of fixes that you verified by running the app, and whenever the user asks how to test, run or set up a change locally, or which variables to set where.
---

# Hand off to human

The maintainer repeats your check without reading the transcript. The hand-off is a recipe they follow top to bottom on their own machine: it ends your closing message, or the PR's "How to test" section when they ask for it there. Build it from what you actually ran in this session.

## 1. Collect the facts

Get each fact from a command or a file, not from memory. Done when every item below has a value or "none".

- **Code:** branch, absolute folder path, last commit, pushed or not (`git status -sb`, `git log origin/<branch>..HEAD --oneline`). Also the main checkout's branch: a branch can be checked out in one folder only, so the main checkout often shows something else (another branch, or a detached older commit).
- **Running services:** the folder each container runs from: `docker ps --format '{{.Names}} {{.Label "com.docker.compose.project.working_dir"}}'`. Every dev server, with its port.
- **Changes outside the diff:** copied `.env` files and keys, env values you edited, `.claude/launch.json` entries, rows you created in the local database, tokens you issued (and whether you removed them).
- **Variables:** every env var the change adds, reads or gives a new meaning: diff both `.env.example` files, grep `env(` in changed config, read changed workflow and Docker build args. For each, every place it must be set: `processor-api/.env`, `client/.env`, the hosting service, CI variables.
- **Test data:** the seeded users in `processor-api/database/seeders/` (name the file), and records you created while testing.
- **Checks:** what you ran and its result; what you could not run, and why.

## 2. Write the hand-off

Sections in this order; leave out a section that would be empty.

1. **Status:** one or two lines. What changed, pushed or not, verified or not.
2. **Where the code is:** branch, folder, and the folder Docker runs from right now.
3. **What I changed on your machine:** each item from step 1 with how to undo it.
4. **Setup steps:** numbered, starting from a cold machine (Docker Desktop stopped, nothing running).
   - One command per PowerShell block, with an absolute `cd`, so each copies on its own.
   - Each step ends on the sign it worked, for example "http://localhost:8080/api/health shows `{"ok":true}`".
   - Point to `docs/agents/local-environment.md` for fresh-worktree setup (Passport keys, `npm ci`, the generated client) instead of repeating it.
5. **Variables:** one table per place, with columns name, value, why.
   - Then a "leave unset" list and a "delete after release" list.
   - For a hosting service, name the exact screen (service → Environment).
   - State the order: which values must exist before the deploy.
6. **What to check:** a table with columns check, how (click path or command), expected result.
   - One row per acceptance criterion or fix, plus the regressions most likely to break.
   - Mark the rows you verified yourself.
7. **Found on the way:** bugs outside the change, each offered as its own `needs-triage` issue.
8. **Switch back:** the command that returns Docker and the checkout to normal work.

## Rules

- Plain words and short bullets. Use a table for three or more parallel items.
- Exact values: real ports, paths and variable names. Use a placeholder only for a value you cannot know (a dashboard's outbound IP ranges), and say where to find it.
- Name where a secret lives (the file, the dashboard screen) and leave its value out of the message.
- "Verified" means you saw the result in this session. Everything else reads "not checked, because …".
- When the maintainer wants to test before you push, the hand-off ends with the push still pending. Push once they say so.

## Traps that confuse the maintainer

- **Fixed container names.** `processor-api/docker-compose.yml` pins names such as `laravel_app`, so the last `docker compose up` wins, whichever folder it ran from. Two branches cannot run side by side. Always say which folder the stack runs from now.
- **Seeing a worktree's branch in the main checkout:** `git switch --detach <branch>`, after their own edits there are committed. A detached checkout takes no commits; those go in the worktree.
- **Cookies ignore ports.** Two local apps on `localhost` share cookies, so a session on one can sign the other out.
- **Dev timings are not production timings.** Locally, every request pays a few hundred milliseconds of framework start-up over the Windows bind mount, and the database sits next door. Compare a request's total with its query time before calling anything slow or fast.
