<?php

namespace Drupal\Tests\epa_workflow\Unit;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\epa_workflow\WorkflowCronDiagnostics;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\epa_workflow\WorkflowCronDiagnostics
 * @group epa_workflow
 */
class WorkflowCronDiagnosticsTest extends UnitTestCase {

  public function testCountsAndSamplesDoNotLoadOrChangeContent(): void {
    $ranges = [];
    $storage = $this->createMock(RevisionableStorageInterface::class);
    foreach (['load', 'loadRevision', 'save', 'delete', 'deleteRevision'] as $method) {
      $storage->expects($this->never())->method($method);
    }
    $storage->method('getQuery')->willReturnCallback(function () use (&$ranges) {
      $query = $this->createMock(QueryInterface::class);
      $query->method('condition')->willReturnSelf();
      $query->method('accessCheck')->with(FALSE)->willReturnSelf();
      $query->method('latestRevision')->willReturnSelf();
      $query->method('currentRevision')->willReturnSelf();
      $query->method('sort')->willReturnSelf();
      $query->method('range')->willReturnCallback(static function ($start, $length) use (&$ranges, $query) {
        $ranges[] = [$start, $length];
        return $query;
      });
      $query->method('count')->willReturnCallback(function () {
        $count = $this->createMock(QueryInterface::class);
        $count->method('execute')->willReturn(50);
        return $count;
      });
      $query->method('execute')->willReturn([100 => 10]);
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

    $rows = (new WorkflowCronDiagnostics($manager, $bundles, $fields))
      ->inventory(new \DateTimeImmutable('2026-12-17T19:00:00Z'));
    $this->assertSame([[0, 10], [0, 10]], $ranges);
    $this->assertCount(2, $rows);
    $this->assertSame('latestRevision', $rows[0]['revision_selection']);
    $this->assertSame('currentRevision', $rows[1]['revision_selection']);
    $this->assertSame(50, $rows[0]['overdue_revision_count']);
    $this->assertSame([['entity_id' => 10, 'revision_id' => 100]], $rows[0]['sample']);
  }

}
