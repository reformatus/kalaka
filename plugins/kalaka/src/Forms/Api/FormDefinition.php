<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

/**
 * The fields of one version of a form, in document order, with its chains in order of their numbers
 * and the triggers: the field keys any condition of the form reads, in document order. A change of
 * a trigger's answer can change what the form shows (S12 re-renders on it).
 */
final readonly class FormDefinition
{
    /**
     * @param list<FormField> $fields
     * @param list<FormChain> $chains
     * @param list<string> $triggers
     * @param list<PageDefinition> $pages the pages in order of their numbers; none
     *     for a form without pages (one page)
     * @param AccountPlace|null $account where the form's account block sits; null when it has none
     * @param bool $pricePreview whether the form holds the price preview block (S75)
     */
    public function __construct(
        public int $formId,
        public int $version,
        public array $fields,
        public array $chains = [],
        public array $triggers = [],
        public array $pages = [],
        public ?AccountPlace $account = null,
        public bool $pricePreview = false,
    ) {
    }

    /**
     * The chains that are not answer-driven (N11): their conditions read a key that is not a field of
     * this form (an event value, a held fact; later a link-only field). The page never ships the
     * branches of these that do not show. `account.logged_in` (`SignUp::LOGGED_IN`) counts like an
     * answer: the in-place login changes it, so its chains ship every branch.
     *
     * @return list<int> chain numbers, ascending
     */
    public function withheldChains(): array
    {
        $fields = [SignUp::LOGGED_IN => true];
        foreach ($this->fields as $field) {
            $fields[$field->key] = true;
        }
        $withheld = [];
        foreach ($this->chains as $chain) {
            foreach ($chain->branches as $branch) {
                foreach ($branch->own?->keys() ?? [] as $key) {
                    if (!isset($fields[$key])) {
                        $withheld[] = $chain->number;
                        continue 3;
                    }
                }
            }
        }

        return $withheld;
    }

    public function field(string $key): ?FormField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }
}
