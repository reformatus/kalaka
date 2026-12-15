<?php

declare(strict_types=1);

namespace Kalaka\Mail\Catalogue;

use Kalaka\Forms\Api\ValueType;
use Kalaka\Forms\Api\Values;

/**
 * An event's layout: the raw HTML that wraps its mails, with exactly one content placeholder and otherwise
 * only placeholders every mail's context holds (mail.md, "Configuration" and "Content"). Until one is set, it
 * is exactly `{{content}}`. [UNAPPROVED R640]
 */
final class MailLayout
{
    /** The one placeholder of a layout: where the mail's rendered body goes. */
    public const CONTENT = '{{content}}';

    /** The prefix of the token that stands in for `{{content}}` while the Forms renderer fills the layout. */
    private const SENTINEL = 'kalaka-content-sentinel';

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
     * The layout HTML with `{{content}}` replaced by a sentinel token, and that token: the Forms renderer fills
     * the layout's own placeholders around it and the already-rendered body is put back in its place.
     *
     * @return array{string, string} the template and its sentinel
     */
    public function template(): array
    {
        $sentinel = self::SENTINEL;
        while (str_contains($this->html, $sentinel)) {
            $sentinel .= '_';
        }

        return [str_replace(self::CONTENT, $sentinel, $this->html), $sentinel];
    }

    /** The rendered layout with the sentinel replaced by the already-rendered body. */
    public static function wrap(string $rendered, string $sentinel, string $body): string
    {
        return str_replace($sentinel, $body, $rendered);
    }
}
