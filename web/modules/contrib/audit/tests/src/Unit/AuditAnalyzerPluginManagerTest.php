<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for AuditAnalyzerPluginManager.
 *
 * @coversDefaultClass \Drupal\audit\AuditAnalyzerPluginManager
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditAnalyzerPluginManagerTest extends UnitTestCase {

  /**
   * Tests that AuditAnalyzerPluginManager extends DefaultPluginManager.
   *
   * @covers ::__construct
   */
  public function testExtendsDefaultPluginManager(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    $this->assertInstanceOf(DefaultPluginManager::class, $manager);
  }

  /**
   * Tests that the constructor properly sets plugin subdirectory.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsPluginSubdirectory(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify the plugin subdirectory is set correctly by checking getType
    // The plugin type should be 'Plugin/AuditAnalyzer'.
    $reflection = new \ReflectionClass($manager);
    $subdirectoryProperty = $reflection->getProperty('subdir');
    $this->assertEquals('Plugin/AuditAnalyzer', $subdirectoryProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly sets the plugin interface.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsPluginInterface(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify the plugin interface is set correctly.
    $reflection = new \ReflectionClass($manager);
    $pluginInterfaceProperty = $reflection->getProperty('pluginInterface');
    $this->assertEquals(AuditAnalyzerInterface::class, $pluginInterfaceProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly sets up alter info.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsUpAlterInfo(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify alter hook info is set.
    $reflection = new \ReflectionClass($manager);
    $alterHookProperty = $reflection->getProperty('alterHook');
    $this->assertEquals('audit_analyzer_info', $alterHookProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly sets cache backend.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsCacheBackend(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify cache backend is set by checking the getCacheBackend method.
    $reflection = new \ReflectionClass($manager);
    $cacheBackendProperty = $reflection->getProperty('cacheBackend');
    $this->assertSame($cache_backend, $cacheBackendProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly sets cache key.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsCacheKey(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify cache key is set.
    $reflection = new \ReflectionClass($manager);
    $cacheKeyProperty = $reflection->getProperty('cacheKey');
    $this->assertEquals('audit_analyzer_plugins', $cacheKeyProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly accepts and stores the module handler.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsModuleHandler(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify module handler is set.
    $reflection = new \ReflectionClass($manager);
    $moduleHandlerProperty = $reflection->getProperty('moduleHandler');
    $this->assertSame($module_handler, $moduleHandlerProperty->getValue($manager));
  }

  /**
   * Tests that the constructor properly accepts and stores namespaces.
   *
   * @covers ::__construct
   */
  public function testConstructorSetsNamespaces(): void {
    $namespaces = new \ArrayIterator(['Drupal\audit' => '/var/www/html/web/modules/custom/audit/src']);
    $cache_backend = $this->createMock(CacheBackendInterface::class);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);

    $manager = new AuditAnalyzerPluginManager($namespaces, $cache_backend, $module_handler);

    // Verify namespaces are set.
    $reflection = new \ReflectionClass($manager);
    $namespacesProperty = $reflection->getProperty('namespaces');
    $this->assertSame($namespaces, $namespacesProperty->getValue($manager));
  }

}
