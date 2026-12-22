<?php

namespace Drupal\epa_visualizations\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the respiratory model in the Layout Builder block picker.
 */
#[Block(
  id: 'epa_visualizations_respiratory',
  admin_label: new TranslatableMarkup('Human Respiratory System Model'),
  category: new TranslatableMarkup('EPA Visualizations'),
)]
final class RespiratoryModel extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the model block.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ModuleHandlerInterface $moduleHandler,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('module_handler'));
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    if ($this->inPreview) {
      return [
        '#markup' => $this->t('Human Respiratory System Model. View the page to use the interactive model.'),
        '#cache' => ['max-age' => 0],
      ];
    }
    // Only deployed code determines which assets a placement can load.
    return [
      '#theme' => 'epa_visualizations_respiratory',
      '#attached' => [
        'library' => ['epa_visualizations/respiratory'],
        'drupalSettings' => [
          'epaVisualizations' => [
            'assets' => base_path() . $this->moduleHandler->getModule('epa_visualizations')->getPath() . '/assets/',
            'generation' => Url::fromRoute('epa_visualizations.generate', ['action' => 'create'])->toString(),
          ],
        ],
      ],
    ];
  }

}
