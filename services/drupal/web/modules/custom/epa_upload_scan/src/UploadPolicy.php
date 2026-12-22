<?php

declare(strict_types=1);

namespace Drupal\epa_upload_scan;

use Drupal\clamav\Config;
use Drupal\clamav\Scanner;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;

/**
 * Adds admission, freshness and byte integrity checks to contrib ClamAV.
 */
final class UploadPolicy {

  use StringTranslationTrait;

  /**
   * Constructs the upload policy.
   */
  public function __construct(
    private readonly Scanner $scanner,
    private readonly Config $config,
    private readonly Settings $settings,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * Returns server-owned policy settings; no permission bypasses these checks.
   */
  private function setting(string $name, int $default = 0): int {
    return (int) ($this->settings->get('epa_upload_scan', [])[$name] ?? $default);
  }

  /**
   * Reports whether the scanner and its signature database satisfy policy.
   */
  public function ready(): bool {
    $daemonModes = [Config::MODE_DAEMON, Config::MODE_UNIX_SOCKET];
    if (!$this->scanner->isEnabled() || $this->scanner->allowUncheckedFiles() || !in_array($this->config->scan_mode(), $daemonModes, TRUE)) {
      return FALSE;
    }
    $maximum = $this->setting('maximum_bytes');
    if ($maximum < 1 || $maximum > 1024 * 1024 * 1024) {
      return FALSE;
    }
    try {
      $version = $this->scanner->version();
      if (!is_string($version) || !preg_match('~^ClamAV\s+[^/\s]+/\d+/(.+)$~D', trim($version), $matches)) {
        return FALSE;
      }
      // Run the daemon in UTC: its VERSION response does not contain a zone.
      $date = \DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $matches[1], new \DateTimeZone('UTC'));
      $errors = \DateTimeImmutable::getLastErrors();
      if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
        return FALSE;
      }
      $age = $this->time->getCurrentTime() - $date->getTimestamp();
      return $age >= -300 && $age <= max(1, min(168, $this->setting('signature_max_age_hours', 48))) * 3600;
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Scans a new incoming file; NULL is the only accepted result.
   */
  public function inspect(FileInterface $file): ?string {
    $slot = NULL;
    for ($index = 0; $index < max(1, min(4, $this->setting('max_concurrent_scans', 2))); $index++) {
      $candidate = 'epa_upload_scan.slot.' . $index;
      if ($this->lock->acquire($candidate, 120)) {
        $slot = $candidate;
        break;
      }
    }
    if ($slot === NULL) {
      return (string) $this->t('File uploads are busy. Try again in a moment.');
    }
    $quarantine = FALSE;
    $input = FALSE;
    $output = FALSE;
    try {
      if (!$this->ready()) {
        return (string) $this->t('File uploads are temporarily unavailable. Try again later.');
      }
      // Core supplies a local PHP upload or temporary:// file before its move
      // to public/private storage. Do not fetch arbitrary URLs or S3 objects.
      $uri = $file->getFileUri();
      if (str_contains($uri, "\0") || (str_contains($uri, '://') && !str_starts_with($uri, 'temporary://'))) {
        return (string) $this->t('The incoming file is not available for inspection.');
      }
      $path = $this->fileSystem->realpath($uri);
      if (!$path || is_link($uri) || !is_file($path)) {
        return (string) $this->t('The incoming file is not available for inspection.');
      }
      $maximum = $this->setting('maximum_bytes');
      $input = fopen($path, 'rb');
      $quarantine = tempnam(sys_get_temp_dir(), 'epa-scan-');
      if (!$input || !$quarantine || !chmod($quarantine, 0600) || str_starts_with($quarantine, DRUPAL_ROOT . DIRECTORY_SEPARATOR)) {
        throw new \RuntimeException('Local quarantine unavailable.');
      }
      $output = fopen($quarantine, 'wb');
      if (!$output) {
        throw new \RuntimeException('Local quarantine unavailable.');
      }
      $size = stream_copy_to_stream($input, $output, $maximum + 1);
      fclose($output);
      $output = FALSE;
      fclose($input);
      $input = FALSE;
      if (!$size || $size > $maximum) {
        return (string) $this->t('The file is empty or exceeds the upload scanning limit.');
      }
      $digest = hash_file('sha256', $quarantine);
      if (!$digest || !chmod($quarantine, 0400)) {
        throw new \RuntimeException('Local quarantine unavailable.');
      }
      $copy = clone $file;
      $copy->setFileUri($quarantine);
      $copy->setFilename('upload.bin');
      $copy->setSize($size);
      // Call the contrib scanner directly. Scheme exclusions and hook-based
      // scannability exemptions cannot skip EPA's required validation.
      if ($this->scanner->scan($copy) !== Scanner::FILE_IS_CLEAN) {
        return (string) $this->t('The file did not pass malware scanning and cannot be uploaded.');
      }
      // Reopen by path so a replaced source inode cannot inherit the verdict.
      clearstatcache(TRUE, $path);
      $input = !is_link($path) && is_file($path) ? fopen($path, 'rb') : FALSE;
      if (!$input) {
        throw new \RuntimeException('Upload changed during scanning.');
      }
      $hash = hash_init('sha256');
      $verified = hash_update_stream($hash, $input, $maximum + 1);
      if ($verified !== $size || !hash_equals($digest, hash_final($hash)) || !hash_equals($digest, hash_file('sha256', $quarantine))) {
        return (string) $this->t('The file changed during inspection. Upload it again.');
      }
      return NULL;
    }
    catch (\Throwable) {
      return (string) $this->t('The file could not be inspected. Try again later.');
    }
    finally {
      if (is_resource($input)) {
        fclose($input);
      }
      if (is_resource($output)) {
        fclose($output);
      }
      if ($quarantine) {
        unlink($quarantine);
      }
      $this->lock->release($slot);
    }
  }

}
