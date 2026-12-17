<?php

namespace Drupal\az_core;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\TranslatableRevisionableInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Service for updating content field values.
 */
final class AZContentFieldUpdater implements AZContentFieldUpdaterInterface {

  use StringTranslationTrait;

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Whether an entity is being saved in place by this service.
   *
   * @var bool
   */
  protected static $savingInPlace = FALSE;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * Constructs a new ContentFieldUpdater.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->loggerFactory = $logger_factory;
  }

  /**
   * {@inheritdoc}
   */
  public function processFieldUpdates(
    string $entity_type_id,
    string $field_name,
    callable $processor,
    array &$sandbox,
    array $options = [],
  ): ?string {
    // Set default options.
    $options += [
      'create_revisions' => FALSE,
      'save_in_place' => FALSE,
      'bundle_name' => '',
      'prefix' => '',
      'suffix' => '',
      'batch_size' => 50,
      'value_key' => 'value',
      'format_key' => 'format',
      'format_required' => FALSE,
      'allowed_formats' => ['az_standard', 'full_html'],
    ];

    if (!isset($sandbox['progress'])) {
      $sandbox['progress'] = 0;
      $sandbox['updated_count'] = 0;
      $sandbox['skipped'] = 0;
    }

    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $logger = $this->loggerFactory->get('az_core');

    // Process entities in batches.
    $ids = array_slice($sandbox['ids'], $sandbox['progress'], $options['batch_size']);

    foreach ($ids as $id) {
      /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
      $entity = $storage->load($id);
      if (!$entity) {
        $logger->warning("Could not load @type @id", [
          '@type' => $entity_type_id,
          '@id' => $id,
        ]);
        $sandbox['skipped']++;
        $sandbox['progress']++;
        continue;
      }

      // Check if the field exists on this entity.
      if (!$entity->hasField($field_name)) {
        $logger->warning("Field @field does not exist on @type @id (@bundle)", [
          '@field' => $field_name,
          '@type' => $entity_type_id,
          '@id' => $id,
          '@bundle' => $entity->bundle(),
        ]);
        $sandbox['skipped']++;
        $sandbox['progress']++;
        continue;
      }

      if ($options['save_in_place']) {
        $this->updateInPlace($entity, $field_name, $processor, $options, $sandbox);
        $sandbox['progress']++;
        continue;
      }

      // The revision of the entity to update in each language, keyed by
      // langcode.
      $revisions = array_fill_keys(array_keys($entity->getTranslationLanguages()), $entity);
      // For a paragraph, the languages of its parent that keep the old value
      // when the paragraph is updated: the paragraph revision ID that each
      // one uses, keyed by langcode.
      $skipped_languages = [];

      // For a paragraph, update the copy that its parent's current revision
      // shows, and skip a paragraph that the parent doesn't show. Without
      // this, a draft's edits can go live: a revert to a draft revision makes
      // the draft's copy of the paragraph its current revision, and the code
      // below points the parent's current revision at the copy it saves.
      if ($options['create_revisions'] && $entity instanceof ParagraphInterface) {
        $revision_ids = $this->getUsedRevisionIds($entity);
        if (!$revision_ids) {
          $logger->notice("Skipped paragraph @id, because the current revision of its parent doesn't use it", [
            '@id' => $id,
          ]);
          $sandbox['skipped']++;
          $sandbox['progress']++;
          continue;
        }
        $revisions = $this->loadUsedRevisions($entity, $revision_ids, $skipped_languages);
        if (!$revisions) {
          $logger->notice("Skipped paragraph @id, because no revision that its parent uses could be loaded", [
            '@id' => $id,
          ]);
          $sandbox['skipped']++;
          $sandbox['progress']++;
          continue;
        }
      }

      $updated_before = $sandbox['updated_count'];

      // The revision that becomes the entity's current revision when it is
      // saved. For a paragraph whose languages use different revisions, that
      // is the fallback revision, which loadUsedRevisions() puts last. The
      // other revisions are saved as revisions that aren't current, so the
      // current revision keeps its languages even if the fallback revision
      // needs no update. Each language of the parent still points at the
      // revision that it uses.
      $default_revision = end($revisions);

      // Check all languages that exist for entity.
      foreach ($revisions as $langcode => $revision) {
        $entity = $revision->getTranslation($langcode);
        $language = $entity->language();

        $needs_update = $this->updateValues($entity, $field_name, $processor, $options);

        if ($needs_update) {
          // Create new revision if requested.
          if ($options['create_revisions'] && $entity instanceof RevisionableInterface) {
            $entity->setNewRevision(TRUE);
            $entity->isDefaultRevision($revision === $default_revision);

            // Add revision metadata for non-paragraph entities.
            if ($entity instanceof RevisionLogInterface && !$entity instanceof ParagraphInterface) {
              $time = \Drupal::time()->getRequestTime();
              $entity->setRevisionCreationTime($time);
              $entity->setRevisionUserId(1);
              $message_args = [
                '@field' => $field_name,
                '@type' => $entity->getEntityTypeId(),
                '@id' => $entity->id(),
                '@language' => $language->getName(),
              ];
              if (!empty($options['bundle_name'])) {
                $message_args['@bundle'] = $options['bundle_name'];
                $message = $this->t('Updated field @field on @bundle @type @id for @language language', $message_args);
              }
              else {
                $message = $this->t('Updated field @field on @type @id for @language language', $message_args);
              }
              // Format and add prefix/suffix to revision log message.
              if ($options['prefix']) {
                $message = $options['prefix'] . ': ' . $message;
              }
              if ($options['suffix']) {
                $message .= ' (' . $options['suffix'] . ')';
              }
              $entity->setRevisionLogMessage($message);
            }
          }

          // Save the entity.
          $entity->save();

          // Handle parent entity revisions for paragraphs.
          $parent_bundle = '';
          $parent_id = '';
          if ($options['create_revisions'] &&
              $entity instanceof ParagraphInterface &&
              $parent = $entity->getParentEntity()) {
            if ($parent instanceof RevisionableInterface) {
              // Load fresh version of parent.
              $parent_storage = $this->entityTypeManager->getStorage($parent->getEntityTypeId());
              /** @var \Drupal\Core\Entity\ContentEntityInterface $parent */
              $parent = $parent_storage->load($parent->id());

              if (!$parent->hasTranslation($langcode)) {
                $logger->warning("Parent @bundle @type @id for @pbundle paragraph @pid does not have a translation for the @language language", [
                  '@bundle' => $parent->bundle(),
                  '@type' => $parent->getEntityTypeId(),
                  '@id' => $parent->id(),
                  '@pbundle' => $entity->bundle(),
                  '@pid' => $entity->id(),
                  '@language' => $language->getName(),
                ]);
              }
              else {
                $parent = $parent->getTranslation($langcode);

                // Create new revision.
                $parent->setNewRevision(TRUE);
                $parent->isDefaultRevision(TRUE);

                // Update revision metadata.
                if ($parent instanceof RevisionLogInterface && !$parent instanceof ParagraphInterface) {
                  $time = \Drupal::time()->getRequestTime();
                  $parent->setRevisionCreationTime($time);
                  $parent->setRevisionUserId(1);
                  if ($parent instanceof TranslatableRevisionableInterface) {
                    $parent->setRevisionTranslationAffected(TRUE);
                  }
                  $message = $this->t('Updated child @bundle paragraph @pid (revision: @vid) for @language language', [
                    '@bundle' => $entity->bundle(),
                    '@pid' => $entity->id(),
                    '@vid' => $entity->getRevisionId(),
                    '@language' => $language->getName(),
                  ]);
                  // Format and add prefix/suffix to revision log message.
                  if ($options['prefix']) {
                    $message = $options['prefix'] . ': ' . $message;
                  }
                  if ($options['suffix']) {
                    $message .= ' (' . $options['suffix'] . ')';
                  }
                  $parent->setRevisionLogMessage($message);
                }

                // Update parent's reference to the paragraph.
                $parent_field = $entity->get('parent_field_name')->value;
                $parent_items = $parent->get($parent_field);
                /** @var \Drupal\entity_reference_revisions\Plugin\Field\FieldType\EntityReferenceRevisionsItem $item */
                foreach ($parent_items as $delta => $item) {
                  if ($item->target_id == $entity->id()) {
                    $parent_items->get($delta)->setValue([
                      'target_id' => $entity->id(),
                      'target_revision_id' => $entity->getRevisionId(),
                    ]);
                    break;
                  }
                }

                // Make parent info available for log messages.
                $parent_bundle = $parent->bundle();
                $parent_id = $parent->id();

                // Save the parent entity.
                $parent->save();
              }
            }
          }

          // Build detailed log message.
          $context = [
            '@bundle' => $entity->bundle(),
            '@type' => $entity->getEntityTypeId(),
            '@id' => $entity->id(),
            '@vid' => $entity->getRevisionId(),
            '@language' => $language->getName(),
          ];
          $message = 'Updated @bundle @type @id (revision: @vid) for @language language';

          // Add parent entity information for paragraphs.
          if (!empty($parent_bundle) && !empty($parent_id)) {
            $message .= ' and parent @parent_bundle @parent_id';
            $context['@parent_bundle'] = $parent_bundle;
            $context['@parent_id'] = $parent_id;
          }

          // Format and add suffix to logger message if provided.
          if ($options['suffix']) {
            $message .= ' (' . $options['suffix'] . ')';
          }

          $logger->notice($message, $context);

          $sandbox['updated_count']++;
        }

      }

      // If the paragraph was updated, log each language of its parent that
      // keeps the old value. For example, the Spanish page uses a paragraph
      // revision that is in English only. The English text is updated in a
      // new revision, and only the English page is pointed at it.
      if ($sandbox['updated_count'] > $updated_before) {
        foreach ($skipped_languages as $langcode => $revision_id) {
          $logger->notice("Did not update paragraph @id for the @langcode language of its parent, because revision @vid, which that language uses, has no @langcode translation", [
            '@id' => $id,
            '@langcode' => $langcode,
            '@vid' => $revision_id,
          ]);
        }
      }

      $sandbox['progress']++;
    }

    $sandbox['#finished'] = empty($sandbox['max']) ? 1 : ($sandbox['progress'] / $sandbox['max']);

    if ($sandbox['#finished'] >= 1) {
      // Get the entity type definition for better labels.
      $entity_type = $this->entityTypeManager->getDefinition($entity_type_id);
      $type_label = mb_strtolower($entity_type->getPluralLabel());

      $message_args = [
        '@count' => $sandbox['progress'],
        '@type' => $type_label,
        '@updated' => $sandbox['updated_count'],
      ];

      if (!empty($options['bundle_name'])) {
        $message_args['@bundle'] = $options['bundle_name'];
        $message = $this->t('Processed @count @bundle @type. @updated @type updated.', $message_args);
      }
      else {
        $message = $this->t('Processed @count @type. @updated @type updated.', $message_args);
      }

      return $message;
    }

    return NULL;
  }

  /**
   * Checks whether an entity is being saved in place by this service.
   *
   * The service saves in place as syncing, so content moderation doesn't make
   * a new revision. Code that treats a syncing save as an import can check
   * this to tell the two apart.
   *
   * @return bool
   *   TRUE during the save.
   */
  public static function isSavingInPlace(): bool {
    return static::$savingInPlace;
  }

  /**
   * {@inheritdoc}
   */
  public function getUsedRevisionIds(ParagraphInterface $paragraph): array {
    // If the entity type of the paragraph's parent no longer exists, return
    // no revisions. For example, the module that provided it was removed.
    // Without this, Paragraph::getParentEntity() gives PHP warnings for the
    // paragraph.
    $parent_type = $paragraph->get('parent_type')->value;
    if ($parent_type && !$this->entityTypeManager->hasDefinition($parent_type)) {
      return [];
    }
    $parent = $paragraph->getParentEntity();
    $parent_field = $paragraph->get('parent_field_name')->value;
    if (!$parent instanceof ContentEntityInterface || !$parent_field || !$parent->hasField($parent_field)) {
      return [];
    }
    return $this->findParagraphRevisionIds($parent, $parent_field, $paragraph);
  }

  /**
   * Finds the paragraph revisions that a revision of its parent uses.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $parent
   *   The revision of the parent.
   * @param string $parent_field
   *   The parent's field that holds the paragraph.
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The paragraph.
   *
   * @return int[]
   *   The paragraph revision IDs, keyed by the langcode of the parent's
   *   translation.
   */
  protected function findParagraphRevisionIds(ContentEntityInterface $parent, string $parent_field, ParagraphInterface $paragraph): array {
    $revision_ids = [];
    foreach (array_keys($parent->getTranslationLanguages()) as $langcode) {
      /** @var \Drupal\entity_reference_revisions\Plugin\Field\FieldType\EntityReferenceRevisionsItem $item */
      foreach ($parent->getTranslation($langcode)->get($parent_field) as $item) {
        if ($item->target_id == $paragraph->id()) {
          $revision_ids[$langcode] = (int) $item->get('target_revision_id')->getValue();
          break;
        }
      }
    }
    return $revision_ids;
  }

  /**
   * Updates an entity's revisions in place, without new revisions.
   *
   * The revisions keep their revision IDs, and their revision log message,
   * user and time. A page with a draft keeps the draft as its latest revision,
   * so editors can keep working on it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, as loaded.
   * @param string $field_name
   *   The field to update.
   * @param callable $processor
   *   Gets a field value and returns the updated value.
   * @param array $options
   *   The options that processFieldUpdates() got.
   * @param array $sandbox
   *   The sandbox of processFieldUpdates().
   */
  protected function updateInPlace(ContentEntityInterface $entity, string $field_name, callable $processor, array $options, array &$sandbox): void {
    foreach ($this->loadRevisionsToUpdateInPlace($entity) as $revision) {
      $languages = [];
      foreach ($revision->getTranslationLanguages() as $langcode => $language) {
        if ($this->updateValues($revision->getTranslation($langcode), $field_name, $processor, $options)) {
          $languages[] = $language->getName();
        }
      }
      if (!$languages) {
        continue;
      }
      if ($revision->getEntityType()->isRevisionable()) {
        $revision->setNewRevision(FALSE);
      }
      // Without this, content moderation saves a moderated entity as a new
      // revision, and the time it was changed is updated.
      $revision->setSyncing(TRUE);
      static::$savingInPlace = TRUE;
      try {
        $revision->save();
      }
      finally {
        static::$savingInPlace = FALSE;
      }
      $this->loggerFactory->get('az_core')->notice('Updated @bundle @type @id in place (revision: @vid) for @languages', [
        '@bundle' => $revision->bundle(),
        '@type' => $revision->getEntityTypeId(),
        '@id' => $revision->id(),
        '@vid' => $revision->getRevisionId() ?? '-',
        '@languages' => implode(', ', $languages),
      ]);
      $sandbox['updated_count'] += count($languages);
    }
  }

  /**
   * Loads the revisions of an entity to update in place.
   *
   * These are the entity's current revision, and its latest revision if that
   * is a draft. For a paragraph, these are the revisions that the current and
   * latest revisions of its parent use, and the paragraph's own current
   * revision. After a revert to a draft, that is the draft's copy.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, as loaded.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface[]
   *   The revisions.
   */
  protected function loadRevisionsToUpdateInPlace(ContentEntityInterface $entity): array {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!$entity->getEntityType()->isRevisionable() || !$storage instanceof RevisionableStorageInterface) {
      return [$entity];
    }
    $current_id = (int) $entity->getRevisionId();
    $revision_ids = [$current_id];
    if ($entity instanceof ParagraphInterface) {
      $used_ids = $this->getUsedRevisionIds($entity);
      $revision_ids = array_merge($revision_ids, array_values($used_ids));
      // getUsedRevisionIds() finds no revisions if the parent is gone.
      $parent = $used_ids ? $entity->getParentEntity() : NULL;
      $parent_field = (string) $entity->get('parent_field_name')->value;
      if ($parent instanceof ContentEntityInterface && $parent->getEntityType()->isRevisionable()) {
        $parent_storage = $this->entityTypeManager->getStorage($parent->getEntityTypeId());
        $latest_id = $parent_storage instanceof RevisionableStorageInterface ? $parent_storage->getLatestRevisionId($parent->id()) : NULL;
        if ($latest_id && (int) $latest_id !== (int) $parent->getRevisionId()) {
          $latest = $parent_storage->loadRevision($latest_id);
          if ($latest instanceof ContentEntityInterface && $latest->hasField($parent_field)) {
            $revision_ids = array_merge($revision_ids, array_values($this->findParagraphRevisionIds($latest, $parent_field, $entity)));
          }
        }
      }
    }
    elseif ($latest_id = $storage->getLatestRevisionId($entity->id())) {
      $revision_ids[] = (int) $latest_id;
    }

    $revisions = [];
    foreach (array_unique($revision_ids) as $revision_id) {
      $revision = ($revision_id === $current_id) ? $entity : $storage->loadRevision($revision_id);
      if (!$revision instanceof ContentEntityInterface) {
        $this->loggerFactory->get('az_core')->warning('Could not load revision @vid of @type @id', [
          '@vid' => $revision_id,
          '@type' => $entity->getEntityTypeId(),
          '@id' => $entity->id(),
        ]);
        continue;
      }
      $revisions[$revision_id] = $revision;
    }
    return $revisions;
  }

  /**
   * Loads the paragraph revision to update for each language.
   *
   * A language of the paragraph is updated in the revision that the same
   * language of the parent uses. Languages that use the same revision get the
   * same object, so that each save keeps the changes of the save before it.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The current revision of the paragraph.
   * @param int[] $revision_ids
   *   The paragraph revision IDs that the parent uses, keyed by the langcode
   *   of the parent's translation.
   * @param int[] $skipped_languages
   *   Gets the languages of the parent that keep the old value when the
   *   paragraph is updated: the paragraph revision ID that each one uses,
   *   keyed by langcode.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   *   The paragraph revisions, keyed by the langcode to update in each one, in
   *   the order to save them.
   */
  protected function loadUsedRevisions(ParagraphInterface $paragraph, array $revision_ids, array &$skipped_languages = []): array {
    $current_id = (int) $paragraph->getRevisionId();
    $storage = $this->entityTypeManager->getStorage('paragraph');
    assert($storage instanceof RevisionableStorageInterface);
    /** @var \Drupal\paragraphs\ParagraphInterface[] $used */
    $used = [];
    foreach (array_unique($revision_ids) as $revision_id) {
      $revision = ($revision_id === $current_id) ? $paragraph : $storage->loadRevision($revision_id);
      if (!$revision instanceof ParagraphInterface) {
        $this->loggerFactory->get('az_core')->warning("Could not load revision @vid of paragraph @id", [
          '@vid' => $revision_id,
          '@id' => $paragraph->id(),
        ]);
        continue;
      }
      $used[$revision_id] = $revision;
    }
    if (!$used) {
      return [];
    }

    // Pick the fallback revision. A language that the paragraph has but the
    // parent doesn't is updated in it. It is the paragraph's current revision
    // if the parent uses that revision, as it does for most paragraphs.
    // Otherwise, it is the revision with the most languages.
    $fallback_id = $current_id;
    if (!isset($used[$current_id])) {
      $fallback_id = array_key_first($used);
      foreach ($used as $revision_id => $revision) {
        if (count($revision->getTranslationLanguages()) > count($used[$fallback_id]->getTranslationLanguages())) {
          $fallback_id = $revision_id;
        }
      }
    }
    // Put the fallback revision last. The caller saves the revisions in this
    // order, and only the last one becomes the paragraph's current revision
    // when it is saved. Without this, the paragraph's current revision can
    // lose a language. For example, the English page uses a revision with
    // English only, and the Spanish page, which was added later, uses a
    // revision with both languages. If the revision with English only became
    // the current revision, code that loads the paragraph by its ID would find
    // no Spanish.
    $fallback = $used[$fallback_id];
    unset($used[$fallback_id]);
    $used[$fallback_id] = $fallback;

    // Whether each language of the parent has its own list of paragraph
    // revisions. If not, the languages share one list.
    $parent_field = $paragraph->getParentEntity()?->getFieldDefinition((string) $paragraph->get('parent_field_name')->value);
    $revision_per_language = (bool) $parent_field?->isTranslatable();

    $revisions = [];
    foreach ($used as $revision_id => $revision) {
      foreach (array_keys($revision->getTranslationLanguages()) as $langcode) {
        if (($revision_ids[$langcode] ?? $fallback_id) === $revision_id) {
          $revisions[$langcode] = $revision;
        }
      }
      // A language of the parent keeps the old value if it uses this
      // revision, and the revision has no translation in that language. If
      // the languages of the parent share one list of revisions, every
      // language is pointed at the new revision, so none keeps the old value.
      if ($revision_per_language) {
        foreach (array_keys($revision_ids, $revision_id, TRUE) as $langcode) {
          if (!$revision->hasTranslation($langcode)) {
            $skipped_languages[$langcode] = $revision_ids[$langcode];
          }
        }
      }
    }
    return $revisions;
  }

  /**
   * Updates the field values of one translation, without saving it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation to update.
   * @param string $field_name
   *   The field to update.
   * @param callable $processor
   *   Gets a field value and returns the updated value.
   * @param array $options
   *   The options that processFieldUpdates() got.
   *
   * @return bool
   *   TRUE if a value changed.
   */
  protected function updateValues(ContentEntityInterface $translation, string $field_name, callable $processor, array $options): bool {
    $updated = FALSE;

    $field = $translation->get($field_name);

    // Skip if field doesn't exist or is empty.
    if (!$field || $field->isEmpty()) {
      return FALSE;
    }

    // Single-value vs multi-value field handling.
    if ($field->getFieldDefinition()->getFieldStorageDefinition()->getCardinality() === 1) {
      // Single-value field.
      $field_item = $field->first();
      if (!$field_item) {
        return FALSE;
      }

      // Check format if required.
      if ($options['format_required']) {
        $format = $field_item->{$options['format_key']} ?? NULL;
        if (!in_array($format, $options['allowed_formats'])) {
          return FALSE;
        }
      }

      // Get current value using configured key.
      $original_value = $field_item->{$options['value_key']} ?? NULL;
      if (empty($original_value)) {
        return FALSE;
      }

      // Process the value.
      $processed_value = $processor($original_value);
      if ($processed_value !== $original_value) {
        $field_item->{$options['value_key']} = $processed_value;
        $updated = TRUE;
      }
    }
    else {
      // Multi-value field.
      foreach ($field as $delta => $field_item) {
        // Check format if required.
        if ($options['format_required']) {
          $format = $field_item->{$options['format_key']} ?? NULL;
          if (!in_array($format, $options['allowed_formats'])) {
            continue;
          }
        }

        // Get current value using configured key.
        $original_value = $field_item->{$options['value_key']} ?? NULL;
        if (empty($original_value)) {
          continue;
        }

        // Process the value.
        $processed_value = $processor($original_value);
        if ($processed_value !== $original_value) {
          // For multi-value fields we need to preserve all properties.
          $new_value = [];
          foreach ($field_item->getProperties() as $property_name => $property) {
            $new_value[$property_name] = ($property_name === $options['value_key']) ? $processed_value : $property->getValue();
          }
          $field->get($delta)->setValue($new_value);
          $updated = TRUE;
        }
      }
    }

    return $updated;
  }

}
