<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Kernel\Service;

use Drupal\audit_config_checks\ConfigChecksSummary;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the configuration checks runner against real configuration.
 *
 * @group audit
 * @coversDefaultClass \Drupal\audit_config_checks\Service\ConfigChecksRunner
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ConfigChecksRunnerKernelTest extends KernelTestBase {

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
   * The settings config object.
   */
  protected const SETTINGS = 'audit_config_checks.settings';

  /**
   * The runner under test.
   */
  protected ConfigChecksRunner $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_config_checks']);

    $runner = \Drupal::service('audit_config_checks.runner');
    assert($runner instanceof ConfigChecksRunner);
    $this->runner = $runner;
  }

  /**
   * Tests that a matching configuration value counts as passed.
   */
  public function testMatchingExpectationPasses(): void {
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame(1, $summary->passed());
    $this->assertSame([], $summary->failures());
    $this->assertSame('success', $summary->status());
  }

  /**
   * Tests that booleans are compared through their canonical form.
   */
  public function testBooleanExpectationIsComparedAsText(): void {
    $this->config('system.performance')->set('css.preprocess', FALSE)->save();
    $this->setExpectations([
      ['config' => 'system.performance', 'key' => 'css.preprocess', 'value' => 'true'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame(0, $summary->passed());
    $this->assertCount(1, $summary->failures());
    $this->assertSame(
      'Expected true, found false.',
      (string) $summary->failures()[0]['detail'],
    );
    $this->assertSame('error', $summary->status());
  }

  /**
   * Tests the negated operator, which is how "page caching is on" is stated.
   *
   * The lifetime is a project decision, so the only thing that can be checked
   * generically is that it is not the "no caching" value.
   */
  public function testNegatedExpectation(): void {
    $this->setExpectations([
      [
        'config' => 'system.performance',
        'key' => 'cache.page.max_age',
        'operator' => '!=',
        'value' => '0',
      ],
    ]);

    $this->config('system.performance')->set('cache.page.max_age', 0)->save();
    $summary = $this->runner->run();
    $this->assertCount(1, $summary->failures());
    $this->assertSame('not 0', (string) $summary->failures()[0]['expected']);
    $this->assertSame('Must be anything other than 0.', (string) $summary->failures()[0]['detail']);

    // Any other lifetime satisfies it, whatever the project picked.
    foreach ([300, 21600, 86400] as $max_age) {
      $this->config('system.performance')->set('cache.page.max_age', $max_age)->save();
      $summary = $this->runner->run();
      $this->assertSame(1, $summary->passed(), "A max-age of $max_age passes.");
      $this->assertSame(100, $summary->score());
    }
  }

  /**
   * Tests that secrets are compared but never shown.
   *
   * A key that looks like a secret, or a mapping that contains one, is still
   * checked, but neither the declared nor the found value reaches the
   * report.
   */
  public function testSensitiveValuesAreHidden(): void {
    $this->config('audit.settings')->set('druscan.project_api_key', 'secret-project-key')->save();
    $this->setExpectations([
      ['config' => 'audit.settings', 'key' => 'druscan.project_api_key', 'value' => 'secret-project-key'],
      ['config' => 'audit.settings', 'key' => 'druscan.project_api_key', 'value' => 'guessed-key'],
      ['config' => 'audit.settings', 'key' => 'druscan', 'value' => 'x'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame(1, $summary->passed());
    $this->assertCount(2, $summary->failures());
    foreach ($summary->results as $result) {
      $shown = implode(' ', array_map('strval', [$result['expected'], $result['actual'], $result['detail']]));
      $this->assertStringNotContainsString('secret-project-key', $shown);
      $this->assertStringNotContainsString('guessed-key', $shown);
      $this->assertSame('(hidden)', (string) $result['actual']);
    }
    $this->assertSame('Does not match the expected value.', (string) $summary->failures()[0]['detail']);
  }

  /**
   * Tests that an expectation stored without an operator compares equality.
   */
  public function testExpectationWithoutOperatorDefaultsToEquality(): void {
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide'],
    ]);

    $this->assertSame(1, $this->runner->run()->passed());
  }

  /**
   * Tests that a key absent from an existing config object is a warning.
   *
   * A value that does not exist cannot be compared, so it must not be
   * reported as a differing value nor counted against the score.
   */
  public function testAbsentKeyIsReportedAsMissing(): void {
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'nonexistent_key', 'value' => 'hide'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame([], $summary->failures());
    $this->assertCount(1, $summary->missing());
    $this->assertSame(ConfigChecksSummary::STATUS_MISSING, $summary->missing()[0]['status']);
    $this->assertSame('Not set', (string) $summary->missing()[0]['actual']);
    $this->assertSame(1, $summary->total());
    $this->assertSame(50, $summary->score(), 'A missing value earns half a point.');
    $this->assertSame('warning', $summary->status());
  }

  /**
   * Tests that an expectation on absent configuration is a missing value.
   */
  public function testExpectationOnAbsentConfigurationIsMissing(): void {
    $this->setExpectations([
      ['config' => 'reroute_email.settings', 'key' => 'enable', 'value' => 'false'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame([], $summary->failures());
    $this->assertCount(1, $summary->missing());
    $this->assertSame('Configuration not found', (string) $summary->missing()[0]['actual']);
    $this->assertSame(1, $summary->total(), 'A missing value is still a declared check.');
    $this->assertSame(50, $summary->score());
    $this->assertSame('warning', $summary->status());
  }

  /**
   * Tests the required and forbidden module expectations.
   */
  public function testModuleExpectations(): void {
    $this->setExpectations([], ['audit'], ['audit_config_checks']);

    $summary = $this->runner->run();

    $this->assertSame(1, $summary->passed(), 'The installed required module passes.');
    $this->assertCount(1, $summary->failures());
    $this->assertSame('Module: audit_config_checks', (string) $summary->failures()[0]['label']);
    $this->assertSame('Must not be installed, but it is.', (string) $summary->failures()[0]['detail']);
    $this->assertSame('Installed', (string) $summary->failures()[0]['actual']);
    $this->assertSame('Not installed', (string) $summary->failures()[0]['expected']);
  }

  /**
   * Tests that the run bubbles the cache tags of everything it inspected.
   */
  public function testCacheabilityCoversInspectedSources(): void {
    $this->setExpectations(
      [['config' => 'system.performance', 'key' => 'css.preprocess', 'value' => 'true']],
      ['audit'],
    );

    $tags = $this->runner->run()->cacheability->getCacheTags();

    $this->assertContains('config:audit_config_checks.settings', $tags);
    $this->assertContains('config:system.performance', $tags);
    $this->assertContains('config:core.extension', $tags);
  }

  /**
   * Tests that incomplete expectations are ignored instead of breaking a run.
   */
  public function testIncompleteExpectationsAreIgnored(): void {
    $this->setExpectations([
      ['config' => '', 'key' => 'error_level', 'value' => 'hide'],
      ['config' => 'system.logging', 'key' => '', 'value' => 'hide'],
    ]);

    $summary = $this->runner->run();

    $this->assertSame(0, $summary->total());
    $this->assertSame([], $summary->results);
  }

  /**
   * Tests that a settings.php override replaces the stored expectations.
   *
   * This is what makes per-environment expectations possible from a single
   * codebase, so it is verified rather than assumed.
   */
  public function testSettingsOverrideReplacesStoredExpectations(): void {
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide'],
    ]);

    // Assigning $config['audit_config_checks.settings'] in settings.php ends
    // up here: ConfigFactory reads $GLOBALS['config'] and applies it as the
    // settings override of the immutable config object.
    $GLOBALS['config']['audit_config_checks.settings']['config_expectations'] = [
      ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'verbose'],
    ];
    \Drupal::service('config.factory')->reset(self::SETTINGS);

    try {
      $summary = $this->runner->run();

      $this->assertSame(0, $summary->passed(), 'The stored expectation is masked by the override.');
      $this->assertCount(1, $summary->failures());
      $this->assertSame(
        'Expected verbose, found hide.',
        (string) $summary->failures()[0]['detail'],
      );
    }
    finally {
      unset($GLOBALS['config']['audit_config_checks.settings']);
      \Drupal::service('config.factory')->reset(self::SETTINGS);
    }
  }

  /**
   * Tests that a settings.php override may use the one-line syntax.
   *
   * An override is plain PHP, so writing the structured form by hand is
   * error prone. The same text the settings form takes is accepted, which
   * makes an environment override a copy of what is on screen.
   */
  public function testSettingsOverrideAcceptsTheTextSyntax(): void {
    $this->config('system.performance')->set('cache.page.max_age', 0)->save();
    $this->setExpectations([]);

    $GLOBALS['config'][self::SETTINGS]['config_expectations'] = [
      'system.performance:cache.page.max_age != 0',
      '# a comment is ignored',
      'system.logging:error_level = hide',
    ];
    \Drupal::service('config.factory')->reset(self::SETTINGS);

    try {
      $summary = $this->runner->run();

      $this->assertSame(2, $summary->total(), 'Both lines became checks.');
      $this->assertCount(1, $summary->failures());
      $this->assertSame(
        'system.performance: cache.page.max_age',
        (string) $summary->failures()[0]['label'],
      );
      $this->assertSame('not 0', (string) $summary->failures()[0]['expected']);
    }
    finally {
      unset($GLOBALS['config'][self::SETTINGS]);
      \Drupal::service('config.factory')->reset(self::SETTINGS);
    }
  }

  /**
   * Tests that a block of text replaces the whole list, instead of merging.
   *
   * Drupal merges a settings.php override into a stored list index by index,
   * so an override with fewer entries silently keeps the tail of the stored
   * one. Overriding with a single block of text avoids that, which is the
   * only reliable way to declare a different set per environment.
   */
  public function testTextOverrideReplacesTheWholeList(): void {
    $this->setExpectations(
      [
        ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '=', 'value' => 'hide'],
        ['config' => 'system.performance', 'key' => 'css.preprocess', 'operator' => '=', 'value' => 'true'],
        ['config' => 'system.performance', 'key' => 'js.preprocess', 'operator' => '=', 'value' => 'true'],
      ],
      ['audit'],
      ['devel', 'webprofiler'],
    );

    $GLOBALS['config'][self::SETTINGS]['config_expectations'] = "system.logging:error_level = verbose";
    $GLOBALS['config'][self::SETTINGS]['forbidden_modules'] = "devel";
    \Drupal::service('config.factory')->reset(self::SETTINGS);

    try {
      $summary = $this->runner->run();

      // One expectation, one required module and one forbidden module: the
      // three stored expectations and the second forbidden module are gone.
      $this->assertSame(3, $summary->total());
      $this->assertSame(
        'system.logging: error_level',
        (string) $summary->results[0]['label'],
      );
      $this->assertSame('verbose', (string) $summary->results[0]['expected']);
    }
    finally {
      unset($GLOBALS['config'][self::SETTINGS]);
      \Drupal::service('config.factory')->reset(self::SETTINGS);
    }
  }

  /**
   * Tests that config supplied only by a settings.php override is compared.
   *
   * The factory applies $GLOBALS['config'] to configuration that is absent
   * from storage too, so an expectation on such an object must be verified
   * against the override instead of being dismissed as missing.
   */
  public function testOverrideOnlyConfigurationIsCompared(): void {
    $this->setExpectations([
      ['config' => 'absent_module.settings', 'key' => 'enable', 'operator' => '=', 'value' => 'false'],
    ]);

    $GLOBALS['config']['absent_module.settings']['enable'] = FALSE;
    \Drupal::service('config.factory')->reset('absent_module.settings');

    try {
      $summary = $this->runner->run();

      $this->assertSame([], $summary->missing(), 'The override supplies the value, so nothing is missing.');
      $this->assertSame(1, $summary->passed());
      $this->assertSame('false', (string) $summary->results[0]['actual']);
    }
    finally {
      unset($GLOBALS['config']['absent_module.settings']);
      \Drupal::service('config.factory')->reset('absent_module.settings');
    }
  }

  /**
   * Tests the null literal: "= null" demands unset, "!= null" demands set.
   */
  public function testNullLiteralComparesUnsetKeys(): void {
    // system.logging exists but has no such key: "= null" passes.
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'nonexistent_key', 'operator' => '=', 'value' => 'null'],
    ]);
    $summary = $this->runner->run();
    $this->assertSame(1, $summary->passed());
    $this->assertSame([], $summary->missing());

    // The key is set: "= null" fails and reports what was found.
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '=', 'value' => 'null'],
    ]);
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $summary = $this->runner->run();
    $this->assertCount(1, $summary->failures());
    $this->assertSame('Expected null, found hide.', (string) $summary->failures()[0]['detail']);

    // "!= null" demands the key to be set: unset fails, set passes.
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'nonexistent_key', 'operator' => '!=', 'value' => 'null'],
    ]);
    $this->assertCount(1, $this->runner->run()->failures());
    $this->setExpectations([
      ['config' => 'system.logging', 'key' => 'error_level', 'operator' => '!=', 'value' => 'null'],
    ]);
    $this->assertSame(1, $this->runner->run()->passed());
  }

  /**
   * Tests that malformed override declarations fail loudly.
   *
   * The settings form validates its input, but settings.php bypasses the
   * form. A line that cannot be parsed, or a module name that is not a
   * machine name, must show up as a failing check instead of silently
   * disappearing from the run.
   */
  public function testMalformedOverrideDeclarationsFail(): void {
    $this->setExpectations([]);

    $GLOBALS['config'][self::SETTINGS]['config_expectations'] = "system.logging:error_level = hide
this is nonsense";
    $GLOBALS['config'][self::SETTINGS]['forbidden_modules'] = "devel
Not A Module!";
    \Drupal::service('config.factory')->reset(self::SETTINGS);

    try {
      $this->config('system.logging')->set('error_level', 'hide')->save();
      $summary = $this->runner->run();

      $this->assertSame(4, $summary->total());
      $failures = $summary->failures();
      $this->assertCount(2, $failures);
      $this->assertSame('this is nonsense', (string) $failures[0]['label']);
      $this->assertSame('Not parseable', (string) $failures[0]['actual']);
      $this->assertSame('Not A Module!', (string) $failures[1]['label']);
    }
    finally {
      unset($GLOBALS['config'][self::SETTINGS]);
      \Drupal::service('config.factory')->reset(self::SETTINGS);
    }
  }

  /**
   * Stores the checks configuration used by a test.
   *
   * @param array<int, array{config: string, key: string, value: string}> $expectations
   *   The configuration expectations.
   * @param array<int, string> $required
   *   Modules that must be installed.
   * @param array<int, string> $forbidden
   *   Modules that must not be installed.
   */
  protected function setExpectations(array $expectations, array $required = [], array $forbidden = []): void {
    $this->config(self::SETTINGS)
      ->set('config_expectations', $expectations)
      ->set('required_modules', $required)
      ->set('forbidden_modules', $forbidden)
      ->save();
  }

}
