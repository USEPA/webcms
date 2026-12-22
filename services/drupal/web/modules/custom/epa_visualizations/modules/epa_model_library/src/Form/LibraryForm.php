<?php

namespace Drupal\epa_model_library\Form;

use Drupal\Core\Cache\Cache;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\file\Upload\FileUploadHandler;
use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\epa_visualizations\Mesh;
use Drupal\file\Upload\FormUploadedFile;

/**
 * Handles model submissions and publication through CSRF-protected actions.
 */
final class LibraryForm extends FormBase {

  /**
   * Constructs the LibraryForm.
   */
  public function __construct(
    protected Connection $connection,
    protected FileSystemInterface $files,
    protected FileUploadHandler $handler,
    protected FileUsageInterface $usage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('file_system'),
      $container->get('file.upload_handler'),
      $container->get('file.usage'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'epa_model_library';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $account = $this->currentUser();
    $review = $account->hasPermission('publish epa models');
    $query = $this->connection->select('epa_model_library', 'm')->fields('m');
    if (!$review) {
      $query->condition($query->orConditionGroup()->condition('uid', $account->id())->condition('status', 1));
    }
    $pager = $query->orderBy('id', 'DESC')->extend(PagerSelectExtender::class);
    if (!$pager instanceof PagerSelectExtender) {
      throw new \LogicException();
    }
    $rows = $pager->limit(25)->execute();
    $form['models'] = [
      '#type' => 'table',
      '#header' => [$this->t('Model'), $this->t('Source'), $this->t('File'), $this->t('Status'), $this->t('Actions')],
      '#empty' => $this->t('No models yet. Submit a mesh below for review.'),
    ];
    foreach ($rows as $row) {
      $id = $row->id;
      $item = &$form['models'][$id];
      $item['model']['title'] = ['#plain_text' => $row->title . ' — ' . $row->description];
      $item['source'] = ['#plain_text' => $row->source];
      $url = Url::fromRoute('epa_model_library.file', ['id' => $id]);
      $item['file'] = Link::fromTextAndUrl($this->t('Download @format • @count (@units)', [
        '@format' => strtoupper($row->format),
        '@count' => $this->formatPlural($row->triangles, '1 triangle', '@count triangles'),
        '@units' => $row->units,
      ]), $url)->toRenderable();
      $item['status'] = ['#plain_text' => $row->status ? $this->t('Published') : $this->t('In review')];
      $item['actions'] = ['#type' => 'container'];
      if ($review) {
        $item['actions']['toggle'] = [
          '#type' => 'submit',
          '#name' => 'change_' . $id . '_' . $row->status,
          '#value' => $row->status ? $this->t('Withdraw @name', ['@name' => $row->title]) : $this->t('Publish @name', ['@name' => $row->title]),
          '#model' => $id,
          '#status' => (int) $row->status,
          '#limit_validation_errors' => [],
          '#submit' => ['::publish'],
          '#attributes' => ['formnovalidate' => 'formnovalidate'],
        ];
      }
      unset($item);
    }
    $form['pager'] = ['#type' => 'pager'];
    if ($account->hasPermission('submit epa models')) {
      $form['add'] = ['#type' => 'fieldset', '#title' => $this->t('Add a model')];
      foreach ([
        'title' => $this->t('Model name'),
        'description' => $this->t('Describe the shape and what it shows for people who cannot see the model'),
        'source' => $this->t('Data source and version'),
        'units' => $this->t('Units of measurement'),
      ] as $key => $label) {
        $form['add'][$key] = [
          '#type' => $key === 'description' ? 'textarea' : 'textfield',
          '#title' => $label,
          '#required' => TRUE,
          '#maxlength' => $key === 'description' ? 2000 : 255,
        ];
      }
      $form['add']['mesh'] = [
        '#type' => 'file',
        '#title' => $this->t('Model file'),
        '#description' => $this->t('Upload one STL or a triangular OBJ with only vertices and faces. Maximum 90 MiB. Each new file goes through malware scanning and review.'),
        '#attributes' => ['accept' => '.obj,.stl'],
      ];
      $form['add']['submit'] = ['#type' => 'submit', '#value' => $this->t('Submit for review')];
    }
    return $form;
  }

  /**
   * Applies the expected state transition only once.
   */
  public function publish(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('publish epa models')) {
      throw new AccessDeniedHttpException();
    }
    $button = $form_state->getTriggeringElement();
    $changed = $this->connection->update('epa_model_library')
      ->condition('id', $button['#model'])->condition('status', $button['#status'])
      ->fields(['status' => 1 - $button['#status']])->execute();
    if ($changed) {
      Cache::invalidateTags(['epa_model_library']);
      $this->messenger()->addStatus($button['#status'] ? $this->t('Model withdrawn.') : $this->t('Model published. Select it in the 3D model block in Layout Builder.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (isset($form_state->getTriggeringElement()['#model'])) {
      return;
    }
    foreach (['title', 'description', 'source', 'units'] as $key) {
      $value = trim((string) $form_state->getValue($key));
      if ($value === '' || preg_match('/[<>]|(?:javascript|data):/i', $value)) {
        $form_state->setErrorByName($key, $this->t('Enter plain text without markup.'));
      }
    }
    $upload = $this->getRequest()->files->all('files')['mesh'] ?? NULL;
    if (!$upload || !$upload->isValid() || !preg_match('/\.(stl|obj)$/iD', $upload->getClientOriginalName(), $matches) || $upload->getSize() > 94371840) {
      $form_state->setErrorByName('mesh', $this->t('Choose an STL or OBJ file up to 90 MiB.'));
      return;
    }
    if ($form_state->hasAnyErrors() || !$this->currentUser()->hasPermission('submit epa models')) {
      return;
    }
    $format = strtolower($matches[1]);
    $path = $upload->getRealPath();
    $handle = fopen($path, 'rb');
    try {
      $triangles = Mesh::inspect($handle, $format);
    }
    catch (\UnexpectedValueException) {
      $form_state->setErrorByName('mesh', $this->t('Check the mesh for incomplete or flat triangles. OBJ files must contain only vertices, numbered triangle faces and comments.'));
      return;
    }
    finally {
      fclose($handle);
    }
    $digest = hash_file('sha256', $path);
    $dir = 'private://epa-models/' . bin2hex(random_bytes(16));
    if (!$this->files->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY)) {
      $form_state->setErrorByName('mesh', $this->t('Private model storage is unavailable.'));
      return;
    }
    $validators = [
      'FileExtension' => ['extensions' => 'stl obj'],
      'FileSizeLimit' => ['fileLimit' => 94371840],
    ];
    $result = $this->handler->handleFileUpload(new FormUploadedFile($upload), $validators, $dir, FileExists::Error, FALSE);
    if ($result->hasViolations()) {
      foreach ($result->getViolations() as $violation) {
        $form_state->setErrorByName('mesh', $violation->getMessage());
      }
      return;
    }
    $file = $result->getFile();
    if (!hash_equals($digest, (string) hash_file('sha256', $file->getFileUri()))) {
      $file->delete();
      $form_state->setErrorByName('mesh', $this->t('The stored file could not be verified.'));
      return;
    }
    $form_state->set('file', $file);
    $form_state->set('metadata', compact('format', 'triangles', 'digest'));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('submit epa models') || !$form_state->get('file')) {
      throw new AccessDeniedHttpException();
    }
    $file = $form_state->get('file');
    $record = $form_state->get('metadata');
    foreach (['title', 'description', 'source', 'units'] as $key) {
      $record[$key] = trim($form_state->getValue($key));
    }
    $record['uid'] = $this->currentUser()->id();
    $record['fid'] = $file->id();
    $database = $this->connection;
    $transaction = $database->startTransaction();
    try {
      $id = $database->insert('epa_model_library')->fields($record)->execute();
      $this->usage->add($file, 'epa_model_library', 'model', $id);
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
    $this->messenger()->addStatus($this->t('Model submitted for review. It will be available in Layout Builder after publication.'));
  }

}
