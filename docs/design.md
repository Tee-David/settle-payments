# How money moves through Settle, and why

Payments fail in quiet ways: a webhook arrives twice, two workers handle it at once, a forged
request claims a payment that never happened, the provider is down, or the webhook never arrives
at all. Each of those is handled below by a specific mechanism, and each mechanism has a test.

```mermaid
sequenceDiagram
    autonumber
    participant P as Paystack / Flutterwave
    participant W as POST /webhooks/{provider}
    participant Q as Queue "webhooks"
    participant S as Settlement
    participant DB as MySQL
    P->>W: signed webhook
    W->>W: size limit, signature and timestamp on the raw body
    W->>DB: store event (unique on payload hash)
    W-->>P: 200 in milliseconds
    W->>Q: ProcessWebhookEvent
    Q->>P: verify the reference (the body is never trusted for money)
    Q->>S: provider's own answer
    S->>DB: BEGIN, lock invoice row, check, insert payment, post journal, COMMIT
    S-->>Q: processed, duplicate or unmatched
    Note over Q,DB: receipt queued only after COMMIT
    loop every 15 minutes
        Q->>P: payments:reconcile asks about pending checkouts
    end
```

## 1. Only the provider can start a payment

**Signatures are checked on the raw bytes**, before anything is parsed, with constant-time
comparison (`hash_equals`). Re-encoding JSON can change the bytes and break a real signature.

- **Paystack, current scheme:** `Paystack-Signature: t=<time>,v1=<key id>:<signature>`, an
  HMAC-SHA512 of `"<t>.<body>"` keyed with the webhook signing secret. A timestamp more than five
  minutes from the server clock is refused, so a captured request cannot be replayed later. During
  a secret rotation Paystack sends one `v1` per secret, and either one is enough.
- **No downgrade:** once a signing secret is configured, the older `x-paystack-signature` header
  (no timestamp) is refused, even when it is valid.
- **Flutterwave:** `flutterwave-signature` (base64 HMAC-SHA256 with the dashboard's secret hash) or
  the older `verif-hash`. With no secret hash set, every request is refused.
- **Bounded input:** bodies over 64 KB get a 413 before they are read, and the endpoint is rate
  limited per provider and address. A request that fails its signature is logged without its body.

## 2. The webhook body is never trusted for money

A webhook only says "look at reference X". The job asks the provider's API about X, and the
amount, currency and status that get recorded come from that answer. A replayed or altered body
cannot change what is recorded. If the answer does not match the checkout we opened (amount,
currency, reference, or a status other than success), **nothing is recorded**. The event is kept
as `unmatched` with a plain note, because guessing with money is how books go wrong quietly.

## 3. Each payment is recorded exactly once

Three independent guards, so that no single bug can pay twice:

1. **Same delivery, same row.** The raw body's SHA-256 is unique per provider in
   `webhook_events`, so a redelivery is recognised and not queued again.
2. **Row lock, then check, then write.** `Settlement` opens a transaction, locks the invoice row
   (`SELECT ... FOR UPDATE`), looks for a payment with the reference, and only then inserts.
   Workers racing on one invoice queue up behind the lock instead of reading stale data.
3. **The database has the last word.** A unique `(provider, provider_reference)` index on
   `payments` refuses a second row even if the code above were ever wrong. `Settlement` catches
   that error and reports a duplicate.

This is tested with real concurrency, not a simulation: `ConcurrentSettlementTest` starts eight
separate PHP processes, each with its own MySQL connection, and has them settle the same payment
at the same moment. Exactly one records it and seven report a duplicate, on every CI run.

## 4. A double-entry ledger, append-only at the database level

Every movement of money is a **journal** of two or more lines whose debits equal their credits.

| Event | Debit | Credit |
| --- | --- | --- |
| Invoice raised | Receivable | Revenue |
| Payment settled | Clearing (Paystack or Flutterwave) | Receivable, up to what is owed |
| Overpayment | | Customer credit, for the excess |

- `Ledger::post()` refuses a journal that does not balance and writes all its lines in one insert,
  inside the same transaction as the payment.
- **Nothing is ever updated or deleted.** MySQL triggers refuse `UPDATE` and `DELETE` on
  `ledger_entries`, so no script, console session or future bug can rewrite history; corrections
  are new reversing journals. In production the app's database user should also have only
  `SELECT, INSERT` on that table.
- `invoices.amount_paid` is a convenient cached figure; the ledger is the record. `ledger:check`
  (daily) adds the ledger up from the start and fails if any journal does not balance, if any
  invoice's balance disagrees with its receivable, or if any provider's clearing account disagrees
  with the payments recorded.

## 5. Nothing is lost when something is down

- **Answer first, work later.** Providers treat a slow answer as a failure and send the event
  again (Paystack retries every 3 minutes, then hourly for 72 hours). The controller only checks,
  stores and queues, so it answers in milliseconds.
- **Retries with backoff.** If the provider's API is down, the job throws and is tried six times in
  all over about 80 minutes, then marked `failed` with the reason. `WithoutOverlapping` stops two copies
  of one event's job running at once.
- **Lost jobs are picked up.** `webhooks:retry` (every 10 minutes) queues events still `received`
  after ten minutes. `webhooks:retry --failed` retries failed ones once the cause is fixed.
- **Lost webhooks are found.** `payments:reconcile` (every 15 minutes) asks the provider about every
  checkout from the last 72 hours that is still pending, and settles paid ones through the same
  `Settlement`, so a webhook that arrives later records nothing new.
- **Receipts cannot undo payments.** The email is its own queued job, dispatched only after the
  transaction commits. A failing mail server delays a receipt; it never rolls back or repeats a
  payment.

## 6. Privacy and retention

Stored webhook payloads hold customer details. Settled and ignored events are pruned after 90
days; unmatched and failed events stay until someone deals with them.

## Not done here, and why

- **IP allow-listing** of the providers' webhook addresses belongs at the firewall or load
  balancer, as a second check after the signature. The addresses change, so they stay out of code.
- **Settling from the payer's return page** would update the invoice a few seconds sooner. The
  exactly-once rules already allow it to race the webhook safely; it is left out to keep this
  change focused.
- **Refunds and chargebacks** would be new journals (reversals) on the same ledger.

## Further reading

- Paystack, [Webhooks](https://paystack.com/docs/payments/webhooks/): signature scheme, retries, allow-list
- Stripe, [Designing robust and predictable APIs with idempotency](https://stripe.com/blog/idempotency)
- Brandur Leach, [Implementing Stripe-like idempotency keys in Postgres](https://brandur.org/idempotency-keys)
