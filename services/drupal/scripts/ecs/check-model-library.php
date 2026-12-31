<?php

/**
 * @file
 * Checks the model library before Drush changes the database.
 *
 * The database may still have the previous schema. Avoid bootstrapping Drupal.
 */

declare(strict_types=1);

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Drupal\upload_guard\PackagePolicy;

/**
 * Verifies private access with a disposable object before accepting imports.
 */
function model_storage_ready(S3Client $signed, S3Client $anonymous, string $bucket): bool {
  $object = [
    'Bucket' => $bucket,
    'Key' => 'models-3d-scenes/' . bin2hex(random_bytes(24)) . '.zip',
  ];
  $sample = bin2hex(random_bytes(16));
  $signed->putObject($object + [
    'Body' => $sample,
    'IfNoneMatch' => '*',
    'ContentType' => 'application/zip',
    'CacheControl' => 'private, no-store',
    'ChecksumSHA256' => base64_encode(hash('sha256', $sample, TRUE)),
  ]);
  try {
    $head = $signed->headObject($object);
    if (empty($head['ETag']) || $head['ContentLength'] !== strlen($sample)) {
      return FALSE;
    }
    $result = $signed->getObject($object + [
      'IfMatch' => $head['ETag'],
      'Range' => 'bytes=0-' . (strlen($sample) - 1),
    ]);
    if ((string) $result['Body'] !== $sample) {
      return FALSE;
    }
    // Anonymous access must be explicitly denied. A timeout proves nothing.
    try {
      $anonymous->headObject($object);
      return FALSE;
    }
    catch (S3Exception $e) {
      return $e->getStatusCode() === 403;
    }
  }
  finally {
    $signed->deleteObject($object);
  }
}

/**
 * Uses the same bucket, region and task credentials as the scene importer.
 */
function model_check_bucket(): bool {
  $bucket = (string) getenv('WEBCMS_S3_BUCKET');
  $region = (string) getenv('WEBCMS_S3_REGION');
  if ($bucket === '' || $region === '') {
    return FALSE;
  }

  require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
  $options = [
    'version' => '2006-03-01',
    'region' => $region,
    'retries' => 0,
    'http' => ['connect_timeout' => 3, 'timeout' => 5],
  ];
  try {
    return model_storage_ready(
      new S3Client($options),
      new S3Client($options + ['credentials' => FALSE]),
      $bucket,
    );
  }
  catch (\Throwable) {
    // Avoid exposing request headers and temporary credentials in task logs.
    return FALSE;
  }
}

/**
 * Checks the UTC signature date against the scene import policy.
 */
function model_signatures_ready(string $response): bool {
  if (!preg_match('~^ClamAV\s+[^/\s]+/\d+/([a-zA-Z0-9: ]+)$~D', rtrim($response, "\r\n"), $matches)) {
    return FALSE;
  }
  $stamp = preg_replace('/ +/', ' ', $matches[1]);
  $date = DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $stamp, new DateTimeZone('UTC'));
  if (!$date || !in_array($stamp, [$date->format('D M j H:i:s Y'), $date->format('D M d H:i:s Y')], TRUE)) {
    return FALSE;
  }
  $age = time() - $date->getTimestamp();
  return $age >= -300 && $age <= 48 * 3600;
}

/**
 * Rejects any DNS answer outside the private IPv4 ranges used by WebCMS.
 */
function model_scanner_private(array $addresses): bool {
  foreach ($addresses as $address) {
    if (!preg_match('~^(10|172\.(1[6-9]|2[0-9]|3[01])|192\.168)\.~', $address)) {
      return FALSE;
    }
  }
  return !empty($addresses);
}

/**
 * Queries the resolved address directly without sending any files.
 */
function model_scanner_responds(string $address, int $port): bool {
  $socket = @stream_socket_client("tcp://$address:$port", timeout: 5);
  if (!$socket) {
    return FALSE;
  }
  stream_set_timeout($socket, 5);
  $command = "nVERSION\n";
  $reply = @fwrite($socket, $command) === strlen($command) ? @fgets($socket, 256) : FALSE;
  fclose($socket);
  return $reply && str_ends_with($reply, "\n") && model_signatures_ready($reply);
}

/**
 * Checks each scanner returned by the service discovery record.
 */
function model_scanner_ready(string $host, int $port): bool {
  if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || $port < 1 || $port > 65535) {
    return FALSE;
  }
  $addresses = @gethostbynamel($host);
  if (!$addresses || !model_scanner_private($addresses)) {
    return FALSE;
  }
  foreach (array_unique($addresses) as $address) {
    if (!model_scanner_responds($address, $port)) {
      return FALSE;
    }
  }
  return TRUE;
}

/**
 * Checks the deployment records without bootstrapping the previous schema.
 */
function model_approvals_ready(string $approvals): bool {
  if (getenv('WEBCMS_MODEL_CLAMAV_HOST') !== FALSE || getenv('WEBCMS_MODEL_CLAMAV_PORT') !== FALSE
    || !str_starts_with(ltrim($approvals), '[')) {
    return FALSE;
  }
  require_once dirname(__DIR__, 2) . '/web/modules/contrib/upload_guard/src/PackagePolicy.php';
  return PackagePolicy::validApprovals(json_decode($approvals, TRUE, 4), time());
}

if (getenv('WEBCMS_MODEL_LIBRARY') === '1') {
  $approvals = getenv('WEBCMS_MODEL_APPROVALS');
  if ($approvals !== FALSE && !model_approvals_ready($approvals)) {
    fwrite(STDERR, "Check scene approval records, expiry dates and conflicting scanner settings.\n");
    exit(1);
  }

  if (!model_check_bucket()) {
    fwrite(STDERR, "Check private model storage, S3 permissions and access restrictions.\n");
    exit(1);
  }

  if ($approvals !== FALSE) {
    exit(0);
  }

  $port = getenv('WEBCMS_MODEL_CLAMAV_PORT');
  $port = $port === FALSE ? 3310 : filter_var($port, FILTER_VALIDATE_INT);
  if (!$port || !model_scanner_ready((string) getenv('WEBCMS_MODEL_CLAMAV_HOST'), $port)) {
    fwrite(STDERR, "Check the private model scanner and its signature age.\n");
    exit(1);
  }
}
