<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\InvalidAnswers;
use Kalaka\Forms\Engine\ChoiceGrid;
use Kalaka\Forms\Engine\FieldMarkup;

/**
 * The choice grid (`kalaka/choice-grid`): a layout only, every row an ordinary single-choice field with its
 * own key, the grid's shared options and required, and the stored type `kalaka/choice-field`.
 */
final class ChoiceGridTest extends FormsTestCase
{
    private const OPTIONS = [
        ['value' => 'yes', 'label' => 'Jelen leszek'],
        ['value' => 'no', 'label' => 'Nem leszek jelen'],
    ];

    private const REQUIRED = 'Ezt a mezőt ki kell töltened.';

    /** @param array<string, mixed> $attributes */
    private function grid(array $attributes = []): string
    {
        return $this->block('kalaka/choice-grid', $attributes + [
            'label' => 'Részvétel',
            'required' => true,
            'options' => self::OPTIONS,
            'rows' => [
                ['key' => 'friday', 'label' => 'Péntek'],
                ['key' => 'saturday', 'label' => 'Szombat'],
            ],
        ]);
    }

    private function definitionOf(string $content): FormDefinition
    {
        return $this->forms->definition($this->readForm($this->insertForm($this->slotFields() . $content)));
    }

    /** @return list<string> */
    private function keysOf(FormDefinition $definition): array
    {
        return array_map(static fn ($field): string => $field->key, $definition->fields);
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, string> the messages of the fields
     */
    private function errorsOf(FormDefinition $definition, array $answers): array
    {
        try {
            $this->forms->validate($definition, $answers);
        } catch (InvalidAnswers $e) {
            return $e->fields;
        }
        self::fail('The answers were accepted.');
    }

    /** @return array<string, mixed> the attributes of the first choice grid in the stored content */
    private function storedGrid(int $id): array
    {
        $post = get_post($id);
        self::assertInstanceOf(\WP_Post::class, $post);
        $found = [];
        $walk = static function (array $blocks) use (&$walk, &$found): void {
            foreach ($blocks as $block) {
                if (($block['blockName'] ?? null) === ChoiceGrid::BLOCK_NAME) {
                    $found[] = $block['attrs'];
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            }
        };
        $walk(parse_blocks($post->post_content));
        self::assertCount(1, $found);

        return $found[0];
    }

    /** @param array<string, mixed> $attributes */
    private function renderGrid(array $attributes = []): string
    {
        return render_block([
            'blockName' => ChoiceGrid::BLOCK_NAME,
            'attrs' => $attributes + [
                'label' => 'Részvétel',
                'required' => true,
                'options' => self::OPTIONS,
                'rows' => [
                    ['key' => 'friday', 'label' => 'Péntek'],
                    ['key' => 'saturday', 'label' => 'Szombat'],
                ],
            ],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
    }

    public function testTheParserExpandsAGridIntoOneChoiceFieldPerRow(): void
    {
        $definition = $this->definitionOf($this->grid());

        self::assertSame(['name', 'email', 'friday', 'saturday'], $this->keysOf($definition));
        $friday = $definition->field('friday');
        self::assertNotNull($friday);
        self::assertSame('kalaka/choice-field', $friday->blockName);
        self::assertSame('Péntek', $friday->label());
        self::assertTrue($friday->isRequired());
        self::assertSame(self::OPTIONS, $friday->attributes['options']);
        self::assertFalse($friday->attributes['multiple']);
    }

    /** An existing form of choice fields alone reads exactly as before: the grid changes nothing for it. */
    public function testAChoiceFieldOnlyFormParsesAsBefore(): void
    {
        $definition = $this->definitionOf(
            $this->field('choice', 'size', ['options' => self::OPTIONS, 'required' => true])
        );

        self::assertSame(['name', 'email', 'size'], $this->keysOf($definition));
        $size = $definition->field('size');
        self::assertNotNull($size);
        self::assertSame('kalaka/choice-field', $size->blockName);
        self::assertSame('size', $size->label());
        self::assertTrue($size->isRequired());
        self::assertSame(self::OPTIONS, $size->attributes['options']);
        self::assertFalse($size->attributes['multiple'] ?? false);
    }

    public function testSavingAGridDeclaresEachRowAsAChoiceParticipantField(): void
    {
        wp_set_current_user($this->fullAccessUser());
        $this->insertChecked($this->slotFields() . $this->grid());

        $byKey = [];
        foreach ((new \Kalaka\ParticipantFields\Api\ParticipantFields())->of(7) as $field) {
            $byKey[$field->key] = $field;
        }
        self::assertArrayHasKey('name', $byKey);
        self::assertArrayHasKey('friday', $byKey);
        self::assertArrayHasKey('saturday', $byKey);
        self::assertArrayNotHasKey('', $byKey);
        self::assertSame('kalaka/choice-field', $byKey['friday']->type);
        self::assertSame('Részvétel – Péntek', $byKey['friday']->title);
    }

    public function testFieldKeysDeriveRowKeysAndSharedOptionValues(): void
    {
        $id = $this->insertForm($this->slotFields() . $this->block('kalaka/choice-grid', [
            'label' => 'Részvétel',
            'options' => [['label' => 'Jelen leszek'], ['label' => 'Nem leszek jelen']],
            'rows' => [
                ['label' => 'Péntek'],
                ['key' => 'szombat', 'label' => 'Szombat'],
            ],
        ]));

        $grid = $this->storedGrid($id);
        self::assertSame(['pentek', 'szombat'], array_column($grid['rows'], 'key'));
        self::assertSame(['jelen_leszek', 'nem_leszek_jelen'], array_column($grid['options'], 'value'));
    }

    public function testASubmitWithOneRequiredRowUnansweredGivesThatRowsErrorOnly(): void
    {
        $definition = $this->definitionOf($this->grid());

        self::assertSame(
            ['saturday' => self::REQUIRED],
            $this->errorsOf($definition, ['name' => 'Nagy Anna', 'email' => 'anna@example.org', 'friday' => 'yes'])
        );
    }

    public function testAConditionOnARowKeyWorks(): void
    {
        $condition = [
            'match' => 'all',
            'items' => [['key' => 'friday', 'operator' => 'equals', 'value' => 'yes']],
        ];
        $content = $this->grid()
            . '<!-- wp:kalaka/if ' . wp_json_encode(['condition' => $condition]) . ' -->'
            . $this->field('text', 'motivation')
            . '<!-- /wp:kalaka/if -->';
        $definition = $this->definitionOf($content);

        $shown = $this->forms->validate($definition, [
            'name' => 'Nagy Anna',
            'email' => 'anna@example.org',
            'friday' => 'yes',
            'saturday' => 'no',
            'motivation' => 'jövök',
        ]);
        self::assertArrayHasKey('motivation', $shown->stored());

        $withheld = $this->forms->validate($definition, [
            'name' => 'Nagy Anna',
            'email' => 'anna@example.org',
            'friday' => 'no',
            'saturday' => 'no',
            'motivation' => 'jövök',
        ]);
        self::assertArrayNotHasKey('motivation', $withheld->stored());
    }

    public function testPrefillOfARowKeyChecksTheRightRadio(): void
    {
        $html = FieldMarkup::withPrefill(['friday' => 'no'], fn (): string => $this->renderGrid());

        self::assertMatchesRegularExpression('/name="friday"\s+value="no"[^>]*checked/s', $html);
        self::assertDoesNotMatchRegularExpression('/name="friday"\s+value="yes"[^>]*checked/s', $html);
        self::assertDoesNotMatchRegularExpression('/name="saturday"\s+value="[^"]+"[^>]*checked/s', $html);
    }

    public function testTheGridRendersATableWithOneRadioGroupPerRow(): void
    {
        $html = $this->renderGrid();

        self::assertStringContainsString('<div class="kalaka-field kalaka-choice-grid">', $html);
        self::assertStringContainsString('<table>', $html);
        self::assertStringContainsString('<legend>Részvétel<span class="kalaka-field__required"', $html);
        self::assertStringContainsString('<th scope="col">Jelen leszek</th>', $html);
        // One radio group per row, one data-kalaka-field on each, two radios in each group.
        self::assertSame(2, substr_count($html, 'data-kalaka-field="'));
        self::assertSame(2, substr_count($html, 'role="radiogroup"'));
        self::assertSame(2, substr_count($html, 'name="friday"'));
        self::assertSame(2, substr_count($html, 'name="saturday"'));
        self::assertStringContainsString('data-kalaka-field="friday"', $html);
        self::assertStringContainsString('aria-label="Péntek: Jelen leszek"', $html);
        self::assertStringContainsString('id="kalaka-field-friday-error"', $html);
        self::assertStringContainsString('id="kalaka-field-saturday-error"', $html);
    }
}
