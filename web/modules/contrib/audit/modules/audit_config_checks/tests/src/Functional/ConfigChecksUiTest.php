<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings section, its validation, the report table and the block.
 *
 * @group audit
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ConfigChecksUiTest extends BrowserTestBase {

  /**
   * The shared audit settings page, where every submodule is configured.
   */
  protected const SETTINGS_PATH = '/admin/reports/audit/settings';

  /**
   * The analyzer detail page.
   */
  protected const REPORT_PATH = '/admin/reports/audit/config_checks';

  /**
   * The expectations field, as named inside the shared settings form.
   */
  protected const EXPECTATIONS_FIELD = 'submodules[config_checks][audit_config_checks_config_expectations]';

  /**
   * The required modules field.
   */
  protected const REQUIRED_FIELD = 'submodules[config_checks][audit_config_checks_required_modules]';

  /**
   * The forbidden modules field.
   */
  protected const FORBIDDEN_FIELD = 'submodules[config_checks][audit_config_checks_forbidden_modules]';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'audit', 'audit_config_checks'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that the three lists live in the shared audit settings page.
   */
  public function testSettingsSectionIsPartOfTheAuditSettings(): void {
    $this->drupalGet(self::SETTINGS_PATH);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::SETTINGS_PATH);
    $this->assertSession()->statusCodeEquals(200);

    $this->assertSession()->fieldExists(self::EXPECTATIONS_FIELD);
    $this->assertSession()->fieldExists(self::REQUIRED_FIELD);
    $this->assertSession()->fieldExists(self::FORBIDDEN_FIELD);

    // The intro states what the lists feed and how to vary them per
    // environment; it is their only explanation, so it is asserted.
    $this->assertSession()->pageTextContains('the score of this audit');
    $this->assertSession()->pageTextContains("\$config['audit_config_checks.settings']");
    $this->assertSession()->pageTextContains('settings.php');
    $this->assertSession()->pageTextContains('Config Split');
  }

  /**
   * Tests that the submitted text is parsed into structured configuration.
   */
  public function testExpectationsAreStored(): void {
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::SETTINGS_PATH);

    $this->submitForm([
      self::EXPECTATIONS_FIELD => "# production\nsystem.logging:error_level = hide\nsystem.performance:cache.page.max_age != 0",
      self::REQUIRED_FIELD => 'audit',
      self::FORBIDDEN_FIELD => "devel\nwebprofiler",
    ], 'Save configuration');
    $this->assertSession()->statusCodeEquals(200);

    $config = $this->config('audit_config_checks.settings');
    $this->assertSame([
      [
        'config' => 'system.logging',
        'key' => 'error_level',
        'operator' => '=',
        'value' => 'hide',
      ],
      [
        'config' => 'system.performance',
        'key' => 'cache.page.max_age',
        'operator' => '!=',
        'value' => '0',
      ],
    ], $config->get('config_expectations'));
    $this->assertSame(['audit'], $config->get('required_modules'));
    $this->assertSame(['devel', 'webprofiler'], $config->get('forbidden_modules'));

    // The stored configuration is rendered back as editable text.
    $this->drupalGet(self::SETTINGS_PATH);
    $this->assertSession()->fieldValueEquals(
      self::EXPECTATIONS_FIELD,
      "system.logging:error_level = hide\nsystem.performance:cache.page.max_age != 0",
    );
    $this->assertSession()->fieldValueEquals(self::FORBIDDEN_FIELD, "devel\nwebprofiler");
  }

  /**
   * Tests that malformed input is rejected with a message pointing at the line.
   */
  public function testInvalidInputIsRejected(): void {
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::SETTINGS_PATH);

    $this->submitForm([
      self::EXPECTATIONS_FIELD => "system.logging:error_level = hide\nthis is not an expectation",
      self::REQUIRED_FIELD => '',
      self::FORBIDDEN_FIELD => 'Not A Module',
    ], 'Save configuration');

    $this->assertSession()->pageTextContains('Line 2 is not a valid expectation.');
    $this->assertSession()->pageTextContains('Line 1 is not a valid module machine name.');
  }

  /**
   * Tests that an overridden environment says so in the settings section.
   *
   * The section edits the stored configuration while the audit reads the
   * overridden values, so without this notice an edit that changes nothing
   * looks like a bug. The override is written to the test site's settings.php
   * because that is what the notice is about.
   */
  public function testOverriddenEnvironmentIsAnnounced(): void {
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::SETTINGS_PATH);
    $this->assertSession()->pageTextNotContains('are currently overridden for this environment');

    $this->writeSettings([
      'config' => [
        'audit_config_checks.settings' => [
          'forbidden_modules' => (object) [
            'value' => ['devel'],
            'required' => TRUE,
          ],
        ],
      ],
    ]);

    $this->drupalGet(self::SETTINGS_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('are currently overridden for this environment');
  }

  /**
   * Tests that expectations this site cannot verify are flagged on save.
   *
   * A typo does not fail validation, it turns into an amber row that quietly
   * costs half a point, so the moment to say something is while the text is
   * still on screen. They are warnings, not errors: the expectation may be
   * meant for another environment.
   */
  public function testUnverifiableExpectationsWarnOnSave(): void {
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::SETTINGS_PATH);

    // cspell:ignore performanceee preprocesss
    $this->submitForm([
      self::EXPECTATIONS_FIELD => implode("\n", [
        // Typo in the configuration object name.
        'system.performanceee:css.preprocess = true',
        // Typo in the key.
        'system.performance:css.preprocesss = true',
        // A boolean compared against something that is not a boolean.
        'system.performance:js.preprocess = yes',
        // Declared twice.
        'system.logging:error_level = hide',
        'system.logging:error_level = verbose',
      ]),
      self::REQUIRED_FIELD => '',
      self::FORBIDDEN_FIELD => '',
    ], 'Save configuration');

    $this->assertSession()->pageTextContains('the configuration system.performanceee does not exist on this environment');
    $this->assertSession()->pageTextContains('system.performance does not define that key');
    $this->assertSession()->pageTextContains('which holds a boolean, against "yes"');
    $this->assertSession()->pageTextContains('already declared on line 4');

    // Warnings never block the save: the text is stored as typed.
    $this->assertCount(5, $this->config('audit_config_checks.settings')->get('config_expectations'));
  }

  /**
   * Tests that a value containing markup is shown as text, not rendered.
   *
   * Values are data and may legitimately contain HTML, so they are escaped
   * on output instead of being rejected on input.
   */
  public function testMarkupInValuesIsEscaped(): void {
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        [
          'config' => 'system.logging',
          'key' => 'error_level',
          'operator' => '=',
          'value' => '<img src="x">',
        ],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::REPORT_PATH);

    $this->assertSession()->responseNotContains('<img src="x">');
    $this->assertSession()->pageTextContains('<img src="x">');
  }

  /**
   * Tests that the audit report lists every check with its own state.
   *
   * The three states are what the table exists for, so each one is asserted
   * through its row class: a differing value is red, a value that does not
   * exist is amber, and a match is green.
   */
  public function testReportTableShowsEveryState(): void {
    $this->config('system.logging')->set('error_level', 'verbose')->save();
    $this->config('system.performance')->set('css.preprocess', TRUE)->save();
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        // Exists with a different value.
        ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'hide'],
        // Exists with the expected value.
        ['config' => 'system.performance', 'key' => 'css.preprocess', 'value' => 'true'],
        // Does not exist on this site.
        ['config' => 'reroute_email.settings', 'key' => 'enable', 'value' => 'false'],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet(self::REPORT_PATH);
    $this->assertSession()->statusCodeEquals(200);

    // Every check is listed, passing ones included.
    $this->assertSession()->pageTextContains('system.logging: error_level');
    $this->assertSession()->pageTextContains('system.performance: css.preprocess');
    $this->assertSession()->pageTextContains('reroute_email.settings: enable');

    $this->assertSession()->elementExists('css', '.audit-table__row--error');
    $this->assertSession()->elementExists('css', '.audit-table__row--warning');
    $this->assertSession()->elementExists('css', '.audit-table__row--success');

    // The only section of this page starts expanded: collapsing it would
    // just put one extra click in front of the table.
    $this->assertSession()->elementExists('css', 'details.audit-section[open]');

    $this->assertSession()->pageTextContains('Failed');
    $this->assertSession()->pageTextContains('Missing');
    $this->assertSession()->pageTextContains('Passed');
    $this->assertSession()->pageTextContains('Configuration not found');
  }

  /**
   * Tests that the block renders its summary for permitted users only.
   */
  public function testBlockVisibility(): void {
    $this->drupalPlaceBlock('audit_config_checks_summary');

    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        ['config' => 'system.logging', 'key' => 'error_level', 'value' => 'verbose_is_wrong'],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $viewer = $this->drupalCreateUser(['view audit config checks']);
    assert($viewer instanceof UserInterface);
    $this->drupalLogin($viewer);
    $this->drupalGet('<front>');
    // A compact indicator: score circle plus counter badges, no table.
    $this->assertSession()->elementExists('css', '.audit-score');
    // Hovering names the audit via core Navigation's tooltip attribute; it
    // rides on the indicator here (no link) and on the link for admins.
    $this->assertSession()->elementAttributeContains('css', '.audit-config-checks-indicator', 'data-drupal-tooltip', 'Config Checks Audit');
    $this->assertSession()->elementExists('css', '.audit-summary-badge--error');
    $this->assertSession()->pageTextContains('1 error');
    $this->assertSession()->elementNotExists('css', '.audit-table');
    // The report is out of reach for this user, so the indicator is no link.
    $this->assertSession()->elementNotExists('css', 'a[href*="/admin/reports/audit/config_checks"]');

    // A user who may see audit results gets the whole indicator as a link
    // to the analyzer's detail page.
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet('<front>');
    $this->assertSession()->elementExists('css', 'a.audit-config-checks-link[href*="/admin/reports/audit/config_checks"] .audit-score');
    $this->assertSession()->elementAttributeContains('css', 'a.audit-config-checks-link', 'data-drupal-tooltip', 'Config Checks Audit');

    $account = $this->drupalCreateUser();
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);
    $this->drupalGet('<front>');
    $this->assertSession()->elementNotExists('css', '.audit-score');
  }

  /**
   * Tests the Navigation placement over the module's whole lifecycle.
   *
   * The block goes to the footer, right above Help, whichever module is
   * installed last, also when it is installed together with other modules,
   * and Navigation keeps its layout when a providing module is uninstalled:
   * without our cleanup, an uninstall leaves an orphan and a reinstall
   * duplicates the block.
   */
  public function testNavigationBlockPlacementLifecycle(): void {
    $installer = $this->container->get('module_installer');

    // Navigation installed after this module.
    $installer->install(['navigation']);
    $this->assertSame(1, $this->countNavigationComponents());
    $component = $this->getNavigationComponent();
    $this->assertSame('footer', $component['region']);
    $this->assertLessThan($this->getHelpWeight(), $component['weight']);

    // Uninstalling cleans the bar; reinstalling it together with another
    // module, as Audit: All does, places it exactly once.
    $installer->uninstall(['audit_config_checks']);
    $this->assertSame(0, $this->countNavigationComponents());
    $installer->install(['audit_cron', 'audit_config_checks']);
    $this->assertSame(1, $this->countNavigationComponents());
    $this->assertSame('footer', $this->getNavigationComponent()['region']);
  }

  /**
   * Counts our block's components in the Navigation layout.
   *
   * @return int
   *   How many times the summary block appears in the bar.
   */
  protected function countNavigationComponents(): int {
    $count = 0;
    foreach (\Drupal::config('navigation.block_layout')->get('sections') ?? [] as $section) {
      foreach ($section['components'] ?? [] as $component) {
        if (($component['configuration']['id'] ?? '') === 'audit_config_checks_summary') {
          $count++;
        }
      }
    }

    return $count;
  }

  /**
   * Returns our block's component in the Navigation layout.
   *
   * @return array<string, mixed>
   *   The component.
   */
  protected function getNavigationComponent(): array {
    foreach (\Drupal::config('navigation.block_layout')->get('sections') ?? [] as $section) {
      foreach ($section['components'] ?? [] as $component) {
        if (($component['configuration']['id'] ?? '') === 'audit_config_checks_summary') {
          return $component;
        }
      }
    }

    return [];
  }

  /**
   * Returns the weight of the Help link in the Navigation footer.
   *
   * @return int
   *   The weight.
   */
  protected function getHelpWeight(): int {
    foreach (\Drupal::config('navigation.block_layout')->get('sections') ?? [] as $section) {
      foreach ($section['components'] ?? [] as $component) {
        if (($component['configuration']['uri'] ?? '') === 'internal:/admin/help') {
          return (int) $component['weight'];
        }
      }
    }

    return 0;
  }

  /**
   * Creates a user allowed to administer the audit configuration.
   *
   * @return \Drupal\user\UserInterface
   *   The administrator account.
   */
  protected function createAdministrator(): UserInterface {
    $account = $this->drupalCreateUser([
      'administer audit configuration',
      'view audit config checks',
      'view audit results',
    ]);
    assert($account instanceof UserInterface);

    return $account;
  }

}
