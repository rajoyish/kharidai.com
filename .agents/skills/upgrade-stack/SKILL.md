---
name: upgrade-stack
description: "Upgrades this app's core stack (Laravel, Inertia, React, Vite and their build plugins) to the latest releases without breaking the cPanel shared-hosting deploy or SSR. Activates when the user asks to upgrade, update or bump Laravel, Inertia, React, Vite, @vitejs/plugin-react, laravel-vite-plugin, composer or npm dependencies to the latest version, or mentions 'latest version' of the framework or frontend stack."
---

# Upgrading Laravel + Inertia + React

Every upgrade here ships to cPanel shared hosting where **nothing is built or
installed on the server**. A green build can still take SSR down, so the
upgrade is not done until the checks in "Verify" pass.

## Before touching anything

1. Activate `ssr-shared-hosting` and read `.ai/rules/general.md` (it governs
   `vite.config.ts`). Both describe failures that no build or test catches.
2. Note `git status`. Upgrades only change lockfiles, `composer.json`,
   `package.json`, and config the release notes require. Keep them separate from
   unrelated work in the summary.
3. Back up the lockfiles to the session scratchpad so a failed upgrade can be
   rolled back exactly:
   `composer.lock`, `package.json`, `package-lock.json`.

## Find what is behind

```bash
composer show --direct
composer outdated --direct            # ! = in range, ~ = new major
npm outdated
npm view <package> version            # confirm "latest" for the core packages
```

The core stack is:

| Side | Packages |
| --- | --- |
| PHP | `laravel/framework`, `inertiajs/inertia-laravel`, Laravel first-party packages (`laravel/boost`, `fortify`, `wayfinder`, `socialite`, …), `larastan/larastan` |
| JS | `react`, `react-dom`, `@types/react`, `@types/react-dom`, `@inertiajs/react`, `@inertiajs/vite`, `vite`, `@vitejs/plugin-react`, `laravel-vite-plugin`, `@laravel/vite-plugin-wayfinder` |

A **new major outside the core stack** (Pest, ESLint, TypeScript, lucide-react,
Tailwind plugins, …) is a separate decision. List it in the summary and ask; do
not fold it into a stack upgrade.

## Read the upgrade notes for every major

- Laravel ecosystem: Boost `search-docs` with `packages` scoped, e.g.
  `["upgrade guide", "breaking changes"]`.
- npm packages: `npm view <pkg>@<major> readme` and `npm view <pkg>@<major>
  peerDependencies --json`. New peers must be installed, and removed options
  fail silently or at build time.

Known migration, kept here because it is the shape these breaks take:
**`@vitejs/plugin-react` 6 removed the `babel` option.** The React Compiler now
runs through `@rolldown/plugin-babel` (peers: `@babel/core`,
`@types/babel__core`, `babel-plugin-react-compiler`):

```ts
import babel from '@rolldown/plugin-babel';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
// plugins: [react(), babel({ presets: [reactCompilerPreset()] }), …]
```

Prefer this over `react({ compiler: true })` while the Rust compiler is marked
experimental.

## Upgrade

```bash
composer update --no-interaction          # within constraints; no surprise majors
npm install react@latest react-dom@latest @inertiajs/react@latest \
  @inertiajs/vite@latest laravel-vite-plugin@latest vite@latest \
  @types/react@latest @types/react-dom@latest
npm install -D @vitejs/plugin-react@latest <new peers>
```

- Raise a `composer.json` constraint only for a deliberate major.
- `composer update` runs `boost:update`, which rewrites `CLAUDE.md`,
  `AGENTS.md` and Boost skills under `.claude/skills` and `.agents/skills`.
  That is expected; mention it.
- Build-time tools belong in `devDependencies`. With `ssr.noExternal: true`
  this does not affect the SSR bundle, but keep runtime packages in
  `dependencies`.

## Never change while upgrading

- `ssr.noExternal` in `vite.config.ts` stays `true` for builds.
- PHP and Node versions in `.github/workflows/deploy.yml` (`php-version`,
  `node-version`). Composer bakes the runner's PHP into `platform_check.php`
  and the deploy's preflight refuses to ship if the server's PHP falls short.
  A PHP bump needs the server upgraded first in cPanel → MultiPHP Manager.
- `"php"` in `composer.json` must not exceed what the server runs.
- Do not commit `bootstrap/ssr` or `public/build`, and never suggest running
  `npm` or `composer` on the server.

## Verify (all of it)

```bash
rm -f public/hot                       # a dev leftover makes SSR look broken
npx eslint . && npx tsc --noEmit
npm run build:ssr
grep -l 'react.memo_cache_sentinel' public/build/assets/*.js | wc -l   # >0: React Compiler still runs
php artisan test --compact
php artisan test --compact tests/Feature/SsrGuestRenderTest.php
npx playwright test --reporter=line
```

**The SSR bundle must run without `node_modules`**, as on the server:

```bash
D=<scratchpad>/ssrcheck; rm -rf $D; mkdir -p $D
cp bootstrap/ssr/ssr.js $D/; [ -d bootstrap/ssr/assets ] && cp -r bootstrap/ssr/assets $D/
echo '{"type":"module"}' > $D/package.json
(cd $D && PORT=13799 node ssr.js > ssr.log 2>&1 &)
curl -sS -m 5 http://127.0.0.1:13799/health      # must answer {"status":"OK",…}
grep -oE '^import [^;]* from "[^./][^"]*"' bootstrap/ssr/ssr.js | sort -u   # only Node built-ins
pkill -f 'node ssr.js'
```

**Real SSR with no hydration errors**, against the Flock site:

```bash
php artisan inertia:start-ssr &        # stop afterwards with inertia:stop-ssr
curl -s http://kharidai-com.test/ | grep -c data-server-rendered   # >0
```

Then load `/`, `/digital-products`, `/physical-products`, `/services`, `/blog`
and one real product page (take a `/products/…` link from the home page, not a
raw DB slug, which may be unpublished) in Playwright's Chromium. For each,
confirm `[data-server-rendered="true"]` is present and that no console error
matches `418|423|425|hydrat`.

Known local noise, not upgrade regressions: 403s on `/storage/products/...`
images, and the 12 Pest skips for disabled Fortify features.

Playwright needs port 8000 free and its browser downloaded
(`npx playwright install chromium` after a Playwright bump). If something else
holds port 8000, ask before killing it.

## Roll back

Restore the three backed-up files, then `composer install` and `npm ci`.

## Summary to give the user

Old → new version for each core package, every config change and why, majors
deliberately left out, and the result of each verify step. State plainly
anything not verified. Do not commit unless asked. The deploy ships on push to
`main`.
