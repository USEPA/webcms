<?php

declare(strict_types=1);

namespace Drupal\epa_upload_scan\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\epa_upload_scan\EventSubscriber\UploadValidationSubscriber;
use Drupal\epa_upload_scan\UploadPolicy;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Inventories file fields and surfaces coverage boundaries without file data.
 */
final class UploadScanCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs the coverage command.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'epa_upload_scan.policy')]
    private readonly UploadPolicy $policy,
    #[Autowire(service: 'clamav.file_validation_subscriber')]
    private readonly EventSubscriberInterface $subscriber,
  ) {
    parent::__construct();
  }

  /**
   * Reports active file policies; does not scan or change existing files.
   */
  #[CLI\Command(name: 'epa-upload-scan:audit')]
  public function audit(): int {
    $covered = $this->subscriber instanceof UploadValidationSubscriber;
    $ready = $this->policy->ready();
    $this->output()->writeln(json_encode([
      'scanner_ready' => $ready,
      'epa_validation_subscriber' => $covered,
      'coverage' => 'New files passed through file.validator; not a sitewide write guarantee.',
    ], JSON_THROW_ON_ERROR));
    $fields = $this->entityTypeManager->getStorage('field_config')->loadMultiple();
    foreach ($fields as $field) {
      if (!in_array($field->getType(), ['file', 'image'], TRUE)) {
        continue;
      }
      $this->output()->writeln(json_encode([
        'field' => $field->id(),
        'extensions' => $field->getSetting('file_extensions'),
        'maximum' => $field->getSetting('max_filesize') ?: 'PHP/application limit',
        'scheme' => $field->getFieldStorageDefinition()->getSetting('uri_scheme'),
      ], JSON_THROW_ON_ERROR));
    }
    foreach (['webform', 'media_entity_file_replace', 'media', 'rest', 'jsonapi'] as $module) {
      $this->output()->writeln(json_encode([
        'module' => $module,
        'enabled' => $this->moduleHandler->moduleExists($module),
      ], JSON_THROW_ON_ERROR));
    }
    // Webform configuration can be excluded from the sync directory.
    if ($this->moduleHandler->moduleExists('webform')) {
      $storage = $this->entityTypeManager->getStorage('webform');
      $types = [
        'managed_file',
        'webform_audio_file',
        'webform_document_file',
        'webform_image_file',
        'webform_video_file',
        'webform_signature',
      ];
      foreach ($storage->loadMultiple() as $form) {
        foreach ($form->getElementsDecodedAndFlattened() ?: [] as $key => $element) {
          $type = $element['#type'] ?? '';
          if (in_array($type, $types, TRUE)) {
            $this->output()->writeln(json_encode([
              'webform' => $form->id(),
              'element' => $key,
              'type' => $type,
              'review' => $type === 'webform_signature' ? 'generated file' : 'managed upload',
            ], JSON_THROW_ON_ERROR));
          }
        }
      }
    }
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple();
    foreach ($roles as $role) {
      if ($role->hasPermission('administer clamav')) {
        $this->output()->writeln(json_encode([
          'scanner_admin_role' => $role->id(),
          'administrator' => $role->isAdmin(),
        ], JSON_THROW_ON_ERROR));
      }
    }
    $ignored = $this->configFactory->get('config_ignore.settings')->get('ignored_config_entities') ?? [];
    $this->output()->writeln(json_encode([
      'webform_configuration_ignored' => in_array('webform.webform.*', $ignored, TRUE),
      'additional_review' => [
        'Active Webform file and signature elements, including ignored configuration.',
        'Media file replacement, remote-video thumbnails, imports and exports.',
        'Direct filesystem/repository writes and existing-file byte replacement.',
        'ClamAV daemon limits, expanded archives, deadlines and signature updates.',
      ],
    ], JSON_THROW_ON_ERROR));
    return $covered && $ready ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

}
