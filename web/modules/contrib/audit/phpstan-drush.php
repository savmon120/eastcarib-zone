<?php

/**
 * @file
 * PHPStan include: skips the Drush front-end where its base class is gone.
 *
 * Drush 15 (Drupal 12) removed Drush\Commands\DrushCommands, and a missing
 * parent class is a non-ignorable PHPStan error. The patterns sit under the
 * "analyse" key: a plain excludePaths list in a PHP include is not merged by
 * PHPStan, and "analyse" still lets the classes be scanned for references.
 */

declare(strict_types=1);

$base_class = '/vendor/drush/drush/src/Commands/DrushCommands.php';
$roots = [
  __DIR__ . '/../../../..',
  __DIR__,
  (string) getcwd() . '/../../../..',
  (string) getenv('CI_PROJECT_DIR'),
];
foreach ($roots as $root) {
  if ($root !== '' && is_file($root . $base_class)) {
    return [];
  }
}
if (class_exists('Drush\Commands\DrushCommands')) {
  return [];
}

return [
  'parameters' => [
    'excludePaths' => [
      'analyse' => [
        '*/src/Drush/*',
        '*/tests/src/Unit/Drush/*',
      ],
    ],
  ],
];
