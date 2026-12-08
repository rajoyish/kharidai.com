---
paths:
  - '**'
---

# General 2

## Never commit real supplier identities
Real suppliers' bot usernames, shop names, contact handles, shop URLs, scan recipes, credentials and scanned bot messages or exports live only in the database (the bot details encrypted) and the admin pages. Never put them in code, tests, factories, seeders, fixtures, skills, docs, commit messages or PR text: use fictional placeholders such as `@example_shop_bot` and "Example Shop". Before committing, grep the diff for the names in the local `suppliers` table; files from `suppliers:explore` or `suppliers:export-batch` belong outside the repo.
