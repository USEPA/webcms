<?php

namespace Drupal\epa_workflow;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Inspects scheduled transitions without loading or saving content entities.
 */
final class WorkflowCronDiagnostics {

  /**
   * Constructs the read-only inventory collector.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $bundleInfo
   *   The entity bundle information service.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $fieldManager
   *   The entity field manager.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityTypeBundleInfoInterface $bundleInfo,
    private readonly EntityFieldManagerInterface $fieldManager,
  ) {}

  /**
   * Counts overdue revisions using the EPA cron's revision selection semantics.
   *
   * Counts describe revisions, not individual transitions or queue items.
   * Latest and current results can overlap and must not be added together.
   * Query failures are reported independently so other fields can be inspected.
   *
   * @param \DateTimeImmutable $now
   *   The fixed cutoff time for all queries.
   *
   * @return array
   *   Counts and bounded revision samples for node and media scheduled fields.
   */
  public function inventory(\DateTimeImmutable $now): array {
    $cutoff = $now->setTimezone(new \DateTimeZone('UTC'))->format('c');
    $rows = [];

    foreach (['node', 'media'] as $entityType) {
      foreach (array_keys($this->bundleInfo->getBundleInfo($entityType)) as $bundle) {
        $fields = $this->fieldManager->getFieldDefinitions($entityType, $bundle);
        foreach ($fields as $fieldName => $field) {
          if (strpos($fieldName, 'field_') === FALSE || $field->getType() !== 'scheduled_publish') {
            continue;
          }

          foreach (['latestRevision', 'currentRevision'] as $revisionLimiter) {
            $row = [
              'entity_type' => $entityType,
              'bundle' => $bundle,
              'field' => $fieldName,
              'revision_selection' => $revisionLimiter,
            ];
            try {
              $query = $this->entityTypeManager->getStorage($entityType)->getQuery('AND');
              $query->condition($entityType === 'media' ? 'bundle' : 'type', $bundle);
              $query->condition($fieldName, $cutoff, '<=');
              $query->accessCheck(FALSE);
              $query->$revisionLimiter();

              $countQuery = clone $query;
              $row['overdue_revision_count'] = (int) $countQuery->count()->execute();
              // Bound the sample; never load every overdue revision into PHP.
              $query->sort($fieldName, 'ASC');
              $query->range(0, 10);
              $row['sample'] = [];
              foreach ($query->execute() as $revisionId => $entityId) {
                $row['sample'][] = [
                  'entity_id' => (int) $entityId,
                  'revision_id' => (int) $revisionId,
                ];
              }
            }
            catch (\Exception $exception) {
              // Exception text can contain SQL parameters; report only its type.
              $row['error_class'] = get_class($exception);
            }
            $rows[] = $row;
          }
        }
      }
    }

    return $rows;
  }

}
