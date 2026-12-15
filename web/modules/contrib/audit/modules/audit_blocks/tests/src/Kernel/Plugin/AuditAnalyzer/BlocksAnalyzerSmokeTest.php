<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_blocks\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the blocks analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class BlocksAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'blocks';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'block',
    'audit',
    'audit_blocks',
  ];

}
