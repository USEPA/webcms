<?php

namespace Drupal\Tests\epa_workflow\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\State\StateInterface;
use Drupal\epa_workflow\EPAScheduledPublishCron;
use Drupal\node\Entity\Node;
use Drupal\scheduled_publish\Service\ScheduledPublishCron;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\epa_workflow\EPAScheduledPublishCron
 * @group epa_workflow
 */
class EPAScheduledPublishCronTest extends UnitTestCase {

  private array $stateData = [];
  private array $persisted = [];
  private array $loaded = [];
  private array $saved = [];
  private array $errors = [];
  private array $queries = [];
  private array $saveFailures = [];
  private array $afterSave = [];
  private int $now = 1800000000;
  private int $saveDuration = 0;
  private bool $lockAvailable = TRUE;
  private int $releases = 0;
  private int $rollbacks = 0;
  private bool $queryFails = FALSE;

  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  private function due(): array {
    return ['value' => gmdate('Y-m-d\TH:i:s', $this->now - 100), 'moderation_state' => 'published'];
  }

  private function entity(int $revision): Node {
    $values = $this->persisted[$revision];
    $entity = $this->createMock(Node::class);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('getValue')->willReturnCallback(static function () use (&$values) {
      return $values;
    });
    $entity->method('get')->with('field_scheduled_transition')->willReturn($field);
    $entity->method('set')->willReturnCallback(static function ($name, $value) use (&$values, $entity) {
      if ($name === 'field_scheduled_transition') {
        $values = $value;
      }
      return $entity;
    });
    $entity->method('getLoadedRevisionId')->willReturn($revision);
    $entity->method('save')->willReturnCallback(function () use ($revision, &$values) {
      if (isset($this->saveFailures[$revision])) {
        throw $this->saveFailures[$revision];
      }
      if (isset($this->afterSave[$revision]) && !in_array($this->afterSave[$revision], $values, TRUE)) {
        $values[] = $this->afterSave[$revision];
      }
      $this->persisted[$revision] = $values;
      $this->saved[] = $revision;
      $this->now += $this->saveDuration;
      return 2;
    });
    return $entity;
  }

  private function runner(array $latest, array $current = []): EPAScheduledPublishCron {
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('getKey')->with('revision')->willReturn('vid');
    $storage->method('getEntityType')->willReturn($definition);
    $storage->expects($this->never())->method('delete');
    $storage->method('loadRevision')->willReturnCallback(function ($revision) {
      $this->loaded[] = $revision;
      return $this->entity($revision);
    });
    $storage->method('getQuery')->willReturnCallback(function () use ($latest, $current) {
      if ($this->queryFails) {
        throw new \RuntimeException('Query failed');
      }
      $query = $this->createMock(QueryInterface::class);
      $limiter = '';
      $after = 0;
      $limit = 0;
      $query->method('condition')->willReturnCallback(static function ($name, $value) use (&$after, $query) {
        if ($name === 'vid') {
          $after = $value;
        }
        return $query;
      });
      $query->method('accessCheck')->with(FALSE)->willReturnSelf();
      $query->method('latestRevision')->willReturnCallback(static function () use (&$limiter, $query) {
        $limiter = 'latest';
        return $query;
      });
      $query->method('currentRevision')->willReturnCallback(static function () use (&$limiter, $query) {
        $limiter = 'current';
        return $query;
      });
      $query->method('sort')->with('vid', 'ASC')->willReturnSelf();
      $query->method('range')->willReturnCallback(static function ($start, $length) use (&$limit, $query) {
        $limit = $length;
        return $query;
      });
      $query->method('execute')->willReturnCallback(function () use (&$limiter, &$after, &$limit, $latest, $current) {
        $this->queries[] = [$limiter, $after, $limit];
        $this->assertGreaterThan(0, $limit);
        $this->assertLessThanOrEqual(25, $limit);
        $rows = $limiter === 'latest' ? $latest : $current;
        $rows = array_filter($rows, static fn ($revision) => $revision > $after, ARRAY_FILTER_USE_KEY);
        ksort($rows);
        return array_slice($rows, 0, $limit, TRUE);
      });
      return $query;
    });

    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('node')->willReturn($storage);
    $bundles = $this->createMock(EntityTypeBundleInfoInterface::class);
    $bundles->method('getBundleInfo')->willReturnMap([
      ['node', ['page' => []]],
      ['media', []],
    ]);
    $field = $this->createMock(FieldDefinitionInterface::class);
    $field->method('getType')->willReturn('scheduled_publish');
    $fields = $this->createMock(EntityFieldManagerInterface::class);
    $fields->method('getFieldDefinitions')->willReturn(['field_scheduled_transition' => $field]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn () => $this->now);
    $channel = $this->createMock(LoggerChannelInterface::class);
    $channel->method('error')->willReturnCallback(function ($message, $context) {
      $this->errors[] = $context;
    });
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($channel);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(fn () => $this->lockAvailable);
    $lock->method('release')->willReturnCallback(function () {
      $this->releases++;
    });
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(fn ($key, $default = NULL) => $this->stateData[$key] ?? $default);
    $state->method('set')->willReturnCallback(function ($key, $value) {
      $this->stateData[$key] = $value;
    });
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturnCallback(function () {
      $transaction = $this->createMock(Transaction::class);
      $transaction->method('rollBack')->willReturnCallback(function () {
        $this->rollbacks++;
      });
      return $transaction;
    });
    return new EPAScheduledPublishCron(
      $this->createMock(ScheduledPublishCron::class), $bundles, $fields,
      $manager, $time, $this->createMock(ModerationInformationInterface::class),
      $logger, $lock, $state, $database,
    );
  }

