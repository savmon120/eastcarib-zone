<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Functional;

use Drupal\user\UserInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the main UI flows of the audit module over real HTTP.
 *
 * Complements AuditAccessTest (pure access control) by exercising the two
 * flows an administrator actually uses: saving the settings form and
 * viewing the reports overview.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditUiFlowsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['audit', 'audit_status'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that submitting the settings form persists the configuration.
   */
  public function testSettingsFormSavesConfiguration(): void {
    $account = $this->drupalCreateUser([
      'view audit results',
      'administer audit configuration',
    ]);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->submitForm([
      'user_type' => 'anonymous',
      'execution_timeout' => 120,
    ], 'Save configuration');

    $this->assertSession()->pageTextContains('The configuration options have been saved.');

    $config = $this->config('audit.settings');
    $this->assertSame('anonymous', $config->get('user_type'));
    $this->assertSame(120, $config->get('execution_timeout'));
  }

  /**
   * Tests that the DruScan API keys are never sent back to the browser.
   *
   * The key fields are password fields: an empty field keeps the stored key
   * and a typed one replaces it.
   */
  public function testDruscanApiKeysAreNotShown(): void {
    $this->config('audit.settings')
      ->set('druscan.project_api_key', 'stored-project-key')
      ->set('druscan.environment_api_key', 'stored-environment-key')
      ->save();
    $account = $this->drupalCreateUser([
      'view audit results',
      'administer audit configuration',
    ]);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->assertSession()->responseNotContains('stored-project-key');
    $this->assertSession()->responseNotContains('stored-environment-key');

    $this->submitForm([], 'Save configuration');
    $config = $this->config('audit.settings');
    $this->assertSame('stored-project-key', $config->get('druscan.project_api_key'));
    $this->assertSame('stored-environment-key', $config->get('druscan.environment_api_key'));

    $this->submitForm(['druscan_project_api_key' => 'new-project-key'], 'Save configuration');
    $this->assertSame('new-project-key', $this->config('audit.settings')->get('druscan.project_api_key'));
  }

  /**
   * Tests that scan directories outside the project are refused.
   */
  public function testSettingsFormRejectsDirectoriesOutsideProject(): void {
    $account = $this->drupalCreateUser([
      'view audit results',
      'administer audit configuration',
    ]);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->submitForm(['scan_directories' => "web/modules/custom\n../private"], 'Save configuration');

    $this->assertSession()->pageTextContains('These directories are outside the project and cannot be scanned: ../private.');
    $this->assertStringNotContainsString('../private', (string) $this->config('audit.settings')->get('scan_directories'));
  }

  /**
   * Tests that the reports overview renders the enabled analyzers.
   *
   * Also acts as an HTTP-level regression test for the autoescaping
   * changes: builder-generated markup must render as HTML, not as
   * escaped text.
   */
  public function testReportsOverviewListsAnalyzers(): void {
    $account = $this->drupalCreateUser(['view audit results']);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit');
    $this->assertSession()->statusCodeEquals(200);

    // The status analyzer row must be present and link to its detail page.
    $this->assertSession()->linkByHrefExists('/admin/reports/audit/status');

    // Builder-generated markup must not leak escaped HTML to the page.
    $this->assertSession()->responseNotContains('&lt;span');
    $this->assertSession()->responseNotContains('&lt;strong&gt;');
  }

  /**
   * Tests that the state-changing run-all route enforces a CSRF token.
   */
  public function testRunAllRequiresCsrfToken(): void {
    $account = $this->drupalCreateUser(['view audit results']);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    // A direct request without a token is denied even with permission.
    $this->drupalGet('/admin/reports/audit/run-all');
    $this->assertSession()->statusCodeEquals(403);

    // The link generated on the overview page carries the token.
    $this->drupalGet('/admin/reports/audit');
    $this->assertSession()->responseMatches('@/admin/reports/audit/run-all\?token=@');
  }

}
