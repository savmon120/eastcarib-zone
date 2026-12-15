<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_security\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the security analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class SecurityAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'security';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'field',
    'audit',
    'audit_security',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_security'];

  /**
   * Tests that an accepted finding stored in config is acknowledged.
   *
   * Strict config schema makes the save throw when the schema is missing.
   */
  public function testAcceptedFindingIsReadFromStoredConfig(): void {
    $this->installConfig(['user']);
    $this->config('user.settings')->set('register', 'visitors')->save();
    $this->config('audit_security.settings')->set('accepted_findings', ['OPEN_REGISTRATION'])->save();

    $result = $this->analyzer->analyze();

    $section = $result['_files']['account_creation'];
    $this->assertSame(0, $section['summary']['warnings']);
    $this->assertSame('OPEN_REGISTRATION', $section['results'][0]['code']);
    $this->assertSame('info', $section['results'][0]['severity']);
    $this->assertSame(100, $result['score']['factors']['account_creation']['score']);
  }

}
