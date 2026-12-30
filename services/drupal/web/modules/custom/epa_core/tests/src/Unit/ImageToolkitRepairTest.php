<?php

namespace Drupal\Tests\epa_core\Unit;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Utility\UpdateException;
use Drupal\epa_core\ImageToolkitRepair;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\epa_core\ImageToolkitRepair
 * @group epa_core
 */
class ImageToolkitRepairTest extends UnitTestCase {

  private function repairer(&$stored, &$saves, $override = FALSE): ImageToolkitRepair {
    $editable = $this->createMock(Config::class);
    $editable->method('get')->with('toolkit')->willReturnCallback(static function () use (&$stored) {
      return $stored;
    });
    $editable->method('set')->willReturnCallback(static function ($key, $value) use (&$stored, $editable) {
      $stored = $value;
      return $editable;
    });
    $editable->method('save')->willReturnCallback(static function () use (&$saves, $editable) {
      $saves++;
      return $editable;
    });
    $effective = $this->createMock(ImmutableConfig::class);
    $effective->method('get')->with('toolkit')->willReturnCallback(static function () use (&$stored, $override) {
      return $override === FALSE ? $stored : $override;
    });
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('getEditable')->with('system.image')->willReturn($editable);
    $factory->method('get')->with('system.image')->willReturn($effective);
    return new ImageToolkitRepair($factory);
  }

  public function testEmptyToolkitIsRepairedOnce(): void {
    $stored = '';
    $saves = 0;
    $repairer = $this->repairer($stored, $saves);
    $repairer->repair(TRUE);
    $repairer->repair(TRUE);
    $this->assertSame('gd', $stored);
    $this->assertSame(1, $saves);
  }

  public function testMissingToolkitIsRepaired(): void {
    $stored = NULL;
    $saves = 0;
    $this->repairer($stored, $saves)->repair(TRUE);
    $this->assertSame('gd', $stored);
    $this->assertSame(1, $saves);
  }

  public function testAlternativeToolkitIsPreserved(): void {
    $stored = 'imagemagick';
    $saves = 0;
    $this->repairer($stored, $saves)->repair(FALSE);
    $this->assertSame('imagemagick', $stored);
    $this->assertSame(0, $saves);
  }

  public function testMissingGdFailsBeforeSaving(): void {
    $stored = '';
    $saves = 0;
    try {
      $this->repairer($stored, $saves)->repair(FALSE);
      $this->fail('An unavailable runtime extension must not be ignored.');
    }
    catch (UpdateException $exception) {
      $this->assertStringContainsString('GD must be enabled', $exception->getMessage());
      $this->assertSame('', $stored);
      $this->assertSame(0, $saves);
    }
  }

  public function testConflictingOverrideIsReported(): void {
    $stored = '';
    $saves = 0;
    $this->expectException(UpdateException::class);
    $this->expectExceptionMessage('configuration override');
    $this->repairer($stored, $saves, 'imagemagick')->repair(TRUE);
  }

  public function testEmptyOverrideCannotHideSuccessfulStorageRepair(): void {
    $stored = '';
    $saves = 0;
    $this->expectException(UpdateException::class);
    $this->expectExceptionMessage('Correct the override');
    $this->repairer($stored, $saves, '')->repair(TRUE);
  }

}
