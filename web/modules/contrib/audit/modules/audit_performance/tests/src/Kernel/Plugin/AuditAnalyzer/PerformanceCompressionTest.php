<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_performance\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the CSS/JS compression check against the stored system configuration.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PerformanceCompressionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit_modules',
    'audit',
    'audit_performance',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit_performance']);
  }

  /**
   * Tests the compress keys of Drupal 11.4 and later.
   */
  public function testCompressKeys(): void {
    $definition = \Drupal::service('config.typed')->getDefinition('system.performance');
    if (!isset($definition['mapping']['css']['mapping']['compress'])) {
      $this->markTestSkipped('The compress keys were added in Drupal 11.4.');
    }
    $config = $this->config('system.performance');
    // The post update of Drupal 11.4 removes the gzip keys.
    $config->clear('css.gzip')->clear('js.gzip');
    $config->set('css.compress', TRUE)->set('js.compress', TRUE)->save();
    $this->assertSame([], $this->checkCompression());

    $config->set('js.compress', FALSE)->save();
    $results = $this->checkCompression();
    $this->assertCount(1, $results);
    $this->assertSame('GZIP_DISABLED', $results[0]['code']);
    $this->assertSame('js.compress', $results[0]['details']['setting']);
    $this->assertStringContainsString('JavaScript compression is disabled', $results[0]['message']);
  }

  /**
   * Tests the gzip keys of cores before Drupal 11.4.
   */
  public function testLegacyGzipKeys(): void {
    $this->storeLegacyKeys(TRUE);
    $this->assertSame([], $this->checkCompression());

    $this->storeLegacyKeys(FALSE);
    $results = $this->checkCompression();
    $this->assertCount(1, $results);
    $this->assertSame('css.gzip', $results[0]['details']['setting']);
    $this->assertStringContainsString('CSS compression is disabled', $results[0]['message']);
  }

  /**
   * Stores system.performance as a core before Drupal 11.4 does.
   *
   * The configuration is written to the storage directly: saving the gzip
   * keys through the configuration API triggers their schema deprecation.
   *
   * @param bool $css_gzip
   *   The css.gzip value; js.gzip is TRUE.
   */
  protected function storeLegacyKeys(bool $css_gzip): void {
    $data = $this->config('system.performance')->getRawData();
    unset($data['css']['compress'], $data['js']['compress']);
    $data['css']['gzip'] = $css_gzip;
    $data['js']['gzip'] = TRUE;
    \Drupal::service('config.storage')->write('system.performance', $data);
    \Drupal::configFactory()->reset('system.performance');
  }

  /**
   * Runs the compression check of the performance analyzer.
   *
   * @return array<int, array<string, mixed>>
   *   The result items.
   */
  protected function checkCompression(): array {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('performance');
    $method = new \ReflectionMethod($analyzer, 'checkGzipCompression');
    $results = [];
    $notices = 0;
    $method->invokeArgs($analyzer, [
      \Drupal::config('system.performance'),
      &$results,
      &$notices,
    ]);
    $this->assertSame(count($results), $notices);
    return $results;
  }

}
