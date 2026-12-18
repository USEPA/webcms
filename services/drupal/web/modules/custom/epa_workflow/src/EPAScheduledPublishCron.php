<?php

namespace Drupal\epa_workflow;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\scheduled_publish\Plugin\Field\FieldType\ScheduledPublish;
use Drupal\scheduled_publish\Service\ScheduledPublishCron;

/**
 * Class EPAScheduledPublishCron copies ScheduledPublishCron.
 *
 * @see Drupal\scheduled_publish\Service\ScheduledPublishCron
 */
class EPAScheduledPublishCron extends ScheduledPublishCron {

  private const LOCK_NAME = 'epa_workflow.scheduled_transitions';
  private const CURSOR_KEY = 'epa_workflow.scheduled_transitions.cursor';
  private const FAILURES_KEY = 'epa_workflow.scheduled_transitions.failures';
  private const MAX_CANDIDATES = 25;
  private const MAX_SECONDS = 60;
  private const LOCK_SECONDS = 3600;
  private const RETRY_SECONDS = 600;
  private const MAX_FAILURES = 1000;

  private bool $running = FALSE;

  /**
   * Original service object.
   *
   * @var \Drupal\scheduled_publish\Service\ScheduledPublishCron
   */
  protected $scheduledPublishCron;

  /**
   * The entity bundle info service.
   *
   * @var \Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  private $entityTypeBundleInfo;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManager
   */
  private $entityFieldManager;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManager
   */
  private $entityTypeManager;

  /**
   * The time component.
   *
   * @var \Drupal\Component\Datetime\Time
   */
  private $dateTime;

  /**
   * The constructor.
   *
   * @param \Drupal\scheduled_publish\Service\ScheduledPublishCron $scheduled_publish_cron
   *   The original service.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entity_type_bundle_info
   *   The entity bundle info service.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $date_time
   *   The datetime.
   */
  public function __construct(ScheduledPublishCron $scheduled_publish_cron, EntityTypeBundleInfoInterface $entity_type_bundle_info, EntityFieldManagerInterface $entity_field_manager, EntityTypeManagerInterface $entity_type_manager, TimeInterface $date_time, ModerationInformationInterface $moderation_info, LoggerChannelFactoryInterface $logger, private readonly LockBackendInterface $cronLock, private readonly StateInterface $state, private readonly Connection $database) {
    $this->scheduledPublishCron = $scheduled_publish_cron;
    $this->entityTypeBundleInfo = $entity_type_bundle_info;
    $this->entityFieldManager = $entity_field_manager;
    $this->entityTypeManager = $entity_type_manager;
    $this->dateTime = $date_time;
    $this->moderationInfo = $moderation_info;
    $this->logger = $logger;
  }

