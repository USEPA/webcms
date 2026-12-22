<?php

namespace Drupal\epa_model_library\Plugin\Block;

use Drupal\Component\Utility\Html;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Places a published mesh by reference.
 */
#[Block(
  id: 'epa_model_library_viewer',
  admin_label: new TranslatableMarkup('3D model'),
  category: new TranslatableMarkup('EPA Visualizations'),
)]
final class ModelBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the ModelBlock.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected Connection $connection,
    protected ModuleExtensionList $extensions,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration, $plugin_id, $plugin_definition,
      $container->get('database'),
      $container->get('extension.list.module'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $models = $this->connection->select('epa_model_library', 'm')->fields('m', ['id', 'title'])->condition('status', 1)->orderBy('title')->execute()->fetchAllKeyed();
    $form['model'] = [
      '#type' => 'select',
      '#title' => $this->t('Published model'),
      '#options' => $models,
      '#default_value' => $this->configuration['model'] ?? NULL,
      '#empty_option' => $this->t('Select a model'),
      '#description' => $this->t('Only published files from the 3D model library appear here.'),
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $this->configuration['model'] = (int) $form_state->getValue('model');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $build = ['#cache' => ['tags' => ['epa_model_library']]];
    $row = $this->connection->select('epa_model_library', 'm')->fields('m')->condition('id', $this->configuration['model'] ?? 0)->condition('status', 1)->execute()->fetchObject();
    if (!$row) {
      return $build;
    }
    if ($this->inPreview) {
      return $build + ['#plain_text' => $row->title];
    }
    $url = Url::fromRoute('epa_model_library.file', ['id' => $row->id]);
    $source = $this->t('Source: @source. Units: @units.', [
      '@source' => $row->source,
      '@units' => $row->units,
    ]);
    $download = $this->t('Download @format (@count)', [
      '@format' => strtoupper($row->format),
      '@count' => $this->formatPlural($row->triangles, '1 triangle', '@count triangles'),
    ]);
    $build['viewer'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['epa-mesh'], 'data-format' => $row->format],
      'title' => ['#type' => 'html_tag', '#tag' => 'strong', '#value' => Html::escape($row->title)],
      'description' => ['#type' => 'container', 'text' => ['#plain_text' => $row->description]],
      'source' => ['#type' => 'container', 'text' => ['#plain_text' => $source]],
      'download' => ['#type' => 'link', '#url' => $url, '#title' => $download],
      '#attached' => [
        'library' => ['epa_model_library/viewer'],
        'drupalSettings' => ['epaMeshPath' => base_path() . $this->extensions->getPath('epa_visualizations') . '/assets/js/'],
      ],
    ];
    return $build;
  }

}
