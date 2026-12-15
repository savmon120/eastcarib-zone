<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_database\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the database analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class DatabaseAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'database';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_database',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_database'];

}
