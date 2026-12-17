<?php

/**
 * @file
 * Post update functions for az_icons module.
 */

use Drupal\az_icons\Utility\AZIconColorNames;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Rename the Arizona Bootstrap color names saved in icons.
 *
 * Arizona Bootstrap 5.3.0 renamed its brand colors (for example, Sky is now
 * Rain). An icon saves its color in formatted text, for example
 * <drupal-icon data-icon-id="material_symbols:home"
 * data-icon-settings='{"color":"sky"}'>. This renames the color of every
 * arizona_icons and material_symbols icon, in every formatted text field,
 * including fields a site added.
 *
 * AZContentFieldUpdater saves each change in place, without new revisions,
 * so a page with a draft keeps the draft as its latest revision.
 */
function az_icons_post_update_rename_icon_colors(&$sandbox) {
  $entity_type_manager = \Drupal::entityTypeManager();

  if (!isset($sandbox['fields'])) {
    // Find the columns that hold formatted text, and the entities that have
    // an icon in one.
    $sandbox['formats'] = AZIconColorNames::getIconFormatIds();
    $sandbox['fields'] = [];
    $sandbox['max'] = 0;
    $entity_field_manager = \Drupal::service('entity_field.manager');
    foreach ($sandbox['formats'] ? $entity_type_manager->getDefinitions() : [] as $entity_type_id => $entity_type) {
      if (!$entity_type instanceof ContentEntityTypeInterface || !is_subclass_of($entity_type->getStorageClass(), SqlEntityStorageInterface::class)) {
        continue;
      }
      foreach ($entity_field_manager->getFieldStorageDefinitions($entity_type_id) as $field_name => $storage_definition) {
        if ($storage_definition->hasCustomStorage()) {
          continue;
        }
        foreach (AZIconColorNames::getTextColumns($storage_definition) as $column => $format_column) {
          $query = $entity_type_manager->getStorage($entity_type_id)->getQuery()
            ->accessCheck(FALSE)
            ->condition("$field_name.$format_column", $sandbox['formats'], 'IN')
            ->condition("$field_name.$column", '<drupal-icon', 'CONTAINS');
          // Search every revision, not just the current one. A draft can have
          // an icon that the current revision doesn't, and after a revert to
          // a draft, the published page can use an older paragraph revision
          // that has one. AZContentFieldUpdater updates the revisions that
          // are in use.
          if ($entity_type->isRevisionable()) {
            $query->allRevisions();
          }
          $ids = array_unique($query->execute());
          if ($ids) {
            $sandbox['fields'][] = [
              'entity_type_id' => $entity_type_id,
              'field_name' => $field_name,
              'value_key' => $column,
              'format_key' => $format_column,
              'sandbox' => ['ids' => array_values($ids), 'max' => count($ids)],
            ];
            $sandbox['max'] += count($ids);
          }
        }
      }
    }
    $sandbox['current'] = 0;
    $sandbox['progress'] = 0;
    $sandbox['updated_count'] = 0;
  }

  // Give the current column to AZContentFieldUpdater, 25 entities per call.
  // Move on to the next column when that column is done.
  if (isset($sandbox['fields'][$sandbox['current']])) {
    $field = &$sandbox['fields'][$sandbox['current']];
    $progress = $field['sandbox']['progress'] ?? 0;
    \Drupal::service('az_core.content_field_updater')->processFieldUpdates(
      $field['entity_type_id'],
      $field['field_name'],
      AZIconColorNames::updateMarkup(...),
      $field['sandbox'],
      [
        'save_in_place' => TRUE,
        'suffix' => 'for Arizona Bootstrap 5.3 color names',
        'batch_size' => 25,
        'value_key' => $field['value_key'],
        'format_key' => $field['format_key'],
        'format_required' => TRUE,
        'allowed_formats' => $sandbox['formats'],
      ],
    );
    $sandbox['progress'] += $field['sandbox']['progress'] - $progress;
    if ($field['sandbox']['#finished'] >= 1) {
      $sandbox['updated_count'] += $field['sandbox']['updated_count'];
      $sandbox['current']++;
    }
    unset($field);
  }

  if (isset($sandbox['fields'][$sandbox['current']])) {
    $sandbox['#finished'] = $sandbox['progress'] / $sandbox['max'];
    return NULL;
  }
  $sandbox['#finished'] = 1;
  // AZContentFieldUpdater counts each column, in each language, that it
  // changed. Each one is a new revision. For example, a page with icons in its
  // body and in its summary counts as 2.
  return \Drupal::translation()->formatPlural(
    $sandbox['updated_count'],
    'Renamed the Arizona Bootstrap color names in icons in 1 field value.',
    'Renamed the Arizona Bootstrap color names in icons in @count field values.',
  );
}
