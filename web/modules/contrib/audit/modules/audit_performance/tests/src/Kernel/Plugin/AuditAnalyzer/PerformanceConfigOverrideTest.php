<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_performance\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that site-level findings say when a value comes from an override.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PerformanceConfigOverrideTest extends KernelTestBase {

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
   * Tests an error display level overridden as in settings.php.
   */
  public function testOverriddenErrorLevel(): void {
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $GLOBALS['config']['system.logging']['error_level'] = 'verbose';
    \Drupal::service('config.factory')->reset('system.logging');

    $result = $this->checkErrorDisplay();

    $this->assertSame('ERROR_DISPLAY_VISIBLE', $result['code']);
    $this->assertSame('override', $result['details']['value_source']);
    $this->assertSame('hide', $result['details']['stored_value']);
    $this->assertStringContainsString('the stored system.logging:error_level value is hide.', $result['message']);
  }

  /**
   * Tests an error display level stored in the configuration.
   */
  public function testStoredErrorLevel(): void {
    $this->config('system.logging')->set('error_level', 'verbose')->save();

    $result = $this->checkErrorDisplay();

    $this->assertSame('ERROR_DISPLAY_VISIBLE', $result['code']);
    $this->assertSame('configuration', $result['details']['value_source']);
    $this->assertArrayNotHasKey('stored_value', $result['details']);
    $this->assertStringNotContainsString('overridden', $result['message']);
  }

  /**
   * Tests Fast 404 enabled through a settings.php override only.
   */
  public function testFast404EnabledByOverride(): void {
    $this->config('system.performance')->set('fast_404', ['enabled' => FALSE])->save();
    $GLOBALS['config']['system.performance']['fast_404']['enabled'] = TRUE;
    \Drupal::service('config.factory')->reset('system.performance');

    $this->assertTrue($this->isFast404Enabled());
  }

  /**
   * Tests Fast 404 disabled in the stored config with no override.
   */
  public function testFast404DisabledWithoutOverride(): void {
    $this->config('system.performance')->set('fast_404', ['enabled' => FALSE])->save();

    $this->assertFalse($this->isFast404Enabled());
  }

  /**
   * Tests Fast 404 disabled by a settings.php override of a stored TRUE.
   */
  public function testFast404DisabledByOverride(): void {
    $this->config('system.performance')->set('fast_404', ['enabled' => TRUE])->save();
    $GLOBALS['config']['system.performance']['fast_404']['enabled'] = FALSE;
    \Drupal::service('config.factory')->reset('system.performance');

    $this->assertFalse($this->isFast404Enabled());
  }

  /**
   * Runs the Fast 404 check of the performance analyzer.
   *
   * @return bool
   *   The result of isFast404Enabled().
   */
  protected function isFast404Enabled(): bool {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('performance');
    $method = new \ReflectionMethod($analyzer, 'isFast404Enabled');
    return $method->invoke($analyzer);
  }

  /**
   * Runs the error display check of the performance analyzer.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  protected function checkErrorDisplay(): array {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('performance');
    $method = new \ReflectionMethod($analyzer, 'checkErrorDisplaySettings');
    return $method->invoke($analyzer)['result'];
  }

}
