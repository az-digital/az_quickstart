<?php

namespace Drupal\az_core;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\TranslatableRevisionableInterface;
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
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
   * The entity value that marks an entity being saved in place.
   *
   * It's set on the entity object only during the save, and isn't stored.
   */
  const SAVING_IN_PLACE = 'az_core_saving_in_place';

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

      // Without new revisions, save the revisions that are in use in place.
      if (!$options['create_revisions']) {
        $this->updateInPlace($entity, $field_name, $processor, $options, $sandbox);
        $sandbox['progress']++;
        continue;
      }

      // Check all languages that exist for entity.
      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        $entity = $entity->getTranslation($langcode);

        $needs_update = $this->updateValues($entity, $field_name, $processor, $options);

        if ($needs_update) {
          // Create new revision if requested.
          if ($options['create_revisions'] && $entity instanceof RevisionableInterface) {
            $entity->setNewRevision(TRUE);
            $entity->isDefaultRevision(TRUE);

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
   * this to tell the two apart. Only the entity that this service saves is
   * marked, so other saves during that save keep their own behavior.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being saved.
   *
   * @return bool
   *   TRUE during the save of that entity.
   */
  public static function isSavingInPlace(EntityInterface $entity): bool {
    return isset($entity->{static::SAVING_IN_PLACE});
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
        $translation = $revision->getTranslation($langcode);
        if ($this->updateValues($translation, $field_name, $processor, $options)) {
          $languages[] = $language->getName();
          // Core marks a translation that changes as affected by the revision,
          // if it isn't marked. The edit form for that language would then
          // open this revision instead of the language's own draft.
          if ($translation instanceof TranslatableRevisionableInterface && $translation->isRevisionTranslationAffected() === NULL) {
            $translation->setRevisionTranslationAffected(FALSE);
          }
        }
      }
      if (!$languages) {
        continue;
      }
      if ($revision->getEntityType()->isRevisionable()) {
        $revision->setNewRevision(FALSE);
      }
      // Without this, content moderation saves a moderated entity as a new
      // revision, and the time it was changed is updated. The entity can be
      // the cached copy, so it gets its previous syncing state back.
      $was_syncing = $revision->isSyncing();
      $revision->setSyncing(TRUE);
      $revision->{static::SAVING_IN_PLACE} = TRUE;
      try {
        $revision->save();
      }
      finally {
        unset($revision->{static::SAVING_IN_PLACE});
        $revision->setSyncing($was_syncing);
      }
      $message = 'Updated @bundle @type @id in place (revision: @vid) for @languages';
      if ($options['suffix']) {
        $message .= ' (' . $options['suffix'] . ')';
      }
      $this->loggerFactory->get('az_core')->notice($message, [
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
   * These are the entity's current revision and its drafts, as
   * getDraftRevisionIds() finds them. For a paragraph, these are the
   * revisions that the current revision and drafts of its parent use, and the
   * paragraph's own current revision. After a revert to a draft, that is the
   * draft's copy.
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
      // Look for the parent's drafts even if its current revision doesn't
      // use the paragraph, for example when a draft added it. Skip a parent
      // whose entity type no longer exists, as getUsedRevisionIds() does.
      $parent_type = $entity->get('parent_type')->value;
      $parent = ($parent_type && $this->entityTypeManager->hasDefinition($parent_type)) ? $entity->getParentEntity() : NULL;
      $parent_field = (string) $entity->get('parent_field_name')->value;
      if ($parent instanceof ContentEntityInterface) {
        $parent_storage = $this->entityTypeManager->getStorage($parent->getEntityTypeId());
        foreach ($this->getDraftRevisionIds($parent) as $draft_id) {
          $draft = $parent_storage instanceof RevisionableStorageInterface ? $parent_storage->loadRevision($draft_id) : NULL;
          if ($draft instanceof ContentEntityInterface && $draft->hasField($parent_field)) {
            $revision_ids = array_merge($revision_ids, array_values($this->findParagraphRevisionIds($draft, $parent_field, $entity)));
          }
        }
      }
    }
    else {
      $revision_ids = array_merge($revision_ids, $this->getDraftRevisionIds($entity));
    }

    $revisions = [];
    foreach (array_unique($revision_ids) as $revision_id) {
      // Load other revisions without the entity cache. A cached copy can
      // have been given an original while it was used, and then core
      // refuses to save it in place if it was a default revision once.
      $revision = ($revision_id === $current_id) ? $entity : $storage->loadRevisionUnchanged($revision_id);
      // A parent's field item can point at a revision of another paragraph if
      // its data is broken. Don't update that paragraph.
      if (!$revision instanceof ContentEntityInterface || (int) $revision->id() !== (int) $entity->id()) {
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
   * Gets the IDs of an entity's drafts, which editors open to edit it.
   *
   * These are its latest revision, and for each language, the latest revision
   * that affected it, unless that was a default revision once. That is the
   * revision the edit form opens for the language. The current revision
   * isn't included.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity's current revision.
   *
   * @return int[]
   *   The revision IDs.
   *
   * @see \Drupal\Core\Entity\EntityRepository::getLatestTranslationAffectedRevision()
   */
  protected function getDraftRevisionIds(ContentEntityInterface $entity): array {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!$entity->getEntityType()->isRevisionable() || !$storage instanceof RevisionableStorageInterface) {
      return [];
    }
    $ids = [(int) $storage->getLatestRevisionId($entity->id())];
    if ($entity instanceof TranslatableRevisionableInterface && $entity->isTranslatable() && $storage instanceof TranslatableRevisionableStorageInterface) {
      foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
        $id = (int) $storage->getLatestTranslationAffectedRevisionId($entity->id(), $langcode);
        if (!$id || in_array($id, $ids, TRUE)) {
          continue;
        }
        $revision = $storage->loadRevision($id);
        if ($revision instanceof RevisionableInterface && !($revision->wasDefaultRevision() && !$revision->isDefaultRevision())) {
          $ids[] = $id;
        }
      }
    }
    return array_values(array_diff(array_filter($ids), [(int) $entity->getRevisionId()]));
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
