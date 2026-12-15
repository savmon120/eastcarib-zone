<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Locates project-level tool configuration files (phpcs.xml, phpstan.neon).
 *
 * The using class sets $appRoot in its create() method.
 */
trait ProjectFileLocatorTrait {

  /**
   * The application root (docroot), used to locate the project root.
   */
  protected string $appRoot = '';

  /**
   * Resolves the project root (the directory that contains composer.json).
   *
   * @return string|null
   *   Absolute path to the project root, or NULL when the app root is not
   *   available (e.g. in unit tests).
   */
  protected function projectRoot(): ?string {
    if ($this->appRoot === '') {
      return NULL;
    }
    $dir = rtrim($this->appRoot, '/');
    for ($i = 0; $i < 4 && $dir !== '' && $dir !== '/'; $i++) {
      if (is_file($dir . '/composer.json')) {
        return $dir;
      }
      $dir = dirname($dir);
    }
    // Fall back to one level above the docroot, the common project layout.
    return dirname(rtrim($this->appRoot, '/'));
  }

  /**
   * Finds the first existing file among candidates in project root or docroot.
   *
   * @param string[] $candidates
   *   Candidate filenames, in order of preference.
   *
   * @return string|null
   *   Absolute path to the file, or NULL if none exists.
   */
  protected function findProjectFile(array $candidates): ?string {
    $root = $this->projectRoot();
    if ($root === NULL) {
      return NULL;
    }
    $dirs = array_values(array_unique([$root, rtrim($this->appRoot, '/')]));
    foreach ($dirs as $dir) {
      foreach ($candidates as $name) {
        $path = $dir . '/' . $name;
        if (is_file($path)) {
          return $path;
        }
      }
    }
    return NULL;
  }

  /**
   * Reads a file, returning an empty string when it cannot be read.
   *
   * @param string $path
   *   The absolute file path.
   *
   * @return string
   *   The file content, or an empty string.
   */
  private function readProjectFile(string $path): string {
    if (!is_file($path) || !is_readable($path)) {
      return '';
    }
    return (string) file_get_contents($path);
  }

  /**
   * Strips the project root prefix from an absolute path.
   *
   * @param string $path
   *   The absolute path.
   *
   * @return string
   *   The path relative to the project root.
   */
  protected function stripProjectRoot(string $path): string {
    $root = $this->projectRoot();
    return $root === NULL ? $path : str_replace($root . '/', '', $path);
  }

}
