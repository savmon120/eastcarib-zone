<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_views\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the views analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ViewsAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'views';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'views',
    'audit',
    'audit_views',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $installConfig = ['audit_views'];

  /**
   * Tests that the unused "detect_searchapi_mysql" setting is gone.
   *
   * It is neither installed on new sites nor kept by the update hook on
   * existing ones.
   */
  public function testUnusedSettingIsRemoved(): void {
    $name = 'audit_views.settings';
    $this->assertArrayNotHasKey('detect_searchapi_mysql', $this->config($name)->getRawData());

    // Recreate the stored data of an existing site, bypassing the schema.
    $storage = \Drupal::service('config.storage');
    $data = $storage->read($name);
    $this->assertIsArray($data);
    $data['detect_searchapi_mysql'] = FALSE;
    $storage->write($name, $data);
    \Drupal::configFactory()->reset($name);

    \Drupal::moduleHandler()->loadInclude('audit_views', 'install');
    audit_views_update_10001();

    $this->assertArrayNotHasKey('detect_searchapi_mysql', $this->config($name)->getRawData());
  }

}
