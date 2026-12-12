# Kaláka – Késedelmi díj

The late fee extension plugin (`kalaka-late-fee`, module `late_fee`): an
event's late fee, as [Money](../../docs/architecture/money.md#late-fee) says.
It is not a charge of its own: the setting points at an ordinary consent-type
extra charge, and the plugin adds that charge while a registration reads
`late`, with the charge's amount, label, payer and `shareable` rule.

Table, created by the schema in `Module.php`: `kalaka_late_fee_settings`
(event, the pointed charge key, the tiers that pay it as a JSON list); only
`LateFeeSettingsRepository` writes it. An event without a row has no late fee.

At the module root: `LateFeeRule` (decision kind `late_fee`, states `open`,
`on_time`, `late`, `exempt`), `LateFeeTimeRule` (the time rule `late_fee`),
`LateFeeCaller` (the extra-charge caller, `late_fee:<charge key>`),
`LateFeeJudgement` (the shared judgement and its preview dry run),
`LateFeeSetting`, `LateFeeSettingsRepository`, `LateFeeSettingsInput`, the
proposed settings `ProposedLateFee` and the admin use case `SetLateFee`
(`kalaka/set-late-fee`; full access only). `Api/LateFee.php` holds the plain
read and `propose()` for `Pricing\Api\MoneySettings`.

Entry points: none. The money settings file carries the setting under `components` as
`"late_fee": {"charge": "<charge key>"|null, "tiers": ["<tier key>", …]|null}`,
so `wp kalaka money-settings show`, `preview` and `apply` read, preview and
save it. `charge: null` turns the late fee off; an absent `tiers` means every
tier pays, an empty list none. The apply re-evaluates every open registration,
and the first save judges deadlines that have already passed; its preview
lists each fee that appears or goes.

There is no screen, route or participant text. The code is in `src/LateFee/`
(see its `AGENTS.md`); tests are in `tests/integration/`.
