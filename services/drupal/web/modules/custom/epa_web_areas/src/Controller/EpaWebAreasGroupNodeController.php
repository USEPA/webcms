<?php

namespace Drupal\epa_web_areas\Controller;

use Drupal\group\Entity\Controller\GroupRelationshipController;
use Drupal\group\Entity\GroupInterface;

/**
 * Displays authorized Web Area content types with their editorial labels.
 */
class EpaWebAreasGroupNodeController extends GroupRelationshipController {

  /**
   * {@inheritdoc}
   */
  public function addPage(GroupInterface $group, $create_mode = FALSE, $base_plugin_id = NULL) {
    // Let Group filter the available relationships and handle single redirects.
    $build = parent::addPage($group, $create_mode, $base_plugin_id ?? 'group_node');
    if (!is_array($build)) {
      return $build;
    }

    $build['#attached']['library'][] = 'epa_web_areas/group_node.add';
    $node_types = $this->entityTypeManager->getStorage('node_type');
    $relationships = $this->entityTypeManager->getStorage('group_content_type');
    foreach ($relationships->loadMultiple(array_keys($build['#bundles'])) as $id => $relationship) {
      /** @var \Drupal\group\Entity\GroupRelationshipTypeInterface $relationship */
      $bundle = $relationship->getPlugin()->getRelationType()->getEntityBundle();
      /** @var \Drupal\node\NodeTypeInterface|null $type */
      $type = $bundle ? $node_types->load($bundle) : NULL;
      if ($type) {
        $label = $type->label();
        $build['#bundles'][$id]['label'] = $label;
        $build['#bundles'][$id]['add_link']->setText($label);
        $build['#bundles'][$id]['description'] = $type->getDescription();
        $this->renderer->addCacheableDependency($build, $type);
      }
    }

    uasort($build['#bundles'], static fn($a, $b) => strnatcmp($a['label'], $b['label']));
    return $build;
  }

}
