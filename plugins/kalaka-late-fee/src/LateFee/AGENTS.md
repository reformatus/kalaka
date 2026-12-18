# Late fee

The late fee extension (`kalaka-late-fee`, module `late_fee`): an event's
setting, the `late_fee` decision and time rule, and the ordinary extra charge
it adds when a registration pays after its deadline
([Money](../../../../docs/architecture/money.md#late-fee)). It uses only core's
public API ([Packaging](../../../../docs/architecture/modules-and-extensions.md#packaging)).

## Sections it implements

- money.md: [Late fee](../../../../docs/architecture/money.md#late-fee),
  [Money settings apply](../../../../docs/architecture/money.md#money-settings-apply)
  for its setting, and [Materializer](../../../../docs/architecture/money.md#materializer)
  through the caller Extras composes.
- foundation.md: [Facts, decisions and computed values](../../../../docs/architecture/foundation.md#facts-decisions-and-computed-values),
  the periodic run of [Deferred work](../../../../docs/architecture/foundation.md#deferred-work).
- registrations-and-identity.md: [Status, capacity and waitlist](../../../../docs/architecture/registrations-and-identity.md#status-capacity-and-waitlist)
  only for what leaving and restoring mean to the judgement.

## Invariants

- The setting is one row per event in `kalaka_late_fee_settings`; only
  `LateFeeSettingsRepository` writes it. No row, or no charge key, means no
  late fee for the next evaluation: a registration never judged gets no record
  or line; turning it off leaves the judgements and the grid column, and only
  the line reverses. The pointed key is one of the
  event's consent-type extra charges, without a payer question (nobody may
  answer who pays a charge the system sets); taking that charge out is refused
  (`ChargeRemovalGuard`), and a file that points at nothing valid is refused
  before any write.
- `LateFeeCaller` is the second caller of that extra charge
  (`Extras\Api\ExtraChargeCaller`): it returns the key exactly while the
  judgement reads `late`, and Extras composes the charge under `late_fee`, so
  the line is `late_fee:<charge key>`. No form of the event holds a field for
  that charge; Forms closes such a form and refuses its published save
  (`pointed_charge_field`), and an apply pointing the fee at a held key closes
  it (`refreshBrokenList()`), turning the fee off reopens it. A preview caller judges afresh with the
  proposed setting (`ProposedLateFee`), so a money settings preview shows the
  fee appearing or going and writes nothing.
- The judgement reads facts, payments and core decisions, never charge lines;
  it composes the fee with the late charge left out
  (`FeeComposition::ofExcluding()`) and reuses confirmation's own check with a
  cutoff at the deadline (`ConfirmationRule::onTimeBy()`). The charge is owed
  exactly while the state is `late`.
- `LateFeeRule` is the only writer of its transitions and writes nothing; the
  evaluation records them. It judges when a registration becomes `registered`,
  at its deadline, on a restore or admission, when a payment valued before the
  judged deadline makes it on time, and again on a money settings apply whose
  deadline changed (`DecisionInput::$settingsApplied`). A changed answer or
  event setting alone judges nothing again. Its effective time is the deadline
  it judged; leaving closes it to `open`.
- `LateFeeTimeRule` is named `late_fee` and names the registrations whose
  payment due fell in the run's (`since`, `until`] window, through
  `Registrations::paymentDueBetween()`, free of late-fee terms. An event
  without a setting has no candidates.
- The labels are the owner's: kind „Késedelmi díj”, states „Még nem dőlt el”,
  „Nincs, időben fizetett”, „Van, nem fizetett időben”, „Mentes”; `late` warns,
  `on_time` checks. No other UI text, no screen, no mail.
- The plugin adds no capability and no use case except `kalaka/set-late-fee`,
  the save step of a money settings apply (full access only). Turning it off
  deletes the row only; the judgements stay and the line reverses in the
  apply.
