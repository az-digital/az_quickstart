<?php

namespace Drupal\az_core;

use Drupal\paragraphs\ParagraphInterface;

/**
 * Interface for content field updater service.
 */
interface AZContentFieldUpdaterInterface {

  /**
   * Process field values with a field processor and field conditions.
   *
   * @param string $entity_type_id
   *   The entity type ID (e.g., 'node', 'paragraph').
   * @param string $field_name
   *   The name of the field to update.
   * @param callable $processor
   *   Function to process field values. For simple fields, should accept a
   *   string and return a string. For complex fields, may accept the entire
   *   field item and return processed values.
   * @param array &$sandbox
   *   The batch sandbox array. Must contain:
   *   - ids: Array of entity IDs to process
   *   - max: Total count of entities to process
   *   - progress: Current progress counter
   *   - updated_count: Number of entities updated.
   * @param array $options
   *   Additional options:
   *   - create_revisions: (bool) Whether to create new revisions. When TRUE,
   *     will also make them the default revision and update parent entity
   *     revisions for paragraphs. When FALSE, the changed revisions are saved
   *     in place, as syncing, so content moderation doesn't make new revisions
   *     and the revision log messages stay the same. It updates the entity's
   *     current revision and its drafts: the latest revision, and for each
   *     language, the revision its edit form opens. Drafts stay the revisions
   *     that editors open. For a paragraph, it updates the revisions that the
   *     current revision and drafts of its parent use, and the paragraph's
   *     own current revision. Defaults to FALSE.
   *   - prefix: (string|null) Optional prefix for revision log messages. Useful
   *     for including the update hook name.
   *   - suffix: (string|null) Optional suffix to append to both revision log
   *     messages and logger messages.
   *   - bundle_name: (string|null) Optional bundle name (e.g., 'az_text',
   *     'az_person') for more descriptive log messages.
   *   - batch_size: (int) Number of entities per batch. Defaults to 20.
   *   - value_key: (string) The property containing the value to process within
   *     the field item. Defaults to 'value'.
   *   - format_key: (string) The property containing the text format within the
   *     field item. Defaults to 'format'.
   *   - format_required: (bool) Whether to check the format property against
   *     allowed_formats before processing. Defaults to TRUE.
   *   - allowed_formats: (array) Text formats that are allowed to be processed.
   *     Only used if format_required is TRUE. Defaults to ['az_standard',
   *     'full_html'].
   *
   * @return string|null
   *   A translated message when complete, NULL otherwise.
   */
  public function processFieldUpdates(
    string $entity_type_id,
    string $field_name,
    callable $processor,
    array &$sandbox,
    array $options = [],
  ): ?string;

  /**
   * Returns the paragraph revision IDs that the parent's current revision uses.
   *
   * For example, a published page with a newer draft shows its own copy of
   * each paragraph. The paragraph's current revision can be the draft's copy.
   *
   * The languages of the parent use the same paragraph revision, unless the
   * parent's paragraph field is translatable. Then each language of the parent
   * can use a different one.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The current revision of the paragraph.
   *
   * @return int[]
   *   The paragraph revision IDs, keyed by the langcode of the parent's
   *   translation. Empty if the paragraph has no parent, the entity type of
   *   the parent no longer exists, or the parent's current revision doesn't
   *   use the paragraph.
   */
  public function getUsedRevisionIds(ParagraphInterface $paragraph): array;

}
