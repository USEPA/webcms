<?php

declare(strict_types=1);

namespace Drupal\epa_model_library;

use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Protects model records when a configuration import removes the library.
 */
final class ModelUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  /**
   * Constructs the model library uninstall validator.
   */
  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    if ($module === 'epa_model_library' && $this->database->select('epa_model_library', 'm')
      ->fields('m', ['id'])
      ->range(0, 1)
      ->execute()
      ->fetchField() !== FALSE) {
      return [(string) $this->t('Preserve and migrate all model records, including withdrawn models, before removing the library')];
    }
    return [];
  }

}
