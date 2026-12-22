<?php

/**
 * @file
 * Run on a disposable DDEV site with epa_visualizations_migrate enabled.
 */

use Drupal\epa_visualizations_migrate\Drush\Commands\LegacyCommands;
use Drupal\layout_builder\Field\LayoutSectionItemList;
use Drupal\node\Entity\Node;
use Symfony\Component\Console\Output\BufferedOutput;

if (getenv('IS_DDEV_PROJECT') !== 'true') {
  throw new RuntimeException('Run only in the local DDEV test environment.');
}
$check = static function (bool $result, string $message): void {
  if (!$result) {
    throw new RuntimeException($message);
  }
  print 'PASS: ' . $message . PHP_EOL;
};
$output = new BufferedOutput();
$commands = LegacyCommands::create(\Drupal::getContainer());
$commands->setOutput($output);
$node = NULL;
$manifest = tempnam(sys_get_temp_dir(), 'epa-migrate-');
try {
  $legacy = '<p>Keep this introduction.</p><script src="/legacy/drupal-lung-model.js"></script>';
  $node = Node::create([
    'type' => 'page',
    'title' => 'Temporary migration verification',
    'uid' => 1,
    'field_page_head' => $legacy,
    'field_description' => 'Keep this introduction.',
  ]);
  $node->save();
  $id = $node->id();
  $revision = $node->getRevisionId();
  $records = [
    [
      'nid' => $id,
      'langcode' => $node->language()->getId(),
      'fields' => [
        [
          'name' => 'field_page_head',
          'sha256' => hash('sha256', $legacy),
          'value' => '',
        ],
      ],
    ],
  ];
  file_put_contents($manifest, json_encode($records));
  $commands->audit(['current-only' => TRUE]);
  $check(str_contains($output->fetch(), '"sha256"'), 'Audit finds legacy executable markup.');
  $commands->migrate($manifest);
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$id]);
  $node = Node::load($id);
  $check($node->getRevisionId() === $revision && $node->field_page_head->value === $legacy, 'Dry run preserves code field and revision.');
  $commands->migrate($manifest, ['apply' => TRUE]);
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$id]);
  $node = Node::load($id);
  $check($node->field_page_head->isEmpty() && $node->field_description->value === 'Keep this introduction.', 'Apply clears Javascript and preserves surrounding content.');
  $check($node->getRevisionId() !== $revision, 'Apply creates a new revision.');
  $layout = $node->get('layout_builder__layout');
  if (!$layout instanceof LayoutSectionItemList) {
    throw new RuntimeException('Expected the real Page layout field.');
  }
  $sections = $layout->getSections();
  $components = end($sections)->getComponents();
  $check(reset($components)->getPluginId() === 'epa_visualizations_respiratory', 'Apply appends the real respiratory block.');
  $commands->audit(['current-only' => TRUE]);
  $check($output->fetch() !== '', 'Migration emits a reviewable receipt.');
  $commands->audit();
  $check(str_contains($output->fetch(), hash('sha256', $legacy)), 'Historical executable revision remains explicitly detectable.');
  try {
    $commands->migrate($manifest, ['apply' => TRUE]);
    throw new RuntimeException('Stale manifest was accepted.');
  }
  catch (InvalidArgumentException) {
    $check(TRUE, 'Stale manifests cannot overwrite changed content.');
  }
}
finally {
  $node?->delete();
  unlink($manifest);
}

require __DIR__ . '/generation.php';
