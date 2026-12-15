<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Functional;

use Drupal\user\UserInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests access control for the audit module routes.
 *
 * Verifies that every route defined by the base module enforces its
 * permission: anonymous and unprivileged users must get 403, users with
 * 'view audit results' can see reports but not settings, and only users
 * with 'administer audit configuration' can access the settings form.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditAccessTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['audit', 'audit_status'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that anonymous users cannot access any audit route.
   */
  public function testAnonymousUserIsDenied(): void {
    $this->drupalGet('/admin/reports/audit');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/reports/audit/status');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/reports/audit/run-all');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that an authenticated user without permissions is denied.
   */
  public function testUnprivilegedUserIsDenied(): void {
    $account = $this->drupalCreateUser();
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that 'view audit results' grants reports but not settings.
   */
  public function testViewerCanSeeReportsButNotSettings(): void {
    $account = $this->drupalCreateUser(['view audit results']);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet('/admin/reports/audit/status');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that 'administer audit configuration' grants the settings form.
   */
  public function testAdministratorCanAccessSettings(): void {
    $account = $this->drupalCreateUser([
      'view audit results',
      'administer audit configuration',
    ]);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit/settings');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonExists('Save configuration');
  }

  /**
   * Tests that an unknown analyzer ID returns 404 for privileged users.
   */
  public function testUnknownAnalyzerReturns404(): void {
    $account = $this->drupalCreateUser(['view audit results']);
    assert($account instanceof UserInterface);
    $this->drupalLogin($account);

    $this->drupalGet('/admin/reports/audit/nonexistent_analyzer');
    $this->assertSession()->statusCodeEquals(404);
  }

}