  public function testAnotherWorkerPreventsProcessingAndIsNotUnlocked(): void {
    $this->lockAvailable = FALSE;
    $this->runner([1 => 1])->doUpdate();
    $this->assertSame([], $this->queries);
    $this->assertSame([], $this->loaded);
    $this->assertSame(0, $this->releases);
  }

  public function testBatchLimitResumesAndRotatesToCurrentRevisions(): void {
    $latest = array_combine(range(1, 30), range(1, 30));
    foreach ($latest as $revision) {
      $this->persisted[$revision] = [$this->due()];
    }
    $this->persisted[31] = [$this->due()];
    $runner = $this->runner($latest, [31 => 31]);
    $runner->doUpdate();
    $this->assertCount(25, $this->saved);
    $this->assertSame('node:page:field_scheduled_transition:currentRevision', $this->stateData['epa_workflow.scheduled_transitions.cursor']['selection']);
    $runner->doUpdate();
    $this->assertCount(31, $this->saved);
    $this->assertSame(31, $this->saved[25]);
    $this->assertSame(['latest', 25, 24], $this->queries[2]);
    $this->assertSame(2, $this->releases);
  }

  public function testOverlappingSelectionsLoadEachRevisionOnlyOnce(): void {
    $this->persisted[1] = [$this->due()];
    $this->runner([1 => 1], [1 => 1])->doUpdate();
    $this->assertSame([1], $this->loaded);
    $this->assertSame([1], $this->saved);
  }

  public function testFailedSaveIsRetainedDeferredAndDoesNotBlockOthers(): void {
    $due = $this->due();
    $this->persisted = [1 => [$due], 2 => [$due]];
    $this->saveFailures[1] = new EntityStorageException('Save failed', 0, new \RuntimeException('1205 Lock wait timeout'));
    $runner = $this->runner([1 => 1, 2 => 2]);
    $runner->doUpdate();
    $this->assertSame([$due], $this->persisted[1]);
    $this->assertSame([], $this->persisted[2]);
    $this->assertSame([2], $this->saved);
    $this->assertStringContainsString('1205 Lock wait timeout', $this->errors[0]['@causes']);
    $this->assertSame(1, $this->rollbacks);
    $runner->doUpdate();
    $this->assertSame(1, count(array_keys($this->loaded, 1, TRUE)));
    $this->now += 601;
    unset($this->saveFailures[1]);
    $runner->doUpdate();
    $this->assertSame([], $this->persisted[1]);
  }

  public function testPhpErrorIsAttributedAndOtherRevisionsContinue(): void {
    $this->persisted = [1 => [$this->due()], 2 => [$this->due()]];
    $this->saveFailures[1] = new \Error('Rendering stack exhausted');
    $this->runner([1 => 1, 2 => 2])->doUpdate();
    $this->assertSame([2], $this->saved);
    $this->assertSame(1, $this->errors[0]['@revision']);
    $this->assertStringContainsString('Rendering stack exhausted', $this->errors[0]['@causes']);
    $this->assertSame(1, $this->rollbacks);
    $this->assertSame(1, $this->releases);
  }

  public function testElapsedBudgetStopsBeforeNextSaveAndResumes(): void {
    $this->persisted = [1 => [$this->due()], 2 => [$this->due()]];
    $this->saveDuration = 61;
    $runner = $this->runner([1 => 1, 2 => 2]);
    $runner->doUpdate();
    $this->assertSame([1], $this->saved);
    $runner->doUpdate();
    $this->assertSame([1, 2], $this->saved);
  }

  public function testFutureTransitionsAndHookAdditionsArePreserved(): void {
    $due = $this->due();
    $secondDue = $due;
    $secondDue['moderation_state'] = 'published_needs_review';
    $future = ['value' => gmdate('Y-m-d\TH:i:s', $this->now + 86400), 'moderation_state' => 'unpublished'];
    $added = ['value' => gmdate('Y-m-d\TH:i:s', $this->now + 172800), 'moderation_state' => 'published_needs_review'];
    $this->persisted[1] = [$due, $secondDue, $future];
    $this->afterSave[1] = $added;
    $this->runner([1 => 1])->doUpdate();
    $this->assertSame([$future, $added], $this->persisted[1]);
  }

  public function testQueryFailureStillReleasesOwnedLock(): void {
    $this->queryFails = TRUE;
    try {
      $this->runner([])->doUpdate();
      $this->fail('A query failure must remain visible.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Query failed', $exception->getMessage());
      $this->assertSame(1, $this->releases);
    }
  }

}
