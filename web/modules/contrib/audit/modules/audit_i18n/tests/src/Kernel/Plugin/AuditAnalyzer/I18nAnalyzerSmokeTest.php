<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_i18n\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the i18n analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class I18nAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'i18n';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_i18n',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_i18n'];

}
