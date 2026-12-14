<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Events\Api\EventCapacity;
use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\UseCase\AdminUseCase;
use Kalaka\Foundation\Api\UseCase\Context;

/**
 * Saves an event's late fee setting, or turns it off with no charge: a step of a money settings apply
 * (`Pricing\Api\MoneySettings::apply()` with `LateFee::propose()`), which then re-evaluates every open
 * registration. Turning it off deletes the row; the judgements stay, and the caller adds no line while no charge
 * is pointed at. Site-level, like core's fixed price: full access only.
 */
final class SetLateFee implements AdminUseCase
{
    public function __construct(
        private readonly LateFeeSettingsRepository $settings = new LateFeeSettingsRepository(),
        private readonly Events $events = new Events(),
        private readonly LateFeeSettingsInput $input = new LateFeeSettingsInput(),
        private readonly EventCapacity $capacity = new EventCapacity(),
    ) {
    }

    public static function name(): string
    {
        return 'kalaka/set-late-fee';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'event_id' => ['type' => 'integer', 'minimum' => 1],
                'charge' => ['type' => ['string', 'null'], 'pattern' => '^[a-z][a-z0-9_]{0,39}$'],
                'tiers' => [
                    'type' => ['array', 'null'],
                    'maxItems' => LateFeeSettingsInput::MAX_TIERS,
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                ],
            ],
            'required' => ['event_id', 'charge'],
            'additionalProperties' => false,
        ];
    }

    public function action(): ?string
    {
        return null;
    }

    public function event(array $input): ?int
    {
        return null;
    }

    public function targets(array $input): array
    {
        return [];
    }

    public function execute(array $input, Context $context): null
    {
        $eventId = (int) $input['event_id'];
        // The event row first, as SetExtraCharges takes it: a removal of the pointed charge serializes behind
        // this lock, so the validated charge cannot dangle behind a concurrent extras save.
        $this->capacity->lockForRegistration($context, $eventId);
        $this->events->find($eventId) ?? throw new NotFound();
        $setting = $this->input->setting($eventId, [
            'charge' => $input['charge'] ?? null,
            'tiers' => $input['tiers'] ?? null,
        ]);

        $stored = $this->settings->findForUpdate($eventId, $context);
        if ($setting->chargeKey === null) {
            if ($stored !== null) {
                $this->settings->delete($stored, $context);
            }

            return null;
        }
        if ($stored === null) {
            $this->settings->upsert(
                new LateFeeSettingsRecord($eventId, $setting->chargeKey, $setting->tiers),
                $context
            );
        } else {
            $stored->chargeKey = $setting->chargeKey;
            $stored->tiers = $setting->tiers;
            $this->settings->upsert($stored, $context);
        }

        return null;
    }
}
