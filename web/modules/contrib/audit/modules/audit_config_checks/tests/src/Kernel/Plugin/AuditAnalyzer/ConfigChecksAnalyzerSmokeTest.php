<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_config_checks\Plugin\AuditAnalyzer\ConfigChecksAnalyzer;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the config checks analyzer.
 *
 * @group audit
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ConfigChecksAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'config_checks';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_config_checks',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_config_checks'];

  /**
   * Tests that the score reflects the ratio of expectations that pass.
   */
  public function testScoreReflectsPassingExpectations(): void {
    $this->config('system.logging')->set('error_level', 'verbose')->save();
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide'],
        ['config' => 'system.performance', 'key' => 'css.preprocess', 'value' => 'true'],
        ['config' => 'system.performance', 'key' => 'js.preprocess', 'value' => 'true'],
        ['config' => 'absent.settings', 'key' => 'whatever', 'value' => 'x'],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();
    $this->config('system.performance')
      ->set('css.preprocess', TRUE)
      ->set('js.preprocess', TRUE)
      ->save();

    $result = $this->analyzer->analyze();

    // Two passing checks, one failing and one missing: (2 + 0.5) / 4 * 100.
    $this->assertSame(63, $result['score']['factors']['expectations']['score']);

    // The report table shows every check, not only the problems.
    $results = $result['_files']['expectations']['results'];
    $this->assertCount(4, $results);
    $this->assertSame(
      ['failed', 'passed', 'passed', 'missing'],
      array_column(array_column($results, 'details'), 'status'),
    );
    $this->assertSame(
      ['error', 'info', 'info', 'warning'],
      array_column($results, 'severity'),
    );
    $this->assertSame(1, $result['_files']['expectations']['summary']['errors']);
    $this->assertSame(1, $result['_files']['expectations']['summary']['warnings']);
  }

  /**
   * Tests that result messages and details are plain text.
   *
   * They are escaped once when the report renders them, so values already
   * escaped by the translated sentence would show as entities.
   */
  public function testResultsArePlainText(): void {
    $this->config('system.site')->set('page.front', '/node')->save();
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        ['config' => 'system.site', 'key' => 'page.front', 'value' => '<front>'],
        ['config' => 'system.site', 'key' => 'page.front', 'operator' => '!=', 'value' => 'a&b'],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $results = $this->analyzer->analyze()['_files']['expectations']['results'];

    $this->assertSame('Expected <front>, found /node.', $results[0]['message']);
    $this->assertSame('<front>', $results[0]['details']['expected']);
    $this->assertSame('not a&b', $results[1]['details']['expected']);
  }

  /**
   * Tests that the defaults the module ships are well formed.
   *
   * They are the first thing every installation runs, and two of their
   * failure modes are silent: an expectation the settings form cannot parse
   * disappears the first time an administrator saves, and a typo in a module
   * name passes forever, because a module that does not exist is simply not
   * installed.
   */
  public function testShippedDefaultsAreWellFormed(): void {
    $config = $this->config('audit_config_checks.settings');

    $expectations = $config->get('config_expectations');
    $this->assertNotEmpty($expectations, 'The module ships a starting point.');
    foreach ($expectations as $expectation) {
      $this->assertSame(['config', 'key', 'operator', 'value'], array_keys($expectation));
      $this->assertContains($expectation['operator'], ['=', '!=']);
      $this->assertNotSame('', trim((string) $expectation['value']));
    }

    // Round trip through the text form the settings section edits.
    $text = ConfigChecksAnalyzer::formatExpectations($expectations);
    $this->assertSame($expectations, ConfigChecksRunner::parseExpectations($text));

    $modules = array_merge(
      $config->get('required_modules') ?? [],
      $config->get('forbidden_modules') ?? [],
    );
    $this->assertNotEmpty($modules);
    foreach ($modules as $module) {
      $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) $module);
    }
  }

  /**
   * Tests that an environment with nothing declared scores 100.
   */
  public function testEmptyExpectationsScorePerfect(): void {
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $result = $this->analyzer->analyze();

    $this->assertSame(100, $result['score']['factors']['expectations']['score']);
  }

}
