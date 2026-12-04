<?php

namespace Drupal\az_search_noindex\Traits;

use Drupal\metatag\MetatagManager;
use Drupal\node\NodeInterface;

/**
 * Checks robots metatag for noindex value and indexes content.
 *
 * @phpstan-require-extends \Drupal\search_node\Plugin\Search\SearchNode
 * @internal This trait is meant for use within the az_search_noindex module.
 */
trait AZSearchNodeNoIndexTrait {

  /**
   * The MetatagManager. MetatagManagerInterface does not have APIs we need.
   */
  protected ?MetatagManager $metatagManager = NULL;

  /**
   * Indexes a single node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to index.
   *
   * @return array
   *   An array of words to update after indexing.
   */
  protected function indexNode(NodeInterface $node): array {
    $words = [];
    $languages = $node->getTranslationLanguages();
    $node_render = $this->entityTypeManager->getViewBuilder('node');

    foreach ($languages as $language) {
      $node = $node->getTranslation($language->getId());
      // Render the metatag tokens for the provided entity.
      $tags = $this->metatagManager->tagsFromEntityWithDefaults($node);
      $tokens = $this->metatagManager->generateTokenValues($tags, $node);
      $robots = $tokens['robots'] ?? '';
      // Do not index the content if it contains a robots noindex tag.
      if (is_string($robots) && str_contains($robots, 'noindex')) {
        // Index no words for something tagged robots noindex.
        $this->searchIndex->index($this->getPluginId(), $node->id(), $language->getId(), '', FALSE);
        continue;
      }
      // Otherwise, proceed with normal indexing.
      // Note: we cannot use parent::indexNode(), because that will trample
      // translations that were treated specially because of noindex tags.
      // Render the node.
      $build = $node_render->view($node, 'search_index', $language->getId());

      unset($build['#theme']);

      // Add the title to text so it is searchable.
      $build['search_title'] = [
        '#prefix' => '<h1>',
        '#plain_text' => $node->label(),
        '#suffix' => '</h1>',
        '#weight' => -1000,
      ];
      $text = $this->renderer->renderInIsolation($build);

      // Fetch extra data normally not visible.
      $extra = $this->moduleHandler->invokeAll('node_update_index', [$node]);
      foreach ($extra as $t) {
        $text .= $t;
      }

      // Update index, using search index "type" equal to the plugin ID.
      $words += $this->searchIndex->index($this->getPluginId(), $node->id(), $language->getId(), $text, FALSE);
    }
    return $words;
  }

}
