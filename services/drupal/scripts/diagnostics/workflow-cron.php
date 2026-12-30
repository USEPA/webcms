<?php

/**
 * @file
 * Read-only WEBSUP-2175 diagnostics; does not invoke cron or save configuration.
 *
 * Run from the Drupal project on the authorized target site:
 * drush --uri=https://SITE php:script scripts/diagnostics/workflow-cron.php
 *
 * No environment variables other than the three named below are collected.
 * Output contains internal entity/revision IDs; review it before sharing.
 * Normal Drupal/Drush bootstrap may populate caches.
 */

use Drupal\epa_workflow\WorkflowCronDiagnostics;

$container = \Drupal::getContainer();
$configFactory = $container->get('config.factory');
$storedImage = $container->get('config.storage')->read('system.image');
$toolkit = $configFactory->get('system.image')->get('toolkit');
$toolkitDefinitions = $container->get('image.toolkit.manager')->getDefinitions();
$environmentState = getenv('WEBCMS_ENV_STATE') ?: NULL;
$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

$report = [
  'ticket' => 'WEBSUP-2175',
  'collected_at_utc' => $now->format(\DateTimeInterface::ATOM),
  'runtime' => [
    'php_version' => PHP_VERSION,
    'php_sapi' => PHP_SAPI,
    'memory_limit' => ini_get('memory_limit'),
    'max_execution_time' => ini_get('max_execution_time'),
    'zend.max_allowed_stack_size' => ini_get('zend.max_allowed_stack_size'),
    'zend.reserved_stack_size' => ini_get('zend.reserved_stack_size'),
    'site_path' => $container->getParameter('site.path'),
    'environment' => getenv('WEBCMS_SITE') ?: NULL,
    'language' => getenv('WEBCMS_LANG') ?: NULL,
    'environment_state' => $environmentState,
    'workflow_skipped_for_migration' => $environmentState === 'migration',
  ],
  'image_toolkit' => [
    'stored' => $storedImage['toolkit'] ?? NULL,
    'effective' => $toolkit,
    'stored_differs_from_effective' => ($storedImage['toolkit'] ?? NULL) !== $toolkit,
    'available_plugin_ids' => array_keys($toolkitDefinitions),
    'effective_plugin_discovered' => is_string($toolkit) && isset($toolkitDefinitions[$toolkit]),
    'gd_extension_loaded' => extension_loaded('gd'),
  ],
  'epa_core_schema_version' => $container->get('keyvalue')->get('system.schema')->get('epa_core'),
  'cron_jobs' => [],
  'scheduled_processing_state' => [
    'cursor' => $container->get('state')->get('epa_workflow.scheduled_transitions.cursor', []),
    'deferred_revisions' => $container->get('state')->get('epa_workflow.scheduled_transitions.failures', []),
    'candidate_limit' => 25,
    'cooperative_time_budget_seconds' => 60,
    'failure_retry_delay_seconds' => 600,
  ],
  'inventory_notes' => [
    'Counts are overdue revisions, not queued cron executions or individual transitions.',
    'Latest and current revision counts may overlap; do not sum them.',
    'Samples contain at most 10 revisions per selection, ordered by scheduled date.',
    'Queries use the same UTC cutoff and field/revision filters as EPA workflow cron.',
    'No transitions, configuration, logs, queues, or locks are changed by this script.',
    'This CLI context does not establish the configuration or limits of a web-triggered run.',
    'The time budget is checked between queries/saves; it cannot interrupt a blocked database statement or a running template.',
    'A query error is reported by class only; inspect restricted site logs for details.',
  ],
];

foreach (['epa_workflow_cron', 'scheduled_publish_cron'] as $jobId) {
  $job = $configFactory->get('ultimate_cron.job.' . $jobId);
  $report['cron_jobs'][$jobId] = [
    'config_exists' => !$job->isNew(),
    'enabled' => $job->get('status'),
    'callback' => $job->get('callback'),
    'scheduler_id' => $job->get('scheduler.id'),
    'schedule_rules' => $job->get('scheduler.configuration.rules'),
    'launcher_id' => $job->get('launcher.id'),
    'lock_timeout' => $job->get('launcher.configuration.timeouts.lock_timeout'),
  ];
}

$diagnostics = new WorkflowCronDiagnostics(
  $container->get('entity_type.manager'),
  $container->get('entity_type.bundle.info'),
  $container->get('entity_field.manager'),
);
$report['scheduled_transition_inventory'] = $diagnostics->inventory($now);

print json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
