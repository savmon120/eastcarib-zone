<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_updates\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the updates analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class UpdatesAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'updates';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'update',
    'audit',
    'audit_updates',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_updates'];

}
