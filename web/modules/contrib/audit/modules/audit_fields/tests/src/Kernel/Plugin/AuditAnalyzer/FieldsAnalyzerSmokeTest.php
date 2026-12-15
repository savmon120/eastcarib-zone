<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_fields\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the fields analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class FieldsAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'fields';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'audit',
    'audit_fields',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_fields'];

  /**
   * Tests that the unused "analyze_field_usage" setting is gone.
   *
   * It is neither installed on new sites nor kept by the update hook on
   * existing ones.
   */
  public function testUnusedSettingIsRemoved(): void {
    $name = 'audit_fields.settings';
    $this->assertArrayNotHasKey('analyze_field_usage', $this->config($name)->getRawData());

    // Recreate the stored data of an existing site, bypassing the schema.
    $storage = \Drupal::service('config.storage');
    $data = $storage->read($name);
    $this->assertIsArray($data);
    $data['analyze_field_usage'] = FALSE;
    $storage->write($name, $data);
    \Drupal::configFactory()->reset($name);

    \Drupal::moduleHandler()->loadInclude('audit_fields', 'install');
    audit_fields_update_10001();

    $this->assertArrayNotHasKey('analyze_field_usage', $this->config($name)->getRawData());
  }

}
