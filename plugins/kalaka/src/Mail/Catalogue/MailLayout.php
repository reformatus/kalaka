<?php

declare(strict_types=1);

namespace Kalaka\Mail\Catalogue;

use Kalaka\Forms\Api\ValueType;
use Kalaka\Forms\Api\Values;

/**
 * An event's layout: the raw HTML that wraps its mails, with exactly one content placeholder and otherwise
 * only typed `{{key}}` placeholders every mail's context holds (mail.md, "Configuration" and "Content").
 * Inline value spans, bindings and chains are not read in a layout and stay verbatim. Until one is set, it is
 * exactly `{{content}}`. [UNAPPROVED R640]
 */
final class MailLayout
{
    /** The one placeholder of a layout: where the mail's rendered body goes. */
    public const CONTENT = '{{content}}';

    public function __construct(
        public readonly int $eventId,
        public string $html,
        public int $version = 0,
    ) {
    }

    /** Whether the HTML holds the placeholder exactly once. */
    public static function isValid(string $html): bool
    {
        return substr_count($html, self::CONTENT) === 1;
    }

    /**
     * Whether the HTML holds a placeholder besides `{{content}}` whose key `$allowed` does not declare.
     *
     * @param array<string, ValueType> $allowed the layout's keys (`MailValues::layoutTypes()`)
     */
    public static function hasOtherPlaceholder(string $html, array $allowed): bool
    {
        if (!str_contains($html, '{{')) {
            return false;
        }
        // The one exact `{{content}}` is the body's place; any other content spelling stays a placeholder to refuse.
        $rest = str_replace(self::CONTENT, '', $html);

        return (new Values())->unknownPlaceholders($rest, $allowed) !== [];
    }

    /**
     * The stored HTML split at its one `{{content}}`: the part before it and the part after it, filled separately
     * around the already-rendered body.
     *
     * @return array{string, string} the HTML before and after `{{content}}`
     */
    public function parts(): array
    {
        $at = strpos($this->html, self::CONTENT);
        if ($at === false) {
            return [$this->html, ''];
        }

        return [
            substr($this->html, 0, $at),
            substr($this->html, $at + strlen(self::CONTENT)),
        ];
    }
}
