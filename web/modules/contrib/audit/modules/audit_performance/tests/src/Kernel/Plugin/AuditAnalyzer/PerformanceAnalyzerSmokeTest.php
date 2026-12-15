<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_performance\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the performance analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PerformanceAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'performance';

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
  protected static array $installConfig = ['audit_performance'];

}
