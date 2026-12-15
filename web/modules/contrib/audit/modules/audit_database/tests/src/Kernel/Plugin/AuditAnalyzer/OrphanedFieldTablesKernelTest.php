<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_database\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the detection of field tables that no installed field uses.
 *
 * @coversDefaultClass \Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class OrphanedFieldTablesKernelTest extends KernelTestBase {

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
    $this->installConfig(['system', 'audit', 'audit_database']);
    $this->installEntitySchema('user');
  }

  /**
   * Tests which tables are reported as orphaned field tables.
   *
   * @covers ::findOrphanedFieldTables
   * @covers ::getFieldTableNames
   */
  public function testFindOrphanedFieldTables(): void {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('database');
    assert($analyzer instanceof DatabaseAnalyzer);

    $tables = [
      // The dedicated tables of the user roles base field.
      'user__roles',
      // Field tables of the user entity type that no field uses.
      'user__field_removed',
      'user_r__0123456789',
      // Not field tables.
      'users_field_data',
      'user_counter',
      'field_deleted_data_0123456789',
    ];

    $method = new \ReflectionMethod($analyzer, 'findOrphanedFieldTables');
    $this->assertSame([
      'user__field_removed' => TRUE,
      'user_r__0123456789' => TRUE,
    ], $method->invoke($analyzer, $tables));
  }

}
