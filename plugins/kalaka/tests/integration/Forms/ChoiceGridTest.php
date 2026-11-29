<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\InvalidAnswers;
use Kalaka\Forms\Api\ValueContext;
use Kalaka\Forms\Engine\ChoiceGrid;
use Kalaka\Forms\Engine\FieldMarkup;
use Kalaka\Forms\Engine\LabelFallback;
use Kalaka\Events\PublishEvent;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\Engine\FormPageView;
use Kalaka\Forms\EventFormHost;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Foundation\ObjectCache;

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

    /** A published event with accounts, as `FormPrefillTest` builds one: a form page needs a real event. */
    private function event(): int
    {
        $day = static fn (int $offset): string => Runner::current()->clock()->now()->setTimezone(wp_timezone())
            ->setTime(0, 0)->modify(sprintf('%+d days', $offset))->format('Y-m-d H:i');
        $id = $this->create('Nyári tábor');
        $this->update($id, [
            'name' => 'Nyári tábor',
            'registration_opens_at' => $day(-1),
            'registration_closes_at' => $day(10),
            'starts_at' => $day(30),
            'ends_at' => $day(36),
        ]);
        $this->transition(new PublishEvent(), $id);
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['account_mode' => 'optional'], ['id' => $id]);
        ObjectCache::clear();

        return $id;
    }

    /** The form page's rendered content. */
    private function page(int $formId): string
    {
        return (new FormPage(new PrefillingHost(new EventFormHost(), [])))->html(
            $formId,
            static function (FormPageView $view): void {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the rendered form
                echo $view->content;
            }
        );
    }

    /** @return array<string, mixed> the condition "the key equals this value" */
    private function when(string $key, string $value): array
    {
        return [
            'match' => 'all',
            'items' => [['key' => $key, 'operator' => 'equals', 'value' => $value]],
        ];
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

    /** A second save of content whose rows lost their keys takes the stored ones back: no `pentek_1`. */
    public function testARowKeyMissingAgainTakesBackItsStoredKey(): void
    {
        $content = $this->slotFields() . $this->block('kalaka/choice-grid', [
            'label' => 'Részvétel',
            'options' => self::OPTIONS,
            'rows' => [['label' => 'Péntek'], ['label' => 'Szombat']],
        ]);
        $id = $this->insertForm($content);
        self::assertSame(['pentek', 'szombat'], array_column($this->storedGrid($id)['rows'], 'key'));

        wp_update_post(['ID' => $id, 'post_content' => $content]);

        self::assertSame(['pentek', 'szombat'], array_column($this->storedGrid($id)['rows'], 'key'));
    }

    public function testARowValueOutsideTheSharedOptionsIsRefused(): void
    {
        $definition = $this->definitionOf($this->grid());

        self::assertSame(
            ['friday' => 'Válassz a megadott lehetőségek közül.'],
            $this->errorsOf($definition, [
                'name' => 'Nagy Anna',
                'email' => 'anna@example.org',
                'friday' => 'maybe',
                'saturday' => 'no',
            ])
        );
    }

    public function testARequiredRowInsideABranchThatDoesNotShowIsNotRequired(): void
    {
        $branchGrid = $this->grid(['rows' => [['key' => 'extra', 'label' => 'Extra']]]);
        $content = $this->grid()
            . '<!-- wp:kalaka/if ' . wp_json_encode(['condition' => $this->when('friday', 'yes')]) . ' -->'
            . $branchGrid
            . '<!-- /wp:kalaka/if -->';
        $definition = $this->definitionOf($content);

        $hidden = $this->forms->validate($definition, [
            'name' => 'Nagy Anna',
            'email' => 'anna@example.org',
            'friday' => 'no',
            'saturday' => 'no',
        ]);
        self::assertArrayHasKey('friday', $hidden->stored());

        self::assertSame(
            ['extra' => self::REQUIRED],
            $this->errorsOf($definition, [
                'name' => 'Nagy Anna',
                'email' => 'anna@example.org',
                'friday' => 'yes',
                'saturday' => 'no',
            ])
        );
    }

    public function testAGridInABranchThatDoesNotShowRendersDisabledRadios(): void
    {
        $content = '<!-- wp:kalaka/account /-->' . $this->slotFields() . $this->grid()
            . '<!-- wp:kalaka/if ' . wp_json_encode(['condition' => $this->when('friday', 'yes')]) . ' -->'
            . $this->grid(['rows' => [['key' => 'extra', 'label' => 'Extra']]])
            . '<!-- /wp:kalaka/if -->';
        $id = $this->insertForm($content, ['kalaka_event_id' => $this->event()]);

        $html = $this->page($id);

        self::assertMatchesRegularExpression('/<input[^>]*disabled[^>]*name="extra"/s', $html);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*disabled[^>]*name="friday"/s', $html);
    }

    public function testAGridsEmptyOptionLabelFallsBackToItsParticipantField(): void
    {
        $block = [
            'blockName' => ChoiceGrid::BLOCK_NAME,
            'attrs' => [
                'label' => 'Részvétel',
                'options' => [['value' => 'yes', 'label' => ''], ['value' => 'no', 'label' => 'Nem']],
                'rows' => [['key' => 'friday', 'label' => 'Péntek']],
            ],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ];
        self::assertSame(['friday'], LabelFallback::keys([$block], ['kalaka/choice-field']));

        $filled = LabelFallback::fill([$block], ['kalaka/choice-field'], [
            'friday' => ['title' => 'Részvétel – Péntek', 'options' => ['yes' => 'Jelen leszek']],
        ]);

        self::assertSame('Jelen leszek', $filled[0]['attrs']['options'][0]['label']);
        self::assertSame('Nem', $filled[0]['attrs']['options'][1]['label']);
        self::assertSame('Péntek', $filled[0]['attrs']['rows'][0]['label']);
    }

    /** An editor's empty row (no label, no key) is no field; a keyed row with an empty label stays. */
    public function testAnEmptyRowIsSkippedButAKeyedOneStays(): void
    {
        $definition = $this->definitionOf($this->block('kalaka/choice-grid', [
            'label' => 'Részvétel',
            'options' => self::OPTIONS,
            'rows' => [
                ['label' => '', 'key' => ''],
                ['label' => '', 'key' => 'kept'],
                ['key' => 'friday', 'label' => 'Péntek'],
            ],
        ]));

        self::assertSame(['name', 'email', 'kept', 'friday'], $this->keysOf($definition));
    }

    /** An option's value, once set, is never derived again: only a missing, invalid or repeated one is. */
    public function testAnExistingGridOptionValueIsNeverOverwritten(): void
    {
        $id = $this->insertForm($this->slotFields() . $this->block('kalaka/choice-grid', [
            'label' => 'Részvétel',
            'options' => [
                ['value' => 'alap', 'label' => 'Alap ár'],
                ['label' => 'Gyülekezeti ár'],
            ],
            'rows' => [['label' => 'Péntek']],
        ]));

        $grid = $this->storedGrid($id);
        self::assertSame(['alap', 'gyulekezeti_ar'], array_column($grid['options'], 'value'));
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
        self::assertContains('friday', $definition->triggers);
        self::assertContains(
            'friday',
            $this->forms->availability($definition, ['friday' => 'yes'], new ValueContext())->triggers
        );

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

        self::assertMatchesRegularExpression('/<div class="([^"]*)"/', $html);
        preg_match('/<div class="([^"]*)"/', $html, $wrapper);
        self::assertStringContainsString('kalaka-field', $wrapper[1]);
        self::assertStringContainsString('kalaka-choice-grid', $wrapper[1]);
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
