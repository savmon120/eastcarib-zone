<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Database\Database;
use Drupal\Tests\migrate\Kernel\MigrateTestBase;
use Drupal\Tests\RandomGeneratorTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests migration of smtp settings.
 *
 * This deliberately extends MigrateTestBase rather than migrate_drupal's
 * MigrateDrupal7TestBase: Drupal 12 removed migrate_drupal, and a test class
 * whose parent cannot be loaded breaks the whole test run there instead of
 * being skipped.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
class MigrateD7SettingsTest extends MigrateTestBase {

  use RandomGeneratorTrait;

  /**
   * The migration this test is testing.
   *
   * @var string
   */
  const MIGRATION_UNDER_TEST = 'd7_smtp_settings';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['migrate_drupal', 'smtp', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Drupal 12 removed migrate_drupal, and with it the Drupal 7 'variable'
    // source plugin that migrations/d7_smtp_settings.yml uses. It is not
    // moving to contrib, so there is nothing to migrate with there. Remove
    // this test and the migration once the module drops Drupal 11.
    if (!class_exists('Drupal\migrate_drupal\Plugin\migrate\source\Variable')) {
      $this->markTestSkipped('Drupal 7 migrations need migrate_drupal, which this version of Drupal core does not provide.');
    }
    parent::setUp();
    $this->installConfig(['system']);

    // Load core's Drupal 7 database into the source connection.
    $default_db = Database::getConnection()->getKey();
    Database::setActiveConnection($this->sourceDatabase->getKey());
    require $this->root . '/core/modules/migrate_drupal/tests/fixtures/drupal7.php';
    Database::setActiveConnection($default_db);
  }

  /**
   * Tests that the migration matches the declared migration state.
   *
   * The Drupal 7 upgrade path of a module is only reported as finished when
   * its source and destination modules are declared in its migrate_drupal.yml
   * file.
   */
  public function testMigrationState(): void {
    $migration = $this->container->get('plugin.manager.migration')->createInstance(self::MIGRATION_UNDER_TEST);
    $source_module = $migration->getSourcePlugin()->getSourceModule();
    $destination_module = $migration->getDestinationPlugin()->getDestinationModule();

    $path = $this->container->get('extension.list.module')->getPath('smtp');
    $state = Yaml::decode(file_get_contents($this->root . '/' . $path . '/migrations/state/smtp.migrate_drupal.yml'));

    $this->assertSame('smtp', $source_module);
    $this->assertSame($destination_module, $state['finished'][7][$source_module]);
  }

  /**
   * Test that we can migrate D7 SMTP settings.
   */
  public function testMigrateSettings() {
    // Generate test data.
    $allowHtml = '0';
    $clientHelo = $this->randomString();
    $clientHostname = $this->randomHostname();
    $debugging = TRUE;
    $from = $this->randomEmail();
    $fromName = $this->randomString();
    $host = $this->randomHostname();
    $hostBackup = $this->randomHostname();
    $smtpOn = TRUE;
    $password = $this->randomString();
    $port = strval(rand(1, 65535));
    $protocol = 'standard';
    $rerouteAddress = $this->randomEmail();
    $username = $this->randomString();

    Database::getConnection('default', 'migrate')
      ->insert('system')
      ->fields(['name', 'type', 'status', 'schema_version'])
      ->values([
        'name' => 'smtp',
        'type' => 'module',
        'status' => 1,
        'schema_version' => '7000',
      ])
      ->execute();

    // Set D7 variables.
    $this->setUpD7Variable('smtp_allowhtml', $allowHtml);
    $this->setUpD7Variable('smtp_client_helo', $clientHelo);
    $this->setUpD7Variable('smtp_client_hostname', $clientHostname);
    $this->setUpD7Variable('smtp_from', $from);
    $this->setUpD7Variable('smtp_fromname', $fromName);
    $this->setUpD7Variable('smtp_host', $host);
    $this->setUpD7Variable('smtp_hostbackup', $hostBackup);
    $this->setUpD7Variable('smtp_on', $smtpOn);
    $this->setUpD7Variable('smtp_password', $password);
    $this->setUpD7Variable('smtp_port', $port);
    $this->setUpD7Variable('smtp_protocol', $protocol);
    $this->setUpD7Variable('smtp_reroute_address', $rerouteAddress);
    $this->setUpD7Variable('smtp_username', $username);

    // Run the migration.
    try {
      $this->executeMigrations([self::MIGRATION_UNDER_TEST]);
    }
    catch (\Throwable $e) {
      $this->fail($e->getMessage());
    }

    // Validate the D7 variable values made it into the destination structure.
    $destConfig = $this->config('smtp.settings');
    // Validate smtp_allowhtml was transformed into a boolean.
    $this->assertSame((bool) $allowHtml, $destConfig->get('smtp_allowhtml'));
    $this->assertSame($clientHelo, $destConfig->get('smtp_client_helo'));
    $this->assertSame($clientHostname, $destConfig->get('smtp_client_hostname'));
    $this->assertSame($from, $destConfig->get('smtp_from'));
    $this->assertSame($fromName, $destConfig->get('smtp_fromname'));
    $this->assertSame($host, $destConfig->get('smtp_host'));
    $this->assertSame($hostBackup, $destConfig->get('smtp_hostbackup'));
    $this->assertSame($smtpOn, $destConfig->get('smtp_on'));
    $this->assertSame($password, $destConfig->get('smtp_password'));
    $this->assertSame($port, $destConfig->get('smtp_port'));
    $this->assertSame($protocol, $destConfig->get('smtp_protocol'));
    $this->assertSame($rerouteAddress, $destConfig->get('smtp_reroute_address'));
    $this->assertSame($username, $destConfig->get('smtp_username'));

    // Validate default_value migrations.
    $this->assertTrue($destConfig->get('smtp_autotls'));
    $this->assertSame(10, $destConfig->get('smtp_timeout'));
    $this->assertSame('php_mail', $destConfig->get('prev_mail_system'));
    $this->assertFalse($destConfig->get('smtp_keepalive'));
  }

  /**
   * Generate a random email address.
   *
   * @return string
   *   A random email address at a random hostname.
   */
  protected function randomEmail() {
    return sprintf('%s@%s', $this->getRandomGenerator()->word(8), $this->randomHostname());
  }

  /**
   * Generate a random hostname.
   *
   * @return string
   *   A random hostname.
   */
  protected function randomHostname() {
    return sprintf('%s.%s.com', $this->getRandomGenerator()->word(8), $this->getRandomGenerator()->word(8));
  }

  /**
   * Set up a D7 variable to be migrated.
   *
   * @param string $name
   *   The name of the variable to be set.
   * @param mixed $value
   *   The value of the variable to be set.
   */
  protected function setUpD7Variable($name, $value) {
    $this->assertIsString($name, 'Name must be a string');

    Database::getConnection('default', 'migrate')
      ->upsert('variable')
      ->key('name')
      ->fields(['name', 'value'])
      ->values([
        'name' => $name,
        'value' => serialize($value),
      ])
      ->execute();
  }

}
