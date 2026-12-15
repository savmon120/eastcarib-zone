<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_performance\Kernel\Plugin\AuditAnalyzer;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Twig debug set only in a development environment.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PerformanceTwigOverrideTest extends KernelTestBase {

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
   * Whether the container turns Twig debug on, as development.services.yml.
   */
  protected bool $developmentServices = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_performance']);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if ($this->developmentServices) {
      // What sites/development.services.yml, loaded by settings.local.php,
      // does.
      $container->setParameter('twig.config', ['debug' => TRUE, 'auto_reload' => TRUE, 'cache' => FALSE]);
    }
  }

  /**
   * Tests Twig debug from a services file loaded only in this environment.
   */
  public function testDevelopmentServicesFile(): void {
    $this->developmentServices = TRUE;
    \Drupal::service('kernel')->rebuildContainer();

    // Without the setting the findings stand.
    $results = $this->checkTwig();
    $this->assertSame('error', $results['TWIG_DEBUG_ENABLED']['severity']);
    $this->assertSame('warning', $results['TWIG_AUTO_RELOAD_ENABLED']['severity']);

    // Set in settings.local.php, as in the report.
    $GLOBALS['config']['audit.settings']['accept_environment_overrides'] = TRUE;
    \Drupal::configFactory()->reset('audit.settings');
    $results = $this->checkTwig();
    foreach (['TWIG_DEBUG_ENABLED', 'TWIG_AUTO_RELOAD_ENABLED'] as $code) {
      $this->assertSame('info', $results[$code]['severity']);
      $this->assertTrue($results[$code]['details']['acknowledged']);
    }
    $this->assertSame(0, $results['errors']);
    $this->assertSame(0, $results['warnings']);

    // The shared services.yml turns Twig debug on too: it is deployed.
    file_put_contents($this->siteDirectory . '/services.yml', "parameters:\n  twig.config:\n    debug: true\n    auto_reload: false\n");
    $results = $this->checkTwig();
    $this->assertSame('error', $results['TWIG_DEBUG_ENABLED']['severity']);
    $this->assertSame('info', $results['TWIG_AUTO_RELOAD_ENABLED']['severity']);
    $this->assertSame(1, $results['errors']);
  }

  /**
   * Tests Twig debug turned on in the development settings form.
   */
  public function testDevelopmentSettingsForm(): void {
    \Drupal::keyValue('development_settings')->setMultiple([
      'twig_debug' => TRUE,
      'twig_cache_disable' => TRUE,
    ]);
    \Drupal::service('kernel')->rebuildContainer();
    $GLOBALS['config']['audit.settings']['accept_environment_overrides'] = TRUE;
    \Drupal::configFactory()->reset('audit.settings');

    $results = $this->checkTwig();
    $this->assertSame('info', $results['TWIG_DEBUG_ENABLED']['severity']);
    $this->assertSame('info', $results['TWIG_AUTO_RELOAD_ENABLED']['severity']);
    $this->assertSame(0, $results['errors'] + $results['warnings']);
  }

  /**
   * Runs the Twig check of the performance analyzer.
   *
   * @return array<string, mixed>
   *   The result items keyed by code, and the 'errors' and 'warnings' counts.
   */
  protected function checkTwig(): array {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('performance');
    $method = new \ReflectionMethod($analyzer, 'checkTwigSettings');
    $check = $method->invoke($analyzer);
    $results = array_column($check['results'], NULL, 'code');
    $results['errors'] = $check['errors'];
    $results['warnings'] = $check['warnings'];
    return $results;
  }

}
