# How webhooks are handled, and why

A webhook is the provider telling us that money moved. It is the only account of a payment that
does not depend on the payer's browser coming back, so it has to be right even when it arrives
twice, arrives late, arrives forged, or arrives while the provider's API is down.

```text
POST /webhooks/{provider}
  1. Body over 64 KB?                      413, nothing read
  2. Signature checked on the raw bytes    401 if wrong, logged without the body
  3. Stored in webhook_events              same bytes again: already stored, not queued again
  4. Answered 200, job queued              the provider stops retrying; we own it now

ProcessWebhookEvent (queue "webhooks", 6 tries over about 80 minutes)
  5. Not a successful charge?              ignored
  6. Ask the provider about the reference  provider down: throw, the queue retries
  7. Settlement                            checks, then records once under a row lock
  8. Receipt                               its own queued job, after the commit
```

## The decisions

**The signature is checked against the raw body.** Parsing and re-encoding JSON can change the
bytes, and then a real event fails its check. Comparison uses `hash_equals`, so the time taken
does not leak how much of a guess was right.

- Paystack: HMAC-SHA512 of the body with the secret key, in `x-paystack-signature`. Test and live
  keys differ, so a test event cannot pass on a live server.
- Flutterwave: `flutterwave-signature` (base64 HMAC-SHA256 with the dashboard's secret hash), or
  the older `verif-hash` header. With no secret hash set, every request is refused.

**The webhook body is never trusted for money.** It only says "look at reference X". The job asks
the provider's API about X, and the amount, currency and status that get recorded come from that
answer. A replayed or altered body cannot change what is recorded.

**Nothing is guessed.** If the provider's answer does not match the checkout we opened (amount,
currency, reference, or a status other than success), nothing is recorded. The event is kept as
`unmatched` with a note in plain words, for a person to look at.

**Each payment is recorded once, held in place three ways:**

1. The exact same delivery is recognised by a unique `(provider, payload_hash)` index and is not
   queued again.
2. Settlement locks the invoice row (`SELECT ... FOR UPDATE`) and looks for a payment with the
   reference before it writes. Workers racing on one invoice wait in turn.
3. A unique `(provider, provider_reference)` index on `payments` refuses a second row even if the
   code above were ever wrong. Settlement catches that error and reports a duplicate.

Eight workers settling the same reference at the same moment against MySQL 8 produced one
payment and seven duplicates.

**Answer first, work later.** Providers treat a slow answer as a failure and send the event
again. The controller only checks, stores and queues, so it answers in milliseconds. The provider
call and the database work happen on the queue, which retries with backoff if the provider is
down.

**Nothing is lost if a worker dies.** An event that is still `received` after ten minutes is
queued again by `webhooks:retry`, which the scheduler runs every ten minutes. Events that used up
every try are marked `failed` with the reason, and are retried with `webhooks:retry --failed`
once the cause is fixed. `WithoutOverlapping` keeps two copies of one event's job from running at
the same time.

**The receipt cannot undo the payment.** The email is its own queued job, sent only after the
settlement transaction commits. A failing mail server delays a receipt; it never rolls back or
repeats a payment.

**An overpayment is recorded, not refused.** Two pay links for one invoice can both be paid. The
money really moved, so both payments are recorded and the event note says by how much the invoice
is overpaid, so someone can decide on a refund or a credit.

**Stored payloads are not kept for ever.** They hold customer details. Settled and ignored events
are pruned after 90 days by `model:prune`. Unmatched and failed events stay until someone deals
with them.

## Also worth doing in production

- Allow only the providers' published webhook IP addresses at the firewall or load balancer, as a
  second check after the signature. The addresses change, so they belong in infrastructure
  settings, not in code.
- Alert when an event is `unmatched` or `failed`. Each one means money that does not add up.
- Settle from the payer's return page as well, through the same `Settlement`, so the invoice
  updates even before the webhook arrives. The exactly-once rules above already allow both paths
  to race.
