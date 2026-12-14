# Ledger

Ledger is lines, payers, balances, organizer-recorded payments, refunds and
corrections
([Core modules](../../../../docs/architecture/modules-and-extensions.md#core-modules)).

## Sections it implements

- money.md: [Ledger](../../../../docs/architecture/money.md#ledger),
  the stored form of [Amounts](../../../../docs/architecture/money.md#amounts),
  the payment facts of [Materializer](../../../../docs/architecture/money.md#materializer)
  ("read from payment lines only").
- foundation.md: the balance of
  [Facts, decisions and computed values](../../../../docs/architecture/foundation.md#facts-decisions-and-computed-values)
  (computed, never stored); the append-only records of
  [Entities, repositories and queries](../../../../docs/architecture/foundation.md#entities-repositories-and-queries);
  the Time and Money rows of [Cross-cutting rules](../../../../docs/architecture/foundation.md#cross-cutting-rules).
- registrations-and-identity.md: the ledger lines of [Attribution and erasure](../../../../docs/architecture/registrations-and-identity.md#attribution-and-erasure).

## Invariants

- The ledger is append-only: a line is inserted once and never updated or
  deleted; every change is a new line with a source reference and an
  idempotency key.
- One ledger per registration: every line belongs to one registration, keyed
  event first, and has a payer; the participant is the default payer.
- A positive amount increases what the payer owes, a negative one decreases
  it; no line is exactly zero. Amounts are `Money`, stored as
  `DECIMAL(26,8)` with their currency.
- An idempotency key is 1–128 characters of `[a-z0-9_:.-]` (lower case, so the
  collation cannot merge two keys) and is recorded once per registration:
  presenting a stored key with the same line writes nothing; with a different
  line it is an error. A duplicate key on a line is never retried (only the
  registration insert's is).
- Balances and totals are computed from the lines and never stored.
- Every line kind declares one side, owed or paid (`LineKind::side()`).
  Payment facts are the lines of the paid side: kinds `payment`, `coupon`, `refund`,
  `manual_payment` and `manual_refund`; `charge` lines are owed, not payment
  facts. Rules never read charge lines for an amount: the Ledger `Api` gives
  them payment facts, read from payment lines only; the one exception is the
  event-wide read of the components with a non-zero charge line, for Pricing's
  blocked check. `Ledger::summaryOf()` (every line)
  and `Ledger::statementOf()` (one payer's lines with their notes) are display
  reads; no rule calls either.
  `chargeTotalsOf()` is the materializer's read of its own lines, and only
  `Pricing\Api\Materializer` calls it (a test checks this).
  `chargedComponentIdsOf()` is the event-wide read of the components with a
  non-zero amount in the fee components' charge lines, summed per registration,
  payer and source, the excepted components left out; only
  `Pricing\Api\BlockedMoney` calls it (a test checks this), excepting the
  registered ones, to notice a component that is not registered now, never to
  compute an amount.
- A payment-fact line carries exactly one time, a UTC instant: `paid_at` on
  `payment`, `coupon` and `refund`; `value_date` on `manual_payment` and
  `manual_refund`, entered as a day and stored as 00:00 of it in the site
  time zone at recording; a correction (a manual row flagged `correction`,
  the owner's ruling 2026-11-19, with no method) has no entered date and
  stores the time it is recorded. A `charge` carries neither.
- The payer kinds are the participant and the kinds modules declare through a `PayerKindSource`
  (`Contributions::payerKindSource()`; `PayerKinds` reads them): a source gives a kind (an ID and a label) and
  says per event whether it applies (`appliesTo(PayerKindInput)`), a plain read that runs inside the record use
  cases, in the admin detail read and in the participant status read (a throw rolls the use case back; in a read it is contained: the kind is
  treated as not applying and logged, as `ThemeAdapters` does), and runs no other code. `PayerKindInput` also
  carries the money settings a preview or an apply proposes, so a source answers under the proposed switch
  (the share, turned on or off in the same file); a plain read carries none. `PayerKinds::of()` passes it on. What the dialog shows is what the server accepts, by one rule (`PayerKinds::payersOf()` lists a
  registration's payers, `mayRecordFor()` tests membership): the participant, the event's applying kinds, and every
  payer that has lines on the registration. A payment, refund, correction, Díj or Kedvezmény is accepted for
  exactly those, judged under the registration's lock, so a payer shown with lines after its kind stops applying
  can still be refunded, corrected, charged and discounted.
- Other modules write and read lines only through `Ledger\Api\Ledger`; only
  Ledger writes its tables.
- A manual charge or discount is a fact in `kalaka_manual_fees`: inserted
  once, never updated except by the erase, which sets its title to null; only
  Ledger writes the table. Its title is free text the registrant sees, so it
  is erased like a note and never reaches the audit. The amount is typed
  positive and the type gives the sign. Nobody writes its `charge` line but
  the materializer.
- Recording a manual charge or discount needs a `registered` registration,
  and marked as completed it writes the fact and the paid entry in one run
  under one audit row; the paid entry is never a correction and nothing links
  the two.
- Recording a manual payment or refund, and the paid entry of a „Díj” or
  „Kedvezmény” ticked „Azonnal befizetve”, decides the "payment recorded" mail in
  the same run (`Mail\Api\ActionMails::lineRecorded()`); a correction, a replay, a
  line of a payer other than the participant and every other use case decide
  none.
- One grant action, `kalaka_record_money`, carries every manual money use
  case: payment, refund, correction, charge and discount.
- `record()` refuses unless the run holds the registration's lock
  (`Context::holdsRegistration()`).
- Ledger lines survive erasure and are kept at least 8 years, so a line holds
  no free text and no personal data: a bank reference, payer note or reason
  lives where erasure can reach it.
- `currency` is `utf8mb4_nopad_bin`: compared exactly.
