<?php

namespace Drupal\epa_model_library\Controller;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams verified model bytes without disclosing a private storage URL.
 */
final class ModelController extends ControllerBase {

  /**
   * Constructs the ModelController.
   */
  public function __construct(
    protected Connection $connection,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
    );
  }

  /**
   * Limits drafts to their submitter and reviewers.
   */
  public function download(int $id): StreamedResponse {
    $row = $this->connection->select('epa_model_library', 'm')->fields('m')->condition('id', $id)->execute()->fetchObject();
    $account = $this->currentUser();
    if (!$row || (!$row->status && !$account->hasPermission('publish epa models') && !($account->hasPermission('submit epa models') && $account->id() == $row->uid))) {
      throw new NotFoundHttpException();
    }
    $file = $this->entityTypeManager()->getStorage('file')->load($row->fid);
    if (!$file || !str_starts_with($file->getFileUri(), 'private://epa-models/')) {
      throw new NotFoundHttpException();
    }
    $input = fopen($file->getFileUri(), 'rb');
    $output = tmpfile();
    if (!$input || !$output || stream_copy_to_stream($input, $output, 94371841) > 94371840) {
      throw new NotFoundHttpException();
    }
    fclose($input);
    rewind($output);
    $hash = hash_init('sha256');
    hash_update_stream($hash, $output);
    if (!hash_equals($row->digest, hash_final($hash))) {
      throw new NotFoundHttpException();
    }
    rewind($output);
    return new StreamedResponse(static function () use ($output): void {
      fpassthru($output);
      fclose($output);
    }, 200, [
      'Content-Type' => 'application/octet-stream',
      'Content-Disposition' => 'attachment; filename="model-' . $id . '.' . $row->format . '"',
      'Cache-Control' => 'private, no-store',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

}
