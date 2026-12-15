<?php

declare(strict_types=1);

namespace Kalaka\Mail\Catalogue;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\UseCase\AdminUseCase;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Mail\Api\ActionMailSettings;
use Kalaka\Mail\Body\MailValues;

/**
 * Sets an event's layout (mail.md, "Configuration": an event-wide layout wraps mails, optional per mail):
 * raw HTML with the placeholder `{{content}}` exactly once and otherwise only typed `{{key}}` placeholders
 * every mail's context holds (`MailValues::layoutTypes()`); spans, bindings and chains are not read; any other
 * save, an empty one included, is refused. It is stored as written, with no sanitising: only full access (and
 * WP-CLI, the system) runs it, trusted like `unfiltered_html`. A new event's layout is exactly `{{content}}`.
 * Audited like every use case. [UNAPPROVED R640, T1562]
 */
final class SetEventMailLayout implements AdminUseCase
{
    // Owner 2026-11-16: the layout is the "levélkeret".
    public const NO_PLACEHOLDER = 'A levélkeretben a {{content}} jelölőnek pontosan egyszer kell szerepelnie.';
    // [UNAPPROVED T1562]
    public const OTHER_PLACEHOLDER = 'A levélkeretben a {{content}} jelölőn kívül csak a minden levélben'
        . ' elérhető értékek (recipient.*, registration.*, event.*) jelölői szerepelhetnek.';

    public function __construct(
        private readonly MailLayoutRepository $layouts = new MailLayoutRepository(),
        private readonly Events $events = new Events(),
        private readonly MailValues $values = new MailValues(),
    ) {
    }

    public static function name(): string
    {
        return 'kalaka/set-event-mail-layout';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'event_id' => ['type' => 'integer', 'minimum' => 1],
                'html' => ['type' => 'string'],
            ],
            'required' => ['event_id', 'html'],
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

    /**
     * @return array<string, mixed> the event's mail settings after the change (`EventMailSettings::toArray()`)
     * @throws NotFound when there is no such event
     * @throws LayoutPlaceholderCount when the HTML does not hold `{{content}}` exactly once
     * @throws LayoutOtherPlaceholder when it holds a typed placeholder outside the layout's allowed keys
     */
    public function execute(array $input, Context $context): array
    {
        $eventId = (int) $input['event_id'];
        $this->events->find($eventId) ?? throw new NotFound();
        $html = (string) $input['html'];
        $context->touch(MailLayoutRepository::subjectOf($eventId));
        if (!MailLayout::isValid($html)) {
            throw new LayoutPlaceholderCount();
        }
        if (MailLayout::hasOtherPlaceholder($html, $this->values->layoutTypes($eventId))) {
            throw new LayoutOtherPlaceholder();
        }

        $layout = $this->layouts->findForUpdate($eventId, $context) ?? new MailLayout($eventId, $html);
        $layout->html = $html;
        $this->layouts->upsert($layout, $context);

        return (new ActionMailSettings(layouts: $this->layouts))->ofEvent($eventId)->toArray();
    }
}
