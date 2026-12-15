<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_testing\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the testing analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class TestingAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'testing';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_testing',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_testing'];

}
