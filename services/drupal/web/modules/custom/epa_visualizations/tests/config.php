<?php

/**
 * @file
 * Compare relevant synchronized configuration with the transformed export.
 */

$sync = \Drupal::service('config.storage.sync');
$export = \Drupal::service('config.storage.export');
$names = [
  'core.extension',
  'core.entity_view_display.node.page.default',
  'user.role.layout_editor',
  'user.role.system_editor',
  'user.role.system_webmaster',
  'clamav.settings',
];
$errors = [];
foreach ($names as $name) {
  if ($sync->read($name) !== $export->read($name)) {
    $errors[] = $name;
  }
}
// A split removes optional extensions and grants from the shared export.
// Check the effective configuration after import as well.
$active = \Drupal::service('config.storage');
$modules = $active->read('core.extension')['module'];
$display = $active->read('core.entity_view_display.node.page.default');
$rules = $display['third_party_settings']['layout_builder_restrictions']['entity_view_mode_restriction'] ?? [];
$blocks = $rules['allowlisted_blocks']['EPA Visualizations'] ?? [];
if (!isset($modules['epa_visualizations']) || !in_array('epa_visualizations_respiratory', $blocks, TRUE)) {
  $errors[] = 'Respiratory block unavailable';
}
$split = \Drupal::config('config_split.config_split.model_library');
if (!$split->isNew() && (bool) $split->get('status') !== isset($modules['epa_model_library'])) {
  $errors[] = 'Model library activation differs from the configured split';
}
if (isset($modules['epa_model_library'])) {
  if (!isset($modules['epa_upload_scan'], $modules['clamav']) || !in_array('epa_model_library_viewer', $blocks, TRUE)) {
    $errors[] = 'Library prerequisites missing';
  }
  foreach (['layout_editor', 'system_editor', 'system_webmaster'] as $role) {
    $permissions = $active->read('user.role.' . $role)['permissions'] ?? [];
    if (!in_array('submit epa models', $permissions, TRUE) || in_array('publish epa models', $permissions, TRUE) !== ($role !== 'layout_editor')) {
      $errors[] = 'Unexpected model grants for ' . $role;
    }
  }
}
if ($errors) {
  throw new RuntimeException(implode(PHP_EOL, $errors));
}
print "Visualization configuration checks passed." . PHP_EOL;
