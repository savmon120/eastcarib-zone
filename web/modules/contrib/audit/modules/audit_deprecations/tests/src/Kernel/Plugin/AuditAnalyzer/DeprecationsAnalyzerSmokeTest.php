<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and asset collection smoke test for the analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class DeprecationsAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'deprecations';

  protected const RUN_ANALYZE = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_deprecations',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_deprecations'];

  /**
   * Tests the asset collection without Upgrade Status is not an error.
   */
  public function testAssetCollectionWithoutUpgradeStatus(): void {
    $method = new \ReflectionMethod($this->analyzer, 'collectAssetFindings');

    $result = $method->invoke($this->analyzer, [], []);

    $this->assertSame('not_enabled', $result['stats']['status']);
    $this->assertSame(0, $result['stats']['extensions']);
    $this->assertSame([], $result['items']);
  }

}
