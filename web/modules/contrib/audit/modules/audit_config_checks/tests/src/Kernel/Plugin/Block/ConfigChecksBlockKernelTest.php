<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Kernel\Plugin\Block;

use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and build smoke test for the summary block.
 *
 * @group audit
 * @coversDefaultClass \Drupal\audit_config_checks\Plugin\Block\ConfigChecksBlock
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ConfigChecksBlockKernelTest extends KernelTestBase {

  /**
   * The block plugin ID.
   */
  protected const PLUGIN_ID = 'audit_config_checks_summary';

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
   * The block under test.
   */
  protected BlockPluginInterface $block;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_config_checks']);

    $block = \Drupal::service('plugin.manager.block')->createInstance(self::PLUGIN_ID);
    assert($block instanceof BlockPluginInterface);
    $this->block = $block;
  }

  /**
   * Tests that the plugin is discoverable and its create() wiring resolves.
   */
  public function testPluginIsInstantiableThroughContainer(): void {
    $definitions = \Drupal::service('plugin.manager.block')->getDefinitions();

    $this->assertArrayHasKey(self::PLUGIN_ID, $definitions);
    $this->assertSame('Audit: configuration checks', (string) $this->block->label());
  }

  /**
   * Tests that the block is opted into the Navigation bar.
   */
  public function testBlockIsAllowedInNavigation(): void {
    $definitions = \Drupal::service('plugin.manager.block')->getDefinitions();

    $this->assertTrue($definitions[self::PLUGIN_ID]['allow_in_navigation'] ?? FALSE);
  }

  /**
   * Tests that build() renders the summary and bubbles its cache tags.
   */
  public function testBuildReturnsSummaryWithCacheability(): void {
    $this->config('audit_config_checks.settings')
      ->set('config_expectations', [
        ['config' => 'system.performance', 'key' => 'css.preprocess', 'value' => 'true'],
      ])
      ->set('required_modules', [])
      ->set('forbidden_modules', [])
      ->save();

    $build = $this->block->build();

    // The block reuses the audit report's own components: the score circle
    // and the counter badges of a section header. Without 'view audit
    // results' (anonymous here) the indicator renders without a link.
    $this->assertSame('audit_score', $build['summary']['score']['#theme']);
    $this->assertStringContainsString('audit-summary-badge', (string) $build['summary']['counters']['#markup']);
    $this->assertSame(['audit_config_checks/block'], $build['#attached']['library']);
    $this->assertContains('config:audit_config_checks.settings', $build['#cache']['tags']);
    $this->assertContains('config:system.performance', $build['#cache']['tags']);
  }

  /**
   * Tests that the block is gated by its own permission.
   */
  public function testAccessRequiresPermission(): void {
    $allowed = $this->createMock(AccountInterface::class);
    $allowed->method('hasPermission')
      ->with('view audit config checks')
      ->willReturn(TRUE);

    $denied = $this->createMock(AccountInterface::class);
    $denied->method('hasPermission')
      ->with('view audit config checks')
      ->willReturn(FALSE);

    $this->assertTrue($this->block->access($allowed));
    $this->assertFalse($this->block->access($denied));
  }

}
