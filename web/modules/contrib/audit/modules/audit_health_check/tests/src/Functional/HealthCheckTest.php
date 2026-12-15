<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_health_check\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the health check endpoint and its settings.
 *
 * @group audit
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class HealthCheckTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache', 'audit', 'audit_config_checks', 'audit_health_check'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The endpoint path.
   */
  private const PATH = 'audit/health';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Nothing declared: the config checks pass with a score of 100.
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();
    // The page cache must not store the endpoint.
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    \Drupal::state()->set('system.cron_last', \Drupal::time()->getRequestTime());
  }

  /**
   * Tests that installing the module generates the secret.
   */
  public function testSecretIsGeneratedOnInstall(): void {
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $this->secret());
    $settings = \Drupal::configFactory()->get('audit_health_check.settings');
    $this->assertTrue($settings->get('show_time'));
    $this->assertFalse($settings->get('show_details'));
  }

  /**
   * Tests that only requests with the secret reach the endpoint.
   */
  public function testSecretIsRequired(): void {
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet(self::PATH, ['query' => ['secret' => 'not-the-secret-at-all']]);
    $this->assertSession()->statusCodeEquals(404);

    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertBody('OK');
    $this->assertSession()->responseHeaderContains('Content-Type', 'text/plain');

    // The endpoint is never public, not even without a secret.
    $this->config('audit_health_check.settings')->set('secret', '')->save();
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet(self::PATH, ['query' => ['secret' => '']]);
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Tests which lines the answer has.
   */
  public function testResponseLines(): void {
    // By default: the status and the generation time, no details.
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertBody('OK');
    $this->assertCount(2, $this->lines());

    // Only the status.
    $this->config('audit_health_check.settings')->set('show_time', FALSE)->save();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSame(['OK'], $this->lines());
  }

  /**
   * Tests the line of every check.
   */
  public function testEveryCheckHasItsOwnLine(): void {
    $this->showDetails();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSame([
      'config_checks: OK (score 100, minimum 100)',
      'database: OK',
      'cron: OK (last run 0 h ago, maximum 24 h)',
      'files: OK',
      'cache: OK',
    ], array_slice($this->lines(), 2));

    // Disabled checks have no line.
    $this->config('audit_health_check.settings')
      ->set('min_scores', [])
      ->set('check_database', FALSE)
      ->set('cron_max_age', 0)
      ->set('check_files', FALSE)
      ->set('check_cache', FALSE)
      ->save();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(2, $this->lines());
  }

  /**
   * Tests that a cron that has not run for too long fails.
   */
  public function testFailsWhenCronIsLate(): void {
    $this->showDetails();
    \Drupal::state()->set('system.cron_last', \Drupal::time()->getRequestTime() - 30 * 3600);

    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(503);
    $this->assertBody('FAIL');
    $this->assertContains('cron: FAIL (last run 30 h ago, maximum 24 h)', $this->lines());
  }

  /**
   * Tests that the endpoint fails below the minimum score.
   */
  public function testFailsBelowMinimumScore(): void {
    $this->showDetails();
    // One failing check out of two: a score of 50.
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        ['config' => 'system.site', 'key' => 'page.front', 'operator' => '=', 'value' => '/does-not-match'],
      ])
      ->set('required_modules', ['audit'])
      ->save();

    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(503);
    $this->assertBody('FAIL');
    $this->assertContains('config_checks: FAIL (score 50, minimum 100)', $this->lines());

    $this->config('audit_health_check.settings')->set('min_scores', ['config_checks' => 50])->save();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(200);

    // An audit left out does not count.
    $this->config('audit_health_check.settings')->set('min_scores', [])->save();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(200);

    // An audit the endpoint cannot score must not pass silently.
    $this->config('audit_health_check.settings')->set('min_scores', ['phpstan' => 0])->save();
    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(503);
    $this->assertContains('phpstan: FAIL (cannot be scored by the health check)', $this->lines());
  }

  /**
   * Tests that every request reaches Drupal.
   */
  public function testResponseIsNotCached(): void {
    foreach ([1, 2] as $request) {
      $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), "Request $request was served from the page cache.");
      $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    }
  }

  /**
   * Tests that the endpoint keeps answering in maintenance mode.
   */
  public function testAnswersInMaintenanceMode(): void {
    \Drupal::state()->set('system.maintenance_mode', TRUE);

    $this->drupalGet(self::PATH, ['query' => ['secret' => $this->secret()]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertBody('OK');
    // Without the secret it answers like a path that does not exist, which
    // in maintenance mode is the maintenance page.
    $this->drupalGet('audit/does-not-exist');
    $not_found_status = $this->getSession()->getStatusCode();
    $this->drupalGet(self::PATH, ['query' => ['secret' => 'not-the-secret-at-all']]);
    $this->assertSession()->statusCodeEquals($not_found_status);
  }

  /**
   * Tests that the endpoint only exists while the module is installed.
   */
  public function testUninstallRemovesEndpoint(): void {
    $secret = $this->secret();
    $this->container->get('module_installer')->uninstall(['audit_health_check']);

    $this->drupalGet(self::PATH, ['query' => ['secret' => $secret]]);
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Tests the endpoint settings in the audit settings page.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet('admin/reports/audit/settings');
    $this->assertSession()->pageTextContains('Health check endpoint');
    $this->assertSession()->pageTextContains('/audit/health?secret=' . $this->secret());

    $this->submitForm(['audit_health_check[secret]' => ''], 'Save configuration');
    $this->assertSession()->pageTextContains('Secret field is required.');
    $this->submitForm(['audit_health_check[secret]' => 'too-short'], 'Save configuration');
    $this->assertSession()->pageTextContains('The secret must be at least 16 letters, digits, hyphens or underscores.');

    $this->submitForm([
      'audit_health_check[secret]' => 'a-new-secret-of-sufficient-length',
      'audit_health_check[config_checks]' => 80,
      'audit_health_check[check_database]' => FALSE,
      'audit_health_check[cron_max_age]' => 6,
      'audit_health_check[check_files]' => FALSE,
      'audit_health_check[check_cache]' => FALSE,
      'audit_health_check[show_time]' => FALSE,
      'audit_health_check[show_details]' => TRUE,
    ], 'Save configuration');
    $settings = \Drupal::configFactory()->get('audit_health_check.settings');
    $this->assertSame('a-new-secret-of-sufficient-length', $settings->get('secret'));
    $this->assertSame(['config_checks' => 80], $settings->get('min_scores'));
    $this->assertFalse($settings->get('show_time'));
    $this->assertTrue($settings->get('show_details'));
    $this->assertFalse($settings->get('check_database'));
    $this->assertSame(6, $settings->get('cron_max_age'));
    $this->assertFalse($settings->get('check_files'));
    $this->assertFalse($settings->get('check_cache'));

    $this->submitForm([
      'audit_health_check[config_checks]' => '',
      'audit_health_check[cron_max_age]' => '',
    ], 'Save configuration');
    $settings = \Drupal::configFactory()->get('audit_health_check.settings');
    $this->assertSame([], $settings->get('min_scores'));
    $this->assertSame(0, $settings->get('cron_max_age'));
  }

  /**
   * Tests that settings overridden in settings.php are never saved.
   *
   * Saving the audit settings page must not copy a secret kept in
   * settings.php into the stored, exportable configuration.
   */
  public function testSettingsFormKeepsOverriddenValuesOutOfConfig(): void {
    $stored_secret = $this->secret();
    $this->writeSettings([
      'config' => [
        'audit_health_check.settings' => [
          'secret' => (object) ['value' => 'secret-from-settings-php', 'required' => TRUE],
          'show_time' => (object) ['value' => FALSE, 'required' => TRUE],
        ],
      ],
    ]);

    $this->drupalLogin($this->createAdministrator());
    $this->drupalGet('admin/reports/audit/settings');
    $this->assertSession()->pageTextContains('The secret is defined in settings.php and cannot be modified from this form.');
    $this->assertSession()->fieldNotExists('audit_health_check[secret]');
    $this->assertSession()->fieldDisabled('audit_health_check[show_time]');

    $this->submitForm(['audit_health_check[show_details]' => TRUE], 'Save configuration');

    $stored = \Drupal::configFactory()->getEditable('audit_health_check.settings');
    $this->assertSame($stored_secret, $stored->get('secret'));
    $this->assertTrue($stored->get('show_time'));
    $this->assertTrue($stored->get('show_details'));
  }

  /**
   * Asserts the status line and the generation time of the response.
   *
   * @param string $status
   *   The expected status: OK or FAIL.
   */
  private function assertBody(string $status): void {
    $lines = $this->lines();
    $this->assertSame($status, $lines[0]);
    $generated = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $lines[1] ?? '');
    $this->assertNotFalse($generated, 'The second line is the generation time in ISO 8601.');
    $this->assertEqualsWithDelta(time(), $generated->getTimestamp(), 60);
  }

  /**
   * Adds the result of every check to the answer.
   */
  private function showDetails(): void {
    $this->config('audit_health_check.settings')->set('show_details', TRUE)->save();
  }

  /**
   * Returns the lines of the response body.
   *
   * @return list<string>
   *   The lines.
   */
  private function lines(): array {
    return explode("\n", trim($this->getSession()->getPage()->getContent()));
  }

  /**
   * Returns the configured secret.
   *
   * @return string
   *   The secret.
   */
  private function secret(): string {
    return (string) \Drupal::configFactory()->get('audit_health_check.settings')->get('secret');
  }

  /**
   * Creates a user allowed to administer the audit configuration.
   *
   * @return \Drupal\user\UserInterface
   *   The administrator account.
   */
  private function createAdministrator(): UserInterface {
    $account = $this->drupalCreateUser(['administer audit configuration', 'view audit results']);
    assert($account instanceof UserInterface);

    return $account;
  }

}
