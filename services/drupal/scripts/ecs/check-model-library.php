<?php

/**
 * @file
 * Checks the model library before Drush changes the database.
 *
 * The database may still have the previous schema. Avoid bootstrapping Drupal.
 */

declare(strict_types=1);

/**
 * Requires a writable EFS mount, even if the underlying directory is writable.
 */
function model_storage_ready(string $path, string $mounts): bool {
  if ($path === '' || realpath($path) !== $path) {
    return FALSE;
  }

  foreach (explode("\n", $mounts) as $mount) {
    $fields = explode(' ', $mount);
    if (($fields[1] ?? '') !== $path ||
      ($fields[2] ?? '') !== 'nfs4' ||
      !in_array('rw', explode(',', $fields[3] ?? ''), TRUE)) {
      continue;
    }

    // Use the same credentials as Drush and never fall back to /tmp.
    $file = $path . '/.probe-' . bin2hex(random_bytes(16));
    $stream = @fopen($file, 'x+b');
    if (!$stream) {
      return FALSE;
    }
    $written = @fwrite($stream, 'ok') === 2 && @fflush($stream);
    $closed = @fclose($stream);
    return @unlink($file) && $written && $closed;
  }
  return FALSE;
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

if (getenv('WEBCMS_MODEL_LIBRARY') === '1') {
  $path = (string) getenv('WEBCMS_MODEL_LIBRARY_PATH');
  if ($path !== '/mnt/webcms-models' || !model_storage_ready($path, (string) @file_get_contents('/proc/self/mounts'))) {
    fwrite(STDERR, "Check the model storage mount and its write permissions.\n");
    exit(1);
  }

  $port = getenv('WEBCMS_MODEL_CLAMAV_PORT');
  $port = $port === FALSE ? 3310 : filter_var($port, FILTER_VALIDATE_INT);
  if (!$port || !model_scanner_ready((string) getenv('WEBCMS_MODEL_CLAMAV_HOST'), $port)) {
    fwrite(STDERR, "Check the private model scanner and its signature age.\n");
    exit(1);
  }
}
