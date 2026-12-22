<?php

/**
 * @file
 * Compares two Composer audit JSON reports. Any open finding fails the gate.
 */

declare(strict_types=1);

/**
 * Indexes advisories by package and ID, and abandoned packages by name.
 */
function audit_findings(string $path): array {
  $report = json_decode(file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  if (!is_array($report['advisories'] ?? NULL) || !is_array($report['abandoned'] ?? NULL)) {
    throw new UnexpectedValueException('Expected full Composer audit JSON.');
  }
  $items = [];
  foreach ($report['advisories'] as $package => $advisories) {
    if (!is_array($advisories) || !$advisories) {
      throw new UnexpectedValueException('Invalid advisory list.');
    }
    foreach ($advisories as $entry) {
      if (empty($entry['advisoryId']) || $package !== ($entry['packageName'] ?? NULL)) {
        throw new UnexpectedValueException('Missing advisory ID or package mismatch.');
      }
      $items[$package . ' ' . $entry['advisoryId']] = $entry['severity'] ?? 'unknown';
    }
  }
  foreach ($report['abandoned'] as $package => $replacement) {
    $items[$package . ' abandoned'] = 'abandoned';
  }
  ksort($items);
  return $items;
}

try {
  if ($argc !== 3) {
    throw new InvalidArgumentException('Supply baseline and candidate JSON paths.');
  }
  $baseline = audit_findings($argv[1]);
  $candidate = audit_findings($argv[2]);
  $new = array_diff_key($candidate, $baseline);
  $removed = array_diff_key($baseline, $candidate);
  foreach ($candidate as $id => $severity) {
    printf("%s %s %s\n", isset($new[$id]) ? 'NEW' : 'OPEN', $severity, $id);
  }
  foreach ($removed as $id => $severity) {
    printf("REMOVED %s %s\n", $severity, $id);
  }
  printf("Candidate %d, new %d, removed %d\n", count($candidate), count($new), count($removed));
  exit($candidate ? 1 : 0);
}
catch (Throwable $error) {
  fwrite(STDERR, $error->getMessage() . PHP_EOL);
  exit(2);
}
