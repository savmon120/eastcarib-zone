<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Resolves the directories the code-analysis analyzers scan.
 *
 * Classes using this trait must extend
 * \Drupal\audit\AuditAnalyzerBase: getScanDirectories() calls its
 * filterScanDirectories() method.
 */
trait ScanDirectoriesTrait {

  /**
   * Gets scan directories from global audit configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $audit_config
   *   The audit configuration.
   *
   * @return list<string>
   *   Array of existing, absolute paths to scan.
   */
  protected function getScanDirectories($audit_config): array {
    $scan_dirs_raw = $audit_config->get('scan_directories') ?? "web/modules/custom\nweb/themes/custom";
    $scan_dirs = $this->filterScanDirectories(array_map('trim', explode("\n", (string) $scan_dirs_raw)));

    $paths = [];
    foreach ($scan_dirs as $dir) {
      // Try relative to DRUPAL_ROOT first.
      $full_path = DRUPAL_ROOT . '/' . ltrim($dir, '/');
      if (is_dir($full_path)) {
        $paths[] = $full_path;
        continue;
      }

      // Try as absolute path.
      if (is_dir($dir)) {
        $paths[] = $dir;
        continue;
      }

      // Try relative to project root (one level up from DRUPAL_ROOT).
      $project_path = dirname(DRUPAL_ROOT) . '/' . ltrim($dir, '/');
      if (is_dir($project_path)) {
        $paths[] = $project_path;
        continue;
      }

      // Try without web/ prefix (common in some setups).
      if (str_starts_with($dir, 'web/')) {
        $without_web = DRUPAL_ROOT . '/' . substr($dir, 4);
        if (is_dir($without_web)) {
          $paths[] = $without_web;
        }
      }
    }

    return array_values(array_unique($paths));
  }

}