  /**
   * Run field updates.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function doUpdate(): void {
    // Ultimate Cron has its own job lock; also protect direct service calls and
    // other cron entry points. Never release a lock owned by another process.
    if ($this->running || !$this->cronLock->acquire(self::LOCK_NAME, self::LOCK_SECONDS)) {
      return;
    }
    $this->running = TRUE;
    try {
      // Long-lived CLI workers must not resume from state cached before another
      // worker's batch. Read the shared cursor only after acquiring the lock.
      $this->state->resetCache();
      $this->processBatch();
    }
    finally {
      $this->running = FALSE;
      $this->cronLock->release(self::LOCK_NAME);
    }
  }

  /**
   * Processes a bounded batch, resuming after the last attempted revision.
   */
  private function processBatch(): void {
    $started = $this->dateTime->getCurrentTime();
    $cutoff = gmdate('c', $started);
    $selections = [];
    foreach (self::$supportedTypes as $entityType) {
      foreach (array_keys($this->entityTypeBundleInfo->getBundleInfo($entityType)) as $bundleName) {
        foreach ($this->getScheduledFields($entityType, $bundleName) as $scheduledField) {
          foreach (['latestRevision', 'currentRevision'] as $limiter) {
            $key = implode(':', [$entityType, $bundleName, $scheduledField, $limiter]);
            $selections[$key] = [$entityType, $bundleName, $scheduledField, $limiter];
          }
        }
      }
    }
    if (!$selections) {
      return;
    }

    $keys = array_keys($selections);
    $cursor = $this->state->get(self::CURSOR_KEY, []);
    $index = array_search($cursor['selection'] ?? '', $keys, TRUE);
    $index = $index === FALSE ? 0 : $index;
    $positions = array_intersect_key($cursor['revisions'] ?? [], $selections);
    $failures = array_filter($this->state->get(self::FAILURES_KEY, []), static fn ($retryAt) => $retryAt > $started);
    $seen = [];
    $attempted = 0;
    $completedSelections = 0;

    try {
      while ($completedSelections < count($keys) && $attempted < self::MAX_CANDIDATES && $this->dateTime->getCurrentTime() - $started < self::MAX_SECONDS) {
        $key = $keys[$index];
        $lastRevision = (int) ($positions[$key] ?? 0);
        [$entityType, $bundleName, $scheduledField, $limiter] = $selections[$key];
        /** @var \Drupal\Core\Entity\RevisionableStorageInterface $storage */
        $storage = $this->entityTypeManager->getStorage($entityType);
        $revisionKey = $storage->getEntityType()->getKey('revision');
        $remaining = self::MAX_CANDIDATES - $attempted;
        $query = $storage->getQuery('AND')
          ->condition($entityType === 'media' ? 'bundle' : 'type', $bundleName)
          ->condition($scheduledField, $cutoff, '<=')
          ->condition($revisionKey, $lastRevision, '>')
          ->accessCheck(FALSE);
        $query->$limiter();
        $query->sort($revisionKey, 'ASC')->range(0, $remaining);
        $entities = $query->execute();

        foreach ($entities as $entityRevision => $entityId) {
          if ($this->dateTime->getCurrentTime() - $started >= self::MAX_SECONDS) {
            return;
          }
          // Refresh only our own lease before starting another entity save.
          if (!$this->cronLock->acquire(self::LOCK_NAME, self::LOCK_SECONDS)) {
            return;
          }
          $attempted++;
          $failureKey = implode(':', [$entityType, $entityRevision, $scheduledField]);
          $transaction = NULL;
          try {
            if (!isset($seen[$failureKey]) && !isset($failures[$failureKey])) {
              $seen[$failureKey] = TRUE;
              $transaction = $this->database->startTransaction();
              $entity = $storage->loadRevision($entityRevision);
              if ($entity instanceof ContentEntityBase) {
                $this->updateEntityField($entity, $scheduledField, $started);
              }
              // Drupal commits when the transaction leaves scope.
              unset($transaction);
            }
          }
          catch (\Throwable $exception) {
            if (isset($transaction)) {
              $transaction->rollBack();
              unset($transaction);
            }
            // No immediate retry: repeating a locked or broken entity in this
            // run amplifies contention and can starve the rest of the backlog.
            $failures[$failureKey] = $this->dateTime->getCurrentTime() + self::RETRY_SECONDS;
            $this->logFailure($entityType, $entityId, $entityRevision, $exception);
          }
          finally {
            // Discard mutated objects after both successful and failed saves.
            $storage->resetCache([$entityId]);
            $lastRevision = (int) $entityRevision;
            $positions[$key] = $lastRevision;
            $this->state->set(self::CURSOR_KEY, ['selection' => $key, 'revisions' => $positions]);
          }
        }

        if (count($entities) < $remaining) {
          $positions[$key] = 0;
        }
        // Rotate even when a selection has more work. Continuous arrivals or a
        // large latest-revision backlog must not starve current revisions.
        $index = ($index + 1) % count($keys);
        $completedSelections++;
        $this->state->set(self::CURSOR_KEY, ['selection' => $keys[$index], 'revisions' => $positions]);
      }
    }
    finally {
      // Bound diagnostic retry state as well as candidate memory usage.
      $this->state->set(self::FAILURES_KEY, array_slice($failures, -self::MAX_FAILURES, NULL, TRUE));
      $this->logger->get('epa_workflow')->info('Scheduled transition batch attempted @count candidates in @seconds seconds. Remaining transitions are retained for subsequent runs.', [
        '@count' => $attempted,
        '@seconds' => $this->dateTime->getCurrentTime() - $started,
      ]);
    }
  }

