<?php

namespace Drupal\Tests\az_paragraphs\Kernel;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the update that renames Arizona Bootstrap 5.3 brand color classes.
 *
 * @see az_paragraphs_update_1130701()
 */
#[Group('az_paragraphs')]
#[RunTestsInSeparateProcesses]
class AZColorClassUpdateTest extends KernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'az_card',
    'az_core',
    'az_paragraphs',
    'az_ranking',
    'config_filter',
    'config_normalizer',
    'config_provider',
    'config_sync',
    'config_update',
    'content_moderation',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'image',
    'language',
    'media',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
    'workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['content_moderation', 'language']);
    ConfigurableLanguage::createFromLangcode('es')->save();

    $this->createParagraphsType('az_text_background', ['az_text_background_paragraph_behavior']);
    $this->createParagraphsType('az_splitscreen', ['az_split_screen']);
    $this->createParagraphsType('az_link_group', ['az_link_group']);
    $this->createParagraphsType('az_cards', ['az_cards_paragraph_behavior']);
    $this->createParagraphsType('az_rankings', ['az_rankings_paragraph_behavior']);
    // A custom paragraph type with a card field but no Quickstart behaviors.
    $this->createParagraphsType('custom_cards', []);
    $this->createParagraphsType('az_text', []);

    $this->createField('az_cards', 'field_az_cards', 'az_card');
    $this->createField('custom_cards', 'field_az_cards', 'az_card');
    $this->createField('az_rankings', 'field_az_rankings', 'az_ranking');

    $this->container->get('module_handler')->loadInclude('az_paragraphs', 'install');
  }

  /**
   * Tests that color classes in behavior settings are renamed.
   */
  public function testBehaviorSettings() {
    $text_background = $this->createParagraph('az_text_background', [
      'az_text_background_paragraph_behavior' => [
        'text_background_color' => 'text-bg-midnight',
        'text_background_pattern' => 'bg-monsoon-sky-start',
        'text_background_padding' => 'py-5',
      ],
    ]);
    $splitscreen = $this->createParagraph('az_splitscreen', [
      'az_split_screen' => ['bg_color' => 'text-bg-warm-gray'],
    ]);
    $link_group = $this->createParagraph('az_link_group', [
      'az_link_group' => ['button_color' => 'btn-outline-sky'],
    ]);
    $cards = $this->createParagraph('az_cards', [
      'az_cards_paragraph_behavior' => ['card_deck_title_color' => 'text-oasis'],
    ]);
    $rankings = $this->createParagraph('az_rankings', [
      'az_rankings_paragraph_behavior' => ['ranking_deck_title_color' => 'text-oasis'],
    ]);
    $text = $this->createParagraph('az_text', [
      'az_text_background_paragraph_behavior' => ['text_background_color' => 'text-bg-chili'],
    ]);
    $revision_id = $text_background->getRevisionId();

    $this->runUpdate();

    $settings = $this->reload($text_background)->getAllBehaviorSettings();
    $this->assertSame('text-bg-tinta', $settings['az_text_background_paragraph_behavior']['text_background_color']);
    $this->assertSame('bg-monsoon-rain-start', $settings['az_text_background_paragraph_behavior']['text_background_pattern']);
    $this->assertSame('py-5', $settings['az_text_background_paragraph_behavior']['text_background_padding']);
    $this->assertSame('text-bg-caliche', $this->reload($splitscreen)->getAllBehaviorSettings()['az_split_screen']['bg_color']);
    $this->assertSame('btn-outline-rain', $this->reload($link_group)->getAllBehaviorSettings()['az_link_group']['button_color']);
    $this->assertSame('text-arroyo-blue', $this->reload($cards)->getAllBehaviorSettings()['az_cards_paragraph_behavior']['card_deck_title_color']);
    $this->assertSame('text-arroyo-blue', $this->reload($rankings)->getAllBehaviorSettings()['az_rankings_paragraph_behavior']['ranking_deck_title_color']);
    // Paragraph types without these behaviors or fields are not updated.
    $this->assertSame('text-bg-chili', $this->reload($text)->getAllBehaviorSettings()['az_text_background_paragraph_behavior']['text_background_color']);
    // The current revision is updated, rather than a new revision created.
    $this->assertEquals($revision_id, $this->reload($text_background)->getRevisionId());
  }

  /**
   * Tests that color classes in card and ranking fields are renamed.
   */
  public function testFieldValues() {
    $cards = $this->createParagraph('az_cards', [], [
      'field_az_cards' => [
        [
          'title' => 'First card',
          'options' => [
            'class' => 'text-bg-chili',
            'link_style' => 'btn w-100 btn-sky',
            'title_alignment' => 'text-start',
          ],
        ],
        [
          'title' => 'Second card',
          'options' => [
            'class' => 'text-bg-blue',
            'link_style' => 'btn w-100 btn-red',
          ],
        ],
      ],
    ]);
    $custom_cards = $this->createParagraph('custom_cards', [], [
      'field_az_cards' => [
        [
          'title' => 'Custom card',
          'options' => ['class' => 'text-bg-river'],
        ],
      ],
    ]);
    $rankings = $this->createParagraph('az_rankings', [], [
      'field_az_rankings' => [
        [
          'ranking_heading' => 'First ranking',
          'ranking_font_color' => 'ranking-text-midnight',
          'ranking_link_style' => 'w-100 btn btn-outline-sky mt-2',
          'options' => [
            'class' => 'bg-cool-gray',
            'hover_class' => 'bg-oasis',
            'ranking_type' => 'standard',
          ],
        ],
      ],
    ]);

    $this->runUpdate();

    $items = $this->reload($cards)->get('field_az_cards')->getValue();
    $this->assertSame([
      'class' => 'text-bg-sonoran-red',
      'link_style' => 'btn w-100 btn-rain',
      'title_alignment' => 'text-start',
    ], $items[0]['options']);
    $this->assertSame('First card', $items[0]['title']);
    $this->assertSame([
      'class' => 'text-bg-blue',
      'link_style' => 'btn w-100 btn-red',
    ], $items[1]['options']);
    $this->assertSame('text-bg-shade', $this->reload($custom_cards)->get('field_az_cards')->getValue()[0]['options']['class']);

    $item = $this->reload($rankings)->get('field_az_rankings')->getValue()[0];
    $this->assertSame('ranking-text-tinta', $item['ranking_font_color']);
    $this->assertSame('w-100 btn btn-outline-rain mt-2', $item['ranking_link_style']);
    $this->assertSame([
      'class' => 'bg-cloud',
      'hover_class' => 'bg-arroyo-blue',
      'ranking_type' => 'standard',
    ], $item['options']);
  }

  /**
   * Tests that color classes are renamed in every translation.
   */
  public function testTranslations() {
    $cards = $this->createParagraph('az_cards', [], [
      'field_az_cards' => [
        ['title' => 'Card', 'options' => ['class' => 'text-bg-chili']],
      ],
    ]);
    $cards->addTranslation('es', [
      'field_az_cards' => [
        ['title' => 'Tarjeta', 'options' => ['class' => 'text-bg-bloom']],
      ],
    ])->save();

    $this->runUpdate();

    $cards = $this->reload($cards);
    $this->assertSame('text-bg-sonoran-red', $cards->get('field_az_cards')->getValue()[0]['options']['class']);
    $this->assertSame('text-bg-bougainvillea', $cards->getTranslation('es')->get('field_az_cards')->getValue()[0]['options']['class']);
  }

  /**
   * Tests a page whose draft came from reverting to a draft revision.
   *
   * Reverting to a draft revision makes the draft's copy the paragraph's
   * current revision. The published page uses an older copy, and that copy
   * gets the new class names. The draft's copy keeps the old ones.
   */
  public function testRevertedDraftParagraph(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    // The paragraph field isn't translatable, as on a Quickstart page. With a
    // translatable field, the steps below leave the paragraph's current
    // revision as the published page's copy.
    FieldConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'bundle' => 'page',
      'translatable' => FALSE,
    ])->save();
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');

    $paragraph = Paragraph::create(['type' => 'az_text_background']);
    $paragraph->setAllBehaviorSettings([
      'az_text_background_paragraph_behavior' => ['text_background_color' => 'text-bg-midnight'],
    ]);
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'moderation_state' => 'published',
      'field_main_content' => [$paragraph],
    ]);
    $node->save();
    $published_revision_id = $node->get('field_main_content')->target_revision_id;

    // Save a draft on a clone, as the edit form does
    // (EntityForm::buildEntity()).
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $draft = clone $node_storage->load($node->id());
    $draft_paragraph = $draft->get('field_main_content')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $draft_paragraph);
    $draft_paragraph->setNeedsSave(TRUE);
    $draft->set('moderation_state', 'draft');
    $draft->setNewRevision(TRUE);
    $draft->save();

    // Revert to the draft, as the Revisions tab does.
    $reverted = $node_storage->createRevision($node_storage->loadRevision($draft->getRevisionId()));
    $this->assertInstanceOf(NodeInterface::class, $reverted);
    $reverted->save();
    $draft_revision_id = $reverted->get('field_main_content')->target_revision_id;
    $this->assertNotEquals($published_revision_id, $draft_revision_id);
    $this->assertEquals($draft_revision_id, $this->reload($paragraph)->getRevisionId());

    $sandbox = [];
    $result = az_paragraphs_update_1130701($sandbox);

    $this->assertSame('Renamed Arizona Bootstrap color classes in 1 paragraphs.', (string) $result);
    // The published page still uses its own copy, and the paragraph's current
    // revision is still the draft's copy.
    $node_storage->resetCache([$node->id()]);
    $published = $node_storage->load($node->id());
    $this->assertSame('published', $published->get('moderation_state')->value);
    $this->assertEquals($published_revision_id, $published->get('field_main_content')->target_revision_id);
    $this->assertEquals($draft_revision_id, $this->reload($paragraph)->getRevisionId());
    // The published page's copy has the new class name, and the draft's copy
    // keeps the old one.
    $this->assertSame('text-bg-tinta', $this->loadRevision($published_revision_id)->getAllBehaviorSettings()['az_text_background_paragraph_behavior']['text_background_color']);
    $this->assertSame('text-bg-midnight', $this->loadRevision($draft_revision_id)->getAllBehaviorSettings()['az_text_background_paragraph_behavior']['text_background_color']);
  }

  /**
   * Tests a page whose languages use different revisions of a paragraph.
   *
   * A translatable paragraph field lets each language of the page use its own
   * revision of the paragraph. Both revisions get the new class names, in
   * place, so both pages show them.
   */
  public function testParagraphRevisionPerLanguage(): void {
    [$cards, $english_revision_id, $spanish_revision_id] = $this->createPageWithRevisionPerLanguage();
    $current_revision_id = $this->reload($cards)->getRevisionId();

    $sandbox = [];
    $result = az_paragraphs_update_1130701($sandbox);

    $this->assertSame('Renamed Arizona Bootstrap color classes in 1 paragraphs.', (string) $result);
    // Both pages show the new class names.
    $this->assertSame('text-bg-sonoran-red', $this->getCardClass($english_revision_id, 'en'));
    $this->assertSame('text-bg-bougainvillea', $this->getCardClass($spanish_revision_id, 'es'));
    // Every language of each revision is renamed, not only the language of
    // the page that uses it.
    $this->assertSame('text-bg-sonoran-red', $this->getCardClass($spanish_revision_id, 'en'));
    // The update adds no revision.
    $this->assertEquals($current_revision_id, $this->reload($cards)->getRevisionId());
  }

  /**
   * Tests a paragraph revision that its parent uses but can't be loaded.
   *
   * The update logs a warning for it, and renames the classes in the other
   * revisions that the parent uses. If none of them can be loaded, it renames
   * the classes in the paragraph's current revision.
   *
   * @param string[] $missing
   *   The langcodes of the page whose paragraph revision can't be loaded.
   * @param string[] $expected_classes
   *   The expected card class in the paragraph's current revision, keyed by
   *   langcode.
   */
  #[DataProvider('providerMissingUsedRevision')]
  public function testMissingUsedRevision(array $missing, array $expected_classes): void {
    [$cards, , $spanish_revision_id] = $this->createPageWithRevisionPerLanguage();
    $current_revision_id = $this->reload($cards)->getRevisionId();
    $this->assertEquals($spanish_revision_id, $current_revision_id);
    // Point each language in $missing at its own paragraph revision that
    // doesn't exist.
    $node_id = $this->reload($cards)->get('parent_id')->value;
    $this->assertNotEmpty($node_id);
    foreach ($missing as $delta => $langcode) {
      foreach (['node__field_main_content', 'node_revision__field_main_content'] as $table) {
        \Drupal::database()->update($table)
          ->fields(['field_main_content_target_revision_id' => 999990 + $delta])
          ->condition('entity_id', $node_id)
          ->condition('langcode', $langcode)
          ->execute();
      }
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $used = $this->container->get('az_core.content_field_updater')->getUsedRevisionIds($this->reload($cards));
    foreach ($missing as $delta => $langcode) {
      $this->assertSame(999990 + $delta, $used[$langcode]);
    }
    $logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($logger);

    $sandbox = [];
    $result = az_paragraphs_update_1130701($sandbox);

    $this->assertSame('Renamed Arizona Bootstrap color classes in 1 paragraphs.', (string) $result);
    $warnings = array_filter($logger->records, fn (array $record): bool => str_starts_with((string) $record['message'], 'Could not load revision'));
    $this->assertCount(count($missing), $warnings);
    foreach ($expected_classes as $langcode => $class) {
      $this->assertSame($class, $this->getCardClass($current_revision_id, $langcode));
    }
    $this->assertEquals($current_revision_id, $this->reload($cards)->getRevisionId());
  }

  /**
   * Provides the cases for testMissingUsedRevision().
   *
   * @return array
   *   For each case: the langcodes whose revision can't be loaded, and the
   *   expected card classes in the paragraph's current revision.
   */
  public static function providerMissingUsedRevision(): array {
    return [
      // The Spanish page still uses the current revision, so it is renamed.
      'English revision missing' => [
        ['en'],
        ['en' => 'text-bg-sonoran-red', 'es' => 'text-bg-bougainvillea'],
      ],
      // No revision that the page uses can be loaded, so the update falls
      // back to the paragraph's current revision.
      'both revisions missing' => [
        ['en', 'es'],
        ['en' => 'text-bg-sonoran-red', 'es' => 'text-bg-bougainvillea'],
      ],
    ];
  }

  /**
   * Tests a page that points at a revision of another paragraph.
   *
   * If a page's field item has the paragraph's ID but another paragraph's
   * revision ID, that revision isn't updated as the paragraph's. A warning is
   * logged, and the paragraph's own current revision is updated.
   */
  public function testUsedRevisionOfAnotherParagraph(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
    $cards = Paragraph::create([
      'type' => 'az_cards',
      'field_az_cards' => [
        ['title' => 'Card', 'options' => ['class' => 'text-bg-chili']],
      ],
    ]);
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_main_content' => [$cards],
    ]);
    $node->save();
    $other = Paragraph::create([
      'type' => 'az_cards',
      'field_az_cards' => [
        ['title' => 'Other', 'options' => ['class' => 'text-bg-chili']],
      ],
    ]);
    $other->save();
    foreach (['node__field_main_content', 'node_revision__field_main_content'] as $table) {
      \Drupal::database()->update($table)
        ->fields(['field_main_content_target_revision_id' => $other->getRevisionId()])
        ->condition('entity_id', $node->id())
        ->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($logger);

    $this->runUpdate();

    $this->assertSame('text-bg-sonoran-red', $this->getCardClass($this->reload($cards)->getRevisionId(), 'en'));
    $warnings = array_filter($logger->records, fn (array $record): bool => str_starts_with((string) $record['message'], 'Could not load revision'));
    $this->assertCount(1, $warnings);
  }

  /**
   * Tests a paragraph whose parent has an entity type that no longer exists.
   *
   * For example, the module that provided the parent's entity type was
   * removed. The paragraph is updated in its current revision, with no PHP
   * warnings.
   */
  public function testMissingParentEntityType(): void {
    $splitscreen = $this->createParagraph('az_splitscreen', [
      'az_split_screen' => ['bg_color' => 'text-bg-leaf'],
    ], [
      'parent_type' => 'custom_removed',
      'parent_id' => 1,
      'parent_field_name' => 'field_custom',
    ]);

    $this->runUpdate();

    $this->assertSame('text-bg-saguaro', $this->reload($splitscreen)->getAllBehaviorSettings()['az_split_screen']['bg_color']);
  }

  /**
   * Tests that a missing behavior plugin does not stop the update.
   */
  public function testMissingBehaviorPlugin() {
    // Write the config directly. Saving this paragraph type through the
    // entity API would create the plugin and fail before the update runs.
    $this->config('paragraphs.paragraphs_type.custom_removed')
      ->setData([
        'langcode' => 'en',
        'status' => TRUE,
        'dependencies' => [],
        'id' => 'custom_removed',
        'label' => 'custom_removed',
        'icon_uuid' => NULL,
        'icon_default' => NULL,
        'description' => '',
        'behavior_plugins' => ['az_removed_behavior' => ['enabled' => TRUE]],
      ])
      ->save();
    $splitscreen = $this->createParagraph('az_splitscreen', [
      'az_split_screen' => ['bg_color' => 'text-bg-leaf'],
    ]);

    $this->runUpdate();

    $this->assertSame('text-bg-saguaro', $this->reload($splitscreen)->getAllBehaviorSettings()['az_split_screen']['bg_color']);
  }

  /**
   * Tests that the update processes paragraphs in batches.
   */
  public function testBatches() {
    $paragraphs = [];
    for ($i = 0; $i < 30; $i++) {
      $paragraphs[] = $this->createParagraph('az_splitscreen', [
        'az_split_screen' => ['bg_color' => 'text-bg-leaf'],
      ]);
    }

    $sandbox = [];
    az_paragraphs_update_1130701($sandbox);
    $this->assertLessThan(1, $sandbox['#finished']);
    $result = az_paragraphs_update_1130701($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    $this->assertSame('Renamed Arizona Bootstrap color classes in 30 paragraphs.', (string) $result);

    foreach ($paragraphs as $paragraph) {
      $this->assertSame('text-bg-saguaro', $this->reload($paragraph)->getAllBehaviorSettings()['az_split_screen']['bg_color']);
    }
  }

  /**
   * Tests that the update finishes when there is nothing to update.
   */
  public function testNoParagraphs() {
    $sandbox = [];
    $result = az_paragraphs_update_1130701($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    $this->assertSame('Renamed Arizona Bootstrap color classes in 0 paragraphs.', (string) $result);
  }

  /**
   * Creates a page whose English and Spanish use different paragraph revisions.
   *
   * The page's paragraph field is translatable. Spanish is added in a second
   * save, as the translation form does. The English page keeps the first
   * revision of the paragraph, which has no Spanish. The Spanish page uses a
   * new revision, which has both languages and is the paragraph's current
   * revision.
   *
   * @return array
   *   The cards paragraph, the revision ID that the English page uses, and the
   *   revision ID that the Spanish page uses.
   */
  protected function createPageWithRevisionPerLanguage(): array {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_main_content',
      'entity_type' => 'node',
      'bundle' => 'page',
      'translatable' => TRUE,
    ])->save();

    $cards = Paragraph::create([
      'type' => 'az_cards',
      'field_az_cards' => [
        ['title' => 'Card', 'options' => ['class' => 'text-bg-chili']],
      ],
    ]);
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_main_content' => [$cards],
    ]);
    $node->save();

    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node_storage->resetCache([$node->id()]);
    $node = $node_storage->load($node->id());
    $translation = $node->addTranslation('es', [
      'title' => 'Pagina',
      'field_main_content' => $node->get('field_main_content')->getValue(),
    ]);
    $paragraph = $translation->get('field_main_content')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
    $paragraph->addTranslation('es', [
      'field_az_cards' => [
        ['title' => 'Tarjeta', 'options' => ['class' => 'text-bg-bloom']],
      ],
    ]);
    $paragraph->setNeedsSave(TRUE);
    $translation->setNewRevision(TRUE);
    $translation->save();

    $node_storage->resetCache([$node->id()]);
    $node = $node_storage->load($node->id());
    $english_revision_id = $node->get('field_main_content')->target_revision_id;
    $spanish_revision_id = $node->getTranslation('es')->get('field_main_content')->target_revision_id;
    $this->assertNotEquals($english_revision_id, $spanish_revision_id);
    return [$cards, $english_revision_id, $spanish_revision_id];
  }

  /**
   * Returns the class of the first card in one language of a revision.
   *
   * @param int|string $revision_id
   *   The paragraph revision ID.
   * @param string $langcode
   *   The langcode.
   *
   * @return string
   *   The card's class.
   */
  protected function getCardClass($revision_id, string $langcode): string {
    return $this->loadRevision($revision_id)->getTranslation($langcode)->get('field_az_cards')->getValue()[0]['options']['class'];
  }

  /**
   * Runs the update until it finishes.
   */
  protected function runUpdate(): void {
    $sandbox = [];
    do {
      az_paragraphs_update_1130701($sandbox);
    } while ($sandbox['#finished'] < 1);
  }

  /**
   * Creates a paragraph type with the given behavior plugins enabled.
   *
   * @param string $id
   *   The paragraph type ID.
   * @param string[] $behavior_plugins
   *   The IDs of the behavior plugins to enable.
   */
  protected function createParagraphsType(string $id, array $behavior_plugins): void {
    $behaviors = [];
    foreach ($behavior_plugins as $plugin_id) {
      $behaviors[$plugin_id] = ['enabled' => TRUE];
    }
    ParagraphsType::create([
      'id' => $id,
      'label' => $id,
      'behavior_plugins' => $behaviors,
    ])->save();
  }

  /**
   * Adds a translatable, multi-value field to a paragraph type.
   *
   * @param string $bundle
   *   The paragraph type ID.
   * @param string $field_name
   *   The field name.
   * @param string $type
   *   The field type.
   */
  protected function createField(string $bundle, string $field_name, string $type): void {
    if (!FieldStorageConfig::loadByName('paragraph', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'paragraph',
        'type' => $type,
        'cardinality' => -1,
      ])->save();
    }
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'paragraph',
      'bundle' => $bundle,
      'translatable' => TRUE,
    ])->save();
  }

  /**
   * Creates and saves a paragraph.
   *
   * @param string $bundle
   *   The paragraph type ID.
   * @param array $behavior_settings
   *   The behavior settings, keyed by behavior plugin ID.
   * @param array $values
   *   Other field values.
   *
   * @return \Drupal\paragraphs\ParagraphInterface
   *   The saved paragraph.
   */
  protected function createParagraph(string $bundle, array $behavior_settings, array $values = []): ParagraphInterface {
    $paragraph = Paragraph::create(['type' => $bundle] + $values);
    $paragraph->setAllBehaviorSettings($behavior_settings);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Loads a fresh copy of a paragraph from storage.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The paragraph.
   *
   * @return \Drupal\paragraphs\ParagraphInterface
   *   The reloaded paragraph.
   */
  protected function reload(ParagraphInterface $paragraph): ParagraphInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    return $storage->load($paragraph->id());
  }

  /**
   * Loads a paragraph revision.
   *
   * @param int|string $revision_id
   *   The revision ID.
   *
   * @return \Drupal\paragraphs\ParagraphInterface
   *   The paragraph revision.
   */
  protected function loadRevision($revision_id): ParagraphInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache();
    $revision = $storage->loadRevision($revision_id);
    $this->assertInstanceOf(ParagraphInterface::class, $revision);
    return $revision;
  }

}
