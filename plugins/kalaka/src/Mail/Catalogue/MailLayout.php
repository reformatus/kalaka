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
        // Check the two parts the renderer fills separately: a placeholder split across `{{content}}` is not
        // a placeholder in either, and its unclosed `{{` is refused as one.
        $values = new Values();
        foreach (self::partsOf($html) as $part) {
            if (str_contains($part, '{{') && $values->unknownPlaceholders($part, $allowed) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored HTML split at its one `{{content}}`: the part before it and the part after it, filled separately
     * around the already-rendered body.
     *
     * @return array{string, string} the HTML before and after `{{content}}`
     */
    public function parts(): array
    {
        return self::partsOf($this->html);
    }

    /** @return array{string, string} the HTML before and after its first `{{content}}` */
    private static function partsOf(string $html): array
    {
        $at = strpos($html, self::CONTENT);
        if ($at === false) {
            return [$html, ''];
        }

        return [
            substr($html, 0, $at),
            substr($html, $at + strlen(self::CONTENT)),
        ];
    }
}
