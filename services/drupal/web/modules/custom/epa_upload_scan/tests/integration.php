<?php

/**
 * @file
 * Tests real ClamAV validation on an isolated, preconfigured DDEV site.
 */

use Drupal\Core\Site\Settings;
use Drupal\file\Entity\File;
use Drupal\clamav\Config;
use Drupal\clamav\EventSubscriber\FileValidationSubscriber;
use Drupal\clamav\Scanner;
use Drupal\epa_upload_scan\UploadPolicy;
use Drupal\epa_upload_scan\EventSubscriber\UploadValidationSubscriber;
use Drupal\file\Validation\FileValidationEvent;
use Symfony\Component\Validator\ConstraintViolationList;

if (getenv('IS_DDEV_PROJECT') !== 'true') {
  throw new RuntimeException('DDEV only');
}
$factory = \Drupal::configFactory();
// Test effective settings without changing the site's stored scanner policy.
$scannerSettings = $factory->get('clamav.settings');
$effective = $scannerSettings->get();
$override = static function (array $changes) use ($scannerSettings, $effective): void {
  $scannerSettings->setSettingsOverride(array_replace_recursive($effective, $changes));
};
$settings = Settings::getAll();
$paths = [];
$check = static function ($pass, $message) {
  if (!$pass) {
    throw new RuntimeException($message);
  }
  print "PASS: $message\n";
};
$makePolicy = static function () {
  return new UploadPolicy(new Scanner(new Config()), new Config(), \Drupal::service('settings'), \Drupal::lock(), \Drupal::time(), \Drupal::service('file_system'));
};
$contents = static function ($text) use (&$paths) {
  $p = tempnam(sys_get_temp_dir(), 'epa-verify-');
  file_put_contents($p, $text);
  $paths[] = $p;
  return File::create(['uri' => $p, 'filename' => 'test.txt', 'filesize' => strlen($text)]);
};
try {
  new Settings(array_replace($settings, ['epa_upload_scan' => ['maximum_bytes' => 128 * 1024 * 1024]]));
  $scanners = [];
  foreach (\Drupal::service('event_dispatcher')->getListeners(FileValidationEvent::class) as $listener) {
    if (is_array($listener) && ($listener[0] instanceof UploadValidationSubscriber || $listener[0] instanceof FileValidationSubscriber)) {
      $scanners[] = get_class($listener[0]);
    }
  }
  $check($scanners === [UploadValidationSubscriber::class], 'Exactly the EPA subscriber replaces contrib validation.');
  $policy = $makePolicy();
  $check($policy->ready(), 'Real daemon and fresh signatures satisfy policy.');
  $clean = $contents('EPA clean upload acceptance fixture.');
  $check($policy->inspect($clean) === NULL, 'Real ClamAV accepts clean bytes.');
  $event = new FileValidationEvent($clean, new ConstraintViolationList());
  \Drupal::service('event_dispatcher')->dispatch($event);
  $check(count($event->violations) === 0, 'Actual Drupal validation event accepts clean bytes.');
  $eicar = $contents('X5O!P%@AP[4' . chr(92) . 'PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*');
  $check($policy->inspect($eicar) !== NULL, 'Real ClamAV rejects standard EICAR bytes.');
  $event = new FileValidationEvent($eicar, new ConstraintViolationList());
  \Drupal::service('event_dispatcher')->dispatch($event);
  $check(count($event->violations) === 1, 'Actual Drupal validation event blocks EICAR.');
  $check($policy->inspect($contents('')) !== NULL, 'Empty uploads fail closed.');
  new Settings(array_replace($settings, ['epa_upload_scan' => ['maximum_bytes' => 8]]));
  $check($policy->inspect($clean) !== NULL, 'Application ceiling rejects oversized bytes.');
  new Settings(array_replace($settings, [
    'epa_upload_scan' => [
      'maximum_bytes' => 128 * 1024 * 1024,
      'signature_max_age_hours' => 1,
    ],
  ]));
  $check(!$policy->ready(), 'Stale signatures block uploads.');
  new Settings(array_replace($settings, ['epa_upload_scan' => ['maximum_bytes' => 128 * 1024 * 1024]]));
  $override(['enabled' => FALSE]);
  $check(!$makePolicy()->ready(), 'Disabled integration is refused.');
  $override(['outage_action' => 1]);
  $check(!$makePolicy()->ready(), 'Allow-unchecked configuration is refused.');
  $override(['scan_mode' => 1]);
  $check(!$makePolicy()->ready(), 'Executable adapter is refused.');
  $override(['mode_daemon_tcpip' => ['port' => 3311]]);
  $check(!$makePolicy()->ready(), 'Unreachable daemon fails closed.');
  $withoutPolicy = $settings;
  unset($withoutPolicy['epa_upload_scan']);
  new Settings($withoutPolicy);
  $check(!$makePolicy()->ready(), 'Missing explicit application ceiling blocks uploads.');
} finally {
  new Settings($settings);
  $factory->reset('clamav.settings');
  foreach ($paths as $p) {
    unlink($p);
  }
}
