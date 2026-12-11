# Costs to Expect: Cashflow

A lightweight Laravel app for tracking cashflow against the
[Costs to Expect API](https://github.com/costs-to-expect/api) — either
allocated expenses (the `allocated-expense` item type) or general
transactions (the `allocated-transaction` item type).

The app supports multiple independent **resource types** (e.g. "Kids",
"Household"), each backed by whichever of the API item types above you
choose when you create it, switchable from the nav. Each resource type tracks
one or more **resources** — a resource can be anything you're tracking
allocated costs for (children, a project, a side hustle, a small business,
whatever fits). What resources are called in the UI ("Child"/"Children" by
default) is configurable per resource type, from Settings.

Currently in alpha, built for a single family's private use, with a
hard-coded two-user allow-list and no public registration.

## Features

- **Multiple resource types** — create as many as you need, each choosing
  expense tracking or transaction tracking independently, with its own
  resources, categories, default split, reporting periods, and naming.
- **Percentage-based splitting** — record an expense once and share it across
  as many resources as needed by percentage, rather than duplicating it per
  resource.
- **Recurring expenses** — set a monthly cost up once; it is posted
  automatically when you sign in, split the same way every time, with any
  months you missed while away added on their own due dates. Recurring
  templates live in this app's own database — the API has no recurring
  concept.
- **Reporting periods** — define recurring day/month-boundary windows (e.g.
  "6 April → 5 April") and see running totals for the current instance of
  each one, per resource and combined across all resources, alongside an
  all-time total. A switcher on the dashboard and resource pages flips every
  figure between the periods, and each resource's share of the combined
  total is shown as a bar.
- **Default split, categories, and resource naming** — configurable from
  Settings, per resource type, all stored locally and layered on top of the
  API's own data. Categories can be switched off for a resource type, which
  removes the category and subcategory fields from its forms and the labels
  from its lists (anything already tagged is kept); while on, both are
  required.

## Tech stack

- Laravel 12, PHP 8.4+
- Tailwind CSS v4 (compiled via the standalone CLI, no Node/npm — see
  `bin/css`)
- Plain vanilla JavaScript for form interactivity, no build step
- MySQL for local dev and production, SQLite for the automated test suite
- A custom API-backed auth guard — there's no local `users` table; every
  request re-resolves the signed-in user from the API via a bearer token
  cookie

## Requirements

- Docker (app + MySQL run as containers alongside a running Costs to Expect
  API instance)

## Local development

```bash
cp .env.example .env
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
```

Or, if you have PHP available locally rather than through Docker:

```bash
composer setup
```

### Key environment variables

| Variable | Purpose |
|---|---|
| `API_URL` | Base URL of the Costs to Expect API instance |
| `API_DEFAULT_CURRENCY_ID` | Default currency pre-selected on the expense form |
| `APP_ALLOWED_EMAILS` | Comma-separated list of emails allowed to sign in |
| `APP_RESOURCE_TERM` / `APP_RESOURCE_TERM_PLURAL` | Default singular/plural naming for a resource in the UI, before a resource type has its own naming set from Settings |

Resource types themselves aren't configured via `.env` — create and switch
between them from the nav once signed in (each one records which API
resource type / item type it maps to in its own `resource_types` row).

See `.env.example` for the full list.

## Frontend assets

CSS is compiled with the standalone Tailwind CLI:

```bash
bin/css          # one-off build
bin/css --watch  # rebuild on change
```

JavaScript has no build step — files are edited directly under
`public/js/{version}/`. Both asset paths are versioned via
`config/app/version.php`, referenced in views through the shared `$version`
variable.

## Testing

```bash
composer test
```

Runs against SQLite and doesn't need a live API connection (the API is faked)
— it covers local logic such as recurring-expense date math and posting, and
reporting-period window calculation.

## Recurring expenses

Nothing posts on a schedule. When a signed-in user has recurring expenses
due (on sign-in, and on the first page load of each day) a background job
posts every occurrence that has fallen due, oldest first, each on its own due
date, using **that user's** API token, so there is no service token. The token
only lives in the (encrypted) queued job.

Posting an occurrence is safe to retry: the run is claimed before anything is
posted and each item's id is saved as it is created, so a failure part way
through a split carries on from where it stopped rather than duplicating.

### Running the queue

Jobs go through Laravel's queue, so how they run depends on where you are:

- **Locally**, `.env.example` uses `QUEUE_CONNECTION=sync`: the jobs run inline
  when you sign in (so sign-in waits for them), which is the simplest way to
  try it. To mirror production instead, set `QUEUE_CONNECTION=database` and
  run a worker:

  ```bash
  docker compose exec costs.cashflow.app php artisan queue:work
  ```

- **In production**, set `QUEUE_CONNECTION=database` and keep a worker
  running, for example a Forge daemon running
  `php artisan queue:work --sleep=3 --max-time=3600`, and add
  `php artisan queue:restart` to the deploy script so the worker picks up new
  code. Without a worker the jobs are queued and never run.

The scheduler (`php artisan schedule:run` every minute, which is Forge's
Scheduler option) only does housekeeping: each day it prunes finished and
abandoned job batches and failed jobs older than a week. Nothing posts from
it, so recurring expenses work without it, the queue's tables just grow.

### How it behaves

- **Dates are UTC.** An occurrence is due from 00:00 UTC on its day.
- **Short months.** A day a month doesn't have (the 31st in April, the 30th in
  February) posts on the month's last day, and the next month goes back to the
  real day.
- **Start dates in the past** post every month since then straight away, up to
  24 months back. Restoring a disabled template doesn't, it skips what it
  missed and carries on from its next date.
- **At most 24 months per template** are posted in one go, the rest at the
  next sign-in or the first page load of the next day.
- **Editing** changes what hasn't posted yet. Anything already posted, including
  the part of a split that went through before a failure, is left as it is.
  Months that are already due stay due when you change the day of the month:
  the first keeps its date and the ones after it follow the new day. Moving
  the start date to after them drops the ones before it, and with nothing due
  an edit counts from today. Saving an edit that leaves something due (a
  template that was stuck and has just been fixed, say) posts it straight
  away rather than waiting for the next sign-in. Clearing or moving out the
  end date of a template that has ended carries it on from today, the months
  in between aren't posted.
- **A long absence can take a few minutes to catch up**, the API allows 60
  requests a minute. The Recurring page says "Due, posting shortly" until it
  has.

### When posting fails

The Recurring page shows what went wrong next to the template. A problem with
the template itself (a resource or category in it that has been deleted, an
amount the API rejects) stops just that template at the month that failed, so
months never post out of sequence. It is tried again at each sign-in, but
usually needs editing first. A temporary problem (the API down or rate
limiting) is retried a few times with a growing delay, then again at the next
sign-in. A sign-in the API no longer accepts waits for the next sign-in.
Anything unexpected ends up in `php artisan queue:failed`.
