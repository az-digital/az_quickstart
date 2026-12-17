<?php

namespace Drupal\Tests\az_core\Kernel;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\az_core\AZContentFieldUpdater;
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
 * Tests AZContentFieldUpdater on paragraphs, saving in place.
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
    'content_translation',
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
   * Tests that a paragraph is updated in place, and its page isn't saved.
   */
  public function testParagraph(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_revision_id = $node->get('field_main_content')->target_revision_id;

    $sandbox = $this->runUpdate([$node->get('field_main_content')->target_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $node = $this->reload($node);
    $this->assertSame(1, $this->countRevisions($node));
    $this->assertEquals($paragraph_revision_id, $node->get('field_main_content')->target_revision_id);
    $this->assertSame('<p>New text</p>', $this->loadParagraphRevision($paragraph_revision_id)->get('field_text')->value);
  }

  /**
   * Tests a page whose draft came from reverting to a draft revision.
   *
   * Reverting to a draft revision makes the draft's copy of the paragraph its
   * current revision. The live page's copy and the draft's copy are both
   * updated, and the draft keeps its unfinished edit.
   */
  public function testRevertedDraftParagraph(): void {
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage('<p>Old text</p>', ['moderation_state' => 'published']);
    $paragraph_id = $node->get('field_main_content')->target_id;
    $published_revision_id = $node->getRevisionId();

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

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame(3, $this->countRevisions($node));
    $published = $this->reload($node);
    $this->assertSame('published', $published->get('moderation_state')->value);
    $this->assertEquals($published_revision_id, $published->getRevisionId());
    $this->assertSame('<p>New text</p>', $this->loadParagraphRevision($published->get('field_main_content')->target_revision_id)->get('field_text')->value);
    $this->assertEquals($reverted->getRevisionId(), $storage->getLatestRevisionId($node->id()));
    $this->assertSame('<p>New text</p><p>Unfinished edit</p>', $this->loadParagraphRevision($draft_paragraph_revision_id)->get('field_text')->value);
  }

  /**
   * Tests a paragraph that only a draft uses.
   *
   * The draft adds the paragraph, so the published page doesn't use it. The
   * draft's copy is updated, and the draft stays the page's latest revision.
   */
  public function testDraftOnlyParagraph(): void {
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage('<p>Old text</p>', ['moderation_state' => 'published']);
    $draft = $this->saveDraftWithNewParagraph($node);
    $paragraph_id = $draft->get('field_main_content')->get(1)->get('target_id')->getValue();

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $this->assertSame(2, $this->countRevisions($node));
    $this->assertCount(1, $this->reload($node)->get('field_main_content'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($draft->getRevisionId(), $storage->getLatestRevisionId($node->id()));
    $this->assertSame('<p>New draft text</p>', $this->getDraftText($node));
  }

  /**
   * Tests a paragraph that only a draft uses, edited in a later draft.
   *
   * The latest draft uses its own copy of the paragraph, and that copy is
   * updated.
   */
  public function testDraftOnlyParagraphEditedAgain(): void {
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = $this->createPage('<p>Old text</p>', ['moderation_state' => 'published']);
    $draft = $this->saveDraftWithNewParagraph($node);
    $paragraph_id = $draft->get('field_main_content')->get(1)->get('target_id')->getValue();

    // Edit the new paragraph in a second draft, on a clone of the latest
    // revision, as the edit form does.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $second = clone $this->loadRevision($storage->getLatestRevisionId($node->id()));
    $paragraph = $second->get('field_main_content')->referencedEntities()[1];
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);
    $paragraph->set('field_text', '<p>Old draft text, edited</p>');
    $paragraph->setNeedsSave(TRUE);
    $second->set('moderation_state', 'draft');
    $second->setNewRevision(TRUE);
    $second->save();

    $this->runUpdate([$paragraph_id]);

    $this->assertEquals($second->getRevisionId(), $storage->getLatestRevisionId($node->id()));
    $this->assertSame('<p>New draft text, edited</p>', $this->getDraftText($node));
  }

  /**
   * Tests a paragraph that its page no longer uses.
   *
   * The paragraph's own current revision is updated, and the page isn't
   * saved.
   */
  public function testUnusedParagraph(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;
    $node->set('field_main_content', []);
    $node->setNewRevision(TRUE);
    $node->save();

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $this->assertSame(2, $this->countRevisions($node));
    $this->assertSame('<p>New text</p>', Paragraph::load($paragraph_id)->get('field_text')->value);
  }

  /**
   * Tests a translated page whose paragraph field isn't translatable.
   *
   * Both languages of the page use the same revision of the paragraph, and
   * both languages of it are updated.
   */
  public function testTranslatedParagraph(): void {
    $this->addSpanish(FALSE);
    $node = $this->createTranslatedPage();
    $revision_count = $this->countRevisions($node);

    $sandbox = $this->runUpdate([$node->get('field_main_content')->target_id]);

    $this->assertSame(2, $sandbox['updated_count']);
    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>New ES</p>', $this->getShownText($node, 'es'));
    $this->assertSame($revision_count, $this->countRevisions($node));
  }

  /**
   * Tests a page whose languages use different revisions of a paragraph.
   *
   * A translatable paragraph field lets each language of the page use its own
   * revision of the paragraph. Each revision is updated in place, so each
   * page keeps the edits in its language, and the paragraph keeps its
   * languages.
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
    $revision_count = $this->countRevisions($node);

    $this->runUpdate([$paragraph_id]);

    $this->assertSame($expected['en'], $this->getShownText($node, 'en'));
    $this->assertSame($expected['es'], $this->getShownText($node, 'es'));
    $this->assertSame($revision_count, $this->countRevisions($node));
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

    $this->runUpdate([$paragraph_id]);

    $this->assertSame('<p>New EN</p>', $this->getShownText($node, 'en'));
    $this->assertSame('<p>New ES, edited</p>', $this->getShownText($node, 'es'));
  }

  /**
   * Tests a paragraph whose parent has an entity type that no longer exists.
   *
   * For example, the module that provided the parent's entity type was
   * removed. The paragraph's own current revision is updated, with no PHP
   * warnings.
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

    $this->assertSame(1, $sandbox['updated_count']);
    $this->assertSame('<p>New text</p>', Paragraph::load($paragraph->id())->get('field_text')->value);
  }

  /**
   * Tests a page that uses a paragraph revision that can't be loaded.
   *
   * A warning is logged, and the paragraph's own current revision is still
   * updated.
   */
  public function testMissingUsedRevision(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;
    foreach (['node__field_main_content', 'node_revision__field_main_content'] as $table) {
      \Drupal::database()->update($table)
        ->fields(['field_main_content_target_revision_id' => 999999])
        ->condition('entity_id', $node->id())
        ->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($logger);

    $sandbox = $this->runUpdate([$paragraph_id]);

    $this->assertSame(1, $sandbox['updated_count']);
    $this->assertSame('<p>New text</p>', Paragraph::load($paragraph_id)->get('field_text')->value);
    $warnings = array_filter($logger->records, fn (array $record): bool => str_starts_with((string) $record['message'], 'Could not load revision'));
    $this->assertCount(1, $warnings);
  }

  /**
   * Tests a page with a draft in each language.
   *
   * A Spanish draft is saved, then an English draft. The Spanish edit form
   * still opens the Spanish draft, which isn't the latest revision, so it's
   * updated too. The update doesn't change which revision each language's
   * edit form opens.
   */
  public function testTranslationDrafts(): void {
    $this->addSpanish(FALSE);
    // Like a multilingual site. Without content translation, a page isn't
    // translatable, and each language's edit form opens the latest revision.
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->createField('node', 'page', 'field_body', 'text_long', 1);
    FieldConfig::loadByName('node', 'page', 'field_body')->set('translatable', TRUE)->save();
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_body' => '<p>Old EN</p>',
      'moderation_state' => 'published',
    ]);
    $node->save();
    $node->addTranslation('es', [
      'title' => 'Pagina',
      'field_body' => '<p>Old ES</p>',
      'moderation_state' => 'published',
    ])->save();
    $es_draft_id = $this->saveTranslationDraft($node, 'es', '<p>Old ES, draft</p>');
    $en_draft_id = $this->saveTranslationDraft($node, 'en', '<p>Old EN, draft</p>');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($es_draft_id, $this->getActiveRevisionId($node, 'es'));
    $this->assertEquals($en_draft_id, $this->getActiveRevisionId($node, 'en'));
    // Core takes the English draft's Spanish values from the published
    // revision, not the Spanish draft.
    $en_draft_es_text = $this->loadRevision($en_draft_id)->getTranslation('es')->get('field_body')->value;
    $this->assertSame('<p>Old ES</p>', $en_draft_es_text);
    $revision_count = $this->countRevisions($node);

    $sandbox = ['ids' => [$node->id()], 'max' => 1];
    do {
      $this->container->get('az_core.content_field_updater')->processFieldUpdates(
        'node',
        'field_body',
        fn (string $value): string => str_replace('Old', 'New', $value),
        $sandbox,
        ['format_required' => FALSE],
      );
    } while ($sandbox['#finished'] < 1);

    $this->assertSame($revision_count, $this->countRevisions($node));
    $published = $this->reload($node);
    $this->assertSame('published', $published->get('moderation_state')->value);
    $this->assertSame('<p>New EN</p>', $published->get('field_body')->value);
    $this->assertSame('<p>New ES</p>', $published->getTranslation('es')->get('field_body')->value);
    $storage->resetCache();
    $this->assertSame('<p>New ES, draft</p>', $this->loadRevision($es_draft_id)->getTranslation('es')->get('field_body')->value);
    $en_draft = $this->loadRevision($en_draft_id);
    $this->assertSame('<p>New EN, draft</p>', $en_draft->get('field_body')->value);
    $this->assertSame('<p>New ES</p>', $en_draft->getTranslation('es')->get('field_body')->value);
    $this->assertEquals($es_draft_id, $this->getActiveRevisionId($node, 'es'));
    $this->assertEquals($en_draft_id, $this->getActiveRevisionId($node, 'en'));
  }

  /**
   * Tests that a loaded entity isn't left marked as syncing.
   *
   * The updater saves the cached copy of the entity. Code that holds that
   * copy and saves it later should get a normal save.
   */
  public function testSyncingRestored(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;
    $paragraph = Paragraph::load($paragraph_id);
    $this->assertInstanceOf(ParagraphInterface::class, $paragraph);

    $this->runUpdate([$paragraph_id]);

    $this->assertSame('<p>New text</p>', $paragraph->get('field_text')->value);
    $this->assertFalse($paragraph->isSyncing());
    $this->assertFalse(AZContentFieldUpdater::isSavingInPlace($paragraph));
  }

  /**
   * Tests a page that points at a revision of another paragraph.
   *
   * If a page's field item has the paragraph's ID but another paragraph's
   * revision ID, that revision isn't updated. A warning is logged, and the
   * paragraph's own current revision is updated.
   */
  public function testUsedRevisionOfAnotherParagraph(): void {
    $node = $this->createPage('<p>Old text</p>');
    $paragraph_id = $node->get('field_main_content')->target_id;
    $other = Paragraph::create(['type' => 'text', 'field_text' => '<p>Old other</p>']);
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

    $this->runUpdate([$paragraph_id]);

    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $this->assertSame('<p>New text</p>', Paragraph::load($paragraph_id)->get('field_text')->value);
    $this->assertSame('<p>Old other</p>', $this->loadParagraphRevision($other->getRevisionId())->get('field_text')->value);
    $warnings = array_filter($logger->records, fn (array $record): bool => str_starts_with((string) $record['message'], 'Could not load revision'));
    $this->assertCount(1, $warnings);
  }

  /**
   * Runs the updater on the text field of paragraphs until it finishes.
   *
   * It replaces "Old" with "New", with the default options, which save in
   * place.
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
      );
    } while ($sandbox['#finished'] < 1);
    return $sandbox;
  }

  /**
   * Saves a draft of a page that adds a text paragraph.
   *
   * Like the edit form, it saves a clone of the page
   * (EntityForm::buildEntity()).
   *
   * @param \Drupal\node\NodeInterface $node
   *   The published page.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved draft.
   */
  protected function saveDraftWithNewParagraph(NodeInterface $node): NodeInterface {
    $draft = clone $this->reload($node);
    $draft->get('field_main_content')->appendItem(Paragraph::create([
      'type' => 'text',
      'field_text' => '<p>Old draft text</p>',
    ]));
    $draft->set('moderation_state', 'draft');
    $draft->setNewRevision(TRUE);
    $draft->save();
    return $draft;
  }

  /**
   * Returns the text of the second paragraph in a page's latest revision.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   *
   * @return string
   *   The text.
   */
  protected function getDraftText(NodeInterface $node): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    $latest = $this->loadRevision($storage->getLatestRevisionId($node->id()));
    return $this->loadParagraphRevision($latest->get('field_main_content')->get(1)->get('target_revision_id')->getValue())->get('field_text')->value;
  }

  /**
   * Saves a draft in one language of a page, as its edit form does.
   *
   * It starts from the revision that the language's edit form opens.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param string $langcode
   *   The langcode.
   * @param string $text
   *   The new text of field_body.
   *
   * @return int
   *   The revision ID of the draft.
   */
  protected function saveTranslationDraft(NodeInterface $node, string $langcode, string $text): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $active = $this->loadRevision($this->getActiveRevisionId($node, $langcode));
    $draft = $storage->createRevision($active->getTranslation($langcode), FALSE);
    $draft->set('field_body', $text);
    $draft->set('moderation_state', 'draft');
    $draft->save();
    return (int) $draft->getRevisionId();
  }

  /**
   * Returns the revision that a language's edit form opens.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param string $langcode
   *   The langcode.
   *
   * @return int
   *   The revision ID.
   */
  protected function getActiveRevisionId(NodeInterface $node, string $langcode): int {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $active = $this->container->get('entity.repository')->getActive('node', $node->id(), ['langcode' => $langcode]);
    $this->assertInstanceOf(NodeInterface::class, $active);
    return (int) $active->getRevisionId();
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
