<?php

namespace Drupal\az_search_noindex\Plugin\Search;

use Drupal\az_search_noindex\Traits\AZSearchNodeNoIndexTrait;
use Drupal\search_node\Plugin\Search\SearchNode;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search\Attribute\Search;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Handles searching for node entities while respecting metatags.
 */
#[Search(
  id: 'az_search_node_noindex',
  title: new TranslatableMarkup('Content (Respects robots noindex)'),
)]
class AZSearchNodeNoIndex extends SearchNode {

  use AZSearchNodeNoIndexTrait;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->metatagManager = $container->get('metatag.manager');
    return $instance;
  }

}
