<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_phpcs\Unit\Double;

use Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer;

/**
 * Configurable test double for the PHPCS analyzer.
 *
 * Replaces the anonymous classes previously duplicated across the unit
 * tests. The double copies all state from a fully configured analyzer and
 * lets each test stub the methods that shell out to external binaries or
 * inspect the filesystem, either with a fixed return value or a closure
 * receiving the original arguments (bound to the double, so $this works).
 */
final class ConfigurablePhpcsAnalyzer extends PhpcsAnalyzer {

  /**
   * Stubbed return values or closures keyed by method name.
   *
   * @var array<string, mixed>
   */
  private array $stubs;

  /**
   * Constructs the double from a configured analyzer instance.
   *
   * @param \Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer $parent
   *   The analyzer whose state (services, config) is copied.
   * @param array<string, mixed> $stubs
   *   Stubbed methods: value to return, or closure invoked with the
   *   original arguments.
   */
  public function __construct(PhpcsAnalyzer $parent, array $stubs = []) {
    // Copy only properties declared in the PhpcsAnalyzer hierarchy, so a
    // parent that is itself a test double with extra properties does not
    // create deprecated dynamic properties on this instance.
    $reflection = new \ReflectionClass(PhpcsAnalyzer::class);
    foreach ($reflection->getProperties() as $property) {
      if ($property->isInitialized($parent)) {
        $property->setValue($this, $property->getValue($parent));
      }
    }
    $this->stubs = $stubs;
  }

  /**
   * Resolves a stub or falls back to the parent implementation.
   *
   * @param string $method
   *   The method name.
   * @param array<int, mixed> $args
   *   The original call arguments.
   * @param callable $parent
   *   The parent implementation.
   *
   * @return mixed
   *   The stubbed or real return value.
   */
  private function stub(string $method, array $args, callable $parent): mixed {
    if (!array_key_exists($method, $this->stubs)) {
      return $parent(...$args);
    }
    $value = $this->stubs[$method];
    if ($value instanceof \Closure) {
      return \Closure::bind($value, $this, static::class)(...$args);
    }
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  protected function findBinary(string $name): ?string {
    return $this->stub('findBinary', func_get_args(), parent::findBinary(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function getInstalledStandards(string $phpcs_path): array {
    return $this->stub('getInstalledStandards', func_get_args(), parent::getInstalledStandards(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function getScanDirectories($audit_config): array {
    return $this->stub('getScanDirectories', func_get_args(), parent::getScanDirectories(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function countFilesInPaths(array $paths, string $extensions, array $exclude_patterns = []): int {
    return $this->stub('countFilesInPaths', func_get_args(), parent::countFilesInPaths(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function runPhpcsProcess(array $command, int $timeout): string {
    return $this->stub('runPhpcsProcess', func_get_args(), parent::runPhpcsProcess(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCoderCompatibility(string $coder_path): array {
    return $this->stub('checkCoderCompatibility', func_get_args(), parent::checkCoderCompatibility(...));
  }

  /**
   * {@inheritdoc}
   */
  protected function findCoderStandardsPath(): ?string {
    return $this->stub('findCoderStandardsPath', func_get_args(), parent::findCoderStandardsPath(...));
  }

}
