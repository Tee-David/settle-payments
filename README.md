# Settle

Invoice payments over Paystack and Flutterwave, built with Laravel 13 and MySQL 8.

A business raises an invoice, sends the customer a signed pay link, and the customer pays on the
provider's own checkout page. The provider's webhook then tells us the money moved, and the
payment is confirmed with the provider and recorded against the invoice exactly once. No card
details ever touch this app. Amounts are stored as whole kobo or cents, so no money passes through
a float.

![CI](https://github.com/Tee-David/settle-payments/actions/workflows/ci.yml/badge.svg)

## How a payment starts

```text
php artisan invoices:create ada@example.com 25000
        │
        ▼
Signed pay link  ──►  GET /pay/{invoice}/{provider}
                        │  checks the signature and that something is still due
                        │  opens a checkout row with our own reference and the amount due
                        ▼
                      Paystack or Flutterwave checkout page
```

- **Pay links are signed URLs** that run out after 7 days. Changing the invoice number or the
  provider in a link breaks the signature.
- **The amount is worked out on the server** from what is still due. It is never read from the
  request.
- **Each checkout gets a reference made on the server** (`INV-…-XXXXXXXXXX`). That reference is
  how a later confirmation from the provider finds its invoice.
- **Paystack works in minor units and Flutterwave in major units.** `App\Payments\Money` is the
  only place that converts between them.

## How a payment is confirmed

```text
Provider  ──►  POST /webhooks/{provider}
                 │  signature and timestamp checked on the raw body, event stored, 200 at once
                 ▼
               queue "webhooks"
                 │  asks the provider about the reference (the body is never trusted for money)
                 │  records the payment once, under a row lock and a unique index
                 │  posts a balanced journal to an append-only ledger
                 ▼
               invoice updated, receipt emailed after commit

Every 15 minutes  payments:reconcile asks the provider about checkouts that never heard back
Every day         ledger:check adds the ledger up from the start and checks it
```

## What makes it safe

| Risk | What stops it | Proved by |
| --- | --- | --- |
| Forged or replayed webhook | HMAC on the raw body, 5-minute timestamp window, no downgrade to the older header | `PaystackSignatureTest` |
| Same webhook twice | Unique payload hash, then a check for the reference | `PaystackWebhookTest` |
| Two workers at once | Invoice row lock and a unique index on the reference | `ConcurrentSettlementTest`: 8 real processes, 1 payment |
| Body says more than was paid | Amount, currency and status re-read from the provider | `PaystackWebhookTest` |
| Provider down | Queue retries with backoff, then `failed` with the reason | `WebhookRetryTest` |
| Webhook never arrives | `payments:reconcile` asks the provider directly | `ReconcileTest` |
| Money history rewritten | Double-entry journals; MySQL triggers refuse UPDATE and DELETE | `LedgerTest` |
| Books drift from payments | `ledger:check` recomputes every balance from the ledger | `LedgerTest`, `ReconcileTest` |

[docs/design.md](docs/design.md) explains each decision, with a sequence diagram.

## Running it

Needs PHP 8.3, Composer and MySQL 8. The ledger migration creates triggers, so with binary logging
on, run `SET GLOBAL log_bin_trust_function_creators = 1;` once as a MySQL admin.

```sh
composer setup                  # install, copy .env, make an app key, migrate
php artisan invoices:create ada@example.com 25000 --name="Ada Obi"
php artisan serve
php artisan queue:work --queue=webhooks,default
```

Set `PAYSTACK_SECRET_KEY`, `PAYSTACK_WEBHOOK_SECRET`, `FLUTTERWAVE_SECRET_KEY` and
`FLUTTERWAVE_WEBHOOK_HASH` in `.env` with test-mode values, and point each provider's webhook URL
at `/webhooks/paystack` or `/webhooks/flutterwave`. A provider with no key is turned off.

## Tests

```sh
php artisan test
```

Tests run on MySQL, not SQLite, so they see the same locking and index behaviour as production. `phpunit.xml` expects a `settle_test` database for a `settle` user; any of the `DB_`
settings can be changed through the environment. Every provider call is faked, and
`Http::preventStrayRequests()` fails any test that forgets to fake one.

CI runs Pint, Larastan at level 8, the tests on MySQL 8.4 and `composer audit` on every push and
pull request.

## Layout

| Path | What is in it |
| --- | --- |
| `app/Payments/` | The `PaymentGateway` interface, one class per provider, `Money`, `Settlement` |
| `app/Ledger/` | The double-entry ledger: accounts, balanced journals, balances |
| `app/Http/Controllers/` | `PayController` (pay links) and `WebhookController` |
| `app/Jobs/ProcessWebhookEvent.php` | Confirms a stored event with the provider and settles it |
| `app/Models/` | `Invoice`, `Checkout`, `Payment`, `WebhookEvent`, `LedgerEntry` |
| `app/Console/Commands/` | `invoices:create`, `webhooks:retry`, `payments:reconcile`, `ledger:check` |
| `docs/design.md` | How money moves through the app, and why |
| `deploy/` | Release script, systemd units and nginx config for a Linux server |
| `.github/workflows/ci.yml` | Tests on every push; deploys `main` once a server is set up |

## Deploying

`main` deploys to a single Ubuntu server over SSH with release folders, an atomic switch, a health
check and an automatic switch back on failure. See [deploy/README.md](deploy/README.md).
