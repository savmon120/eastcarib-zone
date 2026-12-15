<?php

/**
 * @file
 * Rector configuration used by the Audit: Deprecations analyzer.
 *
 * Rector must run with the Composer project root as its working directory.
 * The Drupal root is located with DrupalFinder, never from this file's
 * location, so the module can be symlinked or installed from a path
 * repository.
 *
 * The rule sets of the installed Drupal major and the previous ones down to
 * Drupal 10 are loaded. Rules introduced after the installed core version
 * are skipped by drupal-rector itself. Backward-compatibility wrappers are
 * disabled: a proposed change uses the newest API of the installed core.
 * Multi-version code must be fixed with its own Rector configuration.
 *
 * importNames() is not called on purpose: import-only changes would be
 * reported as deprecations.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use DrupalFinder\DrupalFinder;
use DrupalFinder\DrupalFinderComposerRuntime;
use DrupalRector\Services\DrupalRectorSettings;
use Rector\Config\RectorConfig;

return static function (RectorConfig $rectorConfig): void {
  if (class_exists(DrupalFinderComposerRuntime::class)) {
    $root = (string) (new DrupalFinderComposerRuntime())->getDrupalRoot();
  }
  else {
    // drupal-finder before 1.3 has only the legacy class.
    // @phpstan-ignore new.deprecatedClass, method.deprecatedClass
    $finder = new DrupalFinder();
    // @phpstan-ignore method.deprecatedClass
    $finder->locateRoot((string) getcwd());
    // @phpstan-ignore method.deprecatedClass
    $root = (string) $finder->getDrupalRoot();
  }
  if ($root === '') {
    throw new \RuntimeException('audit_deprecations: Drupal root not found.');
  }

  $version = class_exists(\Drupal::class)
    ? \Drupal::VERSION
    : (string) InstalledVersions::getVersion('drupal/core');
  $major = (int) explode('.', $version)[0];
  $sets = [];
  for ($m = 10; $m <= $major; $m++) {
    $class = 'DrupalRector\\Set\\Drupal' . $m . 'SetList';
    if (class_exists($class) && defined($class . '::DRUPAL_' . $m)) {
      $sets[] = constant($class . '::DRUPAL_' . $m);
    }
  }
  if ($sets === []) {
    throw new \RuntimeException('audit_deprecations: palantirnet/drupal-rector set lists not found.');
  }
  $rectorConfig->sets($sets);

  if (class_exists(DrupalRectorSettings::class)) {
    $rectorConfig->singleton(
      DrupalRectorSettings::class,
      static fn () => (new DrupalRectorSettings())->disableBackwardCompatibility()
    );
  }

  $rectorConfig->autoloadPaths([
    $root . '/core',
    $root . '/modules',
    $root . '/profiles',
    $root . '/themes',
  ]);
  $rectorConfig->fileExtensions(['php', 'module', 'theme', 'install', 'profile', 'inc', 'engine']);
  $rectorConfig->disableParallel();

  $cache = getenv('AUDIT_DEPRECATIONS_RECTOR_CACHE');
  if (is_string($cache) && $cache !== '') {
    $rectorConfig->cacheDirectory($cache);
  }

  // The analyzer passes its exclude patterns as a JSON list of fnmatch
  // patterns, so Rector does not spend its time on tests and vendored code.
  $skip = getenv('AUDIT_DEPRECATIONS_RECTOR_SKIP');
  $patterns = is_string($skip) && $skip !== '' ? json_decode($skip, TRUE) : NULL;
  if (is_array($patterns)) {
    $rectorConfig->skip(array_values(array_filter($patterns, 'is_string')));
  }
};
