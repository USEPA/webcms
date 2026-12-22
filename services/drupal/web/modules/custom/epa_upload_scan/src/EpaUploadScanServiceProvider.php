<?php

declare(strict_types=1);

namespace Drupal\epa_upload_scan;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\epa_upload_scan\EventSubscriber\UploadValidationSubscriber;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Applies EPA policy at contrib's existing validation subscription.
 */
final class EpaUploadScanServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    // Replace the subscriber, preserving its tag. Keep the contrib scanner
    // service so each file is scanned exactly once through the maintained API.
    $container->getDefinition('clamav.file_validation_subscriber')
      ->setClass(UploadValidationSubscriber::class)
      ->setArguments([new Reference('epa_upload_scan.policy')]);
  }

}
