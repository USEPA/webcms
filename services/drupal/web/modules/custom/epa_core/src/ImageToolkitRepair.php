<?php

namespace Drupal\epa_core;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Utility\UpdateException;

/**
 * Repairs an empty toolkit without changing an explicitly selected alternative.
 */
final class ImageToolkitRepair {

  public function __construct(private readonly ConfigFactoryInterface $configFactory) {}

  /**
   * Repairs active storage only; configuration overrides must be fixed at source.
   */
  public function repair(bool $gdAvailable): string {
    $config = $this->configFactory->getEditable('system.image');
    $stored = $config->get('toolkit');

    if ($stored !== NULL && $stored !== '' && $stored !== 'gd') {
      return 'The explicitly selected image toolkit was preserved.';
    }
    if (!$gdAvailable) {
      throw new UpdateException('GD must be enabled in the PHP runtime running this update. Rebuild the Drush image with GD before retrying.');
    }

    if ($stored === NULL || $stored === '') {
      $effective = $this->configFactory->get('system.image')->get('toolkit');
      if ($effective !== NULL && $effective !== '' && $effective !== 'gd') {
        throw new UpdateException('A configuration override selects a different image toolkit. Resolve the system.image override before retrying.');
      }
      $config->set('toolkit', 'gd')->save(TRUE);
    }

    if ($this->configFactory->get('system.image')->get('toolkit') !== 'gd') {
      throw new UpdateException('Active storage selects GD, but a configuration override changes system.image.toolkit. Correct the override before retrying.');
    }

    return 'The GD image toolkit is configured and available.';
  }

}
