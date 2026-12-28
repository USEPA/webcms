<?php

/**
 * @file
 * Rehearse card defaults on a fresh disposable MySQL configuration install.
 */

use Drupal\paragraphs\Entity\Paragraph;

if (PHP_SAPI !== 'cli' || getenv('EPA_CARD_DEFAULTS_FIXTURE') !== 'disposable-mysql') {
  throw new RuntimeException('Run only on a fresh disposable CLI test site.');
}

$database = \Drupal::database();
if ($database->driver() !== 'mysql') {
  throw new RuntimeException('This fixture requires MySQL.');
}
$path = \Drupal::service('extension.list.module')->getPath('epa_core');
require_once DRUPAL_ROOT . '/' . $path . '/epa_core.deploy.php';

$verify = static function (bool $ok, string $label): void {
  if (!$ok) {
    throw new RuntimeException($label);
  }
  echo 'PASS: ' . $label . PHP_EOL;
};
$fields = [
  'field_image_style' => ['card_group', 'exdent', 'inset'],
  'field_title_placement' => ['card_group', 'media-first', 'header-first'],
  'field_flag_card_alignment' => ['card', 'default', 'right'],
];
$prefixes = ['paragraph__', 'paragraph_revision__'];
$tables = [
  'paragraphs_item',
  'paragraphs_item_revision',
  'paragraphs_item_field_data',
  'paragraphs_item_revision_field_data',
];
foreach ($prefixes as $prefix) {
  foreach ($fields as $name => $settings) {
    $tables[] = $prefix . $name;
  }
}
$empty = static function () use ($database, $tables): bool {
  foreach ($tables as $table) {
    if ($database->select($table)->countQuery()->execute()->fetchField()) {
      return FALSE;
    }
  }
  return TRUE;
};
$verify($empty(), 'All source and target tables start empty.');
$run = static function (): int {
  $sandbox = [];
  $calls = 0;
  do {
    if (++$calls > 15) {
      throw new RuntimeException('Card backfill did not finish.');
    }
    unset($sandbox['#finished']);
    epa_core_deploy_0004_set_card_field_default_values($sandbox);
  } while (($sandbox['#finished'] ?? 1) < 1);
  return $calls;
};
$verify($run() === 1 && $empty(), 'Empty installation is a no-op.');
$transaction = $database->startTransaction();
try {
  $make = static function (string $bundle): array {
    $paragraph = Paragraph::create([
      'type' => $bundle,
      'langcode' => 'es',
      'status' => 1,
    ]);
    $paragraph->addTranslation('en', ['status' => 1]);
    $paragraph->save();
    $first = $paragraph->getRevisionId();
    $paragraph->setNewRevision(TRUE);
    $paragraph->save();
    return [(int) $paragraph->id(), (int) $first, (int) $paragraph->getRevisionId()];
  };
  $items = [];
  foreach (['card_group', 'card'] as $bundle) {
    $items[$bundle] = [$make($bundle), $make($bundle), $make($bundle)];
  }
  $make('author');

  $expected = [];
  foreach ($fields as $name => [$bundle, $default, $authored]) {
    $column = $name . '_value';
    [[$id, $old, $vid], [$peer, $first, $second], [$stale, $before, $current]] = $items[$bundle];
    foreach ($prefixes as $prefix) {
      $historical = $prefix === 'paragraph_revision__';
      $table = $prefix . $name;
      // Replace only values created in this transaction by the fixture.
      $database->delete($table)->condition('entity_id', [$id, $peer, $stale], 'IN')->execute();
      $rows = [];
      $seed = static function (int $entity, int $revision, ?string $value, array $overrides = [], ?string $after = NULL, bool $missing = FALSE) use ($database, $table, $bundle, $column, &$rows): void {
        $row = $overrides + [
          'bundle' => $bundle,
          'deleted' => 0,
          'entity_id' => $entity,
          'revision_id' => $revision,
          'langcode' => 'es',
          'delta' => 0,
          $column => $value,
        ];
        if (!$missing) {
          $database->insert($table)->fields($row)->execute();
        }
        $rows[] = [$column => $after ?? $value] + $row;
      };

      // Missing and blank rows, a non-default translation, extra delta,
      // deleted row and orphan. Only a live default-language slot is filled.
      $seed($id, $vid, '', [], $default, !$historical);
      $seed($id, $vid, $authored, ['langcode' => 'en']);
      $seed($id, $vid, $authored, ['delta' => 1]);
      $seed($id, $vid, $authored, ['deleted' => 1]);
      $seed(990001, 990001, '', ['bundle' => 'author']);

      // Keep an authored choice when its other copy is missing.
      $seed($peer, $second, $authored, [], $authored, $historical);
      // Current storage can contain an older revision under the same key.
      $seed($stale, $historical ? $current : $before, $authored);
      if ($historical) {
        $seed($id, $old, $authored);
        $seed($peer, $first, '', [], $default, TRUE);
        $seed($stale, $before, '', [], $default);
      }
      $expected[$table] = $rows;
    }
  }

  // Compare complete tables, including the exact number of inserted rows.
  $normalize = static function (array $rows): array {
    $result = [];
    foreach ($rows as $row) {
      $row = (array) $row;
      ksort($row);
      $result[] = json_encode(array_map('strval', $row), JSON_THROW_ON_ERROR);
    }
    sort($result);
    return $result;
  };
  foreach (['first run', 'repeat'] as $pass) {
    $verify($run() === 1, "Backfill completed on $pass.");
    foreach ($expected as $table => $rows) {
      $actual = $database->select($table, 'f')->fields('f')->execute()->fetchAll();
      $verify($normalize($actual) === $normalize($rows), "$table preserved exact rows on $pass.");
    }
  }
}
finally {
  $transaction->rollBack();
}
$verify($empty(), 'All fixture rows rolled back.');
