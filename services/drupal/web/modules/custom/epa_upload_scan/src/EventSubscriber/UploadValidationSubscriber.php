<?php

declare(strict_types=1);

namespace Drupal\epa_upload_scan\EventSubscriber;

use Drupal\epa_upload_scan\UploadPolicy;
use Drupal\file\Validation\FileValidationEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Checks incoming files after field validation and before storage.
 */
final class UploadValidationSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(private readonly UploadPolicy $policy) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [FileValidationEvent::class => ['validate', -100]];
  }

  /**
   * Adds a violation for every result except an explicit clean scan.
   */
  public function validate(FileValidationEvent $event): void {
    // Existing references also validate when editing or removing attachments.
    // Replacing their bytes is a separate ingress requiring its own audit.
    if (!$event->file->isNew() || count($event->violations)) {
      return;
    }
    $message = $this->policy->inspect($event->file);
    if ($message !== NULL) {
      $event->violations->add(new ConstraintViolation(
        $message, $message, [], $event->file, '', NULL,
        NULL, 'epa_upload_scan.rejected',
      ));
    }
  }

}
