<?php

namespace Drupal\Tests\az_core\Kernel;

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
 * Tests AZContentFieldUpdater on paragraphs, with new revisions.
 *
 * @see \Drupal\az_core\AZContentFieldUpdater
 */
#[Group('az_core')]
#[RunTestsInSeparateProcesses]
class AZContentFieldUpdaterTest extends KernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'az_core',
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
    'language',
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
    $this->installConfig(['content_moderation']);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'text', 'label' => 'Text'])->save();
    $this->createField('paragraph', 'text', 'field_text', 'text_long', 1);
    $this->createField('node', 'page', 'field_main_content', 'entity_reference_revisions', -1, ['target_type' => 'paragraph']);
  }

  /**
   * Tests that a paragraph and its page get new revisions.
   */
  public function testParagraph(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $node = $this->reload($node);
    $this->assertSame(2, $this->countRevisions($node));
    $this->assertSame('<p>New text</p>', $this->loadParagraphRevision($node->get('field_main_content')->target_revision_id)->get('field_text')->value);
    $this->assertStringStartsWith('test: Updated child text paragraph ' . $paragraph_id, $node->getRevisionLogMessage());
  }

  /**
   * Tests a page whose draft came from reverting to a draft revision.
   *
   * Reverting to a draft revision makes the draft's copy of the paragraph its
   * current revision. The live page gets the update in its own copy, and the
   * draft's unfinished edit doesn't go live.
   */
  public function testRevertedDraftParagraph(): void {
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage('<p>Old text</p>', ['moderation_state' => 'published']);
    $paragraph_id = $node->get('field_main_content')->target_id;

    // Save a draft on a clone, as the edit form does
    // (EntityForm::buildEntity()).
    $draft = clone $this->reload($node);
    $paragraph = $draft->get('field_main_content')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
    $paragraph->set('field_text', '<p>Old text</p><p>Unfinished edit</p>');
    $paragraph->setNeedsSave(TRUE);
    $draft->set('moderation_state', 'draft');
    $draft->setNewRevision(TRUE);
    $draft->save();

    // Revert to the draft, as the Revisions tab does.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $reverted = $storage->createRevision($this->loadRevision($draft->getRevisionId()));
    $reverted->save();
    $draft_paragraph_revision_id = $reverted->get('field_main_content')->target_revision_id;
    $this->assertEquals($draft_paragraph_revision_id, Paragraph::load($paragraph_id)->getRevisionId());

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $published = $this->reload($node);
    $this->assertSame('published', $published->get('moderation_state')->value);
    $this->assertSame('<p>New text</p>', $this->loadParagraphRevision($published->get('field_main_content')->target_revision_id)->get('field_text')->value);
    // The draft keeps its own copy of the paragraph.
    $draft = $this->loadRevision($reverted->getRevisionId());
    $this->assertSame('draft', $draft->get('moderation_state')->value);
    $this->assertEquals($draft_paragraph_revision_id, $draft->get('field_main_content')->target_revision_id);
    $this->assertSame('<p>Old text</p><p>Unfinished edit</p>', $this->loadParagraphRevision($draft_paragraph_revision_id)->get('field_text')->value);
  }

  /**
   * Tests that a paragraph that only a draft uses is skipped.
   *
   * The draft adds the paragraph, so the published page doesn't use it. The
   * page gets no new revision, and the draft stays its latest revision.
   * Without the skip, the published page gets a new revision that is newer
   * than the draft, and the draft's copy of the paragraph still isn't updated.
   */
  public function testDraftOnlyParagraph(): void {
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage('<p>Old text</p>', ['moderation_state' => 'published']);

    // Save a draft that adds a paragraph, on a clone, as the edit form does
    // (EntityForm::buildEntity()).
    $draft = clone $this->reload($node);
    $draft->get('field_main_content')->appendItem(Paragraph::create([
      'type' => 'text',
      'field_text' => '<p>Old draft text</p>',
    ]));
    $draft->set('moderation_state', 'draft');
    $draft->setNewRevision(TRUE);
    $draft->save();
    $paragraph_id = $draft->get('field_main_content')->get(1)->get('target_id')->getValue();

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(0, $sandbox['updated_count']);
    $this->assertSame(1, $sandbox['skipped']);
    $this->assertSame(2, $this->countRevisions($node));
    $published = $this->reload($node);
    $this->assertSame('published', $published->get('moderation_state')->value);
    $this->assertCount(1, $published->get('field_main_content'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($draft->getRevisionId(), $storage->getLatestRevisionId($node->id()));
    $this->assertSame('<p>Old draft text</p>', Paragraph::load($paragraph_id)->get('field_text')->value);
  }

  /**
   * Tests that a paragraph that a page no longer uses is skipped.
   */
  public function testUnusedParagraph(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;
    $node->set('field_main_content', []);
    $node->setNewRevision(TRUE);
    $node->save();

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(0, $sandbox['updated_count']);
    $this->assertSame(1, $sandbox['skipped']);
    $this->assertSame(2, $this->countRevisions($node));
    $this->assertSame('<p>Old text</p>', Paragraph::load($paragraph_id)->get('field_text')->value);
  }

  /**
   * Tests a translated page whose paragraph field isn't translatable.
   *
   * Both languages of the page use the same revision of the paragraph.
   */
  public function testTranslatedParagraph(): void {
    $this->addSpanish(FALSE);
    $node = $this->createTranslatedPage();

    $sandbox = $this->runUpdate([$node->get('field_main_content')->target_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>New ES</p>', $this->getShownText($node, 'es'));
  }

  /**
   * Tests a page whose languages use different revisions of a paragraph.
   *
   * A translatable paragraph field lets each language of the page use its own
   * revision of the paragraph. Each language gets the update in the revision
   * that it uses, so each page keeps the edits in its language. The
   * paragraph's current revision keeps the languages that it has.
   *
   * @param string[] $edits
   *   The langcodes to edit the paragraph's text in, in order.
   */
  #[DataProvider('providerParagraphRevisionPerLanguage')]
  public function testParagraphRevisionPerLanguage(array $edits): void {
    $this->addSpanish(TRUE);
    $node = $this->createTranslatedPage();
    $paragraph_id = $node->get('field_main_content')->target_id;
    $expected = ['en' => '<p>New EN</p>', 'es' => '<p>New ES</p>'];
    foreach ($edits as $langcode) {
      $this->editParagraph($node, $langcode, '<p>Old ' . strtoupper($langcode) . ', edited</p>');
      $expected[$langcode] = '<p>New ' . strtoupper($langcode) . ', edited</p>';
    }
    $node = $this->reload($node);
    $this->assertNotEquals(
      $node->get('field_main_content')->target_revision_id,
      $node->getTranslation('es')->get('field_main_content')->target_revision_id,
    );
    $langcodes = array_keys(Paragraph::load($paragraph_id)->getTranslationLanguages());

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame($expected['en'], $this->getShownText($node, 'en'));
    $this->assertSame($expected['es'], $this->getShownText($node, 'es'));
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $this->assertSame($langcodes, array_keys(Paragraph::load($paragraph_id)->getTranslationLanguages()));
  }

  /**
   * Provides the edits for testParagraphRevisionPerLanguage().
   *
   * @return array
   *   The langcodes to edit the paragraph's text in, in order.
   */
  public static function providerParagraphRevisionPerLanguage(): array {
    return [
      'no edits' => [[]],
      'Spanish, then English' => [['es', 'en']],
      'English, then Spanish' => [['en', 'es']],
    ];
  }

  /**
   * Tests different revisions per language, after a revert.
   *
   * After the revert of an English edit, neither language of the page uses
   * the paragraph's current revision. The reverted edit doesn't come back, and
   * the Spanish page keeps the Spanish edit.
   */
  public function testRevertedParagraphRevisionPerLanguage(): void {
    $this->addSpanish(TRUE);
    $node = $this->createTranslatedPage();
    $paragraph_id = $node->get('field_main_content')->target_id;
    $this->editParagraph($node, 'es', '<p>Old ES, edited</p>');
    $revision_id = $this->reload($node)->getRevisionId();
    $this->editParagraph($node, 'en', '<p>Old EN, unwanted</p>');

    // Revert the English edit, as the Revisions tab does.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->createRevision($this->loadRevision($revision_id))->save();
    $node = $this->reload($node);
    $used_revision_ids = [
      $node->get('field_main_content')->target_revision_id,
      $node->getTranslation('es')->get('field_main_content')->target_revision_id,
    ];
    $this->assertNotEquals($used_revision_ids[0], $used_revision_ids[1]);
    $this->assertNotContains(Paragraph::load($paragraph_id)->getRevisionId(), $used_revision_ids);

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>New ES, edited</p>', $this->getShownText($node, 'es'));
  }

  /**
   * Tests a paragraph with a language that its page doesn't have.
   *
   * The page is in English only, and the paragraph also has Spanish. After
   * the revert of an English edit, the page doesn't use the paragraph's
   * current revision. Both languages of the paragraph get the update in the
   * revision that the page uses, and the reverted edit doesn't come back.
   */
  public function testParagraphLanguageThatParentLacks(): void {
    $this->addSpanish(TRUE);
    $paragraph = Paragraph::create([
      'type' => 'text',
      'field_text' => '<p>Old EN</p>',
    ]);
    $paragraph->addTranslation('es', ['field_text' => '<p>Old ES</p>']);
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_main_content' => [$paragraph],
    ]);
    $node->save();
    $paragraph_id = $node->get('field_main_content')->target_id;
    $revision_id = $node->getRevisionId();
    $this->editParagraph($node, 'en', '<p>Old EN, unwanted</p>');
    // Revert the English edit, as the Revisions tab does.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->createRevision($this->loadRevision($revision_id))->save();
    $this->assertNotEquals(Paragraph::load($paragraph_id)->getRevisionId(), $this->reload($node)->get('field_main_content')->target_revision_id);

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $paragraph = Paragraph::load($paragraph_id);
    $this->assertSame('<p>New EN</p>', $paragraph->get('field_text')->value);
    $this->assertSame('<p>New ES</p>', $paragraph->getTranslation('es')->get('field_text')->value);
  }

  /**
   * Tests that the paragraph's current revision keeps its languages.
   *
   * After the revert of a Spanish edit, neither language of the page uses the
   * paragraph's current revision. The English page uses a revision with
   * English only, and the Spanish page uses a revision with both languages.
   * The revision with both languages is saved last, so it becomes the
   * paragraph's current revision.
   */
  public function testUnusedCurrentRevisionKeepsLanguages(): void {
    $this->addSpanish(TRUE);
    $node = $this->createTranslatedPage();
    $paragraph_id = $node->get('field_main_content')->target_id;
    $this->editParagraph($node, 'es', '<p>Old ES, edited</p>');
    $revision_id = $this->reload($node)->getRevisionId();
    $this->editParagraph($node, 'es', '<p>Old ES, unwanted</p>');

    // Revert the Spanish edit, as the Revisions tab does.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->createRevision($this->loadRevision($revision_id)->getTranslation('es'))->save();
    $node = $this->reload($node);
    $used_revision_ids = [
      $node->get('field_main_content')->target_revision_id,
      $node->getTranslation('es')->get('field_main_content')->target_revision_id,
    ];
    $paragraph = Paragraph::load($paragraph_id);
    $this->assertNotContains($paragraph->getRevisionId(), $used_revision_ids);
    $this->assertSame(['en', 'es'], array_keys($paragraph->getTranslationLanguages()));

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>New ES, edited</p>', $this->getShownText($node, 'es'));
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $this->assertSame(['en', 'es'], array_keys(Paragraph::load($paragraph_id)->getTranslationLanguages()));
  }

  /**
   * Tests that the current revision keeps its languages when it isn't updated.
   *
   * The English page uses a revision with English only, which needs the
   * update. The Spanish page uses the paragraph's current revision, which has
   * both languages and needs no update. Only the English revision is saved,
   * and the current revision stays the same, so it keeps Spanish.
   */
  public function testCurrentRevisionNotUpdatedKeepsLanguages(): void {
    $this->addSpanish(TRUE);
    $node = $this->createTranslatedPage();
    $paragraph_id = $node->get('field_main_content')->target_id;
    $this->editParagraph($node, 'es', '<p>Other ES</p>');
    $node = $this->reload($node);
    $spanish_revision_id = $node->getTranslation('es')->get('field_main_content')->target_revision_id;
    $this->assertNotEquals($node->get('field_main_content')->target_revision_id, $spanish_revision_id);
    $paragraph = Paragraph::load($paragraph_id);
    $this->assertEquals($spanish_revision_id, $paragraph->getRevisionId());
    $this->assertSame(['en', 'es'], array_keys($paragraph->getTranslationLanguages()));

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>Other ES</p>', $this->getShownText($node, 'es'));
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $paragraph = Paragraph::load($paragraph_id);
    $this->assertEquals($spanish_revision_id, $paragraph->getRevisionId());
    $this->assertSame(['en', 'es'], array_keys($paragraph->getTranslationLanguages()));
  }

  /**
   * Tests a page with a language that its paragraph doesn't have.
   *
   * The page is in English and Spanish, and the paragraph is in English only.
   * If the paragraph field is translatable, the Spanish page keeps its own
   * pointer to a paragraph revision, so it still shows the old text after the
   * English text is updated. A notice is logged for that, and only if the
   * paragraph is updated. If the paragraph field isn't translatable, both
   * pages use the new revision, and there is nothing to log.
   *
   * @param bool $translatable_paragraph_field
   *   Whether the paragraph field of pages is translatable.
   * @param string $text
   *   The English text of the paragraph, before the update.
   * @param string $expected_text
   *   The text that the Spanish page shows after the update.
   * @param int $expected_notices
   *   The number of notices about a language that wasn't updated.
   */
  #[DataProvider('providerParentLanguageThatParagraphLacks')]
  public function testParentLanguageThatParagraphLacks(bool $translatable_paragraph_field, string $text, string $expected_text, int $expected_notices): void {
    $this->addSpanish($translatable_paragraph_field);
    $logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($logger);
    $node = $this->reload($this->createPage($text));
    $translation = $node->addTranslation('es', [
      'title' => 'Pagina',
      'field_main_content' => $node->get('field_main_content')->getValue(),
    ]);
    $translation->setNewRevision(TRUE);
    $translation->save();

    $this->runUpdate([$node->get('field_main_content')->target_id]);

    $spanish_page = $this->reload($node)->getTranslation('es');
    $this->assertSame($expected_text, $this->loadParagraphRevision($spanish_page->get('field_main_content')->target_revision_id)->get('field_text')->value);
    $notices = array_filter($logger->records, fn (array $record): bool => str_starts_with((string) $record['message'], 'Did not update paragraph'));
    $this->assertCount($expected_notices, $notices);
  }

  /**
   * Provides the cases for testParentLanguageThatParagraphLacks().
   *
   * @return array
   *   For each case: whether the paragraph field is translatable, the English
   *   text before the update, the text that the Spanish page shows after it,
   *   and the number of notices.
   */
  public static function providerParentLanguageThatParagraphLacks(): array {
    return [
      'translatable, text updated' => [TRUE, '<p>Old EN</p>', '<p>Old EN</p>', 1],
      'translatable, nothing to update' => [TRUE, '<p>Other EN</p>', '<p>Other EN</p>', 0],
      'not translatable, text updated' => [FALSE, '<p>Old EN</p>', '<p>New EN</p>', 0],
    ];
  }

  /**
   * Tests a paragraph whose parent has an entity type that no longer exists.
   *
   * For example, the module that provided the parent's entity type was
   * removed. The paragraph is skipped, with no PHP warnings.
   */
  public function testMissingParentEntityType(): void {
    $paragraph = Paragraph::create([
      'type' => 'text',
      'field_text' => '<p>Old text</p>',
      'parent_type' => 'custom_removed',
      'parent_id' => 1,
      'parent_field_name' => 'field_custom',
    ]);
    $paragraph->save();

    $sandbox = $this->runUpdate([$paragraph->id()]);

    $this->assertSame(0, $sandbox['updated_count']);
    $this->assertSame(1, $sandbox['skipped']);
    $this->assertSame('<p>Old text</p>', Paragraph::load($paragraph->id())->get('field_text')->value);
  }

  /**
   * Runs the updater on the text field of paragraphs until it finishes.
   *
   * It replaces "Old" with "New", and makes new revisions.
   *
   * @param array $paragraph_ids
   *   The paragraph IDs.
   *
   * @return array
   *   The sandbox, with the updater's counts.
   */
  protected function runUpdate(array $paragraph_ids): array {
    $sandbox = [
      'ids' => $paragraph_ids,
      'max' => count($paragraph_ids),
    ];
    do {
      $this->container->get('az_core.content_field_updater')->processFieldUpdates(
        'paragraph',
        'field_text',
        fn (string $value): string => str_replace('Old', 'New', $value),
        $sandbox,
        ['create_revisions' => TRUE, 'prefix' => 'test'],
      );
    } while ($sandbox['#finished'] < 1);
    return $sandbox;
  }

  /**
   * Adds a field to a bundle.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field name.
   * @param string $type
   *   The field type.
   * @param int $cardinality
   *   The number of values the field can hold, or -1 for unlimited.
   * @param array $settings
   *   The field storage settings.
   */
  protected function createField(string $entity_type_id, string $bundle, string $field_name, string $type, int $cardinality, array $settings = []): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type_id,
      'type' => $type,
      'cardinality' => $cardinality,
      'settings' => $settings,
    ])->save();
    // Like Quickstart's paragraph fields on content types, these fields aren't
    // translatable. Without this, a revert wouldn't save the paragraphs again,
    // and testRevertedDraftParagraph() wouldn't test anything.
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type_id,
      'bundle' => $bundle,
      'translatable' => FALSE,
    ])->save();
  }

  /**
   * Creates a page with a text paragraph.
   *
   * @param string $text
   *   The paragraph's text.
   * @param array $values
   *   More field values for the page.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved page.
   */
  protected function createPage(string $text, array $values = []): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_main_content' => [
        Paragraph::create([
          'type' => 'text',
          'field_text' => $text,
        ]),
      ],
    ] + $values);
    $node->save();
    return $node;
  }

  /**
   * Adds Spanish, and makes the text of paragraphs translatable.
   *
   * @param bool $translatable_paragraph_field
   *   Whether the paragraph field of pages is translatable. In Quickstart, the
   *   paragraph field of flexible blocks is, and the paragraph fields of
   *   content types aren't.
   */
  protected function addSpanish(bool $translatable_paragraph_field): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('es')->save();
    FieldConfig::loadByName('paragraph', 'text', 'field_text')->set('translatable', TRUE)->save();
    FieldConfig::loadByName('node', 'page', 'field_main_content')->set('translatable', $translatable_paragraph_field)->save();
  }

  /**
   * Creates a page in English and Spanish, with a text paragraph in both.
   *
   * Like the translation form, it adds Spanish to the page and to the
   * paragraph in a second save. If the paragraph field is translatable, the
   * English page still uses the first revision of the paragraph after that,
   * which has no Spanish.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved page.
   */
  protected function createTranslatedPage(): NodeInterface {
    $node = $this->reload($this->createPage('<p>Old EN</p>'));
    $translation = $node->addTranslation('es', [
      'title' => 'Pagina',
      'field_main_content' => $node->get('field_main_content')->getValue(),
    ]);
    $paragraph = $translation->get('field_main_content')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
    $paragraph->addTranslation('es', ['field_text' => '<p>Old ES</p>']);
    $paragraph->setNeedsSave(TRUE);
    $translation->setNewRevision(TRUE);
    $translation->save();
    return $node;
  }

  /**
   * Edits the paragraph's text in one language of a page.
   *
   * Like the edit form, it changes the paragraph revision that the language
   * of the page uses, and saves a new revision of the page.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param string $langcode
   *   The langcode of the page and paragraph translation to edit.
   * @param string $text
   *   The new text.
   */
  protected function editParagraph(NodeInterface $node, string $langcode, string $text): void {
    $node = $this->reload($node)->getTranslation($langcode);
    $paragraph = $node->get('field_main_content')->entity;
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
    $paragraph->getTranslation($langcode)->set('field_text', $text);
    $paragraph->setNeedsSave(TRUE);
    $node->setNewRevision(TRUE);
    $node->save();
  }

  /**
   * Returns the paragraph text that one language of a page shows.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param string $langcode
   *   The langcode.
   *
   * @return string
   *   The text of the paragraph revision that the language of the page's
   *   current revision uses.
   */
  protected function getShownText(NodeInterface $node, string $langcode): string {
    $node = $this->reload($node)->getTranslation($langcode);
    return $this->loadParagraphRevision($node->get('field_main_content')->target_revision_id)->getTranslation($langcode)->get('field_text')->value;
  }

  /**
   * Counts the revisions of a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return int
   *   The number of revisions.
   */
  protected function countRevisions(NodeInterface $node): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->allRevisions()
      ->condition('nid', $node->id())
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Loads a node revision.
   *
   * @param int|string $revision_id
   *   The revision ID.
   *
   * @return \Drupal\node\NodeInterface
   *   The node revision.
   */
  protected function loadRevision($revision_id): NodeInterface {
    $revision = $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($revision_id);
    $this->assertInstanceOf(NodeInterface::class, $revision);
    return $revision;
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
  protected function loadParagraphRevision($revision_id): ParagraphInterface {
    $revision = $this->container->get('entity_type.manager')->getStorage('paragraph')->loadRevision($revision_id);
    $this->assertInstanceOf(ParagraphInterface::class, $revision);
    return $revision;
  }

  /**
   * Loads a fresh copy of a node from storage.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return \Drupal\node\NodeInterface
   *   The reloaded node.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

}
