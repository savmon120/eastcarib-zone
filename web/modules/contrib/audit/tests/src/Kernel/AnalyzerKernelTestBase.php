<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * Base class for analyzer smoke tests against the real container.
 *
 * Unit tests instantiate analyzers directly and inject their dependencies
 * via reflection, so the create() factory (the actual service wiring) is
 * never executed by them. Every analyzer submodule gets a small subclass of
 * this base that instantiates the plugin through the plugin manager and,
 * where safe, runs a full analyze() cycle.
 *
 * Subclasses define PLUGIN_ID and $modules, and set RUN_ANALYZE to FALSE
 * for analyzers that execute external binaries (phpcs, phpstan, phploc,
 * jscpd), which must not run inside the test environment.
 */
abstract class AnalyzerKernelTestBase extends KernelTestBase {

  /**
   * The analyzer plugin ID under test.
   */
  protected const PLUGIN_ID = '';

  /**
   * Whether the analyze() smoke test should run.
   *
   * Set to FALSE for analyzers that shell out to external binaries.
   */
  protected const RUN_ANALYZE = TRUE;

  /**
   * Config objects to install in addition to system and audit.
   *
   * @var array<int, string>
   */
  protected static array $installConfig = [];

  /**
   * The analyzer instance created through the container.
   */
  protected AuditAnalyzerInterface $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(array_merge(['system', 'audit'], static::$installConfig));

    $instance = \Drupal::service('plugin.manager.audit_analyzer')
      ->createInstance(static::PLUGIN_ID);
    assert($instance instanceof AuditAnalyzerInterface);
    $this->analyzer = $instance;
  }

  /**
   * Tests that the plugin is discoverable and create() wiring resolves.
   */
  public function testPluginIsInstantiableThroughContainer(): void {
    $definitions = \Drupal::service('plugin.manager.audit_analyzer')
      ->getDefinitions();

    $this->assertArrayHasKey(static::PLUGIN_ID, $definitions);
    $this->assertInstanceOf(AuditAnalyzerInterface::class, $this->analyzer);
    $this->assertNotEmpty((string) $this->analyzer->label());
  }

  /**
   * Tests that the audit checks definition is well formed.
   */
  public function testAuditChecksAreWellFormed(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertNotEmpty($checks);
    foreach ($checks as $check_id => $check) {
      foreach (['label', 'description', 'affects_score', 'file_key'] as $key) {
        $this->assertArrayHasKey($key, $check, "Check '$check_id' must define '$key'.");
      }
    }
  }

  /**
   * Tests that the configuration form is buildable with real config.
   */
  public function testBuildConfigurationFormReturnsArray(): void {
    $form = $this->analyzer->buildConfigurationForm([]);
    // Every element of a (possibly empty) config form is a render array.
    $this->assertCount(
      count($form),
      array_filter($form, 'is_array'),
      'Every configuration form element must be a render array.'
    );
  }

  /**
   * Tests a full analyze() cycle returns the documented structure.
   */
  public function testAnalyzeReturnsValidStructure(): void {
    if (!static::RUN_ANALYZE) {
      $this->markTestSkipped('analyze() shells out to external binaries; not exercised in kernel tests.');
    }

    $result = $this->analyzer->analyze();

    if (isset($result['_files'])) {
      // Multi-section contract.
      $this->assertNotEmpty($result['_files']);
      foreach ($result['_files'] as $section_id => $section) {
        $this->assertArrayHasKey('summary', $section, "Section '$section_id' must have a summary.");
        $this->assertArrayHasKey('results', $section, "Section '$section_id' must have results.");
      }
    }
    else {
      // Single-file contract (see AuditRunner normalization).
      $this->assertArrayHasKey('_filename', $result);
      $this->assertArrayHasKey('summary', $result);
      $this->assertArrayHasKey('results', $result);
    }

    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('factors', $result['score']);
    foreach ($result['score']['factors'] as $factor_id => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor '$factor_id' must have a score.");
    }

    $this->assertIsString(json_encode($result), 'Analyzer output must be JSON-serializable.');
  }

}
