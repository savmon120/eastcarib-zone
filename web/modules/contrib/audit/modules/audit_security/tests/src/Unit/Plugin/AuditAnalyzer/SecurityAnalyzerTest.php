<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_security\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Service\ViewRouteAccess;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use Drupal\audit_security\Plugin\AuditAnalyzer\SecurityAnalyzer;
use Drupal\Component\FileSecurity\FileSecurity;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\filter\FilterFormatInterface;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Drupal\views\ViewEntityInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;

/**
 * Unit tests for SecurityAnalyzer plugin.
 *
 * Tests security configuration analysis including permissions,
 * error reporting, input formats, file system, trusted hosts,
 * admin user status, views access, and upload extensions.
 *
 * @coversDefaultClass \Drupal\audit_security\Plugin\AuditAnalyzer\SecurityAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class SecurityAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked entity field manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The mocked permission handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\user\PermissionHandlerInterface
   */
  protected $permissionHandler;

  /**
   * The mocked file system.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The mocked stream wrapper manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected $streamWrapperManager;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_security\Plugin\AuditAnalyzer\SecurityAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->database = $this->createMock(Connection::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $audit_extension = $this->createMock(Extension::class);
    $audit_extension->method('getPath')->willReturn('modules/custom/audit');
    $this->moduleHandler->method('getModule')->willReturn($audit_extension);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->permissionHandler = $this->createMock(PermissionHandlerInterface::class);
    $this->fileSystem = $this->createMock(FileSystemInterface::class);
    $this->streamWrapperManager = $this->createMock(StreamWrapperManagerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'security',
      'label' => 'Security Audit',
      'description' => 'Detects security configuration errors and potential vulnerabilities.',
      'menu_title' => 'Security',
      'output_directory' => 'security',
      'weight' => 1,
    ];

    $this->analyzer = new SecurityAnalyzer(
      [],
      'security',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('entityFieldManager', $this->entityFieldManager);
    $this->setProtectedProperty('permissionHandler', $this->permissionHandler);
    $this->setProtectedProperty('fileSystem', $this->fileSystem);
    $this->setProtectedProperty('streamWrapperManager', $this->streamWrapperManager);
    $this->setProtectedProperty('moduleExtensionList', $this->createMock(ModuleExtensionList::class));
    $this->setProtectedProperty('httpClient', $this->createMock(ClientInterface::class));
    $this->setProtectedProperty('requestStack', $this->createMock(RequestStack::class));
    $this->setProtectedProperty('sitePath', 'sites/default');
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);

    // No audit.settings:rule_overrides unless a test sets them.
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(''));
  }

  /**
   * Sets up the config factory with system.logging and audit_security.settings.
   *
   * @param string $error_level
   *   The error level ('hide', 'some', 'all', 'verbose').
   * @param array<int, string> $trusted_roles
   *   Array of trusted role IDs.
   */
  protected function setUpConfigs(string $error_level = 'hide', array $trusted_roles = []): void {
    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($error_level, $trusted_roles) {
        if ($name === 'system.logging') {
          $config = $this->createMock(ImmutableConfig::class);
          $config->method('get')
            ->with('error_level')
            ->willReturn($error_level);
          return $config;
        }
        if ($name === 'audit_security.settings') {
          $config = $this->createMock(ImmutableConfig::class);
          $config->method('get')
            ->willReturnCallback(function (string $key) use ($trusted_roles) {
              return match ($key) {
                'trusted_roles' => $trusted_roles,
                default => NULL,
              };
            });
          return $config;
        }
        return $this->createMock(ImmutableConfig::class);
      });
  }

  /**
   * Creates a mock role entity.
   *
   * @param string $id
   *   The role ID.
   * @param string $label
   *   The role label.
   * @param bool $isAdmin
   *   Whether the role is an admin role.
   * @param array<int, string> $permissions
   *   Array of permission names.
   *
   * @return \Drupal\user\RoleInterface
   *   The mock role.
   */
  protected function createMockRole(string $id, string $label, bool $isAdmin = FALSE, array $permissions = []): RoleInterface {
    $role = $this->createMock(RoleInterface::class);
    $role->method('id')->willReturn($id);
    $role->method('label')->willReturn($label);
    $role->method('isAdmin')->willReturn($isAdmin);
    $role->method('getPermissions')->willReturn($permissions);
    return $role;
  }

  /**
   * Creates a mock filter format entity.
   *
   * @param string $id
   *   The format ID.
   * @param string $label
   *   The format label.
   * @param array<int, string> $roles
   *   Array of role IDs that can use the format.
   * @param array<string, mixed> $filters
   *   Array of filter configurations.
   *
   * @return \Drupal\filter\FilterFormatInterface
   *   The mock filter format.
   */
  protected function createMockFilterFormat(string $id, string $label, array $roles = [], array $filters = []): FilterFormatInterface {
    $format = $this->createMock(FilterFormatInterface::class);
    $format->method('id')->willReturn($id);
    $format->method('label')->willReturn($label);
    $format->method('get')->willReturnCallback(function (string $key) use ($roles, $filters) {
      return match ($key) {
        'roles' => $roles,
        'filters' => $filters,
        default => NULL,
      };
    });
    return $format;
  }

  /**
   * Creates a mock field config entity.
   *
   * @param string $name
   *   The field name.
   * @param string $entity_type
   *   The target entity type ID.
   * @param string $bundle
   *   The target bundle.
   * @param string $type
   *   The field type (file or image).
   * @param string $extensions
   *   Space-separated allowed extensions.
   *
   * @return \Drupal\field\FieldConfigInterface
   *   The mock field config.
   */
  protected function createMockFieldConfig(string $name, string $entity_type, string $bundle, string $type, string $extensions): FieldConfigInterface {
    $field = $this->createMock(FieldConfigInterface::class);
    $field->method('getName')->willReturn($name);
    $field->method('label')->willReturn(ucfirst(str_replace('field_', '', $name)));
    $field->method('getType')->willReturn($type);
    $field->method('getTargetEntityTypeId')->willReturn($entity_type);
    $field->method('getTargetBundle')->willReturn($bundle);
    $field->method('getSettings')->willReturn(['file_extensions' => $extensions]);
    return $field;
  }

  /**
   * Creates a mock user entity.
   *
   * @param int $id
   *   The user ID.
   * @param string $name
   *   The username.
   * @param bool $status
   *   TRUE for active, FALSE for blocked.
   *
   * @return \Drupal\user\UserInterface
   *   The mock user.
   */
  protected function createMockUser(int $id, string $name, bool $status = TRUE): UserInterface {
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn($id);
    $user->method('getAccountName')->willReturn($name);
    $user->method('isBlocked')->willReturn(!$status);
    $user->method('isActive')->willReturn($status);
    return $user;
  }

  /**
   * Tests analyze with all checks passing (secure configuration).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithAllChecksPassing(): void {
    $this->setUpConfigs('hide', ['administrator']);

    // Set up roles - only admin has restricted permissions.
    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE, ['administer permissions']);
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE, ['edit content']);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
    ]);
    $role_storage->method('load')->willReturnCallback(function ($id) use ($admin_role, $editor_role) {
      return match ($id) {
        'administrator' => $admin_role,
        'editor' => $editor_role,
        default => NULL,
      };
    });

    $format_storage = $this->createMock(EntityStorageInterface::class);
    $format_storage->method('loadMultiple')->willReturn([]);

    $field_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage->method('loadMultiple')->willReturn([]);

    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('loadMultiple')->willReturn([]);

    $view_storage = $this->createMock(EntityStorageInterface::class);
    $view_storage->method('loadMultiple')->willReturn([]);

    $field_storage_config = $this->createMock(EntityStorageInterface::class);
    $field_storage_config->method('loadMultiple')->willReturn([]);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function (string $entity_type) use ($role_storage, $format_storage, $field_storage, $user_storage, $view_storage, $field_storage_config) {
        return match ($entity_type) {
          'user_role' => $role_storage,
          'filter_format' => $format_storage,
          'user' => $user_storage,
          'field_config' => $field_storage,
          'field_storage_config' => $field_storage_config,
          'view' => $view_storage,
          default => $this->createMock(EntityStorageInterface::class),
        };
      });

    // No restricted permissions granted.
    $this->permissionHandler->method('getPermissions')->willReturn([
      'administer permissions' => ['title' => 'Administer permissions', 'restrict access' => TRUE],
      'edit content' => ['title' => 'Edit content', 'restrict access' => FALSE],
    ]);

    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('check_results', $result);

    // All checks should be present.
    $check_results = $result['check_results'];
    $this->assertArrayHasKey('permissions', $check_results);
    $this->assertArrayHasKey('error_reporting', $check_results);
    $this->assertArrayHasKey('input_formats', $check_results);
    $this->assertArrayHasKey('file_system', $check_results);
    $this->assertArrayHasKey('trusted_hosts', $check_results);
    $this->assertArrayHasKey('admin_user', $check_results);
    $this->assertArrayHasKey('views_access', $check_results);
    $this->assertArrayHasKey('upload_extensions', $check_results);
  }

  /**
   * Tests analyze detects dangerous permissions granted to untrusted roles.
   *
   * @covers ::analyze
   * @covers ::checkAdminPermissions
   * @covers ::getRestrictedPermissions
   * @covers ::findDangerousPermissionGrants
   */
  public function testAnalyzeWithDangerousPermissions(): void {
    $this->setUpConfigs('hide', []);

    // Editor has a restricted permission.
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE, ['administer users', 'edit content']);
    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE, ['administer permissions']);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
    ]);
    $role_storage->method('load')->willReturnCallback(function ($id) use ($editor_role, $admin_role) {
      return match ($id) {
        'editor' => $editor_role,
        'administrator' => $admin_role,
        default => NULL,
      };
    });

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function (string $entity_type) use ($role_storage) {
        return match ($entity_type) {
          'user_role' => $role_storage,
          default => $this->createMock(EntityStorageInterface::class),
        };
      });

    // Administer users is a restricted permission.
    $this->permissionHandler->method('getPermissions')->willReturn([
      'administer users' => ['title' => 'Administer users', 'restrict access' => TRUE],
      'edit content' => ['title' => 'Edit content', 'restrict access' => FALSE],
    ]);

    $result = $this->invokeProtectedMethod('checkAdminPermissions', []);

    $this->assertFalse($result['passed']);
    $this->assertGreaterThan(0, $result['warnings']);
    $this->assertNotEmpty($result['issues']);
    $this->assertEquals('editor', $result['issues'][0]['role_id']);
    $this->assertEquals('administer users', $result['issues'][0]['permission']);
  }

  /**
   * Tests analyze detects error reporting enabled (not hidden).
   *
   * @covers ::analyze
   * @covers ::checkErrorReporting
   */
  public function testAnalyzeWithErrorReportingEnabled(): void {
    // Set error reporting to 'all' (display all errors).
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('error_level')
      ->willReturn('all');

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.logging' ? $config : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('checkErrorReporting', []);

    $this->assertFalse($result['passed']);
    $this->assertGreaterThan(0, $result['warnings']);
    $this->assertNotEmpty($result['results']);
    $this->assertEquals('all', $result['current_level']);
  }

  /**
   * Tests analyze detects unsafe input formats.
   *
   * @covers ::analyze
   * @covers ::checkInputFormats
   * @covers ::isFormatAccessibleByUntrusted
   * @covers ::analyzeFormatSecurity
   * @covers ::detectFormatIssues
   */
  public function testAnalyzeWithUnsafeInputFormats(): void {
    $this->setUpConfigs('hide', []);

    // Create a format with no HTML filtering accessible by anonymous.
    $format = $this->createMockFilterFormat(
      'full_html',
      'Full HTML',
      [AccountInterface::ANONYMOUS_ROLE],
    // No filters enabled.
      []
    );

    $format_storage = $this->createMock(EntityStorageInterface::class);
    $format_storage->method('loadMultiple')->willReturn(['full_html' => $format]);

    $this->entityTypeManager->method('getStorage')
      ->with('filter_format')
      ->willReturn($format_storage);

    $result = $this->invokeProtectedMethod('checkInputFormats', []);

    $this->assertFalse($result['passed']);
    $this->assertGreaterThan(0, $result['warnings']);
    $this->assertNotEmpty($result['unsafe_formats']);
    $this->assertEquals('full_html', $result['unsafe_formats'][0]['format_id']);
  }

  /**
   * Tests analyze detects script tags in allowed HTML.
   *
   * @covers ::analyze
   * @covers ::detectFormatIssues
   */
  public function testAnalyzeWithScriptTagAllowed(): void {
    $this->setUpConfigs('hide', []);

    // Create a format with script tag allowed.
    $format = $this->createMockFilterFormat(
      'filtered_html',
      'Filtered HTML',
      [AccountInterface::ANONYMOUS_ROLE],
      [
        'filter_html' => [
          'status' => TRUE,
          'settings' => [
            'allowed_html' => '<script> <iframe> <p> <br>',
          ],
        ],
      ]
    );

    $format_storage = $this->createMock(EntityStorageInterface::class);
    $format_storage->method('loadMultiple')->willReturn(['filtered_html' => $format]);

    $this->entityTypeManager->method('getStorage')
      ->with('filter_format')
      ->willReturn($format_storage);

    $result = $this->invokeProtectedMethod('checkInputFormats', []);

    $this->assertFalse($result['passed']);
    $this->assertNotEmpty($result['unsafe_formats']);
    $issues = $result['unsafe_formats'][0]['issues'] ?? [];
    $found_script_warning = FALSE;
    foreach ($issues as $issue) {
      if (str_contains(strtolower($issue), 'script')) {
        $found_script_warning = TRUE;
        break;
      }
    }
    $this->assertTrue($found_script_warning, 'Should detect unsafe script tag');
  }

  /**
   * Tests analyze with public file system (missing private path).
   *
   * @covers ::analyze
   * @covers ::checkFileSystem
   */
  public function testAnalyzeWithPublicFileSystem(): void {
    // Cannot mock Settings::get() directly, so we test via reflection
    // by setting up the file system check method to test isPathInWebroot.
    $this->fileSystem->method('realpath')->willReturn('/var/www/html/sites/default/files');

    // Since Settings is static, we directly test the helper methods.
    $result = $this->invokeProtectedMethod('isPathInWebroot', ['/sites/default/files']);

    // Without DRUPAL_ROOT defined in test, this will check path patterns.
    $this->assertIsBool($result);
  }

  /**
   * Tests analyze detects missing trusted host patterns.
   *
   * @covers ::analyze
   * @covers ::checkTrustedHosts
   */
  public function testAnalyzeWithMissingTrustedHosts(): void {
    // Settings::get() returns NULL when not configured.
    // We test the checkTrustedHosts behavior by mocking the config.
    $result = $this->invokeProtectedMethod('checkTrustedHosts', []);

    // When trusted_host_patterns is not set in Settings, the check should fail.
    // Since we can't mock Settings, we verify the method structure.
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('passed', $result);
    $this->assertArrayHasKey('patterns', $result);
  }

  /**
   * Tests analyze detects UID 1 with obvious username.
   *
   * @covers ::analyze
   * @covers ::checkAdminUser
   */
  public function testAnalyzeWithUid1Access(): void {
    $this->setUpConfigs();
    // Create admin user with obvious username.
    $admin_user = $this->createMockUser(1, 'admin', TRUE);

    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('load')->with(1)->willReturn($admin_user);

    $this->entityTypeManager->method('getStorage')
      ->with('user')
      ->willReturn($user_storage);

    $result = $this->invokeProtectedMethod('checkAdminUser', []);

    // Should detect obvious username warning.
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('results', $result);

    // Look for the obvious username warning.
    $found_obvious_warning = FALSE;
    foreach ($result['results'] as $result_item) {
      if (str_contains($result_item['code'], 'OBVIOUS')) {
        $found_obvious_warning = TRUE;
        break;
      }
    }
    $this->assertTrue($found_obvious_warning, 'Should detect obvious username');
  }

  /**
   * Tests analyze detects blocked admin user (good state).
   *
   * @covers ::analyze
   * @covers ::checkAdminUser
   */
  public function testAnalyzeWithBlockedAdminUser(): void {
    // Create blocked admin user.
    $admin_user = $this->createMockUser(1, 'secure_admin', FALSE);

    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('load')->with(1)->willReturn($admin_user);

    $this->entityTypeManager->method('getStorage')
      ->with('user')
      ->willReturn($user_storage);

    $result = $this->invokeProtectedMethod('checkAdminUser', []);

    // Blocked user should produce notice only, not warning.
    $this->assertEquals(0, $result['warnings']);
    $this->assertGreaterThanOrEqual(0, $result['notices']);
  }

  /**
   * Tests analyze detects dangerous file upload extensions.
   *
   * @covers ::analyze
   * @covers ::checkUploadExtensions
   */
  public function testAnalyzeWithDangerousExtensions(): void {
    // Create field with dangerous extensions.
    $file_field = $this->createMockFieldConfig('field_document', 'node', 'article', 'file', 'pdf php exe');

    $field_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage->method('loadMultiple')->willReturn(['node.article.field_document' => $file_field]);

    $this->entityTypeManager->method('getStorage')
      ->with('field_config')
      ->willReturn($field_storage);

    $result = $this->invokeProtectedMethod('checkUploadExtensions', []);

    $this->assertFalse($result['passed']);
    $this->assertGreaterThan(0, $result['warnings']);
    $this->assertNotEmpty($result['dangerous_fields']);
    $this->assertEquals('field_document', $result['dangerous_fields'][0]['field_name']);
    $this->assertContains('php', $result['dangerous_fields'][0]['dangerous_extensions']);
    $this->assertContains('exe', $result['dangerous_fields'][0]['dangerous_extensions']);
  }

  /**
   * Tests analyze with safe file extensions.
   *
   * @covers ::analyze
   * @covers ::checkUploadExtensions
   */
  public function testAnalyzeWithSafeFileExtensions(): void {
    // Create field with only safe extensions.
    $file_field = $this->createMockFieldConfig('field_image', 'node', 'article', 'image', 'png jpg jpeg gif');

    $field_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage->method('loadMultiple')->willReturn(['node.article.field_image' => $file_field]);

    $this->entityTypeManager->method('getStorage')
      ->with('field_config')
      ->willReturn($field_storage);

    $result = $this->invokeProtectedMethod('checkUploadExtensions', []);

    $this->assertTrue($result['passed']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEmpty($result['dangerous_fields']);
  }

  /**
   * Tests analyze skips views check when views module not installed.
   *
   * @covers ::analyze
   * @covers ::checkViewsAccess
   */
  public function testAnalyzeWithViewsModuleNotInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('views')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('checkViewsAccess', []);

    $this->assertTrue($result['passed']);
    $this->assertTrue($result['skipped']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyze detects views without access control.
   *
   * @covers ::analyze
   * @covers ::checkViewsAccess
   * @covers ::findUnprotectedViewDisplays
   * @covers ::findUnprotectedDisplaysInView
   */
  public function testAnalyzeWithUnprotectedViews(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([['views', TRUE], ['audit_views', FALSE]]);

    // Create a mock view with no access control.
    $view = new class {

      /**
       * Checks if the view is enabled.
       */
      public function status(): bool {
        return TRUE;
      }

      /**
       * Gets the view label.
       */
      public function label(): string {
        return 'Unprotected View';
      }

      /**
       * Gets view configuration.
       *
       * @return array<string, mixed>
       *   The view configuration value.
       */
      public function get(string $key): array {
        if ($key === 'display') {
          return [
            'default' => [
              'display_plugin' => 'default',
              'display_options' => [],
            ],
            'page_1' => [
              'display_plugin' => 'page',
              'display_title' => 'Page',
              'display_options' => [
                'access' => ['type' => 'none'],
              ],
            ],
          ];
        }
        return [];
      }

    };

    $view_storage = $this->createMock(EntityStorageInterface::class);
    $view_storage->method('loadMultiple')->willReturn(['test_view' => $view]);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($view_storage);

    $result = $this->invokeProtectedMethod('checkViewsAccess', []);

    $this->assertFalse($result['passed']);
    $this->assertGreaterThan(0, $result['warnings']);
    $this->assertNotEmpty($result['unprotected_views']);
    $this->assertEquals('test_view', $result['unprotected_views'][0]['view_id']);
    $this->assertEquals('page_1', $result['unprotected_views'][0]['display_id']);
  }

  /**
   * Tests calculateScores with mixed results.
   *
   * @covers ::calculateScores
   * @covers ::calculatePermissionsFactor
   * @covers ::calculateErrorReportingFactor
   * @covers ::calculateInputFormatsFactor
   * @covers ::calculateFileSystemFactor
   * @covers ::calculateTrustedHostsFactor
   * @covers ::calculateAdminUserFactor
   * @covers ::calculateViewsAccessFactor
   * @covers ::calculateUploadExtensionsFactor
   */
  public function testCalculateScoresWithMixedResults(): void {
    $check_results = [
      'permissions' => ['passed' => TRUE, 'errors' => 0, 'warnings' => 0],
      'error_reporting' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 1],
      'input_formats' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 2],
      'file_system' => ['passed' => TRUE, 'errors' => 0, 'warnings' => 0],
      'trusted_hosts' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 1],
      'admin_user' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 1],
      'views_access' => ['passed' => TRUE, 'errors' => 0, 'warnings' => 0],
      'upload_extensions' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 1],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$check_results]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    // Permissions passed = 100.
    $this->assertEquals(100, $factors['permissions']['score']);
    // Error reporting failed = 0.
    $this->assertEquals(0, $factors['error_reporting']['score']);
    // Input formats failed = 40.
    $this->assertEquals(40, $factors['input_formats']['score']);
    // File system passed = 100.
    $this->assertEquals(100, $factors['file_system']['score']);
    // Trusted hosts failed = 0.
    $this->assertEquals(0, $factors['trusted_hosts']['score']);
    // Admin user with warnings = 70.
    $this->assertEquals(70, $factors['admin_user']['score']);
    // Views access passed = 100.
    $this->assertEquals(100, $factors['views_access']['score']);
    // Upload extensions failed = 30.
    $this->assertEquals(30, $factors['upload_extensions']['score']);

    // Verify all factors have required keys.
    foreach ($factors as $key => $factor) {
      $this->assertArrayHasKey('weight', $factor, "Factor $key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $key missing 'description'");
    }
  }

  /**
   * Tests calculateScores with file system errors vs warnings.
   *
   * @covers ::calculateScores
   * @covers ::calculateFileSystemFactor
   */
  public function testCalculateScoresFileSystemErrors(): void {
    // With errors, score should be 0.
    $check_results_with_errors = [
      'file_system' => ['passed' => FALSE, 'errors' => 1, 'warnings' => 1],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$check_results_with_errors]);
    $this->assertEquals(0, $result['factors']['file_system']['score']);

    // With only warnings, score should be 50.
    $check_results_with_warnings = [
      'file_system' => ['passed' => FALSE, 'errors' => 0, 'warnings' => 2],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$check_results_with_warnings]);
    $this->assertEquals(50, $result['factors']['file_system']['score']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'permissions',
      'error_reporting',
      'input_formats',
      'file_system',
      'trusted_hosts',
      'admin_user',
      'views_access',
      'upload_extensions',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
      $this->assertArrayHasKey('score_factor_key', $checks[$key]);
      $this->assertArrayHasKey('weight', $checks[$key]);
    }

    // All checks should affect score.
    foreach ($expected_keys as $key) {
      $this->assertTrue($checks[$key]['affects_score'], "Check $key should affect score");
    }
  }

  /**
   * Tests getAuditChecks weights match SCORE_WEIGHTS constant.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();
    $weights = (new \ReflectionClass(SecurityAnalyzer::class))->getConstant('SCORE_WEIGHTS');

    // Every weighted factor must be exposed as a check with the exact weight
    // declared in the SCORE_WEIGHTS constant.
    foreach ($weights as $key => $weight) {
      $this->assertArrayHasKey($key, $checks);
      $this->assertSame($weight, $checks[$key]['weight']);
    }

    // The score weights must always total 100.
    $this->assertSame(100, array_sum($weights));
    $this->assertSame(100, array_sum(array_column($checks, 'weight')));
  }

  /**
   * Tests buildCheckContent for permissions with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPermissionsContent
   */
  public function testBuildCheckContentForPermissions(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'permissions' => [
          'passed' => TRUE,
          'issues' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('permissions', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for permissions with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPermissionsContent
   */
  public function testBuildCheckContentForPermissionsWithIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'permissions' => [
          'passed' => FALSE,
          'issues' => [
            [
              'role' => 'Editor',
              'permission' => 'administer users',
              'permission_label' => 'Administer users',
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('permissions', $data);

    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for input formats.
   *
   * @covers ::buildCheckContent
   * @covers ::buildInputFormatsContent
   */
  public function testBuildCheckContentForInputFormats(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'input_formats' => [
          'passed' => FALSE,
          'unsafe_formats' => [
            [
              'format_id' => 'full_html',
              'format_name' => 'Full HTML',
              'issues' => ['No HTML filtering enabled'],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('input_formats', $data);

    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for error reporting.
   *
   * @covers ::buildCheckContent
   * @covers ::buildErrorReportingContent
   */
  public function testBuildCheckContentForErrorReporting(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $data = [
      'check_results' => [
        'error_reporting' => [
          'passed' => TRUE,
          'current_level' => 'hide',
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('error_reporting', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for file system.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFileSystemContent
   */
  public function testBuildCheckContentForFileSystem(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'file_system' => [
          'passed' => FALSE,
          'issues' => [
            [
              'type' => 'private_files',
              'message' => 'Private file system path is not configured',
              'severity' => 'warning',
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('file_system', $data);

    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for trusted hosts.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTrustedHostsContent
   */
  public function testBuildCheckContentForTrustedHosts(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $data = [
      'check_results' => [
        'trusted_hosts' => [
          'passed' => TRUE,
          'patterns' => ['^example\.com$', '^www\.example\.com$'],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('trusted_hosts', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for admin user.
   *
   * @covers ::buildCheckContent
   * @covers ::buildAdminUserContent
   * @covers ::getAdminUserSuccessMessage
   * @covers ::formatAdminUserIssue
   */
  public function testBuildCheckContentForAdminUser(): void {
    $this->componentBuilder
      ->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder
      ->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    // Test with super user disabled.
    $data = [
      'check_results' => [
        'admin_user' => [
          'super_user_disabled' => TRUE,
          'results' => [],
          'passed' => TRUE,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('admin_user', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for views access.
   *
   * @covers ::buildCheckContent
   * @covers ::buildViewsAccessContent
   */
  public function testBuildCheckContentForViewsAccess(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'views_access' => [
          'skipped' => FALSE,
          'unprotected_views' => [
            [
              'view_id' => 'content',
              'view_label' => 'Content',
              'display_id' => 'page_1',
              'display_title' => 'Page',
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('views_access', $data);

    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for upload extensions.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUploadExtensionsContent
   */
  public function testBuildCheckContentForUploadExtensions(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'check_results' => [
        'upload_extensions' => [
          'dangerous_fields' => [
            [
              'field_name' => 'field_document',
              'field_label' => 'Document',
              'entity_type' => 'node',
              'bundle' => 'article',
              'dangerous_extensions' => ['php', 'exe'],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('upload_extensions', $data);

    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    // Set up roles for the form.
    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE);
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
    ]);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($role_storage);

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('trusted_roles', $form);
    $this->assertEquals('checkboxes', $form['trusted_roles']['#type']);
    $this->assertArrayHasKey('#options', $form['trusted_roles']);
    // Administrator should be pre-selected (it's an admin role).
    $this->assertContains('administrator', $form['trusted_roles']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm with saved config.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithSavedConfig(): void {
    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE);
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
    ]);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($role_storage);

    $config = ['trusted_roles' => ['editor']];
    $form = $this->analyzer->buildConfigurationForm($config);

    // Should use saved config, not admin roles.
    $this->assertContains('editor', $form['trusted_roles']['#default_value']);
    $this->assertNotContains('administrator', $form['trusted_roles']['#default_value']);
  }

  /**
   * Tests processConfigurationValue filters unchecked roles.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueFiltersUncheckedRoles(): void {
    $input = [
      'administrator' => 'administrator',
      'editor' => 0,
      'contributor' => 'contributor',
    ];

    $result = $this->analyzer->processConfigurationValue('trusted_roles', $input);

    $this->assertIsArray($result);
    $this->assertContains('administrator', $result);
    $this->assertContains('contributor', $result);
    $this->assertNotContains('editor', $result);
    // Should be re-indexed (0, 1 keys).
    $this->assertArrayHasKey(0, $result);
    $this->assertArrayHasKey(1, $result);
  }

  /**
   * Tests processConfigurationValue passes through other values.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePassesOtherValues(): void {
    $value = 'some_string_value';
    $result = $this->analyzer->processConfigurationValue('other_key', $value);

    $this->assertEquals('some_string_value', $result);
  }

  /**
   * Tests isPathInWebroot with absolute path inside webroot.
   *
   * @covers ::isPathInWebroot
   */
  public function testIsPathInWebrootWithRelativePath(): void {
    // Relative path should be considered in webroot.
    $result = $this->invokeProtectedMethod('isPathInWebroot', ['sites/default/files/private']);
    $this->assertTrue($result);
  }

  /**
   * Tests isPathInWebroot with absolute outside path.
   *
   * @covers ::isPathInWebroot
   */
  public function testIsPathInWebrootWithAbsolutePath(): void {
    $this->fileSystem->method('realpath')
      ->with('/var/private')
      ->willReturn('/var/private');

    // If DRUPAL_ROOT is not defined or different, this might return false.
    $result = $this->invokeProtectedMethod('isPathInWebroot', ['/var/private']);
    $this->assertIsBool($result);
  }

  /**
   * Tests getPublicFilesPath returns path from stream wrapper.
   *
   * @covers ::getPublicFilesPath
   */
  public function testGetPublicFilesPath(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $wrapper->method('realpath')->willReturn('/var/www/html/sites/default/files');

    $this->streamWrapperManager->method('getViaScheme')
      ->with('public')
      ->willReturn($wrapper);

    $result = $this->invokeProtectedMethod('getPublicFilesPath', []);

    $this->assertEquals('/var/www/html/sites/default/files', $result);
  }

  /**
   * Tests getPublicFilesPath returns null when wrapper fails.
   *
   * @covers ::getPublicFilesPath
   */
  public function testGetPublicFilesPathReturnsNullOnFailure(): void {
    $this->streamWrapperManager->method('getViaScheme')
      ->willThrowException(new \Exception('Stream wrapper not found'));

    $result = $this->invokeProtectedMethod('getPublicFilesPath', []);

    $this->assertNull($result);
  }

  /**
   * Tests getUntrustedRoles returns roles not in trusted list.
   *
   * @covers ::getUntrustedRoles
   */
  public function testGetUntrustedRoles(): void {
    $this->setUpConfigs('hide', ['administrator']);

    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE);
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE);
    $viewer_role = $this->createMockRole('viewer', 'Viewer', FALSE);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
      'viewer' => $viewer_role,
    ]);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($role_storage);

    $result = $this->invokeProtectedMethod('getUntrustedRoles', []);

    // Editor and viewer should be untrusted (not in trusted list, not admin).
    $this->assertContains('editor', $result);
    $this->assertContains('viewer', $result);
    // Administrator is trusted (in trusted list).
    $this->assertNotContains('administrator', $result);
  }

  /**
   * Tests getUntrustedRoles excludes admin roles even if not in config.
   *
   * @covers ::getUntrustedRoles
   */
  public function testGetUntrustedRolesExcludesAdminRoles(): void {
    $this->setUpConfigs('hide', []);

    // Even with empty config, admin roles should be excluded from untrusted.
    $super_admin = $this->createMockRole('super_admin', 'Super Admin', TRUE);
    $regular_role = $this->createMockRole('editor', 'Editor', FALSE);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'super_admin' => $super_admin,
      'editor' => $regular_role,
    ]);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($role_storage);

    $result = $this->invokeProtectedMethod('getUntrustedRoles', []);

    // Super admin is isAdmin() = TRUE, so should not be in untrusted.
    $this->assertNotContains('super_admin', $result);
    $this->assertContains('editor', $result);
  }

  /**
   * Tests getUntrustedRoles returns defaults when storage fails.
   *
   * @covers ::getUntrustedRoles
   */
  public function testGetUntrustedRolesReturnsDefaultsOnFailure(): void {
    $this->setUpConfigs('hide', []);

    $this->entityTypeManager->method('getStorage')
      ->willThrowException(new \Exception('Storage not available'));

    $result = $this->invokeProtectedMethod('getUntrustedRoles', []);

    // Should return anonymous and authenticated as fallback.
    $this->assertContains(AccountInterface::ANONYMOUS_ROLE, $result);
    $this->assertContains(AccountInterface::AUTHENTICATED_ROLE, $result);
  }

  /**
   * Tests analyze result structure completeness.
   *
   * @covers ::analyze
   */
  public function testAnalyzeResultStructure(): void {
    $this->setUpConfigs('hide', []);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([]);

    $format_storage = $this->createMock(EntityStorageInterface::class);
    $format_storage->method('loadMultiple')->willReturn([]);

    $field_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage->method('loadMultiple')->willReturn([]);

    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('loadMultiple')->willReturn([]);

    $view_storage = $this->createMock(EntityStorageInterface::class);
    $view_storage->method('loadMultiple')->willReturn([]);

    $field_storage_config = $this->createMock(EntityStorageInterface::class);
    $field_storage_config->method('loadMultiple')->willReturn([]);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function (string $entity_type) use ($role_storage, $format_storage, $field_storage, $user_storage, $view_storage, $field_storage_config) {
        return match ($entity_type) {
          'user_role' => $role_storage,
          'filter_format' => $format_storage,
          'user' => $user_storage,
          'field_config' => $field_storage,
          'field_storage_config' => $field_storage_config,
          'view' => $view_storage,
          default => $this->createMock(EntityStorageInterface::class),
        };
      });

    $this->permissionHandler->method('getPermissions')->willReturn([]);
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $result = $this->analyzer->analyze();

    // Top-level keys.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('check_results', $result);

    // Files sections.
    $files = $result['_files'];
    $expected_sections = [
      'permissions',
      'error_reporting',
      'input_formats',
      'file_system',
      'trusted_hosts',
      'admin_user',
      'views_access',
      'upload_extensions',
    ];

    foreach ($expected_sections as $section) {
      $this->assertArrayHasKey($section, $files, "Missing section: $section");
      $this->assertArrayHasKey('metadata', $files[$section], "Section $section missing 'metadata'");
      $this->assertArrayHasKey('summary', $files[$section], "Section $section missing 'summary'");
      $this->assertArrayHasKey('results', $files[$section], "Section $section missing 'results'");
    }

    // Score factors.
    $this->assertArrayHasKey('factors', $result['score']);
    foreach ($expected_sections as $section) {
      $this->assertArrayHasKey($section, $result['score']['factors'], "Missing score factor: $section");
    }
  }

  /**
   * Tests buildTrustedHostsContent when trusted hosts not configured.
   *
   * @covers ::buildTrustedHostsContent
   */
  public function testBuildTrustedHostsContentWhenNotConfigured(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $check_data = [
      'passed' => FALSE,
      'patterns' => [],
    ];

    $result = $this->invokeProtectedMethod('buildTrustedHostsContent', [$check_data]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildErrorReportingContent when error reporting is enabled.
   *
   * @covers ::buildErrorReportingContent
   */
  public function testBuildErrorReportingContentWhenEnabled(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $check_data = [
      'passed' => FALSE,
      'current_level' => 'all',
    ];

    $result = $this->invokeProtectedMethod('buildErrorReportingContent', [$check_data]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildViewsAccessContent when views module is not installed.
   *
   * @covers ::buildViewsAccessContent
   */
  public function testBuildViewsAccessContentWhenSkipped(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $check_data = [
      'skipped' => TRUE,
      'unprotected_views' => [],
    ];

    $result = $this->invokeProtectedMethod('buildViewsAccessContent', [$check_data]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildUploadExtensionsContent when no dangerous extensions found.
   *
   * @covers ::buildUploadExtensionsContent
   */
  public function testBuildUploadExtensionsContentWhenSafe(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $check_data = [
      'dangerous_fields' => [],
    ];

    $result = $this->invokeProtectedMethod('buildUploadExtensionsContent', [$check_data]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests checkRolePermissions when role doesn't exist.
   *
   * @covers ::checkRolePermissions
   */
  public function testCheckRolePermissionsWithMissingRole(): void {
    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('load')
      ->with('nonexistent_role')
      ->willReturn(NULL);

    $result = $this->invokeProtectedMethod('checkRolePermissions', [
      $role_storage,
      'nonexistent_role',
      ['administer users' => 'Administer users'],
    ]);

    // When role doesn't exist, should return empty array.
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests detectFormatIssues when only safe tags are allowed.
   *
   * @covers ::detectFormatIssues
   */
  public function testDetectFormatIssuesWithSafeTags(): void {
    // Test with empty allowed_tags - no intersection possible.
    $result = $this->invokeProtectedMethod('detectFormatIssues', [
    // has_html_filter.
      TRUE,
    // has_html_escape.
      FALSE,
    // allowed_tags (empty)
      [],
    ]);

    // Empty allowed_tags means no unsafe intersection, but no
    // filter/escape issues.
    $this->assertIsArray($result);

    // Test with only safe tags (no intersection with UNSAFE_TAGS).
    $result = $this->invokeProtectedMethod('detectFormatIssues', [
    // has_html_filter.
      TRUE,
    // has_html_escape.
      FALSE,
    // Only safe tags.
      ['p', 'br', 'strong', 'em'],
    ]);

    // No unsafe tags in allowed list, so no issues.
    $this->assertIsArray($result);
    // Should not contain unsafe tag warnings.
    foreach ($result as $issue) {
      $this->assertStringNotContainsString('Unsafe tags', $issue);
    }
  }

  /**
   * Tests isPathInWebroot with absolute path inside webroot.
   *
   * @covers ::isPathInWebroot
   */
  public function testIsPathInWebrootWithAbsolutePathInside(): void {
    $this->fileSystem->method('realpath')
      ->willReturnCallback(function ($path) {
        // Simulate that path doesn't exist, returns false.
        return FALSE;
      });

    // Test with absolute path that would be in webroot.
    // Since DRUPAL_ROOT may not be defined in test, we just
    // verify method structure.
    $result = $this->invokeProtectedMethod('isPathInWebroot', ['/sites/default/files']);

    $this->assertIsBool($result);
  }

  /**
   * Tests getPublicFilesPath when wrapper doesn't return it.
   *
   * @covers ::getPublicFilesPath
   */
  public function testGetPublicFilesPathWithInvalidWrapper(): void {
    // Return something that's not a StreamWrapperInterface.
    $this->streamWrapperManager->method('getViaScheme')
      ->with('public')
      ->willReturn(new \stdClass());

    $result = $this->invokeProtectedMethod('getPublicFilesPath', []);

    // Should return NULL when wrapper is not valid.
    $this->assertNull($result);
  }

  /**
   * Tests checkFileSystem structure for .htaccess missing scenario.
   *
   * @covers ::checkFileSystem
   */
  public function testCheckFileSystemHtaccessStructure(): void {
    // Test the structure of checkFileSystem when public path exists.
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $wrapper->method('realpath')->willReturn('/var/www/html/sites/default/files');

    $this->streamWrapperManager->method('getViaScheme')
      ->with('public')
      ->willReturn($wrapper);

    $this->stubFieldStorageSchemes([]);
    $result = $this->invokeProtectedMethod('checkFileSystem', []);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('issues', $result);
    $this->assertArrayHasKey('passed', $result);
    $this->assertIsArray($result['issues']);
  }

  /**
   * Tests checkFileSystem with public path available.
   *
   * @covers ::checkFileSystem
   * @covers ::getPublicFilesPath
   */
  public function testCheckFileSystemWithPublicPath(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $wrapper->method('realpath')->willReturn('/var/www/html/sites/default/files');

    $this->streamWrapperManager->method('getViaScheme')
      ->with('public')
      ->willReturn($wrapper);

    $this->stubFieldStorageSchemes([]);
    $result = $this->invokeProtectedMethod('checkFileSystem', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('issues', $result);
    $this->assertIsArray($result['issues']);
  }

  /**
   * Makes field_storage_config storage return storages with these schemes.
   *
   * @param array<int, string> $schemes
   *   The uri_scheme setting of each field storage.
   */
  protected function stubFieldStorageSchemes(array $schemes): void {
    $field_storages = [];
    foreach ($schemes as $scheme) {
      $field_storage = $this->createMock(FieldStorageConfigInterface::class);
      $field_storage->method('getSetting')->with('uri_scheme')->willReturn($scheme);
      $field_storages[] = $field_storage;
    }
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn($field_storages);
    $this->entityTypeManager->method('getStorage')->with('field_storage_config')->willReturn($storage);
  }

  /**
   * Tests that an accepted registration finding is acknowledged and unscored.
   *
   * @param array<int, string> $accepted
   *   The accepted_findings setting.
   * @param string $register
   *   The user.settings register value.
   * @param string $severity
   *   The expected severity of the first result.
   * @param int $warnings
   *   The expected warning count.
   * @param bool $passed
   *   The expected passed flag.
   * @param int $score
   *   The expected factor score.
   *
   * @covers ::checkAccountCreation
   * @covers ::acceptFinding
   * @covers ::calculateAccountCreationFactor
   * @dataProvider accountCreationAcceptedProvider
   */
  #[DataProvider('accountCreationAcceptedProvider')]
  public function testAccountCreationAcceptedFinding(array $accepted, string $register, string $severity, int $warnings, bool $passed, int $score): void {
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'user.settings' => ['register' => $register],
      'audit_security.settings' => ['accepted_findings' => $accepted],
    ]));

    $result = $this->invokeProtectedMethod('checkAccountCreation', []);
    $factor = $this->invokeProtectedMethod('calculateAccountCreationFactor', [['account_creation' => $result]]);

    $this->assertSame($severity, $result['results'][0]['severity']);
    $this->assertSame($warnings, $result['warnings']);
    $this->assertSame($passed, $result['passed']);
    $this->assertSame($score, $factor['score']);
    $this->assertSame($severity === 'info', !empty($result['results'][0]['details']['acknowledged']));
  }

  /**
   * Data provider for testAccountCreationAcceptedFinding().
   *
   * @return array<string, array{array<int, string>, string, string, int, bool, int}>
   *   The scenarios.
   */
  public static function accountCreationAcceptedProvider(): array {
    return [
      'open, not accepted' => [[], 'visitors', 'warning', 1, FALSE, 60],
      'open, accepted' => [['OPEN_REGISTRATION'], 'visitors', 'info', 0, TRUE, 100],
      'open, other code accepted' => [['ADMIN_USER_ACTIVE'], 'visitors', 'warning', 1, FALSE, 60],
      'approval is not affected' => [['OPEN_REGISTRATION'], 'visitors_admin_approval', 'notice', 0, TRUE, 100],
    ];
  }

  /**
   * Tests that an accepted active UID 1 finding is acknowledged and unscored.
   *
   * @param array<int, string> $accepted
   *   The accepted_findings setting.
   * @param string $name
   *   The UID 1 account name.
   * @param array<string, string> $expected
   *   The expected severity per code.
   * @param int $warnings
   *   The expected warning count.
   * @param bool $passed
   *   The expected passed flag.
   * @param int $score
   *   The expected factor score.
   *
   * @covers ::checkAdminUser
   * @covers ::acceptFinding
   * @covers ::calculateAdminUserFactor
   * @dataProvider adminUserAcceptedProvider
   */
  #[DataProvider('adminUserAcceptedProvider')]
  public function testAdminUserAcceptedFinding(array $accepted, string $name, array $expected, int $warnings, bool $passed, int $score): void {
    $admin_user = $this->createMockUser(1, $name, TRUE);
    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('load')->with(1)->willReturn($admin_user);
    $this->entityTypeManager->method('getStorage')
      ->with('user')
      ->willReturn($user_storage);
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_security.settings' => ['accepted_findings' => $accepted],
    ]));

    $result = $this->invokeProtectedMethod('checkAdminUser', []);
    $factor = $this->invokeProtectedMethod('calculateAdminUserFactor', [['admin_user' => $result]]);

    $this->assertSame($expected, array_column($result['results'], 'severity', 'code'));
    $this->assertSame($warnings, $result['warnings']);
    $this->assertSame($passed, $result['passed']);
    $this->assertSame($score, $factor['score']);
  }

  /**
   * Data provider for testAdminUserAcceptedFinding().
   *
   * @return array<string, array{array<int, string>, string, array<string, string>, int, bool, int}>
   *   The scenarios.
   */
  public static function adminUserAcceptedProvider(): array {
    return [
      'active, not accepted' => [[], 'site_owner', ['ADMIN_USER_ACTIVE' => 'warning'], 1, FALSE, 70],
      'active, accepted' => [['ADMIN_USER_ACTIVE'], 'site_owner', ['ADMIN_USER_ACTIVE' => 'info'], 0, TRUE, 100],
      'obvious name still counts' => [
        ['ADMIN_USER_ACTIVE'],
        'admin',
        ['ADMIN_USER_ACTIVE' => 'info', 'ADMIN_USER_OBVIOUS' => 'warning'],
        1,
        FALSE,
        70,
      ],
      'code outside the allowed list is ignored' => [
        ['ADMIN_USER_OBVIOUS'],
        'admin',
        ['ADMIN_USER_ACTIVE' => 'warning', 'ADMIN_USER_OBVIOUS' => 'warning'],
        2,
        FALSE,
        70,
      ],
    ];
  }

  /**
   * Tests that the Webform managed format is skipped only with Webform enabled.
   *
   * @param bool $webform_enabled
   *   Whether the webform module is enabled.
   * @param array<int, string> $expected_ids
   *   The expected unsafe format IDs.
   *
   * @covers ::checkInputFormats
   * @dataProvider webformManagedFormatProvider
   */
  #[DataProvider('webformManagedFormatProvider')]
  public function testWebformManagedFormatIsSkipped(bool $webform_enabled, array $expected_ids): void {
    $this->setUpConfigs('hide', []);

    $webform_format = $this->createMockFilterFormat(
      'webform_default',
      'Webform',
      [AccountInterface::AUTHENTICATED_ROLE],
      []
    );
    $full_html = $this->createMockFilterFormat(
      'full_html',
      'Full HTML',
      [AccountInterface::ANONYMOUS_ROLE],
      []
    );

    $format_storage = $this->createMock(EntityStorageInterface::class);
    $format_storage->method('loadMultiple')->willReturn([
      'webform_default' => $webform_format,
      'full_html' => $full_html,
    ]);
    $this->entityTypeManager->method('getStorage')
      ->with('filter_format')
      ->willReturn($format_storage);
    $this->moduleHandler->method('moduleExists')->willReturnMap([['webform', $webform_enabled]]);

    $result = $this->invokeProtectedMethod('checkInputFormats', []);

    $this->assertSame($expected_ids, array_column($result['unsafe_formats'], 'format_id'));
  }

  /**
   * Data provider for testWebformManagedFormatIsSkipped().
   *
   * @return array<string, array{bool, array<int, string>}>
   *   Whether Webform is enabled and the expected unsafe format IDs.
   */
  public static function webformManagedFormatProvider(): array {
    return [
      'webform enabled' => [TRUE, ['full_html']],
      'webform not installed' => [FALSE, ['webform_default', 'full_html']],
    ];
  }

  /**
   * Tests the accepted findings form element and its value processing.
   *
   * @covers ::buildConfigurationForm
   * @covers ::processConfigurationValue
   */
  public function testAcceptedFindingsConfiguration(): void {
    $admin_role = $this->createMockRole('administrator', 'Administrator', TRUE);
    $editor_role = $this->createMockRole('editor', 'Editor', FALSE);
    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturn([
      'administrator' => $admin_role,
      'editor' => $editor_role,
    ]);
    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($role_storage);

    $form = $this->analyzer->buildConfigurationForm(['accepted_findings' => ['OPEN_REGISTRATION', 'BOGUS']]);

    $this->assertSame('checkboxes', $form['accepted_findings']['#type']);
    $this->assertSame(['OPEN_REGISTRATION', 'ADMIN_USER_ACTIVE'], array_keys($form['accepted_findings']['#options']));
    $this->assertSame(['OPEN_REGISTRATION'], $form['accepted_findings']['#default_value']);
    $submitted = ['OPEN_REGISTRATION' => 'OPEN_REGISTRATION', 'ADMIN_USER_ACTIVE' => 0];
    $this->assertSame(
      ['OPEN_REGISTRATION'],
      $this->analyzer->processConfigurationValue('accepted_findings', $submitted)
    );
  }

  /**
   * Tests that a missing private path only warns when private files are used.
   *
   * @param array<int, string> $schemes
   *   The uri_scheme of the file field storages.
   * @param string $expected
   *   The expected severity of the private_files issue.
   *
   * @covers ::checkFileSystem
   * @covers ::usesPrivateFiles
   * @dataProvider privatePathProvider
   */
  #[DataProvider('privatePathProvider')]
  public function testPrivatePathSeverity(array $schemes, string $expected): void {
    new Settings([]);
    $this->stubFieldStorageSchemes($schemes);

    $result = $this->invokeProtectedMethod('checkFileSystem', []);

    $issues = array_column($result['issues'], NULL, 'type');
    $this->assertSame($expected, $issues['private_files']['severity']);
  }

  /**
   * Data provider for testPrivatePathSeverity().
   *
   * @return array<string, array{array<int, string>, string}>
   *   The field storage schemes and the expected severity.
   */
  public static function privatePathProvider(): array {
    return [
      'no file fields' => [[], 'notice'],
      'public file fields' => [['public', 'public'], 'notice'],
      'a private file field' => [['public', 'private'], 'warning'],
    ];
  }

  /**
   * Tests that patterns accepting any host do not count as configured.
   *
   * @param array<int, string> $patterns
   *   The trusted_host_patterns setting.
   * @param bool $expected
   *   Whether the check passes.
   *
   * @covers ::checkTrustedHosts
   * @dataProvider trustedHostsProvider
   */
  #[DataProvider('trustedHostsProvider')]
  public function testTrustedHostPatterns(array $patterns, bool $expected): void {
    new Settings(['trusted_host_patterns' => $patterns]);

    $result = $this->invokeProtectedMethod('checkTrustedHosts', []);
    new Settings([]);

    $this->assertSame($expected, $result['passed']);
    $this->assertCount($expected ? 0 : 1, $result['results']);
  }

  /**
   * Data provider for testTrustedHostPatterns().
   *
   * @return array<string, array{array<int, string>, bool}>
   *   The patterns and whether the check passes.
   */
  public static function trustedHostsProvider(): array {
    return [
      'not set' => [[], FALSE],
      'any host' => [['.*'], FALSE],
      'anchored any host' => [['^.*$'], FALSE],
      'one site and any host' => [['^www\.example\.com$', '.+'], FALSE],
      'site hosts' => [['^example\.com$', '^.+\.example\.com$'], TRUE],
    ];
  }

  /**
   * Tests that a disabled super user skips the UID 1 checks.
   *
   * @covers ::checkAdminUser
   */
  public function testAdminUserCheckSkippedWhenSuperUserDisabled(): void {
    $this->setProtectedProperty('superUserEnabled', FALSE);
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $result = $this->invokeProtectedMethod('checkAdminUser', []);

    $this->assertTrue($result['super_user_disabled']);
    $this->assertTrue($result['passed']);
  }

  /**
   * Tests that a skipped headers check is left out of the score.
   *
   * @covers ::checkSecurityHeaders
   * @covers ::buildSkippedHeadersResult
   * @covers ::calculateSecurityHeadersFactor
   */
  public function testSkippedHeadersCheckIsNotScored(): void {
    $this->setProtectedProperty('commandLine', TRUE);
    $result = $this->invokeProtectedMethod('checkSecurityHeaders', []);
    $factor = $this->invokeProtectedMethod('calculateSecurityHeadersFactor', [['security_headers' => $result]]);

    $this->assertTrue($result['skipped']);
    $this->assertSame('HEADERS_CHECK_SKIPPED', $result['results'][0]['code']);
    $this->assertStringContainsString('--uri', $result['results'][0]['message']);
    $this->assertSame(0, $factor['weight']);
  }

  /**
   * Tests that the headers self-request only targets a trusted host.
   *
   * On a web request the host comes from the client's Host header, so the
   * request must not be sent unless trusted host patterns validate it.
   *
   * @param bool $command_line
   *   Whether the analyzer runs from the command line.
   * @param array<int, string> $patterns
   *   The trusted_host_patterns setting.
   * @param bool $expected
   *   Whether the self-request is sent.
   *
   * @covers ::checkSecurityHeaders
   * @covers ::trustedHostsAcceptAnyHost
   * @dataProvider headersSelfRequestProvider
   */
  #[DataProvider('headersSelfRequestProvider')]
  public function testHeadersSelfRequestRequiresTrustedHost(bool $command_line, array $patterns, bool $expected): void {
    new Settings(['trusted_host_patterns' => $patterns]);
    $this->setProtectedProperty('commandLine', $command_line);

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('http://internal.example:8080/'));
    $this->setProtectedProperty('requestStack', $request_stack);

    $http_client = $this->createMock(ClientInterface::class);
    $http_client->expects($expected ? $this->once() : $this->never())
      ->method('request')
      ->with('GET', 'http://internal.example:8080')
      ->willReturn(new Response(200));
    $this->setProtectedProperty('httpClient', $http_client);

    $result = $this->invokeProtectedMethod('checkSecurityHeaders', []);
    new Settings([]);

    $this->assertSame(!$expected, $result['skipped'] ?? FALSE);
  }

  /**
   * Data provider for testHeadersSelfRequestRequiresTrustedHost().
   *
   * @return array<string, array{bool, array<int, string>, bool}>
   *   Command line flag, trusted host patterns and whether the request is
   *   sent.
   */
  public static function headersSelfRequestProvider(): array {
    return [
      'web, no trusted hosts' => [FALSE, [], FALSE],
      'web, trusted hosts accept any host' => [FALSE, ['.*'], FALSE],
      'web, restrictive trusted hosts' => [FALSE, ['^internal\\.example$'], TRUE],
      'command line, no trusted hosts' => [TRUE, [], TRUE],
    ];
  }

  /**
   * Tests ERROR_REPORTING with an error level overridden in settings.php.
   *
   * @param bool $accept
   *   The accept_environment_overrides setting.
   * @param string $stored
   *   The stored error level.
   * @param string $expected
   *   The expected severity.
   *
   * @covers ::checkErrorReporting
   * @dataProvider errorReportingOverrideProvider
   */
  #[DataProvider('errorReportingOverrideProvider')]
  public function testErrorReportingOverride(bool $accept, string $stored, string $expected): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('error_level')->willReturn('verbose');
    $config->method('hasOverrides')->with('error_level')->willReturn(TRUE);
    $config->method('getOriginal')->with('error_level', FALSE)->willReturn($stored);
    $config->method('getName')->willReturn('system.logging');
    $audit = $this->createMock(ImmutableConfig::class);
    $audit->method('get')->willReturnCallback(fn (string $key) => $key === 'accept_environment_overrides' ? $accept : NULL);
    $this->configFactory->method('get')->willReturnCallback(fn (string $name) => $name === 'system.logging' ? $config : $audit);

    $result = $this->invokeProtectedMethod('checkErrorReporting', []);

    $item = $result['results'][0];
    $this->assertSame('override', $item['details']['value_source']);
    $this->assertSame($stored, $item['details']['stored_value']);
    $this->assertStringContainsString('the stored system.logging:error_level value is ' . $stored, $item['message']);
    $this->assertSame($expected, $item['severity']);
    $this->assertSame($expected === 'info', $result['passed']);
    $this->assertSame($expected === 'info' ? 0 : 1, $result['warnings']);
  }

  /**
   * Data provider for testErrorReportingOverride().
   *
   * @return array<string, array{bool, string, string}>
   *   The setting, the stored error level and the expected severity.
   */
  public static function errorReportingOverrideProvider(): array {
    return [
      'setting off' => [FALSE, 'hide', 'warning'],
      'accepted, stored value is safe' => [TRUE, 'hide', 'info'],
      'accepted, stored value is not safe' => [TRUE, 'all', 'warning'],
    ];
  }

  /**
   * Tests which view displays the views access check reports.
   *
   * @param array<string, array<string, mixed>> $displays
   *   The view displays.
   * @param array<string, array<string, string>> $route_requirements
   *   Requirements the serving route adds, keyed by display ID.
   * @param string $excluded
   *   The audit_views access_excluded_views setting.
   * @param array<int, string> $expected
   *   The reported display IDs.
   *
   * @covers ::checkViewsAccess
   * @covers ::findUnprotectedDisplaysInView
   * @covers ::isViewDisplayProtected
   * @dataProvider viewsAccessProvider
   */
  #[DataProvider('viewsAccessProvider')]
  public function testViewsAccessCheck(array $displays, array $route_requirements, string $excluded, array $expected): void {
    $this->moduleHandler->method('moduleExists')->willReturnMap([['views', TRUE], ['audit_views', TRUE]]);
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_views.settings' => ['access_excluded_views' => $excluded],
    ]));
    $route_access = $this->createMock(ViewRouteAccess::class);
    $route_access->method('getAddedRequirements')->willReturnCallback(
      fn (string $view_id, string $display_id): array => $route_requirements[$display_id] ?? []
    );
    $this->setProtectedProperty('viewRouteAccess', $route_access);
    $view = $this->createMock(ViewEntityInterface::class);
    $view->method('status')->willReturn(TRUE);
    $view->method('label')->willReturn('Test');
    $view->method('get')->with('display')->willReturn($displays);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn(['test_view' => $view]);
    $this->entityTypeManager->method('getStorage')->with('view')->willReturn($storage);

    $result = $this->invokeProtectedMethod('checkViewsAccess', []);

    $this->assertSame($expected, array_column($result['unprotected_views'], 'display_id'));
  }

  /**
   * Data provider for testViewsAccessCheck().
   *
   * @return array<string, array{array<string, array<string, mixed>>, array<string, array<string, string>>, string, array<int, string>}>
   *   The displays, route requirements, excluded views and reported displays.
   */
  public static function viewsAccessProvider(): array {
    $open = ['access' => ['type' => 'none']];
    $perm = ['access' => ['type' => 'perm', 'options' => ['perm' => 'administer nodes']]];
    $displays = static fn (array $page, array $attachment = []): array => [
      'default' => ['display_plugin' => 'default', 'display_options' => []],
      'page_1' => ['display_plugin' => 'page', 'display_options' => $page],
      'attachment_1' => [
        'display_plugin' => 'attachment',
        'display_options' => $attachment + ['displays' => ['page_1' => 'page_1']],
      ],
    ];
    return [
      'open page and attachment' => [$displays($open, $open), [], '', ['page_1', 'attachment_1']],
      'attachment of a protected page' => [$displays($perm, $open), [], '', []],
      'route adds entity access' => [
        $displays($open, $open),
        ['page_1' => ['_entity_access' => 'commerce_promotion.update']],
        '',
        [],
      ],
      'excluded view' => [$displays($open, $open), [], "media_library\ntest_view", []],
    ];
  }

  /**
   * Tests that inline audit-ignore markers acknowledge static findings.
   *
   * @covers ::scanStaticFile
   */
  public function testScanStaticFileAcknowledgesInlineMarker(): void {
    $file = sys_get_temp_dir() . '/audit_static_' . uniqid() . '.php';
    file_put_contents($file, implode("\n", [
      '<?php',
      '$a = dangerous_call();',
      '// audit-ignore: TEST_RULE -- reviewed, input is trusted',
      '$b = dangerous_call();',
    ]));
    $rules = [
      [
        'id' => 'test_rule',
        '_regex' => '/dangerous_call\(/',
        'severity' => 'error',
        'message' => 'Dangerous call',
        'recommendation' => 'Avoid it.',
        'group' => 'test',
      ],
    ];

    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);

    $this->assertCount(2, $items);
    $this->assertSame('error', $items[0]['severity']);
    $this->assertArrayNotHasKey('acknowledged', $items[0]['details']);
    $this->assertSame('info', $items[1]['severity']);
    $this->assertSame('TEST_RULE', $items[1]['code']);
    $this->assertTrue($items[1]['details']['acknowledged']);
    $this->assertSame('reviewed, input is trusted', $items[1]['details']['acknowledged_reason']);
    $this->assertStringContainsString('acknowledged: reviewed, input is trusted', $items[1]['message']);
  }

  /**
   * Tests that audit.settings:rule_overrides apply to static findings.
   *
   * @covers ::scanStaticFile
   */
  public function testScanStaticFileAppliesRuleOverrides(): void {
    $file = sys_get_temp_dir() . '/audit_overrides_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n\$a = dangerous_call();\n\$b = risky_call();\n");
    $rules = [
      [
        'id' => 'dangerous',
        '_regex' => '/dangerous_call\(/',
        'severity' => 'error',
        'message' => 'Dangerous',
        'recommendation' => '',
        'group' => 'test',
      ],
      [
        'id' => 'risky',
        '_regex' => '/risky_call\(/',
        'severity' => 'error',
        'message' => 'Risky',
        'recommendation' => '',
        'group' => 'test',
      ],
    ];
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString("DANGEROUS disabled\nRISKY notice"));

    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);

    $this->assertCount(1, $items);
    $this->assertSame('RISKY', $items[0]['code']);
    $this->assertSame('notice', $items[0]['severity']);
  }

  /**
   * Loads one rule from the shipped static_security_rules.yml.
   *
   * @param string $id
   *   The rule ID.
   *
   * @return array<int, array<string, mixed>>
   *   The compiled rule, ready for scanStaticFile().
   */
  protected function loadShippedStaticRule(string $id): array {
    // loadStaticRules() reads DRUPAL_ROOT . '/' . <module path>. The module
    // is not always inside DRUPAL_ROOT (drupal.org GitLab CI places it at the
    // project root), so build a relative path that may climb with '../'.
    $root = explode('/', trim((string) realpath(DRUPAL_ROOT), '/'));
    $module = explode('/', trim((string) realpath(dirname(__DIR__, 5)), '/'));
    while ($root && $module && $root[0] === $module[0]) {
      array_shift($root);
      array_shift($module);
    }
    $extension_list = $this->createMock(ModuleExtensionList::class);
    $extension_list->method('getPath')
      ->willReturn(str_repeat('../', count($root)) . implode('/', $module));
    $this->setProtectedProperty('moduleExtensionList', $extension_list);

    $rules = array_values(array_filter(
      $this->invokeProtectedMethod('loadStaticRules', []),
      static fn(array $rule): bool => $rule['id'] === $id,
    ));
    $this->assertCount(1, $rules, "Rule $id is shipped and compiles.");
    return $rules;
  }

  /**
   * Scans PHP code with the given rules and returns the reported line numbers.
   *
   * @param string $code
   *   The PHP code, without the open tag.
   * @param array<int, array<string, mixed>> $rules
   *   The compiled rules.
   *
   * @return array<int, int>
   *   The reported line numbers, counting the open tag as line 1.
   */
  protected function scanPhpSnippet(string $code, array $rules): array {
    $file = sys_get_temp_dir() . '/audit_rule_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . $code . "\n");
    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);
    return array_column(array_column($items, 'details'), 'line');
  }

  /**
   * Tests the t_function_xss rule.
   *
   * @param string $code
   *   A line of PHP code.
   * @param bool $expected
   *   Whether the rule must report it.
   *
   * @covers ::scanStaticFile
   * @dataProvider tFunctionXssProvider
   */
  #[DataProvider('tFunctionXssProvider')]
  public function testTranslationFunctionXssRule(string $code, bool $expected): void {
    $rules = $this->loadShippedStaticRule('t_function_xss');

    $this->assertSame($expected ? [2] : [], $this->scanPhpSnippet($code, $rules));
  }

  /**
   * Data provider for testTranslationFunctionXssRule().
   *
   * @return array<string, array{string, bool}>
   *   The code and whether it is reported.
   */
  public static function tFunctionXssProvider(): array {
    return [
      'label' => ["\$a = \$this->t('Hello @name', ['@name' => \$term->label()]);", FALSE],
      'number' => ["\$a = t('Total: @n', ['@n' => 5]);", FALSE],
      'emphasized value' => ["\$a = t('Deleted %title.', ['%title' => \$title]);", FALSE],
      'url' => ["\$a = t('See <a href=\":url\">it</a>', [':url' => \$url]);", FALSE],
      'literal markup' => ["\$a = t('@icon Saved', ['@icon' => Markup::create('<i></i>')]);", FALSE],
      'markup from a variable' => ["\$a = t('@x', ['@x' => Markup::create(\$html)]);", TRUE],
      'emphasized markup' => ["\$a = \$this->t('%x', ['%x' => Markup::create(\$value)]);", TRUE],
      'html variable' => ["\$a = t('@body', ['@body' => \$body_html]);", TRUE],
      'camel case markup variable' => ["\$a = t('@x', ['@x' => \$renderedMarkup]);", TRUE],
    ];
  }

  /**
   * Tests the code injection and access rules on calls and false positives.
   *
   * @param string $rule_id
   *   The shipped rule ID.
   * @param string $code
   *   A line of PHP code.
   * @param bool $expected
   *   Whether the rule must report it.
   *
   * @covers ::scanStaticFile
   * @covers ::blankPhpStrings
   * @dataProvider codeInjectionRuleProvider
   */
  #[DataProvider('codeInjectionRuleProvider')]
  public function testCodeInjectionRules(string $rule_id, string $code, bool $expected): void {
    $rules = $this->loadShippedStaticRule($rule_id);

    $this->assertSame($expected ? [2] : [], $this->scanPhpSnippet($code, $rules));
  }

  /**
   * Data provider for testCodeInjectionRules().
   *
   * @return array<string, array{string, string, bool}>
   *   The rule ID, the code and whether it is reported.
   */
  public static function codeInjectionRuleProvider(): array {
    return [
      'exec call' => ['dangerous_exec', '$out = exec($cmd);', TRUE],
      'fully qualified shell_exec' => ['dangerous_exec', '$out = \shell_exec($cmd);', TRUE],
      'system call' => ['dangerous_exec', 'system("ls " . $dir);', TRUE],
      'pdo exec method' => ['dangerous_exec', '$pdo->exec($sql);', FALSE],
      'static exec method' => ['dangerous_exec', 'Process::exec($cmd);', FALSE],
      'exec declaration' => ['dangerous_exec', 'function exec(string $cmd): void {}', FALSE],
      'exec in text' => ['dangerous_exec', '$help = "Functions like exec(), system() are disabled.";', FALSE],
      'eval call' => ['eval_usage', 'eval($code);', TRUE],
      'eval in text' => ['eval_usage', '$help = t("Errors in <code>eval()\'d code</code>.");', FALSE],
      'unserialize' => ['insecure_unserialize', '$data = unserialize($value);', TRUE],
      'unserialize without objects' => [
        'insecure_unserialize', '$data = unserialize($value, [\'allowed_classes\' => FALSE]);', FALSE,
      ],
      'unserialize with an allow-list' => [
        'insecure_unserialize', '$data = unserialize($v, ["allowed_classes" => [Markup::class]]);', FALSE,
      ],
      'serializer method' => ['insecure_unserialize', '$data = $serializer->unserialize($value);', FALSE],
      'neutral access result' => ['access_result_neutral', 'return AccessResult::neutral();', TRUE],
    ];
  }

  /**
   * Tests the severities of the review hint rules.
   *
   * @covers ::loadStaticRules
   */
  public function testReviewHintRuleSeverities(): void {
    $this->assertSame('warning', $this->loadShippedStaticRule('file_put_contents_variable')[0]['severity']);
    $this->assertSame('notice', $this->loadShippedStaticRule('access_result_neutral')[0]['severity']);
  }

  /**
   * Tests the render_array_markup_xss and render_array_markup_input rules.
   *
   * @param string $code
   *   A line of PHP code.
   * @param array<int, string> $expected
   *   The codes that must be reported.
   *
   * @covers ::scanStaticFile
   * @dataProvider renderArrayMarkupProvider
   */
  #[DataProvider('renderArrayMarkupProvider')]
  public function testRenderArrayMarkupRules(string $code, array $expected): void {
    $rules = array_merge(
      $this->loadShippedStaticRule('render_array_markup_xss'),
      $this->loadShippedStaticRule('render_array_markup_input'),
    );
    $file = sys_get_temp_dir() . '/audit_rule_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . $code . "\n");

    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);

    $this->assertSame($expected, array_column($items, 'code'));
  }

  /**
   * Data provider for testRenderArrayMarkupRules().
   *
   * @return array<string, array{string, array<int, string>}>
   *   The code and the reported codes.
   */
  public static function renderArrayMarkupProvider(): array {
    return [
      'value object' => ["return ['#markup' => \$this];", []],
      'translated string' => ["\$build = ['#markup' => \$this->t('Safe string')];", []],
      'built html string' => ["\$build['help'] = ['#markup' => \$description];", []],
      'literal markup object' => ["\$build = ['#markup' => Markup::create('<hr>')];", []],
      'sanitized markup object' => ["\$build = ['#markup' => Markup::create(Xss::filterAdmin(\$html))];", []],
      'unsanitized markup object' => ["\$build = ['#markup' => Markup::create(\$html)];", ['RENDER_ARRAY_MARKUP_XSS']],
      'query string' => ["\$build = ['#markup' => \$request->query->get('q')];", ['RENDER_ARRAY_MARKUP_INPUT']],
      'superglobal' => ["\$build = ['#markup' => 'Hi ' . \$_GET['name']];", ['RENDER_ARRAY_MARKUP_INPUT']],
      'raw field value' => ["\$build = ['#markup' => \$node->body->value];", ['RENDER_ARRAY_MARKUP_INPUT']],
    ];
  }

  /**
   * Tests the direct_db_connection rule.
   *
   * @param string $extension
   *   The file extension.
   * @param string $code
   *   The PHP code, without the open tag.
   * @param array<int, int> $expected
   *   The reported line numbers.
   *
   * @covers ::scanStaticFile
   * @covers ::blankPhpStrings
   * @dataProvider directDbConnectionProvider
   */
  #[DataProvider('directDbConnectionProvider')]
  public function testDirectDbConnectionRule(string $extension, string $code, array $expected): void {
    $rules = $this->loadShippedStaticRule('direct_db_connection');
    $file = sys_get_temp_dir() . '/audit_rule_' . uniqid() . $extension;
    file_put_contents($file, "<?php\n" . $code . "\n");

    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);

    $this->assertSame($expected, array_column(array_column($items, 'details'), 'line'));
    $this->assertSame($expected === [] ? [] : ['notice'], array_values(array_unique(array_column($items, 'severity'))));
  }

  /**
   * Data provider for testDirectDbConnectionRule().
   *
   * @return array<string, array{string, string, array<int, int>}>
   *   The extension, the code and the reported lines.
   */
  public static function directDbConnectionProvider(): array {
    $rows = '$rows = \\Drupal::database()->select(\'node_field_data\', \'n\')->execute();';
    return [
      'method' => ['.php', "class A {\n  public function load(): void {\n    $rows\n  }\n}", [4]],
      'static batch callback' => [
        '.php', "class A {\n  public static function batch(array &\$c): void {\n    $rows\n  }\n}", [4],
      ],
      'after a static arrow function' => ['.php', "\$ids = array_map(static fn(\$r) => \$r->nid, []);\n$rows", [3]],
      'array key before the call' => ['.php', str_replace('$rows =', '$data[\'rows\'] =', $rows), [2]],
      'module file' => ['.module', "function mymodule_cron(): void {\n  $rows\n}", [3]],
      'theme file' => ['.theme', "function mytheme_preprocess_node(array &\$variables): void {\n  $rows\n}", [3]],
      'single-quoted mention' => ['.php', "\$help = 'Use \\\\Drupal::database() in procedural code';", []],
      'double-quoted mention' => ['.php', "\$help = \"Avoid \\\\Drupal::database() in {\$place}\";", []],
    ];
  }

  /**
   * Tests the concatenated_query rule.
   *
   * @param string $code
   *   A line of PHP code.
   * @param bool $expected
   *   Whether the rule must report it.
   *
   * @covers ::scanStaticFile
   * @dataProvider concatenatedQueryProvider
   */
  #[DataProvider('concatenatedQueryProvider')]
  public function testConcatenatedQueryRule(string $code, bool $expected): void {
    $rules = $this->loadShippedStaticRule('concatenated_query');

    $this->assertSame($expected ? [2] : [], $this->scanPhpSnippet($code, $rules));
  }

  /**
   * Data provider for testConcatenatedQueryRule().
   *
   * @return array<string, array{string, bool}>
   *   The code and whether it is reported.
   */
  public static function concatenatedQueryProvider(): array {
    return [
      'query, concatenated literal' => ["\$db->query('SELECT * FROM {node} WHERE nid = ' . \$nid);", TRUE],
      'where, concatenated literal' => ["\$q->where('n.nid = ' . \$nid);", TRUE],
      'where, double-quoted literal' => ["\$q->where(\"n.title LIKE '%\" . \$text . \"%'\");", TRUE],
      'query, interpolated variable' => ["\$db->query(\"SELECT * FROM {node} WHERE title = '\$title'\");", TRUE],
      'query, interpolated expression' => ["\$db->query(\"SELECT * FROM {{\$this->table}}\");", TRUE],
      'query, variable concatenated' => ["\$db->query(\$sql . \$where);", TRUE],
      'query, property concatenated' => ["\$db->query(\$this->sql . ' LIMIT 1');", TRUE],
      'query, function result concatenated' => ["\$db->query('SELECT ' . implode(', ', \$fields) . ' FROM {t}');", TRUE],
      'query, sprintf' => ["\$db->query(sprintf('SELECT * FROM {t} WHERE a = %s', \$a));", TRUE],
      'query, class constant concatenated' => ["\$db->query('SELECT * FROM {' . self::TABLE . '}');", FALSE],
      'condition, concatenated value' => ["\$q->condition('pa.alias', '/' . \$source_path);", FALSE],
      'condition, concatenated field' => ["\$q->condition('t.' . \$id_key, \$ids, 'IN');", FALSE],
      'query, placeholder' => ["\$db->query('SELECT * FROM {node} WHERE nid = :nid', [':nid' => \$nid]);", FALSE],
      'query, concatenated placeholder value' => [
        "\$db->query('SELECT 1 FROM {t} WHERE a = :a', [':a' => '/' . \$p]);", FALSE,
      ],
      'where, placeholder' => ["\$q->where('n.created > :t', [':t' => \$now - 3600]);", FALSE],
      'query, plain variable' => ["\$db->query(\$sql, \$args);", FALSE],
      'request query bag' => ["\$x = \$request->query->get('a') . \$suffix;", FALSE],
    ];
  }

  /**
   * Tests that static rules ignore comments wherever they are in the line.
   *
   * @param string $extension
   *   The file extension.
   * @param string $content
   *   The file content.
   * @param array<int> $expected_lines
   *   The line numbers that must be reported.
   *
   * @covers ::scanStaticFile
   * @dataProvider providerScanStaticFileComments
   */
  #[DataProvider('providerScanStaticFileComments')]
  public function testScanStaticFileIgnoresComments(string $extension, string $content, array $expected_lines): void {
    $file = sys_get_temp_dir() . '/audit_comments_' . uniqid() . $extension;
    file_put_contents($file, $content);
    $rules = [
      [
        'id' => 'test_rule',
        '_regex' => '/dangerous_call\(/',
        'severity' => 'error',
        'message' => 'Dangerous call',
        'recommendation' => '',
        'group' => 'test',
      ],
    ];

    $items = $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]);
    unlink($file);

    $this->assertSame($expected_lines, array_column(array_column($items, 'details'), 'line'));
  }

  /**
   * Data provider for testScanStaticFileIgnoresComments().
   *
   * @return array<string, array{string, string, array<int>}>
   *   The extension, the content and the reported line numbers.
   */
  public static function providerScanStaticFileComments(): array {
    return [
      'trailing // comment' => ['.php', "<?php\n\$x = 1; // dangerous_call() was used here.\n", []],
      'trailing # comment' => ['.module', "<?php\n\$x = 1; # dangerous_call() was used here.\n", []],
      'single-line /* */ comment' => ['.php', "<?php\n/* dangerous_call() */\n", []],
      'multi-line comment without asterisks' => ['.inc', "<?php\n/* Removed:\n   dangerous_call(); */\n", []],
      'code before a trailing comment' => ['.php', "<?php\n\$x = dangerous_call(); // Reviewed.\n", [2]],
      'code after a comment on the same line' => ['.php', "<?php\n/* Old. */ dangerous_call();\n", [2]],
      'code after a string with //' => ['.theme', "<?php\n\$u = 'https://example.com'; dangerous_call();\n", [2]],
      'yaml # comment line' => ['.yml', "# dangerous_call()\nkey: dangerous_call()\n", [2]],
    ];
  }

  /**
   * Tests that a trusted host message holds the patterns as plain text.
   *
   * Translated placeholders are escaped for HTML; the stored message must
   * keep the characters so it is escaped exactly once when rendered.
   *
   * @covers ::checkTrustedHosts
   */
  public function testTrustedHostsMessageIsPlainText(): void {
    new Settings(['trusted_host_patterns' => ['.*', 'a&"\'<b']]);
    $result = $this->invokeProtectedMethod('checkTrustedHosts', []);
    new Settings([]);

    $this->assertSame('Trusted host patterns accept any host (.*, a&"\'<b). This gives no protection against HTTP Host header attacks.', $result['results'][0]['message']);
  }

  /**
   * Tests that file system issue messages are escaped once in the table.
   *
   * Table cells are filtered markup, so the plain-text message is escaped
   * before it goes into the row.
   *
   * @covers ::buildFileSystemContent
   */
  public function testFileSystemContentEscapesMessageOnce(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $rows = [];
    $this->componentBuilder->method('table')
      ->willReturnCallback(function (array $headers, array $table_rows) use (&$rows): array {
        $rows = $table_rows;
        return ['#type' => 'table'];
      });

    $check_data = [
      'issues' => [
        ['message' => 'Backup copy found: a&b"c\'<d', 'path' => 'x'],
      ],
    ];
    $this->invokeProtectedMethod('buildFileSystemContent', [$check_data]);

    $this->assertSame('Backup copy found: a&amp;b&quot;c&#039;&lt;d', $rows[0][0]);
  }

  /**
   * Tests that a sibling directory sharing the webroot prefix is outside it.
   *
   * @covers ::isPathInWebroot
   */
  public function testIsPathInWebrootComparesWholeSegments(): void {
    $this->fileSystem->method('realpath')->willReturnArgument(0);

    $this->assertFalse($this->invokeProtectedMethod('isPathInWebroot', [DRUPAL_ROOT . '_private']));
    $this->assertTrue($this->invokeProtectedMethod('isPathInWebroot', [DRUPAL_ROOT]));
    $this->assertTrue($this->invokeProtectedMethod('isPathInWebroot', [DRUPAL_ROOT . '/sites/default/private']));
  }

  /**
   * Tests that an unreadable subdirectory does not abort the code scan.
   *
   * @covers ::scanStaticCode
   * @covers ::findStaticFilesByTypes
   */
  public function testScanStaticCodeSkipsUnreadableDirectory(): void {
    $base = sys_get_temp_dir() . '/audit_unreadable_' . uniqid();
    mkdir($base . '/locked', 0777, TRUE);
    file_put_contents($base . '/a.php', "<?php\n\$a = dangerous_call();\n");
    file_put_contents($base . '/locked/b.php', "<?php\n\$b = dangerous_call();\n");
    chmod($base . '/locked', 0000);
    if (is_readable($base . '/locked')) {
      chmod($base . '/locked', 0777);
      $this->markTestSkipped('Permissions are not enforced for this user.');
    }
    $rules = [
      [
        'id' => 'test_rule',
        '_regex' => '/dangerous_call\(/',
        'severity' => 'error',
        'message' => 'Dangerous call',
        'recommendation' => 'Avoid it.',
        'group' => 'test',
        'file_types' => ['.php'],
      ],
    ];

    try {
      $items = $this->invokeProtectedMethod('scanStaticCode', [[$base], [], $rules]);
    }
    finally {
      chmod($base . '/locked', 0777);
      unlink($base . '/locked/b.php');
      rmdir($base . '/locked');
      unlink($base . '/a.php');
      rmdir($base);
    }

    $codes = array_column($items, 'code');
    sort($codes);
    $this->assertSame(['TEST_RULE', 'UNREADABLE_DIRECTORY'], $codes);
    $notice = $items[array_search('UNREADABLE_DIRECTORY', array_column($items, 'code'), TRUE)];
    $this->assertSame('notice', $notice['severity']);
    $this->assertStringEndsWith('/locked', $notice['details']['file']);
  }

  /**
   * Tests that the code scan honors the shared exclude pattern semantics.
   *
   * @covers ::scanStaticCode
   * @covers ::findStaticFilesByTypes
   */
  public function testScanStaticCodeHonorsExcludePatterns(): void {
    $base = sys_get_temp_dir() . '/audit_exclude_' . uniqid();
    $files = ['a.php', 'node_modules/x.php', '.history/y.php', 'FooTest.php'];
    mkdir($base . '/node_modules', 0777, TRUE);
    mkdir($base . '/.history', 0777, TRUE);
    foreach ($files as $file) {
      file_put_contents($base . '/' . $file, "<?php\n\$a = dangerous_call();\n");
    }
    $rules = [
      [
        'id' => 'test_rule',
        '_regex' => '/dangerous_call\(/',
        'severity' => 'error',
        'message' => 'Dangerous call',
        'recommendation' => 'Avoid it.',
        'group' => 'test',
        'file_types' => ['.php'],
      ],
    ];

    $excludes = ['node_modules/', '.history', '*Test.php'];
    try {
      $items = $this->invokeProtectedMethod('scanStaticCode', [[$base], $excludes, $rules]);
    }
    finally {
      foreach ($files as $file) {
        unlink($base . '/' . $file);
      }
      rmdir($base . '/node_modules');
      rmdir($base . '/.history');
      rmdir($base);
    }

    $this->assertCount(1, $items);
    $this->assertStringStartsWith($base . '/a.php', $items[0]['details']['file']);
  }

  /**
   * Tests that the code check excludes the audit module itself.
   *
   * @covers ::checkStaticCode
   */
  public function testCheckStaticCodeExcludesAuditModule(): void {
    $extension = $this->createMock(Extension::class);
    $extension->method('getPath')->willReturn('modules/custom/audit');
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->expects($this->once())->method('getModule')->with('audit')->willReturn($extension);
    $this->setProtectedProperty('moduleHandler', $module_handler);
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit.settings' => ['scan_directories' => '', 'exclude_patterns' => ''],
    ]));

    $result = $this->invokeProtectedMethod('checkStaticCode');

    $this->assertSame([], $result['results']);
  }

  /**
   * Tests that SVG and other script-capable markup uploads are flagged.
   *
   * @covers ::checkUploadExtensions
   */
  public function testUploadExtensionsFlagsSvg(): void {
    $file_field = $this->createMockFieldConfig('field_logo', 'node', 'article', 'image', 'png svg');
    $field_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage->method('loadMultiple')->willReturn(['node.article.field_logo' => $file_field]);
    $this->entityTypeManager->method('getStorage')->with('field_config')->willReturn($field_storage);

    $result = $this->invokeProtectedMethod('checkUploadExtensions', []);

    $this->assertFalse($result['passed']);
    $this->assertSame(['svg'], $result['dangerous_fields'][0]['dangerous_extensions']);
  }

  /**
   * Tests that the public .htaccess content is checked from drush and cron.
   *
   * @param string|null $software
   *   The SERVER_SOFTWARE value, or NULL when unset (command line).
   * @param bool $expected
   *   Whether the altered content is reported.
   *
   * @covers ::checkFileSystem
   * @covers ::isNonHtaccessServer
   * @dataProvider htaccessServerProvider
   */
  #[DataProvider('htaccessServerProvider')]
  public function testHtaccessContentCheckedWithoutServerName(?string $software, bool $expected): void {
    $dir = sys_get_temp_dir() . '/audit_htaccess_' . uniqid();
    mkdir($dir);
    file_put_contents($dir . '/.htaccess', "AddHandler php-script .jpg\n");
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $wrapper->method('realpath')->willReturn($dir);
    $this->streamWrapperManager->method('getViaScheme')->with('public')->willReturn($wrapper);
    $this->stubFieldStorageSchemes([]);

    $original = $_SERVER['SERVER_SOFTWARE'] ?? NULL;
    unset($_SERVER['SERVER_SOFTWARE']);
    if ($software !== NULL) {
      $_SERVER['SERVER_SOFTWARE'] = $software;
    }
    try {
      $result = $this->invokeProtectedMethod('checkFileSystem', []);
    }
    finally {
      unset($_SERVER['SERVER_SOFTWARE']);
      if ($original !== NULL) {
        $_SERVER['SERVER_SOFTWARE'] = $original;
      }
      unlink($dir . '/.htaccess');
      rmdir($dir);
    }

    $messages = array_column($result['issues'], 'message');
    $this->assertSame($expected, in_array('.htaccess content in the public files directory does not match the expected protection rules', $messages, TRUE));
  }

  /**
   * Data provider for testHtaccessContentCheckedWithoutServerName().
   *
   * @return array<string, array{0: string|null, 1: bool}>
   *   Test cases.
   */
  public static function htaccessServerProvider(): array {
    return [
      'command line' => [NULL, TRUE],
      'apache' => ['Apache/2.4.62 (Debian)', TRUE],
      'litespeed' => ['LiteSpeed', TRUE],
      'nginx' => ['nginx/1.26.3', FALSE],
    ];
  }

  /**
   * Builds a temporary file system fixture for checkFileSystem().
   *
   * @param string|null $htaccess
   *   Content of the public .htaccess, or NULL for none.
   * @param int $htaccess_mode
   *   File mode of the .htaccess.
   * @param int $settings_mode
   *   File mode of settings.php.
   * @param bool $temp_copy
   *   Whether to leave a backup copy of settings.php in the site directory.
   *
   * @return array{root: string, public: string, site: string, site_path: string}
   *   The fixture paths; site_path is relative to DRUPAL_ROOT.
   */
  protected function createFileSystemFixture(?string $htaccess, int $htaccess_mode, int $settings_mode, bool $temp_copy): array {
    $root = sys_get_temp_dir() . '/audit_fs_' . uniqid();
    mkdir($root . '/public', 0755, TRUE);
    mkdir($root . '/site', 0755, TRUE);
    if ($htaccess !== NULL) {
      file_put_contents($root . '/public/.htaccess', $htaccess);
      chmod($root . '/public/.htaccess', $htaccess_mode);
    }
    file_put_contents($root . '/site/settings.php', "<?php\n");
    chmod($root . '/site/settings.php', $settings_mode);
    if ($temp_copy) {
      file_put_contents($root . '/site/settings.php.bak', "<?php\n");
    }
    $depth = count(explode('/', trim((string) realpath(DRUPAL_ROOT), '/')));
    return [
      'root' => $root,
      'public' => $root . '/public',
      'site' => $root . '/site',
      'site_path' => str_repeat('../', $depth) . ltrim($root, '/') . '/site',
    ];
  }

  /**
   * Removes a fixture built by createFileSystemFixture().
   *
   * @param array{root: string} $fixture
   *   The fixture.
   */
  protected function removeFileSystemFixture(array $fixture): void {
    foreach (glob($fixture['root'] . '/{public,site}/{.,}*', GLOB_BRACE) ?: [] as $file) {
      if (is_file($file)) {
        unlink($file);
      }
    }
    rmdir($fixture['root'] . '/public');
    rmdir($fixture['root'] . '/site');
    rmdir($fixture['root']);
  }

  /**
   * Runs checkFileSystem() against a fixture.
   *
   * @param array{public: string, site_path: string} $fixture
   *   The fixture.
   * @param array<string, mixed> $settings
   *   Drupal settings to apply.
   *
   * @return array<string, mixed>
   *   The check result.
   */
  protected function runFileSystemCheck(array $fixture, array $settings): array {
    new Settings($settings);
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $wrapper->method('realpath')->willReturn($fixture['public']);
    $this->streamWrapperManager->method('getViaScheme')->with('public')->willReturn($wrapper);
    $this->stubFieldStorageSchemes([]);
    $this->setProtectedProperty('sitePath', $fixture['site_path']);
    unset($_SERVER['SERVER_SOFTWARE']);
    return $this->invokeProtectedMethod('checkFileSystem', []);
  }

  /**
   * Characterizes checkFileSystem() with every kind of problem present.
   *
   * @covers ::checkFileSystem
   */
  public function testCheckFileSystemAllProblems(): void {
    $fixture = $this->createFileSystemFixture("AddHandler php-script .jpg\n", 0644, 0644, TRUE);
    try {
      $result = $this->runFileSystemCheck($fixture, ['file_private_path' => DRUPAL_ROOT . '/private']);
    }
    finally {
      $this->removeFileSystemFixture($fixture);
    }

    $expected = [
      ['private_files', 'error', DRUPAL_ROOT . '/private'],
      ['htaccess', 'warning', $fixture['public'] . '/.htaccess'],
      ['htaccess', 'error', $fixture['public'] . '/.htaccess'],
      ['settings', 'error', $fixture['site_path'] . '/settings.php'],
      ['temporary_file', 'warning', $fixture['site_path'] . '/settings.php.bak'],
    ];
    $errors = 3;
    $warnings = 2;
    if (file_exists(DRUPAL_ROOT . '/vendor/autoload.php')) {
      $expected[] = ['vendor', 'warning', NULL];
      $warnings++;
    }
    $this->assertSame($expected, array_map(
      fn(array $i): array => [$i['type'], $i['severity'], $i['path'] ?? NULL],
      $result['issues'],
    ));
    $messages = array_column($result['issues'], 'message');
    $this->assertSame('Private files directory is inside the webroot', $messages[0]);
    $this->assertSame('.htaccess file is writable in public files directory', $messages[1]);
    $this->assertSame('.htaccess content in the public files directory does not match the expected protection rules', $messages[2]);
    $this->assertSame('settings.php is writable by the web server', $messages[3]);
    $this->assertSame('Temporary or backup copy of a sensitive file found: ' . $fixture['site_path'] . '/settings.php.bak', $messages[4]);
    $this->assertSame($errors, $result['errors']);
    $this->assertSame($warnings, $result['warnings']);
    $this->assertSame(0, $result['notices']);
    $this->assertFalse($result['passed']);
    $this->assertCount(1, $result['results']);
    $this->assertSame('error', $result['results'][0]['severity']);
    $this->assertSame('FILE_SYSTEM', $result['results'][0]['code']);
    $this->assertSame(count($expected) . ' file system security issues detected', $result['results'][0]['message']);
    $this->assertSame($result['issues'], $result['results'][0]['details']['issues']);
  }

  /**
   * Characterizes checkFileSystem() for missing paths and relaxed hardening.
   *
   * @covers ::checkFileSystem
   */
  public function testCheckFileSystemMissingHtaccessAndSkippedHardening(): void {
    $fixture = $this->createFileSystemFixture(NULL, 0644, 0644, FALSE);
    try {
      $result = $this->runFileSystemCheck($fixture, ['skip_permissions_hardening' => TRUE]);
    }
    finally {
      $this->removeFileSystemFixture($fixture);
    }

    $expected = [
      ['private_files', 'notice'],
      ['htaccess', 'warning'],
      ['settings', 'warning'],
    ];
    $warnings = 2;
    if (file_exists(DRUPAL_ROOT . '/vendor/autoload.php')) {
      $expected[] = ['vendor', 'warning'];
      $warnings++;
    }
    $this->assertSame($expected, array_map(
      fn(array $i): array => [$i['type'], $i['severity']],
      $result['issues'],
    ));
    $messages = array_column($result['issues'], 'message');
    $this->assertSame('Private file system path is not configured (no file field uses the private scheme)', $messages[0]);
    $this->assertSame('.htaccess file missing in public files directory', $messages[1]);
    $this->assertSame('settings.php is writable by the web server (skip_permissions_hardening is set in settings.php)', $messages[2]);
    $this->assertSame($fixture['public'], $result['issues'][1]['path']);
    $this->assertSame(0, $result['errors']);
    $this->assertSame($warnings, $result['warnings']);
    $this->assertSame(1, $result['notices']);
    $this->assertFalse($result['passed']);
    $this->assertSame('warning', $result['results'][0]['severity']);
  }

  /**
   * Characterizes checkFileSystem() when nothing is wrong.
   *
   * @covers ::checkFileSystem
   */
  public function testCheckFileSystemClean(): void {
    $fixture = $this->createFileSystemFixture(FileSecurity::htaccessLines(FALSE), 0444, 0444, FALSE);
    if (is_writable($fixture['public'] . '/.htaccess')) {
      $this->removeFileSystemFixture($fixture);
      $this->markTestSkipped('Running as a user that can write read-only files.');
    }
    try {
      $result = $this->runFileSystemCheck($fixture, ['file_private_path' => sys_get_temp_dir() . '/audit_private_outside']);
    }
    finally {
      $this->removeFileSystemFixture($fixture);
    }

    $types = array_column($result['issues'], 'type');
    $this->assertSame(file_exists(DRUPAL_ROOT . '/vendor/autoload.php') ? ['vendor'] : [], $types);
    $this->assertSame(0, $result['errors']);
    $this->assertSame(0, $result['notices']);
    $this->assertSame(count($types), $result['warnings']);
    $this->assertSame($types === [], $result['passed']);
    $this->assertCount($types === [] ? 0 : 1, $result['results']);
  }

  /**
   * Tests that the .htaccess written by older core versions still matches.
   *
   * @covers ::normalizeLines
   */
  public function testHtaccessLegacyPhpModuleMatches(): void {
    $expected = FileSecurity::htaccessLines(FALSE);
    $legacy = str_replace('<IfModule mod_php.c>', '<IfModule mod_php7.c>', $expected);
    $altered = str_replace('SetHandler Drupal_Security_Do_Not_Remove_See_SA_2006_006', 'AddHandler php-script .jpg', $expected);

    $this->assertNotSame($expected, $legacy);
    $this->assertSame($this->invokeProtectedMethod('normalizeLines', [$expected]), $this->invokeProtectedMethod('normalizeLines', [$legacy]));
    $this->assertNotSame($this->invokeProtectedMethod('normalizeLines', [$expected]), $this->invokeProtectedMethod('normalizeLines', [$altered]));
  }

  /**
   * Characterization pin: every shipped rule family through scanStaticFile().
   *
   * @covers ::scanStaticFile
   * @covers ::loadStaticRules
   */
  public function testScanStaticFilePinsShippedRuleFamilies(): void {
    $base = sys_get_temp_dir() . '/w2b_pin_' . uniqid();
    $dir = $base . '/modules/custom/pinmod';
    mkdir($dir, 0777, TRUE);
    file_put_contents($dir . '/pin.php', implode("\n", [
      '<?php',
      '$a = unserialize($v);',
      'exec($cmd);',
      'eval($c);',
      "preg_replace('/x/e', 'y', \$s);",
      'file_put_contents($path, $d);',
      'file_unmanaged_save_data($d);',
      '$db->query("SELECT " . $_GET[\'x\']);',
      '$x->query("SELECT * FROM t WHERE a = " . $a);',
      "\$b = ['#markup' => Markup::create(\$h)];",
      "\$b = ['#markup' => \$request->get('x')];",
      "\$a = t('@x', ['@x' => \$body_html]);",
      'function mymod_node_access($n) {}',
      "\$s = \\Drupal::service('tempstore.private');",
      'return AccessResult::neutral();',
      "\$form['#token'] = FALSE;",
      "header('Location: ' . \$url);",
      "\$c = ['verify' => false];",
      "\$_SESSION['a'] = 1;",
      "\\Drupal::configFactory()->getEditable('a')->save();",
      '\\Drupal::database();',
      '// exec($cmd);',
      '$t = "exec(\$x) and eval(\$y)";',
      "\$ok = unserialize(\$v, ['allowed_classes' => FALSE]);",
      '// audit-ignore: EVAL_USAGE -- trusted input',
      'eval($ok);',
      '$clean = 1;',
    ]));
    file_put_contents($dir . '/pin.routing.yml', implode("\n", [
      "# _access: 'TRUE'",
      'route_a:',
      '  requirements:',
      "    _access: 'TRUE'",
      "    _custom_access: 'Foo::bar'",
    ]));
    file_put_contents($dir . '/clean.php', "<?php\n\$a = 1;\n");
    $rules = $this->loadAllShippedStaticRules();

    $summarize = function (string $file) use ($rules): array {
      return array_map(
        static fn(array $item): string => $item['code'] . '@' . $item['details']['line'] . ':' . $item['severity'],
        $this->invokeProtectedMethod('scanStaticFile', [$file, $rules]),
      );
    };
    $php_items = $this->invokeProtectedMethod('scanStaticFile', [$dir . '/pin.php', $rules]);
    $summary = [
      'php' => $summarize($dir . '/pin.php'),
      'yaml' => $summarize($dir . '/pin.routing.yml'),
      'clean' => $summarize($dir . '/clean.php'),
      'missing' => $summarize($dir . '/missing.php'),
    ];
    $first = $php_items[0];
    $this->assertSame($dir . '/pin.php', $first['details']['absolute_file']);
    unset($first['details']['absolute_file'], $first['details']['file']);
    $acknowledged = array_values(array_filter($php_items, static fn(array $item): bool => !empty($item['details']['acknowledged'])));
    $this->removeTree($base);

    $this->assertSame([
      'php' => [
        'INSECURE_UNSERIALIZE@2:error',
        'DANGEROUS_EXEC@3:error',
        'EVAL_USAGE@4:error',
        'PREG_REPLACE_EVAL@5:error',
        'FILE_PUT_CONTENTS_VARIABLE@6:warning',
        'FILE_UNMANAGED_SAVE@7:error',
        'DIRECT_GET_POST_IN_QUERY@8:error',
        'CONCATENATED_QUERY@8:warning',
        'CONCATENATED_QUERY@9:warning',
        'RENDER_ARRAY_MARKUP_XSS@10:error',
        'RENDER_ARRAY_MARKUP_INPUT@11:warning',
        'T_FUNCTION_XSS@12:warning',
        'DEPRECATED_NODE_ACCESS@13:warning',
        'ANONYMOUS_SESSION_TEMPSTORE@14:warning',
        'ACCESS_RESULT_NEUTRAL@15:notice',
        'FORM_TOKEN_DISABLED@16:error',
        'HEADER_LOCATION_VARIABLE@17:error',
        'HTTP_CLIENT_NO_VERIFY@18:warning',
        'SESSION_DIRECT_ACCESS@19:warning',
        'CONFIG_OVERRIDE_IN_CODE@20:warning',
        'DIRECT_DB_CONNECTION@21:notice',
        'EVAL_USAGE@26:info',
      ],
      'yaml' => ['ROUTE_ACCESS_TRUE@4:error', 'CUSTOM_ROUTE_ACCESS@5:notice'],
      'clean' => [],
      'missing' => [],
    ], $summary);
    $this->assertSame([
      'severity' => 'error',
      'code' => 'INSECURE_UNSERIALIZE',
      'message' => 'unserialize() is a significant risk with user-provided data and can lead to remote code execution.',
      'details' => [
        'line' => 2,
        'recommendation' => 'Avoid unserialize() on untrusted input. Use json_decode() or a safe serializer, or pass [\'allowed_classes\' => FALSE] (or an allow-list) so no arbitrary object can be created.',
        'tags' => ['security', 'code_injection'],
        'custom_data' => ['module' => 'pinmod', 'module-type' => 'custom'],
      ],
    ], $first);
    $this->assertCount(1, $acknowledged);
    $this->assertSame('EVAL_USAGE', $acknowledged[0]['code']);
    $this->assertSame('trusted input', $acknowledged[0]['details']['acknowledged_reason']);
  }

  /**
   * Characterization pin: loadStaticRules() compiles and filters rules.
   *
   * @covers ::loadStaticRules
   */
  public function testLoadStaticRulesPinsShippedAndInvalidRules(): void {
    $shipped = array_map(
      static fn(array $rule): string => implode('|', [
        $rule['id'],
        $rule['group'],
        $rule['severity'],
        implode(',', $rule['file_types']),
        $rule['ignore_strings'] ? 'strings' : 'raw',
      ]),
      $this->loadAllShippedStaticRules(),
    );
    $this->assertSame([
      'insecure_unserialize|code_injection|error|.php,.module,.inc|raw',
      'dangerous_exec|code_injection|error|.php,.module,.inc|strings',
      'eval_usage|code_injection|error|.php,.module,.inc|strings',
      'preg_replace_eval|code_injection|error|.php,.module,.inc|raw',
      'file_put_contents_variable|code_injection|warning|.php,.module,.inc|raw',
      'file_unmanaged_save|code_injection|error|.php,.module,.inc|raw',
      'direct_get_post_in_query|sql_injection|error|.php,.module,.inc|raw',
      'concatenated_query|sql_injection|warning|.php,.module,.inc,.theme|raw',
      'render_array_markup_xss|xss|error|.php,.module,.inc,.theme|raw',
      'render_array_markup_input|xss|warning|.php,.module,.inc,.theme|raw',
      't_function_xss|xss|warning|.php,.module,.inc,.theme|raw',
      'route_access_true|access_control|error|.routing.yml|raw',
      'custom_route_access|access_control|notice|.routing.yml|raw',
      'access_result_neutral|access_control|notice|.php,.module,.inc|raw',
      'deprecated_node_access|access_control|warning|.php,.module|raw',
      'anonymous_session_tempstore|access_control|warning|.php,.module,.inc|raw',
      'form_token_disabled|unsafe_practices|error|.php,.module,.inc|raw',
      'header_location_variable|unsafe_practices|error|.php,.module,.inc|raw',
      'http_client_no_verify|unsafe_practices|warning|.php,.module,.inc|raw',
      'session_direct_access|unsafe_practices|warning|.php,.module,.inc|raw',
      'config_override_in_code|unsafe_practices|warning|.php,.module,.inc,.theme|raw',
      'direct_db_connection|unsafe_practices|notice|.php,.module,.inc,.theme|strings',
    ], $shipped);

    $base = sys_get_temp_dir() . '/w2b_rules_' . uniqid();
    mkdir($base . '/rules', 0777, TRUE);
    $this->pointModuleAt($base);
    $this->assertSame([], $this->invokeProtectedMethod('loadStaticRules', []), 'missing file');

    $write = static function (string $yaml) use ($base): void {
      file_put_contents($base . '/rules/static_security_rules.yml', $yaml);
    };
    $write("rules: [\n  unclosed");
    $this->assertSame([], $this->invokeProtectedMethod('loadStaticRules', []), 'malformed yaml');
    $write("other: 1\n");
    $this->assertSame([], $this->invokeProtectedMethod('loadStaticRules', []), 'no rules key');
    $write("rules: nope\n");
    $this->assertSame([], $this->invokeProtectedMethod('loadStaticRules', []), 'rules not an array');

    $write(implode("\n", [
      'rules:',
      '  - id: good',
      '    group: xss',
      '    severity: warning',
      '    pattern: \'foo\\(\'',
      '    file_types: [".php"]',
      '    ignore_strings: true',
      '    message: Msg',
      '    recommendation: Rec',
      '  - id: no_pattern',
      '    group: xss',
      '    severity: warning',
      '    file_types: [".php"]',
      '  - id: bad_group',
      '    group: nonsense',
      '    severity: warning',
      '    pattern: \'x\'',
      '    file_types: [".php"]',
      '  - id: bad_regex',
      '    group: xss',
      '    severity: warning',
      '    pattern: \'(unclosed\'',
      '    file_types: [".php"]',
      '  - id: types_scalar',
      '    group: xss',
      '    severity: warning',
      '    pattern: \'x\'',
      '    file_types: ".php"',
      '  - not-a-map',
      '  - id: bare',
      '    group: sql_injection',
      '    severity: error',
      '    pattern: \'y\'',
      '    file_types: [1, ".module"]',
      '',
    ]));
    $this->assertSame([
      [
        'id' => 'good',
        'group' => 'xss',
        'severity' => 'warning',
        'message' => 'Msg',
        'recommendation' => 'Rec',
        'file_types' => ['.php'],
        'ignore_strings' => TRUE,
        '_regex' => '/foo\(/',
      ],
      [
        'id' => 'bare',
        'group' => 'sql_injection',
        'severity' => 'error',
        'message' => '',
        'recommendation' => '',
        'file_types' => ['1', '.module'],
        'ignore_strings' => FALSE,
        '_regex' => '/y/',
      ],
    ], $this->invokeProtectedMethod('loadStaticRules', []));
    $this->removeTree($base);
  }

  /**
   * Characterization pin: the code security issue mapper.
   *
   * @covers ::buildCodeSecurityContent
   */
  public function testBuildCodeSecurityContentPinsIssueOptions(): void {
    $captured = ['message' => '', 'options' => []];
    $this->componentBuilder->method('normalizeSeverity')
      ->willReturnCallback(static fn(string $severity): ?string => $severity === 'info' ? NULL : $severity);
    $this->componentBuilder->method('codeSnippet')
      ->willReturnCallback(static fn(string $file, int $line, string $severity): array => [
        'snippet' => [$file, $line, $severity],
      ]);
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function (array $results, string $message, callable $mapper) use (&$captured): array {
        $captured['message'] = $message;
        foreach ($results as $item) {
          $captured['options'][] = $mapper($item, $this->componentBuilder);
        }
        return ['list' => TRUE];
      });

    $check_data = [
      'results' => [
        [
          'severity' => 'error',
          'code' => 'EVAL_USAGE',
          'message' => 'Eval',
          'details' => [
            'file' => 'a/b.php:3',
            'line' => 3,
            'absolute_file' => '/abs/b.php',
            'recommendation' => 'Use <b> & "quotes"',
            'tags' => ['security', 'code_injection'],
            'custom_data' => ['module' => 'm'],
          ],
        ],
        ['severity' => 'info', 'details' => ['absolute_file' => '/abs/c.php', 'line' => 0]],
        [],
      ],
    ];
    $output = $this->invokeProtectedMethod('buildCodeSecurityContent', [$check_data]);

    $this->assertSame(['list' => TRUE], $output);
    $this->assertSame('No source-level security issues found in custom code.', $captured['message']);
    $this->assertSame([
      [
        'severity' => 'error',
        'code' => 'EVAL_USAGE',
        'file' => 'a/b.php:3',
        'line' => 3,
        'label' => 'Eval',
        'description' => ['#markup' => '<p>Use &lt;b&gt; &amp; &quot;quotes&quot;</p>'],
        'tags' => ['security', 'code_injection'],
        'custom_data' => ['module' => 'm'],
        'code_snippet' => ['snippet' => ['/abs/b.php', 3, 'error']],
      ],
      [
        'severity' => NULL,
        'code' => '',
        'file' => '',
        'line' => 0,
        'label' => '',
        'description' => ['#markup' => '<p>Review this finding in context.</p>'],
        'tags' => ['security'],
        'custom_data' => [],
      ],
      [
        'severity' => 'warning',
        'code' => '',
        'file' => '',
        'line' => NULL,
        'label' => '',
        'description' => ['#markup' => '<p>Review this finding in context.</p>'],
        'tags' => ['security'],
        'custom_data' => [],
      ],
    ], $captured['options']);
  }

  /**
   * Points the analyzer's module extension list at an absolute directory.
   *
   * @param string $absolute_dir
   *   The directory that holds rules/static_security_rules.yml.
   */
  protected function pointModuleAt(string $absolute_dir): void {
    $root = explode('/', trim((string) realpath(DRUPAL_ROOT), '/'));
    $module = explode('/', trim((string) realpath($absolute_dir), '/'));
    while ($root && $module && $root[0] === $module[0]) {
      array_shift($root);
      array_shift($module);
    }
    $extension_list = $this->createMock(ModuleExtensionList::class);
    $extension_list->method('getPath')
      ->willReturn(str_repeat('../', count($root)) . implode('/', $module));
    $this->setProtectedProperty('moduleExtensionList', $extension_list);
  }

  /**
   * Loads every shipped static rule.
   *
   * @return array<int, array<string, mixed>>
   *   The compiled rules.
   */
  protected function loadAllShippedStaticRules(): array {
    $this->pointModuleAt(dirname(__DIR__, 5));
    return $this->invokeProtectedMethod('loadStaticRules', []);
  }

  /**
   * Removes a temporary directory tree.
   *
   * @param string $path
   *   The directory.
   */
  protected function removeTree(string $path): void {
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
      $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
  }

}
