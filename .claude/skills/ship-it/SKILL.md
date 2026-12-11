---
name: ship-it
description: Trigger when the user says "ship it", "commit and pr", "deploy this", or runs "/ship".
---

# Ship It: Commit, Push, and PR Workflow

Merging to `main` deploys to production (`.github/workflows/deploy.yml`), so
shipping includes checking the diff against what that pipeline does and does
not do. Follow this workflow:

1. **Pre-flight Check**: Run `git status --porcelain`. If the output is empty, tell the user there is nothing to commit and stop.
2. **Branch Management**: Run `git branch --show-current`.
   - On `main`, create a feature branch with a concise, contextual name (e.g. `feat/esewa-payment`, `fix/sidebar-ui`) via `git checkout -b <name>`.
   - Otherwise stay on the current branch.
3. **Read the Changes**: Run `git status` and `git diff` (plus the contents of untracked files). If the changes cover unrelated topics, stage and commit each topic separately; otherwise `git add .`.
4. **Supplier Check**: Query the local `suppliers` table for names and grep the diff and untracked files for them. Any hit must be replaced with a fictional placeholder before committing (see `.ai/rules/general-2.md`).
5. **Local Quality Gate**: CI (`.github/workflows/lint.yml`) runs Pint, Prettier and ESLint on the PR and has no test job, so run these locally first: `vendor/bin/pint --dirty --format agent`, `npx prettier --write <changed files>`, `npx eslint <changed files>`, `npx tsc --noEmit`, and the Pest tests covering the change. Report failures that already exist on `main` as pre-existing instead of hiding them.
6. **Deploy Impact Check**: Walk the diff through the checklist below and collect only the items that need a human or carry a risk. Do not list anything the deploy already does on its own.
7. **Commit**: `git commit -m "<message>"` in the format below.
8. **Push**: `git push -u origin HEAD`.
9. **Create or Update Pull Request**: Run `gh pr view`.
   - If a PR exists, you are done; output a brief success message (and `gh pr edit --body` if the new commits change its deploy notes).
   - If none exists, run `gh pr create --base main --title "<type(scope): short subject>" --body "<body>"`. The body is the change bullets, then a `**Deploy notes:**` section holding the step 6 items only when there are any, then `> **Note:** Merging this PR will trigger the automated deployment pipeline.`

## What the deploy already does (never ask the user to do these)

On every push to `main`, queued one at a time:

- **On the GitHub runner:** `composer install --no-dev`, `npm ci`, `npm run build:ssr` and `npm run build:scanner`. It then verifies that `bootstrap/ssr/ssr.js` exists and that the scanner bundle runs without `node_modules`.
- **Preflight:** runs Composer's platform check with the server's PHP, and refuses to deploy if the server's `public/.htaccess` has a cPanel PHP handler block the repo lacks.
- **Ship:** `php artisan down`, then `rsync --delete` of the workspace. Only `.git`, `.github`, `.env`, `node_modules`, `tests` and `storage/` are excluded.
- **Post-deploy:** storage dirs and `storage:link`, `optimize:clear`, **`migrate --force`**, `products:generate-thumbnails`, config/route/view/event cache, `queue:restart`, `telegram:set-webhook`, **`scripts/ssr-server.sh restart`**, then `php artisan up` (always, even on failure).
- **Smoke test:** `/up` must answer, and `/` must contain `data-server-rendered`.

So migrations, cache rebuilds, the queue restart and the SSR restart are automatic. Nothing is ever built or installed on the server, so never tell the user to run `npm` or `composer` there.

## Deploy impact checklist

Flag an item in the PR's deploy notes (and tell the user) only when the diff touches it:

| Diff touches | Risk | What to do |
| --- | --- | --- |
| A new key in `.env.example` or `config/*` reading a new `env()` | `.env` is excluded from rsync, so production never gets the key | Note the key and its production value as a manual step |
| `package.json` `dependencies` | Vite externalises dependencies unless `ssr.noExternal: true` stays in `vite.config.ts`; an externalised import crashes SSR with `ERR_MODULE_NOT_FOUND` on a green deploy | Confirm `noExternal` is intact; run `npm run build:ssr` and the no-`node_modules` health check from the `ssr-shared-hosting` skill |
| `resources/js/ssr.tsx` or `resources/js/app.tsx` | The two must render the same tree, or React throws #418 and discards SSR on every page | Verify both entries changed together |
| A new guest-reachable page or route | It may render client-side only, silently | Add a case to `tests/Feature/SsrGuestRenderTest.php`; decide whether it belongs in `CacheGuestPagesAtEdge::CACHEABLE_ROUTES` |
| `CacheGuestPagesAtEdge`, `resources/js/lib/csrf.ts`, cookies or session config | Can serve one visitor's page or session to another, or 419 every first write | Call it out for careful review |
| Server-only files, scripts or configs expected to persist outside `storage/` | `rsync --delete` removes anything not in the repo | Commit them, or keep them outside the app root |
| `public/.htaccess` | The deploy preflight refuses to run if the cPanel handler block goes missing | Keep the `php -- BEGIN cPanel-generated handler` block |
| `composer.json` PHP version or `ext-*` | The server preflight fails and the deploy stops before rsync | Note that the server's PHP must be upgraded in cPanel first |
| `scripts/ssr-server.sh`, `scripts/scheduler.sh` or new scheduled work needing Node/PHP | cPanel cron has a minimal `PATH` | Interpreters must be resolved explicitly (`NODE_BIN`, `PHP_BIN`, `TELEGRAM_SCANNER_NODE_BIN`); cron entries live in cPanel, not the repo |
| Migrations that drop, rename or retype columns, or backfill large tables | `migrate --force` runs unattended during maintenance mode | Call out data loss or long locks; check that index names stay under 64 chars for MySQL |
| A one-off artisan command the change depends on (e.g. a reset or backfill) | The deploy does not run it | List it as a post-merge manual step |
| New cron jobs or Cloudflare rules | They live outside the repo | List them as manual setup |

If nothing matches, the PR body needs no deploy notes.

## After merge

If the user asks how the deploy went: a smoke-test 403 with `Cf-Mitigated: challenge` is Cloudflare, not the app. A page without `data-server-rendered` means SSR fell back to client-side rendering. Diagnose it with the `ssr-shared-hosting` skill.

## Commit Message Rules
Format:

    type(scope): short subject

    - bullet of what changed
    - bullet of why

- **Types**: Use one of `feat`, `fix`, `refactor`, `chore`, `docs`, `style`, `test`.
- **Scope**: Keep scopes relevant to the architecture (e.g., `ui`, `api`, `deps`, `auth`, `seo`, `admin`, `ssr`, `deploy`).
- **Subject**: Must be under 60 characters and in the imperative mood (e.g., "add eSewa QR", not "added eSewa QR").
- **Body bullets**: Mandatory if the code change spans multiple files or complex logic.
- **NEVER** include a Co-Authored-By trailer.
- **NEVER** name a supplier or its bot (display name, bot username, handle) in the commit message, branch name, PR title or PR body. Say "a supplier" or "a supplier bot" instead.
