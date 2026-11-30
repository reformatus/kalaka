<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Forms\Api\ValueContext;
use Kalaka\Forms\Engine\ChoiceParts;
use Kalaka\Forms\Engine\FormEngine;
use Kalaka\Forms\EventFormHost;
use Kalaka\Forms\Module;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Tests\Integration\Foundation\AdminProbe;

/**
 * A field's description and a choice option's description (events-and-forms.md, "Fields"): the form's own
 * text, rendered from its blocks and never stored on the participant field.
 */
final class FieldDescriptionTest extends FormsTestCase
{
    private const EVENT = 7;

    private const TIERS = [
        ['value' => 'korai', 'label' => 'Korai ár'],
        ['value' => 'alap', 'label' => 'Alap ár'],
    ];

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
    public function set_up(): void
    {
        parent::set_up();

        (new Module())->registerMeta();
        $this->runner->run(
            new AdminProbe(static function (array $input, Context $context): void {
                (new ParticipantFields())->declareExtensionField(
                    $context,
                    self::EVENT,
                    'price_tier',
                    'kalaka/choice-field',
                    'Díjkategória',
                    self::TIERS,
                    true,
                    'test_module'
                );
            }),
            [],
            new CliActor(null)
        );
    }

    /** @return array<string, mixed> the first stored block of the type, by name */
    private function storedBlock(int $formId, string $name): array
    {
        $post = get_post($formId);
        self::assertInstanceOf(\WP_Post::class, $post);
        $found = [];
        $walk = static function (array $blocks) use (&$walk, &$found, $name): void {
            foreach ($blocks as $block) {
                if (($block['blockName'] ?? null) === $name) {
                    $found[] = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            }
        };
        $walk(parse_blocks($post->post_content));

        return $found[0] ?? [];
    }

    /** The form's blocks as the page renders them. */
    private function rendered(int $formId): string
    {
        return implode('', array_map(
            static fn (array $block): string => render_block($block),
            $this->forms->blocks($this->readForm($formId))
        ));
    }

    /**
     * Declares an extension's choice field on the event, as an extension's own save does.
     *
     * @param list<array{value: string, label: string}> $options
     */
    private function declareExtensionChoice(string $key, string $title, array $options): void
    {
        $this->runner->run(
            new AdminProbe(static function (array $input, Context $context) use ($key, $title, $options): void {
                (new ParticipantFields())->declareExtensionField(
                    $context,
                    self::EVENT,
                    $key,
                    'kalaka/choice-field',
                    $title,
                    $options,
                    true,
                    'test_module'
                );
            }),
            [],
            new CliActor(null)
        );
    }

    public function testAFormsDescriptionsAreSavedAndThePageRendersThem(): void
    {
        $id = $this->insertChecked($this->slotFields() . $this->block('kalaka/choice-field', [
            'key' => 'size',
            'label' => 'Méret',
            'description' => 'Válaszd a rád illőt.',
            'options' => [
                ['value' => 'kicsi', 'label' => 'Kicsi', 'description' => 'Egy hétre'],
                ['value' => 'nagy', 'label' => 'Nagy', 'description' => 'Két hétre'],
            ],
        ]));

        $stored = $this->storedBlock($id, 'kalaka/choice-field');
        self::assertSame('Válaszd a rád illőt.', $stored['description']);
        self::assertSame('Egy hétre', $stored['options'][0]['description']);

        $html = $this->rendered($id);
        self::assertStringContainsString(
            '<span id="kalaka-field-size-description" class="kalaka-field__description">'
            . 'Válaszd a rád illőt.</span>',
            $html
        );
        self::assertStringContainsString('id="kalaka-field-size-option-kicsi-description"', $html);
        self::assertStringContainsString('Egy hétre', $html);
        self::assertStringContainsString('id="kalaka-field-size-option-nagy-description"', $html);
        self::assertStringContainsString('Két hétre', $html);
    }

    /** The participant field keeps only the title and each option's value and label, never a description. */
    public function testNoDescriptionReachesTheParticipantField(): void
    {
        $this->insertChecked($this->slotFields() . $this->block('kalaka/choice-field', [
            'key' => 'size',
            'label' => 'Méret',
            'description' => 'Válaszd a rád illőt.',
            'options' => [
                ['value' => 'kicsi', 'label' => 'Kicsi', 'description' => 'Egy hétre'],
                ['value' => 'nagy', 'label' => 'Nagy', 'description' => 'Két hétre'],
            ],
        ]));

        $byKey = [];
        foreach ((new ParticipantFields())->of(self::EVENT) as $field) {
            $byKey[$field->key] = $field;
        }
        self::assertArrayHasKey('size', $byKey);
        self::assertSame('Méret', $byKey['size']->title);
        self::assertSame(
            [['value' => 'kicsi', 'label' => 'Kicsi'], ['value' => 'nagy', 'label' => 'Nagy']],
            array_map(
                static fn (array $option): array => ['value' => $option['value'], 'label' => $option['label']],
                $byKey['size']->options
            )
        );
        foreach ($byKey['size']->options as $option) {
            // The participant field's option is its value, its label and whether it is retired; no description.
            self::assertSame(['value', 'label', 'retired'], array_keys($option));
        }
        self::assertArrayNotHasKey('description', $byKey['size']->settings);
    }

    /** An extension's choice: the form offers some of its options and may set its own descriptions on them. */
    public function testAnExtensionChoiceRendersTheFormsDescriptionsAndTheDeclarerKeepsItsOwnTexts(): void
    {
        $id = $this->insertChecked($this->slotFields() . $this->block('kalaka/choice-field', [
            'key' => 'price_tier',
            'label' => 'Díjkategória',
            'description' => 'A díj egy felét a gyülekezeted fizeti.',
            'options' => [
                ['value' => 'korai', 'label' => '44 500 Ft – Megosztott ár', 'description' => 'A díj korábbi ár.'],
                ['value' => 'alap', 'label' => '49 000 Ft – Teljes ár', 'description' => 'A díj teljes összege.'],
            ],
        ]));

        $html = $this->rendered($id);

        self::assertStringContainsString('id="kalaka-field-price_tier-description"', $html);
        self::assertStringContainsString('id="kalaka-field-price_tier-option-korai-description"', $html);
        self::assertStringContainsString('A díj korábbi ár.', $html);
        self::assertStringContainsString('44 500 Ft – Megosztott ár', $html);

        $byKey = [];
        foreach ((new ParticipantFields())->of(self::EVENT) as $field) {
            $byKey[$field->key] = $field;
        }
        self::assertSame(
            [['value' => 'korai', 'label' => 'Korai ár'], ['value' => 'alap', 'label' => 'Alap ár']],
            array_map(
                static fn (array $option): array => ['value' => $option['value'], 'label' => $option['label']],
                $byKey['price_tier']->options
            )
        );
        self::assertArrayNotHasKey('description', $byKey['price_tier']->settings);
    }

    /** A `share_mode` subset: the form sets descriptions on the extension's options, which keep theirs. */
    public function testAShareModeSubsetCarriesTheFormsOptionDescriptions(): void
    {
        $this->declareExtensionChoice('share_mode', 'Gyülekezeti hozzájárulás', [
            ['value' => 'none', 'label' => 'Nem'],
            ['value' => 'shared', 'label' => 'Megosztott'],
            ['value' => 'full', 'label' => 'Teljes'],
        ]);

        $id = $this->insertChecked($this->slotFields() . $this->block('kalaka/choice-field', [
            'key' => 'share_mode',
            'label' => 'Hozzájárulás',
            'options' => [
                [
                    'value' => 'shared',
                    'label' => '44 500 Ft – Megosztott ár',
                    'description' => 'A díj egy részét a küldő közösséged fizeti.',
                ],
                [
                    'value' => 'full',
                    'label' => '49 000 Ft – Teljes ár',
                    'description' => 'A díj teljes összegét te fizeted.',
                ],
            ],
        ]));

        $html = $this->rendered($id);
        self::assertStringContainsString('id="kalaka-field-share_mode-option-shared-description"', $html);
        self::assertStringContainsString('A díj egy részét a küldő közösséged fizeti.', $html);
        self::assertStringContainsString('id="kalaka-field-share_mode-option-full-description"', $html);
        self::assertStringContainsString('A díj teljes összegét te fizeted.', $html);
        // The form's own label, with the label text as the control's accessible name.
        self::assertStringContainsString(
            'aria-labelledby="kalaka-field-share_mode-option-shared-label"',
            $html
        );

        $byKey = [];
        foreach ((new ParticipantFields())->of(self::EVENT) as $field) {
            $byKey[$field->key] = $field;
        }
        self::assertSame(
            [
                ['value' => 'none', 'label' => 'Nem'],
                ['value' => 'shared', 'label' => 'Megosztott'],
                ['value' => 'full', 'label' => 'Teljes'],
            ],
            array_map(
                static fn (array $option): array => ['value' => $option['value'], 'label' => $option['label']],
                $byKey['share_mode']->options
            )
        );
    }

    /** The re-fetch's `parts` render the choice field again; their options keep their descriptions. */
    public function testChoicePartsKeepTheOptionDescriptions(): void
    {
        $condition = [
            'match' => 'all',
            'items' => [['key' => 'track', 'operator' => 'equals', 'value' => 'pro']],
        ];
        $id = $this->insertForm($this->slotFields() . $this->block('kalaka/choice-field', [
            'key' => 'track',
            'label' => 'Sáv',
            'options' => [['value' => 'pro', 'label' => 'PRO'], ['value' => 'ifi', 'label' => 'Ifi']],
        ]) . $this->block('kalaka/choice-field', [
            'key' => 'modules',
            'label' => 'Modulok',
            'multiple' => true,
            'options' => [
                ['value' => 'pro_a', 'label' => 'PRO A', 'description' => 'Haladó csoport', 'condition' => $condition],
                ['value' => 'ifi_a', 'label' => 'Ifi A', 'description' => 'Kezdő csoport'],
            ],
        ]));

        $form = $this->readForm($id);
        $definition = $this->forms->definition($form);
        $availability = $this->forms->availability($definition, ['track' => 'pro'], new ValueContext());
        $parts = (new ChoiceParts(new FormEngine(new EventFormHost())))
            ->of($form, $form->version, $availability, new ValueContext());

        self::assertArrayHasKey('modules', $parts);
        self::assertStringContainsString('id="kalaka-field-modules-option-pro_a-description"', $parts['modules']);
        self::assertStringContainsString('Haladó csoport', $parts['modules']);
        self::assertStringContainsString('id="kalaka-field-modules-option-ifi_a-description"', $parts['modules']);
        self::assertStringContainsString('Kezdő csoport', $parts['modules']);
    }
}
