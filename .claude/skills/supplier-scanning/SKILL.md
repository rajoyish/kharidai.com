---
name: supplier-scanning
description: Scans a supplier's Telegram bot and prepares an import file (schema version 1) for Admin → Imports. Activates when asked to scan a supplier, write or fix a supplier scan recipe, explore a supplier bot, produce supplier "seeders" or an import batch, or when the user mentions suppliers:scan, suppliers:explore, suppliers:export-batch, telegram:scanner-login, scan recipes or import batches.
---

# Supplier scanning

Supplier catalogs reach the store only through a reviewed **import batch**. A
local agent never writes products, variants or prices to a database directly:
it produces a JSON file, the admin uploads it in **Admin → Imports**, reviews,
and approves. Seeders are not used for supplier data.

## Words and text rules

- A supplier's currency is always **credits**. Never write a coin or token
  name, ticker or "coin" in any text. The importer rewrites coin names anyway;
  do not rely on it.
- `product.description` is **one paragraph**, plain text, under 600
  characters, guest-facing: a pitch of the product's value as an official
  listing would put it. No fulfillment, activation, sourcing, warranty,
  discount or unofficial-route wording (see the `enrich-supplier-export`
  skill's "Guest-facing copy"; the upload refuses it).
- Everything else for the buyer (login steps, activation, redeem codes,
  warranty terms) goes in `variant.hidden_description`, which only logged-in
  buyers see, or in `guide` (created unpublished).
- Never copy supplier secrets (bot username, credentials, recipe) into files,
  commits, issues or chat. They live encrypted on the supplier record.
- Never name a supplier or its bot in commit messages, branch names, PR
  titles or PR bodies, even when the fix came from that supplier. Say "a
  supplier" or "a supplier bot".

## Commands

| Command | Does |
| --- | --- |
| `php artisan telegram:scanner-login` | One-time login of the dedicated scanner account (never a personal account). Interactive. |
| `php artisan suppliers:explore {id} [--recipe=draft.json] [--output=messages.json]` | Dumps the bot's raw messages, for writing a recipe. |
| `php artisan suppliers:scan {id} --dry-run` | Shows what the saved recipe reads. Changes nothing. |
| `php artisan suppliers:export-batch {id} out.json [--from=messages.json] [--partial]` | Writes an import file with TODOs to fill in. |
| `php artisan suppliers:validate-batch file.json [--supplier={id}]` | Checks an enriched file as an upload would; `--supplier` also warns about keys that supplier is not known to list. |
| `php artisan suppliers:scan {id}` | Real scan: applies price and stock changes, raises a batch for new or renamed items. |

The scanner bundle must be built first: `npm run build:scanner`.

Admin → Imports does the same round trip without a terminal: **Export**
queues a dry-run scan that the next `suppliers:scan --due` run performs
(before any scheduled scan, under the same lock; locally run that command
yourself), then offers the file for download. It keeps the last good file
until a newer export succeeds. The page also offers `categories.json`, checks an
enriched file as soon as it is chosen, and uploads it. A dry run never
changes the catalog, but a flood wait still pauses the supplier and an
expired or banned session still switches scanning off.

## Workflow for a new supplier

1. In the supplier's page, set the bot username and switch scanning off.
2. `suppliers:explore {id} --output=messages.json` with a draft recipe holding
   only navigation (`steps`, `pages`, `items`).
3. Write `extract` against those messages; save the recipe in the supplier's
   page (it is validated on save). Check with `suppliers:scan {id} --dry-run`.
4. `suppliers:export-batch {id} batch.json --from=messages.json`, then fill
   every TODO: title, one-paragraph description, type, variant name,
   hidden_description, guide. Keep `key`, `name`, `cost_credits`, `in_stock`
   exactly as exported.
5. The admin uploads `batch.json` in Admin → Imports and decides each item.
6. Switch scanning on. Scheduled scans then keep prices and stock current.

## Recipe

```json
{
  "steps": [{ "send": "/start" }, { "click": "Products|Shop" }],
  "pages": { "next": "Next|➡", "max": 10 },
  "items": { "button": ".", "back": "Back", "max": 50 },
  "extract": {
    "scope": "line",
    "pattern": "^(?<name>.+?)\\s+[-–]\\s+(?<price>[\\d.,]+)",
    "out_of_stock": "sold out|out of stock|❌",
    "key": "name"
  },
  "credits_per_unit": "1"
}
```

- `click`, `next`, `button`, `back` are case-insensitive regexes over button text.
- `items` opens each matching button and reads the reply; omit it when the
  listing itself shows prices.
- `pattern` needs `(?<price>…)`, and `(?<name>…)` unless items are opened by
  button. An optional `(?<stock>…)` narrows where `out_of_stock` looks.
- `scope` is `line` (one item per line of text), `message` (one per message),
  or `buttons` (one per button label, for bots that put "Name — 2.50" on
  the buttons of a listing).
- `key: "button"` keys items by the button's callback data, which survives
  renames; `name` keys by the normalised name. When the data also holds
  something that changes, such as the listing page in `item:<id>:<page>`,
  add `key_pattern` with the stable part in group 1: `"^item:(\\w+):"`.
- Bots often drop the price of a sold-out item. Make the price optional in
  `pattern` and set `out_of_stock`: a priceless line it matches marks a known
  offer out of stock and keeps its last cost; an unknown one is ignored.
- Listings read from buttons cannot be forwarded to the admin bot: Telegram
  drops those buttons from forwards.
- Product descriptions live on each product's own page. Add
  `"details": {"button": "…", "back": "…", "pattern": "…"}` to open them:
  exports and `suppliers:explore` then keep each page whole as the item's
  `supplier_description` (the export file field the agent writes the
  description, hidden description and guide from), and a `(?<name>…)` in
  `details.pattern` starts `product.title` with the uncut name. A
  `(?<description>…)` narrows the text kept. Scheduled scans never open
  product pages. Match only priced buttons: sold-out items are left out of
  the file anyway.

## Scanner session

Each install (local, production) logs in with its own
`telegram:scanner-login`. Telegram logs the account out when one session is
used from two places at once, so a `session.enc` copied from another install
is refused, and runs on one install take turns on a lock.
- Sold-out items are never added to the catalog. A sold-out item that is not
  linked yet is left out of the review batch, and approval refuses to create
  a product or variant from one; it is raised again once a scan sees it back
  in stock. A linked offer that sells out still updates, so the store stops
  selling it.
- A recipe that reads nothing is reported as broken; it never marks the
  catalog empty. Items count as missing only after two full scans without them.

## Import file (schema version 1)

```json
{
  "schema_version": 1,
  "full_catalog": true,
  "items": [{
    "key": "name:netflix 1 month",
    "name": "Netflix 1 Month",
    "cost_credits": "2.04",
    "in_stock": true,
    "product": { "title": "Netflix", "type": "digital", "description": "One paragraph." },
    "variant": { "name": "1 Month", "details": null, "hidden_description": "Steps after purchase…" },
    "guide": { "title": "How to activate", "content": "…" }
  }]
}
```

`full_catalog: true` lets missing linked items be raised as "disappeared";
use `--partial` when the file is a subset.

## Safety on shared hosting

The scanner runs from cron, one supplier per five minutes, capped at 128 MB
and 300 s, with 2–5 s pauses between clicks. Flood waits pause that supplier;
an expired session or banned account turns scanning off and alerts the admin
bot. Do not lower the delays.
