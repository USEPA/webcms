<?php

namespace Drupal\epa_visualizations;

/**
 * Checks complete STL records and self-contained triangular OBJ surfaces.
 */
final class Mesh {

  /**
   * Returns the triangle count or throws on malformed or incomplete input.
   *
   * @param resource $file
   *   Seekable local file.
   * @param string $format
   *   Lowercase file extension.
   */
  public static function inspect($file, string $format): int {
    $size = fstat($file)['size'];
    self::check($size > 0 && $size <= 134217728 && rewind($file));
    if ($format === 'obj') {
      return self::obj($file);
    }
    self::check($format === 'stl' && $size >= 84);
    $header = fread($file, 84);
    $count = unpack('V', $header, 80)[1];
    if ($size === 84 + $count * 50) {
      self::check($count > 0);
      for ($i = 0; $i < $count; $i++) {
        $record = fread($file, 50);
        self::check(strlen($record) === 50);
        $vectors = array_chunk(unpack('g12', $record), 3);
        foreach ($vectors[0] as $value) {
          self::check(is_finite($value));
        }
        self::triangle($vectors[1], $vectors[2], $vectors[3]);
      }
      return $count;
    }
    rewind($file);
    $count = 0;
    $state = 'solid';
    $start = 0;
    $points = [];
    foreach (self::lines($file) as $line) {
      if ($state === 'solid' || $state === 'done') {
        $start = $count;
        self::check(preg_match('/^solid(?: |$)/', $line));
        $state = 'facet';
      }
      elseif ($state === 'facet' && preg_match('/^endsolid(?: |$)/', $line)) {
        self::check($count > $start);
        $state = 'done';
      }
      elseif ($state === 'facet') {
        self::vector($line, 'facet normal ');
        $state = 'outer loop';
        $points = [];
      }
      elseif ($state === 'vertex') {
        $points[] = self::vector($line, 'vertex ');
        if (count($points) === 3) {
          self::triangle(...$points);
          $state = 'endloop';
        }
      }
      else {
        self::check($state !== 'done' && $line === $state);
        if ($state === 'endfacet') {
          $count++;
        }
        $state = match ($state) {
          'outer loop' => 'vertex',
          'endloop' => 'endfacet',
          'endfacet' => 'facet',
          default => throw new \UnexpectedValueException(),
        };
      }
    }
    self::check($state === 'done' && $count > 0);
    return $count;
  }

  /**
   * Reads bounded lines and normalizes horizontal whitespace.
   */
  private static function lines($file): \Generator {
    while (($line = fgets($file, 4098)) !== FALSE) {
      self::check(strlen($line) <= 4096 && !preg_match('/[^\x20-\x7e\t\r\n]/', $line));
      $line = preg_replace('/[ \t]+/', ' ', trim($line));
      if ($line !== '') {
        yield $line;
      }
    }
    self::check(feof($file));
  }

  /**
   * Accepts vertex-only OBJ triangles without materials or linked resources.
   */
  private static function obj($file): int {
    $vertices = '';
    $count = 0;
    foreach (self::lines($file) as $line) {
      if (str_starts_with($line, '#')) {
        continue;
      }
      if (str_starts_with($line, 'v ')) {
        self::check(strlen($vertices) < 12000000);
        $vertices .= pack('g3', ...self::vector($line, 'v '));
        continue;
      }
      self::check(preg_match('/^f ([1-9]\d{0,6}) ([1-9]\d{0,6}) ([1-9]\d{0,6})$/D', $line, $matches));
      $points = [];
      foreach (array_slice($matches, 1) as $index) {
        self::check($index * 12 <= strlen($vertices));
        $points[] = array_values(unpack('g3', $vertices, ($index - 1) * 12));
      }
      self::triangle(...$points);
      self::check(++$count <= 1000000);
    }
    self::check($count > 0);
    return $count;
  }

  /**
   * Validates numbers at the precision used by Three.js.
   */
  private static function vector(string $line, string $prefix): array {
    self::check(str_starts_with($line, $prefix));
    $xyz = explode(' ', substr($line, strlen($prefix)));
    self::check(count($xyz) === 3);
    foreach ($xyz as $value) {
      self::check(is_numeric($value) && abs((float) $value) <= 3.4028234e38);
    }
    return array_values(unpack('g3', pack('g3', ...$xyz)));
  }

  /**
   * Rejects collapsed and nonfinite triangles.
   */
  private static function triangle(array $a, array $b, array $c): void {
    for ($i = 0; $i < 3; $i++) {
      $b[$i] -= $a[$i];
      $c[$i] -= $a[$i];
    }
    $area = ($b[1] * $c[2] - $b[2] * $c[1]) ** 2
      + ($b[2] * $c[0] - $b[0] * $c[2]) ** 2
      + ($b[0] * $c[1] - $b[1] * $c[0]) ** 2;
    self::check(is_finite($area) && $area > 0);
  }

  /**
   * Stops parsing without reflecting input into errors.
   */
  private static function check(bool $valid): void {
    if (!$valid) {
      throw new \UnexpectedValueException('Invalid or incomplete mesh.');
    }
  }

}
