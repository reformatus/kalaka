<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Foundation\Api\Module\AbstractModule;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Module\Schema;

/**
 * The late fee's setting and rule (money.md, "Late fee"): one row per event that has a setting, pointing at an
 * ordinary consent-type extra charge and, optionally, listing the price tiers that pay it. It contributes the
 * charge as a second caller (`Contributions::extraChargeCaller()`), the decision kind `late_fee`
 * (`Contributions::decisionRule()`) and the time rule `late_fee` (`Contributions::timeRule()`). An event without
 * a row has no late fee, no decision and no line.
 */
final class Module extends AbstractModule
{
    /**
     * An event's late fee: the pointed charge's key (null or no row: none) and the tiers that pay it as a JSON
     * list (null: every tier). The amounts are the extra charge's, read as they are now; there is no tariff
     * snapshot. Only `LateFeeSettingsRepository` writes it.
     */
    private const SETTINGS = <<<'SQL'
CREATE TABLE {prefix}kalaka_late_fee_settings (
  event_id bigint(20) unsigned NOT NULL,
  charge_key varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL,
  tiers longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci DEFAULT NULL,
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL;

    public function id(): string
    {
        return 'late_fee';
    }

    /** During 0.x a minor bump of VERSION updates this range in the same change. */
    public function requiresApi(): string
    {
        return '>=0.1 <0.2';
    }

    public function schema(): Schema
    {
        return new Schema(1, [self::SETTINGS]);
    }

    public function contribute(Contributions $to): void
    {
        $settings = new LateFeeSettingsRepository();
        $to->extraChargeCaller(new LateFeeCaller(settings: $settings));
        $to->decisionRule(new LateFeeRule());
        $to->timeRule(new LateFeeTimeRule(settings: $settings));
    }

    public function boot(): void
    {
    }
}