  /**
   * Records the original cause, not only an EntityStorageException wrapper.
   */
  private function logFailure(string $entityType, $entityId, $revision, \Throwable $exception): void {
    $causes = [];
    $cause = $exception;
    do {
      $causes[] = get_class($cause) . ': ' . substr($cause->getMessage(), 0, 2000);
      $cause = $cause->getPrevious();
    } while ($cause && count($causes) < 5);
    $this->logger->get('epa_workflow')->error('Scheduled transition failed for @type @id (revision @revision); retry deferred. Causes: @causes Trace: @trace', [
      '@type' => $entityType,
      '@id' => $entityId,
      '@revision' => $revision,
      '@causes' => implode(' <- ', $causes),
      '@trace' => substr($exception->getTraceAsString(), 0, 16000),
    ]);
  }

  /**
   * Returns scheduled publish fields.
   *
   * @param string $entityTypeName
   * @param string $bundleName
   *
   * @return array
   */
  private function getScheduledFields(string $entityTypeName, string $bundleName): array {
    $scheduledFields = [];
    $fields = $this->entityFieldManager
      ->getFieldDefinitions($entityTypeName, $bundleName);
    foreach ($fields as $fieldName => $field) {
      /** @var FieldConfig $field */
      if (strpos($fieldName, 'field_') !== FALSE) {
        if ($field->getType() === 'scheduled_publish') {
          $scheduledFields[] = $fieldName;
        }
      }
    }

    return $scheduledFields;
  }

  /**
   * Update scheduled publish fields.
   *
   * @param \Drupal\Core\Entity\ContentEntityBase $entity
   * @param string $scheduledField
   *
   * @throws \Exception
   */
  private function updateEntityField(ContentEntityBase $entity, string $scheduledField, int $cutoff): void {
    /** @var FieldItemList $scheduledEntity */
    $scheduledEntity = $entity->get($scheduledField);
    $scheduledValue = $scheduledEntity->getValue();
    if (empty($scheduledValue)) {
      return;
    }

    $datetime_utc = (new \DateTimeImmutable('@' . $cutoff))->setTimezone(new \DateTimeZone(ScheduledPublish::STORAGE_TIMEZONE));
    $processed = 0;
    foreach ($scheduledValue as $value) {
      if ($processed >= self::MAX_CANDIDATES || $this->dateTime->getCurrentTime() - $cutoff >= self::MAX_SECONDS) {
        return;
      }
      $scheduled_date = new \DateTime($value['value'], new \DateTimeZone(ScheduledPublish::STORAGE_TIMEZONE));
      if ($scheduled_date <= $datetime_utc) {
        // A successful save can schedule additional transitions in hooks. Read
        // the current field so the next save cannot overwrite those additions.
        $remaining = $entity->get($scheduledField)->getValue();
        $delta = array_search($value, $remaining, TRUE);
        if ($delta !== FALSE) {
          unset($remaining[$delta]);
          $this->updateEntity($entity, $value['moderation_state'], $scheduledField, array_values($remaining));
          $processed++;
        }
      }
    }
  }

  /**
   * Returns timestamp from ISO-8601 datetime.
   *
   * @param string $dateIso8601
   *
   * @return int
   *
   * @throws \Exception
   */
  private function getTimestampFromIso8601(string $dateIso8601): int {
    $datetime = new \DateTime($dateIso8601, new \DateTimeZone(ScheduledPublish::STORAGE_TIMEZONE));
    $datetime->setTimezone(new \DateTimeZone(date_default_timezone_get()));

    return $datetime->getTimestamp();
  }

  /**
   * Updates entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityBase $entity
   * @param string $moderationState
   * @param string $scheduledPublishField
   * @param $scheduledValue
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *
   * @todo Use a better key.
   */
  private function updateEntity(ContentEntityBase $entity, string $moderationState, string $scheduledPublishField, $scheduledValue): void {
    $entity->set($scheduledPublishField, $scheduledValue);
    $entity->set('moderation_state', $moderationState);
    $entity->setRevisionCreationTime($this->dateTime->getCurrentTime());
    $entity->setRevisionLogMessage(t('Created by an automated transition based on revision %vid',
      ['%vid' => $entity->getLoadedRevisionId(), '@current_status' => $moderationState]));
    $entity->set('epa_revision_automated', 1);
    $entity->save();
  }

}
