<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_database\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the table report on a database with a table prefix.
 *
 * Kernel tests run with a table prefix in the database of the site, which
 * then holds the tables of other "sites" (the site itself, other tests).
 *
 * @coversDefaultClass \Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class TablePrefixKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_database',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (\Drupal::database()->databaseType() !== 'mysql') {
      $this->markTestSkipped('Table statistics are only read on MySQL and MariaDB.');
    }
    $this->installConfig(['system', 'audit', 'audit_database']);
    $this->installEntitySchema('user');
  }

  /**
   * Tests that only this site's tables are listed, and classified by name.
   *
   * @covers ::getTableInfo
   * @covers ::buildTableData
   */
  public function testOnlyPrefixedTablesWithUnprefixedNames(): void {
    $database = \Drupal::database();
    $this->assertNotSame('', $database->getPrefix());
    $schema = $database->schema();
    $spec = [
      'fields' => ['id' => ['type' => 'int', 'not null' => TRUE]],
      'primary key' => ['id'],
    ];
    foreach (['cache_audit_test', 'watchdog', 'field_deleted_data_audit'] as $table) {
      $schema->createTable($table, $spec);
    }

    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('database');
    assert($analyzer instanceof DatabaseAnalyzer);
    $result = $analyzer->analyze();
    $tables = array_column($result['_files']['table_inventory']['tables'], NULL, 'name');

    // Exactly the tables of this site, by their names without the prefix.
    $expected = $schema->findTables('%');
    sort($expected);
    $names = array_keys($tables);
    sort($names);
    $this->assertSame($expected, $names);

    $this->assertTrue($tables['cache_audit_test']['is_cache_table']);
    $this->assertTrue($tables['field_deleted_data_audit']['is_deleted_field_table']);
    $this->assertTrue($tables['watchdog']['is_problematic']);
  }

}
