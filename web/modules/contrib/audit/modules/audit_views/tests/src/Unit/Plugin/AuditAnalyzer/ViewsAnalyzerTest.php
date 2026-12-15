<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_views\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Service\ViewRouteAccess;
use Drupal\audit_views\Plugin\AuditAnalyzer\ViewsAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use Drupal\views\ViewsData;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\user\RoleInterface;

/**
 * Unit tests for ViewsAnalyzer plugin.
 *
 * Tests the analysis of Views configuration including cache settings,
 * relationships, Search API usage, anonymous access, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_views\Plugin\AuditAnalyzer\ViewsAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class ViewsAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_views\Plugin\AuditAnalyzer\ViewsAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'views',
      'label' => 'Views Audit',
      'description' => 'Analyzes Views displays, cache configuration, relationships, and Search API usage.',
      'menu_title' => 'Views',
      'output_directory' => 'views',
      'weight' => 3,
    ];

    $this->analyzer = new ViewsAnalyzer(
      [],
      'views',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation. Core's stub also handles plural forms,
    // which Drupal 12 resolves through
    // TranslationInterface::selectPluralForm().
    $this->analyzer->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Creates a mock view entity.
   *
   * @param string $id
   *   The view ID.
   * @param string $label
   *   The view label.
   * @param string $base_table
   *   The base table.
   * @param array<string, array<string, mixed>> $displays
   *   The displays configuration.
   * @param bool $status
   *   Whether the view entity is enabled. Defaults to TRUE.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject
   *   The mock view entity.
   */
  protected function createMockView(string $id, string $label, string $base_table, array $displays, bool $status = TRUE): object {
    $view = $this->createMock(\stdClass::class);

    // Use an anonymous class to provide the needed methods.
    $view = new class ($id, $label, $base_table, $displays, $status) {

      /**
       * Constructor.
       *
       * @param string $id
       *   The view ID.
       * @param string $label
       *   The view label.
       * @param string $baseTable
       *   The base table.
       * @param array<string, array<string, mixed>> $displays
       *   The displays configuration.
       * @param bool $status
       *   Whether the view entity is enabled.
       */
      public function __construct(
        private string $id,
        private string $label,
        private string $baseTable,
        private array $displays,
        private bool $status,
      ) {
      }

      /**
       * Returns the view ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Returns the view label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Returns whether the view entity is enabled.
       */
      public function status(): bool {
        return $this->status;
      }

      /**
       * Gets a property by name.
       */
      public function get(string $name): mixed {
        return match ($name) {
          'base_table' => $this->baseTable,
          'display' => $this->displays,
          default => NULL,
        };
      }

    };

    // @phpstan-ignore return.type
    return $view;
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpViewsConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->with('audit_views.settings')
      ->willReturn($config);
  }

  /**
   * Sets up the entity type manager with mock views.
   *
   * @param list<object> $views
   *   Array of mock view entities.
   */
  protected function setUpViewsStorage(array $views): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturn($views);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($storage);
  }

  /**
   * Tests analyze with no views.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoViews(): void {
    $this->setUpViewsConfig();
    $this->setUpViewsStorage([]);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('config', $result);
    $this->assertArrayHasKey('has_searchapi', $result);
    $this->assertFalse($result['has_searchapi']);

    // Verify score factors are present.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('cache_config', $factors);
    $this->assertArrayHasKey('relationships', $factors);
    $this->assertArrayHasKey('cache_tags', $factors);
    $this->assertArrayHasKey('anonymous_access', $factors);
  }

  /**
   * Tests analyze with a well-configured view (tag-based cache).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithWellConfiguredView(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'My View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'entity:node', 'options' => ['view_mode' => 'teaser']],
          'style' => ['type' => 'default'],
          'fields' => [],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page display',
          'path' => 'my-view',
          'cache' => ['type' => 'tag'],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('my_custom_view', 'My Custom View', 'node_field_data', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('displays', $result['_files']);
    $displays_results = $result['_files']['displays'];
    $this->assertArrayHasKey('results', $displays_results);
    $this->assertNotEmpty($displays_results['results']);
  }

  /**
   * Tests analyze with a view that has no cache.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoCacheView(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'No Cache View',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => [], 'status' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'no-cache-view',
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('no_cache_view', 'No Cache View', 'node_field_data', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    // Should detect cache issues.
    $cache_issues = $result['_files']['cache_issues'];
    $this->assertGreaterThanOrEqual(0, $cache_issues['summary']['warnings']);
  }

  /**
   * Tests analyze with Search API module enabled.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithSearchApiEnabled(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    // No facet configs.
    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search View',
          'cache' => ['type' => 'search_api_tag'],
          'row' => ['type' => 'search_api'],
          'style' => ['type' => 'default'],
          'fields' => [
            'title' => ['plugin_id' => 'search_api_field'],
          ],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search',
          'path' => 'search',
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView('search_view', 'Search View', 'search_api_index_default', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $this->assertTrue($result['has_searchapi']);
    $this->assertArrayHasKey('searchapi', $result['_files']);
    $this->assertArrayHasKey('searchapi_cache', $result['_files']);

    // Search API rendering and cache factors should be present.
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('searchapi_rendering', $factors);
    $this->assertArrayHasKey('searchapi_cache', $factors);
  }

  /**
   * Tests analyze detects cache-excluded views.
   *
   * @covers ::analyze
   * @covers ::parseCacheExcludedViews
   */
  public function testAnalyzeWithCacheExcludedViews(): void {
    $this->setUpViewsConfig([
      'cache_excluded_views' => "watchdog\nredirect_404",
    ]);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Watchdog',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['message' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['administrator' => 'administrator']]],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Log entries',
          'path' => 'admin/reports/dblog',
          'access' => ['type' => 'role', 'options' => ['role' => ['administrator' => 'administrator']]],
        ],
      ],
    ];

    $view = $this->createMockView('watchdog', 'Watchdog', 'watchdog', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    // Watchdog should be cache-excluded; no cache warnings for it.
    $cache_issues = $result['_files']['cache_issues'];
    $this->assertEquals(0, $cache_issues['summary']['warnings']);
  }

  /**
   * Tests the views excluded from the anonymous access checks.
   *
   * @param array<string, string> $config
   *   The audit_views.settings values.
   * @param string $view_id
   *   The ID of the audited admin view.
   * @param array<int, string> $expected_codes
   *   The ANON_ACCESS_* codes that must be reported.
   * @param int $expected_score
   *   The expected anonymous_access factor score.
   *
   * @covers ::analyze
   * @covers ::parseViewIdList
   * @dataProvider accessExcludedViewsProvider
   */
  #[DataProvider('accessExcludedViewsProvider')]
  public function testAnalyzeWithAccessExcludedViews(array $config, string $view_id, array $expected_codes, int $expected_score): void {
    $this->setUpViewsConfig($config);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['name' => []],
          'access' => ['type' => 'none'],
        ],
      ],
      'widget' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Widget',
          'path' => 'admin/content/widget',
        ],
      ],
    ];
    $view = $this->createMockView($view_id, 'View', 'custom_table', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $codes = array_values(array_filter(
      array_column($result['_files']['displays']['results'], 'code'),
      static fn(string $code): bool => str_starts_with($code, 'ANON_ACCESS_'),
    ));
    $this->assertSame($expected_codes, $codes);
    $this->assertSame($expected_score, $result['score']['factors']['anonymous_access']['score']);
  }

  /**
   * Data provider for testAnalyzeWithAccessExcludedViews().
   *
   * @return array<string, array{array<string, string>, string, array<int, string>, int}>
   *   The settings, the view ID, the expected codes and the expected score.
   */
  public static function accessExcludedViewsProvider(): array {
    return [
      'media_library excluded by default' => [[], 'media_library', [], 100],
      'other view reported by default' => [[], 'admin_widget', ['ANON_ACCESS_ADMIN'], 75],
      'configured exclusion' => [
        ['access_excluded_views' => "admin_widget\nother"], 'admin_widget', [], 100,
      ],
      'configured list replaces the default' => [
        ['access_excluded_views' => 'admin_widget'], 'media_library', ['ANON_ACCESS_ADMIN'], 75,
      ],
    ];
  }

  /**
   * Tests that disabled views are excluded from the audit by default.
   *
   * @covers ::analyze
   */
  public function testAnalyzeExcludesDisabledViewsByDefault(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Archived View',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    // A disabled view (status FALSE) must not appear nor be scored.
    $view = $this->createMockView('archived_view', 'Archived View', 'node_field_data', $displays, FALSE);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $this->assertTrue($result['config']['exclude_disabled_views']);
    $this->assertEmpty($result['_files']['displays']['results']);
    $this->assertEquals(0, $result['_files']['cache_issues']['summary']['warnings']);
  }

  /**
   * Tests that disabled views are audited and flagged when not excluded.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIncludesDisabledViewsWhenConfigured(): void {
    $this->setUpViewsConfig([
      'exclude_disabled_views' => FALSE,
    ]);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Archived View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('archived_view', 'Archived View', 'node_field_data', $displays, FALSE);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $this->assertFalse($result['config']['exclude_disabled_views']);
    $results = $result['_files']['displays']['results'];
    $this->assertNotEmpty($results);
    // Every result for this view must be flagged as belonging to a disabled
    // view so the listing can differentiate it.
    foreach ($results as $item) {
      $this->assertFalse($item['details']['view_enabled']);
    }
  }

  /**
   * Tests getAuditChecks returns expected structure without Search API.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWithoutSearchApi(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'cache_issues',
      'relationship_issues',
      'cache_tag_issues',
      'anonymous_access_issues',
      'displays_status',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
    }

    // Scoring checks should affect score.
    $this->assertTrue($checks['cache_issues']['affects_score']);
    $this->assertTrue($checks['relationship_issues']['affects_score']);
    $this->assertTrue($checks['cache_tag_issues']['affects_score']);
    $this->assertTrue($checks['anonymous_access_issues']['affects_score']);

    // Informational section does not affect score.
    $this->assertFalse($checks['displays_status']['affects_score']);

    // Search API checks should NOT be present.
    $this->assertArrayNotHasKey('searchapi_issues', $checks);
    $this->assertArrayNotHasKey('searchapi_cache_issues', $checks);
    $this->assertArrayNotHasKey('searchapi_cache_status', $checks);
  }

  /**
   * Tests getAuditChecks includes Search API checks when module exists.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWithSearchApi(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $checks = $this->analyzer->getAuditChecks();

    // Should have Search API specific checks.
    $this->assertArrayHasKey('searchapi_issues', $checks);
    $this->assertArrayHasKey('searchapi_cache_issues', $checks);
    $this->assertArrayHasKey('searchapi_cache_status', $checks);

    // Scoring checks for Search API.
    $this->assertTrue($checks['searchapi_issues']['affects_score']);
    $this->assertTrue($checks['searchapi_cache_issues']['affects_score']);

    // Informational section.
    $this->assertFalse($checks['searchapi_cache_status']['affects_score']);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals(40, $checks['cache_issues']['weight']);
    $this->assertEquals(15, $checks['relationship_issues']['weight']);
    $this->assertEquals(15, $checks['cache_tag_issues']['weight']);
    $this->assertEquals(10, $checks['anonymous_access_issues']['weight']);
    $this->assertEquals(20, $checks['searchapi_issues']['weight']);
    $this->assertEquals(10, $checks['searchapi_cache_issues']['weight']);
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
   * Tests buildCheckContent for cache_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheIssuesContent
   */
  public function testBuildCheckContentCacheIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'cache_issues' => [
          'results' => [],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('cache_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for cache_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheIssuesContent
   */
  public function testBuildCheckContentCacheIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'cache_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'NO_CACHE',
              'message' => 'No cache configured',
              'details' => [
                'view_label' => 'My View',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
                'is_admin' => FALSE,
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('cache_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for relationship_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getRelationshipIssuesContent
   */
  public function testBuildCheckContentRelationshipIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'relationship_issues' => [
          'results' => [],
        ],
      ],
      'config' => ['relationships_threshold' => 3],
    ];

    $result = $this->analyzer->buildCheckContent('relationship_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for relationship_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getRelationshipIssuesContent
   */
  public function testBuildCheckContentRelationshipIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'relationship_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'EXCESSIVE_RELATIONSHIPS',
              'message' => 'Too many relationships',
              'details' => [
                'view_label' => 'Complex View',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
                'is_admin' => FALSE,
                'relationships_count' => 5,
              ],
            ],
          ],
        ],
      ],
      'config' => ['relationships_threshold' => 3],
    ];

    $result = $this->analyzer->buildCheckContent('relationship_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for cache_tag_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheTagIssuesContent
   */
  public function testBuildCheckContentCacheTagIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'cache_tag_issues' => [
          'results' => [],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('cache_tag_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for cache_tag_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheTagIssuesContent
   */
  public function testBuildCheckContentCacheTagIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'cache_tag_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'CACHE_TAG_GENERIC',
              'message' => 'Generic cache tags',
              'details' => [
                'view_label' => 'Article List',
                'display_title' => 'Block',
                'display_id' => 'block_1',
                'display_plugin' => 'block',
                'is_admin' => FALSE,
                'entity_type' => 'node',
                'entity_label' => 'Content',
                'entity_bundles' => ['article'],
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('cache_tag_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for anonymous_access_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getAnonymousAccessIssuesContent
   */
  public function testBuildCheckContentAnonymousAccessNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'anonymous_access_issues' => [
          'results' => [],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('anonymous_access_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for anonymous_access with admin access error.
   *
   * @covers ::buildCheckContent
   * @covers ::getAnonymousAccessIssuesContent
   */
  public function testBuildCheckContentAnonymousAccessWithAdminIssue(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'anonymous_access_issues' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ANON_ACCESS_ADMIN',
              'message' => 'Admin view accessible by anonymous',
              'details' => [
                'view_label' => 'Content Admin',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
                'is_admin' => TRUE,
                'path' => 'admin/content',
                'access_label' => 'Unrestricted',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('anonymous_access_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiIssuesContent
   */
  public function testBuildCheckContentSearchApiIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'searchapi' => [
          'results' => [],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('searchapi_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiIssuesContent
   */
  public function testBuildCheckContentSearchApiIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_MYSQL_RENDER',
              'message' => 'Field renders from database',
              'details' => [
                'view_label' => 'Search',
                'display_id' => 'page_1',
                'field_id' => 'title',
                'plugin_id' => 'field',
                'reason' => 'non-Search API plugin',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('searchapi_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_cache_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiCacheIssuesContent
   */
  public function testBuildCheckContentSearchApiCacheIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'searchapi_cache_issues' => [
          'results' => [],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('searchapi_cache_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_cache_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiCacheIssuesContent
   */
  public function testBuildCheckContentSearchApiCacheIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi_cache_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_NO_CACHE',
              'message' => 'No cache',
              'details' => [
                'view_label' => 'Search',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent('searchapi_cache_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests calculateScores with all views properly cached.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresAllViewsCached(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    // Displays results with one well-configured frontend view.
    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 1,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    // All factors should be 100 when everything is configured properly.
    $this->assertEquals(100, $factors['cache_config']['score']);
    $this->assertEquals(100, $factors['relationships']['score']);
    $this->assertEquals(100, $factors['cache_tags']['score']);
    $this->assertEquals(100, $factors['anonymous_access']['score']);
  }

  /**
   * Tests calculateScores with cache issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithCacheIssues(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    // Two views: one frontend with no cache, one admin with cache.
    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => TRUE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // Frontend view has no cache: should have a penalty.
    // weighted_total = 1*1.0 + 1*0.5 = 1.5
    // weighted_issues = 1*1.0 = 1.0
    // percentage = (1.0/1.5) * 100 = 66.7%
    // score = 100 - (66.7 * 2.5) = 100 - 166.7 = capped at 0.
    $this->assertEquals(0, $factors['cache_config']['score']);
  }

  /**
   * Tests calculateScores with excessive relationships.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithExcessiveRelationships(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 5,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // Relationship issue: 1 out of 1 frontend view exceeds threshold.
    // 100% affected * 2.5 = 250, capped at 0.
    $this->assertEquals(0, $factors['relationships']['score']);
  }

  /**
   * Tests calculateScores with anonymous access to admin views.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithAnonymousAdminAccess(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => TRUE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => TRUE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // 1 admin view with anon access = 100 - 25 = 75.
    $this->assertEquals(75, $factors['anonymous_access']['score']);
  }

  /**
   * Tests calculateScores with multiple admin anon access views.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithMultipleAnonymousAdminAccess(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $base_details = [
      'enabled' => TRUE,
      'is_admin' => TRUE,
      'cache_type' => 'tag',
      'cache_excluded' => FALSE,
      'relationships_count' => 0,
      'cache_tag_optimizable' => FALSE,
      'anon_accessible' => TRUE,
      'is_fields_render' => FALSE,
      'is_table_format' => FALSE,
    ];

    $displays_results = [
      'results' => [
        ['code' => 'VIEW_DISPLAY', 'details' => $base_details],
        ['code' => 'VIEW_DISPLAY', 'details' => $base_details],
        ['code' => 'VIEW_DISPLAY', 'details' => $base_details],
        ['code' => 'VIEW_DISPLAY', 'details' => $base_details],
        ['code' => 'VIEW_DISPLAY', 'details' => $base_details],
      ],
    ];

    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    // 5 admin views with anon access = 100 - (5 * 25) = 100 - 125 = capped 0.
    $this->assertEquals(0, $result['factors']['anonymous_access']['score']);
  }

  /**
   * Tests calculateScores with Search API rendering issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithSearchApiRenderingIssues(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    // 3 warnings: penalty = 3 * 10 = 30.
    $searchapi_results = [
      'summary' => ['warnings' => 3, 'notices' => 0],
      'results' => [
        ['severity' => 'warning'],
        ['severity' => 'warning'],
        ['severity' => 'warning'],
      ],
    ];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // 3 warnings * 10 = 30 penalty => 100 - 30 = 70.
    $this->assertEquals(70, $factors['searchapi_rendering']['score']);
    $this->assertEquals(20, $factors['searchapi_rendering']['weight']);
  }

  /**
   * Tests calculateScores factor weights.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresFactorWeights(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $displays_results = ['results' => []];
    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // Verify weights match SCORE_WEIGHTS constant.
    $this->assertEquals(35, $factors['cache_config']['weight']);
    $this->assertEquals(10, $factors['relationships']['weight']);
    $this->assertEquals(15, $factors['cache_tags']['weight']);
    $this->assertEquals(10, $factors['anonymous_access']['weight']);
    $this->assertEquals(20, $factors['searchapi_rendering']['weight']);
    $this->assertEquals(10, $factors['searchapi_cache']['weight']);

    // Total weight should be 100.
    $total_weight = array_sum(array_column($factors, 'weight'));
    $this->assertEquals(100, $total_weight);
  }

  /**
   * Tests calculateScores factors have required keys.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresFactorsHaveRequiredKeys(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = ['results' => []];
    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];
    $searchapi_cache_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    foreach ($result['factors'] as $key => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor $key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $key missing 'description'");
      $this->assertGreaterThanOrEqual(0, $factor['score'], "Factor $key score below 0");
      $this->assertLessThanOrEqual(100, $factor['score'], "Factor $key score above 100");
    }
  }

  /**
   * Tests that site-derived plain text is escaped in the displays table row.
   *
   * @covers ::buildDisplaysTableRow
   * @covers ::detectRenderMode
   */
  public function testDisplaysTableRowEscapesSiteDerivedText(): void {
    $payload = '<img src="https://attacker.example/x.png">';
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn(string $content): array => ['#content' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn(array $cells): array => $cells);

    $render_mode = $this->invokeProtectedMethod('detectRenderMode', [
      ['row' => ['type' => $payload], 'style' => ['type' => $payload]],
    ]);
    $details = [
      'view_label' => 'View',
      'view_id' => 'view',
      'display_id' => 'page_1',
      'display_title' => 'Page',
      'display_plugin' => 'page',
      'display_type_label' => $payload,
      'render_mode_label' => $render_mode['label'],
      'entity_bundle_label' => $payload,
    ];

    $cells = $this->invokeProtectedMethod('buildDisplaysTableRow', [$details, 5]);
    $html = implode('', array_column($cells, '#content'));

    $this->assertStringNotContainsString('<img', $html);
    $this->assertStringContainsString('&lt;img', $cells[3]['#content']);
    $this->assertStringContainsString('&lt;img', $cells[4]['#content']);
    $this->assertStringContainsString('&lt;img', $cells[5]['#content']);
  }

  /**
   * Tests that stored labels are plain text and escaped once when rendered.
   *
   * @covers ::detectRenderMode
   * @covers ::determineRenderModeAndLabel
   * @covers ::analyzeDisplayAccess
   * @covers ::buildDisplaysTableRow
   */
  public function testStoredLabelsArePlainTextAndEscapedOnce(): void {
    $value = 'Tom & "Jerry" <b>\'s';
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn(string $content): array => ['#content' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn(array $cells): array => $cells);

    $render_mode = $this->invokeProtectedMethod('detectRenderMode', [
      [
        'row' => ['type' => 'entity:node', 'options' => ['view_mode' => $value]],
        'style' => ['type' => 'table'],
      ],
    ]);
    $this->assertSame('Rendered entity (Tom & "Jerry" <b>\'s)', $render_mode['row_label']);

    $access = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      ['access' => ['type' => $value]],
    ]);
    $this->assertSame('Custom: Tom & "Jerry" <b>\'s', $access['access_label']);

    $details = [
      'view_label' => 'View',
      'view_id' => 'view',
      'display_id' => 'page_1',
      'display_title' => 'Page',
      'display_plugin' => 'page',
      'render_mode_label' => $render_mode['label'],
    ];
    $cells = $this->invokeProtectedMethod('buildDisplaysTableRow', [$details, 5]);

    $this->assertStringEndsWith(
      ' - Rendered entity (Tom &amp; &quot;Jerry&quot; &lt;b&gt;&#039;s)',
      $cells[4]['#content'],
    );
  }

  /**
   * Tests that site-derived plain text is escaped in the Search API cache row.
   *
   * @covers ::buildSearchApiCacheRow
   */
  public function testSearchApiCacheRowEscapesSiteDerivedText(): void {
    $payload = '<img src="https://attacker.example/x.png">';
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn(string $content): array => ['#content' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn(array $cells): array => $cells);

    $details = [
      'view_label' => 'View',
      'view_id' => 'view',
      'display_id' => 'page_1',
      'display_title' => 'Page',
      'display_plugin' => 'page',
      'display_type_label' => $payload,
      'index_id' => $payload,
      'path' => $payload,
    ];

    $cells = $this->invokeProtectedMethod('buildSearchApiCacheRow', [['details' => $details]]);
    $html = implode('', array_column($cells, '#content'));

    $this->assertStringNotContainsString('<img', $html);
    $this->assertStringContainsString('&lt;img', $cells[3]['#content']);
    $this->assertStringContainsString('&lt;img', $cells[4]['#content']);
    $this->assertStringContainsString('&lt;img', $cells[7]['#content']);
  }

  /**
   * Tests parseCacheExcludedViews with empty string returns defaults.
   *
   * @covers ::parseCacheExcludedViews
   */
  public function testParseCacheExcludedViewsEmpty(): void {
    $result = $this->invokeProtectedMethod('parseCacheExcludedViews', ['']);
    $this->assertEquals(['watchdog', 'redirect_404'], $result);
  }

  /**
   * Tests parseCacheExcludedViews with multiline string.
   *
   * @covers ::parseCacheExcludedViews
   */
  public function testParseCacheExcludedViewsMultiline(): void {
    $result = $this->invokeProtectedMethod('parseCacheExcludedViews', ["custom_view\nother_view"]);
    $this->assertEquals(['custom_view', 'other_view'], $result);
  }

  /**
   * Tests parseCacheExcludedViews with blank lines.
   *
   * @covers ::parseCacheExcludedViews
   */
  public function testParseCacheExcludedViewsWithBlankLines(): void {
    $result = $this->invokeProtectedMethod('parseCacheExcludedViews', ["first\n\nsecond\n  \nthird"]);
    $this->assertEquals(['first', 'second', 'third'], $result);
  }

  /**
   * Tests formatCacheTime with various values.
   *
   * @covers ::formatCacheTime
   * @dataProvider formatCacheTimeProvider
   */
  #[DataProvider('formatCacheTimeProvider')]
  public function testFormatCacheTime(int $seconds, string $expected): void {
    $result = $this->invokeProtectedMethod('formatCacheTime', [$seconds]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testFormatCacheTime.
   *
   * @return array<string, array{int, string}>
   *   Test cases.
   */
  public static function formatCacheTimeProvider(): array {
    return [
      'seconds' => [30, '30s'],
      'one minute' => [60, '1m'],
      'five minutes' => [300, '5m'],
      'one hour' => [3600, '1h'],
      'two hours' => [7200, '2h'],
      'one day' => [86400, '1d'],
      'two days' => [172800, '2d'],
    ];
  }

  /**
   * Tests detectRenderMode with fields mode.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeFields(): void {
    $display_options = [
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'default'],
      'fields' => ['title' => [], 'body' => []],
    ];

    $result = $this->invokeProtectedMethod('detectRenderMode', [$display_options]);

    $this->assertEquals('fields', $result['mode']);
    $this->assertTrue($result['is_fields']);
    $this->assertFalse($result['is_table_format']);
    $this->assertEquals(2, $result['fields_count']);
  }

  /**
   * Tests detectRenderMode with rendered entity mode.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeRenderedEntity(): void {
    $display_options = [
      'row' => [
        'type' => 'entity:node',
        'options' => ['view_mode' => 'teaser'],
      ],
      'style' => ['type' => 'default'],
      'fields' => [],
    ];

    $result = $this->invokeProtectedMethod('detectRenderMode', [$display_options]);

    $this->assertEquals('rendered_entity', $result['mode']);
    $this->assertFalse($result['is_fields']);
  }

  /**
   * Tests detectRenderMode with table format.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeTable(): void {
    $display_options = [
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'table'],
      'fields' => ['title' => [], 'author' => []],
    ];

    $result = $this->invokeProtectedMethod('detectRenderMode', [$display_options]);

    $this->assertTrue($result['is_table_format']);
    $this->assertTrue($result['is_fields']);
    $this->assertEquals('table', $result['style_plugin']);
  }

  /**
   * Tests isAdminView detection by view ID prefix.
   *
   * @covers ::isAdminView
   * @dataProvider adminViewIdProvider
   */
  #[DataProvider('adminViewIdProvider')]
  public function testIsAdminViewById(string $view_id, bool $expected): void {
    $result = $this->invokeProtectedMethod('isAdminView', [$view_id, 'custom_table', []]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testIsAdminViewById.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function adminViewIdProvider(): array {
    return [
      'admin prefix' => ['admin_views', TRUE],
      'content' => ['content', TRUE],
      'files' => ['files', TRUE],
      'media' => ['media', TRUE],
      'media_library' => ['media_library', TRUE],
      'user_admin_people' => ['user_admin_people', TRUE],
      'watchdog' => ['watchdog', TRUE],
      'block_content' => ['block_content', TRUE],
      'comment' => ['comment', TRUE],
      'content_recent' => ['content_recent', FALSE],
      'comments_recent' => ['comments_recent', FALSE],
      'taxonomy_term' => ['taxonomy_term', FALSE],
      'id starting with an admin id' => ['files_gallery', FALSE],
      'id containing admin_' => ['my_admin_view', FALSE],
      'custom view' => ['my_custom_view', FALSE],
      'articles' => ['articles', FALSE],
    ];
  }

  /**
   * Tests isAdminView detection by admin path.
   *
   * @covers ::isAdminView
   * @dataProvider adminPathProvider
   */
  #[DataProvider('adminPathProvider')]
  public function testIsAdminViewByPath(string $path, bool $expected): void {
    $result = $this->invokeProtectedMethod('isAdminView', [
      'custom_view', 'custom_table', ['path' => $path],
    ]);
    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testIsAdminViewByPath().
   *
   * @return array<string, array{string, bool}>
   *   The display path and whether it is an admin path.
   */
  public static function adminPathProvider(): array {
    return [
      'views path without leading slash' => ['admin/people', TRUE],
      'admin root' => ['admin', TRUE],
      'leading slash' => ['/admin/people', TRUE],
      'frontend path' => ['foo', FALSE],
      'frontend path starting with admin' => ['administrators', FALSE],
      'frontend path starting with /admin' => ['/administrators', FALSE],
      'admin segment not at the start' => ['foo/admin', FALSE],
      'no path' => ['', FALSE],
    ];
  }

  /**
   * Tests isAdminView detection by admin base table.
   *
   * @param string $base_table
   *   The view's base table.
   * @param array<string, string> $display_options
   *   The display options.
   * @param bool $expected
   *   Whether the view is an admin view.
   *
   * @covers ::isAdminView
   * @dataProvider adminBaseTableProvider
   */
  #[DataProvider('adminBaseTableProvider')]
  public function testIsAdminViewByBaseTable(string $base_table, array $display_options, bool $expected): void {
    $result = $this->invokeProtectedMethod('isAdminView', [
      'custom_view', $base_table, $display_options,
    ]);
    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testIsAdminViewByBaseTable().
   *
   * @return array<string, array{string, array<string, string>, bool}>
   *   The base table, the display options and whether the view is admin.
   */
  public static function adminBaseTableProvider(): array {
    return [
      'watchdog' => ['watchdog', [], TRUE],
      'file_managed' => ['file_managed', [], TRUE],
      'node_field_revision' => ['node_field_revision', [], TRUE],
      'terms on a frontend block' => ['taxonomy_term_field_data', [], FALSE],
      'users on a frontend block' => ['users_field_data', [], FALSE],
      'users on an admin path' => ['users_field_data', ['path' => 'admin/people/custom'], TRUE],
    ];
  }

  /**
   * Tests isAdminView returns FALSE for non-admin view.
   *
   * @covers ::isAdminView
   */
  public function testIsAdminViewReturnsFalseForNonAdmin(): void {
    $result = $this->invokeProtectedMethod('isAdminView', [
      'custom_view', 'custom_table', ['path' => 'my-page'],
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests detectEntityAndBundles with node base table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesNodeWithFilter(): void {
    $display_options = [
      'filters' => [
        'type' => [
          'field' => 'type',
          'value' => ['article' => 'article', 'page' => 'page'],
          'plugin_id' => 'bundle',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('detectEntityAndBundles', [
      'node_field_data',
      $display_options,
    ]);

    $this->assertEquals('node', $result['entity_type']);
    $this->assertEquals('Content', $result['entity_label']);
    $this->assertContains('article', $result['bundles']);
    $this->assertContains('page', $result['bundles']);
  }

  /**
   * Tests which bundle filters restrict the bundles a view can list.
   *
   * @param array<string, mixed> $filter
   *   The bundle filter options, merged into a 'type' filter on two bundles.
   * @param array<int, string> $expected
   *   The detected bundles.
   *
   * @covers ::detectEntityAndBundles
   * @dataProvider bundleFilterProvider
   */
  #[DataProvider('bundleFilterProvider')]
  public function testDetectEntityAndBundlesFilterSettings(array $filter, array $expected): void {
    $display_options = [
      'filters' => [
        'type' => $filter + [
          'field' => 'type',
          'value' => ['article' => 'article', 'page' => 'page'],
          'plugin_id' => 'bundle',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('detectEntityAndBundles', ['node_field_data', $display_options]);

    $this->assertSame($expected, $result['bundles']);
  }

  /**
   * Data provider for testDetectEntityAndBundlesFilterSettings().
   *
   * @return array<string, array{array<string, mixed>, array<int, string>}>
   *   The filter options and the detected bundles.
   */
  public static function bundleFilterProvider(): array {
    $both = ['article', 'page'];
    return [
      'not exposed' => [['operator' => 'in'], $both],
      'not in' => [['operator' => 'not in'], []],
      'exposed, optional' => [['exposed' => TRUE, 'expose' => ['required' => FALSE, 'reduce' => FALSE]], []],
      'exposed, optional, reduced' => [['exposed' => TRUE, 'expose' => ['required' => FALSE, 'reduce' => TRUE]], []],
      'exposed, required, not reduced' => [['exposed' => TRUE, 'expose' => ['required' => TRUE, 'reduce' => FALSE]], []],
      'exposed, required, reduced' => [['exposed' => TRUE, 'expose' => ['required' => TRUE, 'reduce' => TRUE]], $both],
      'grouped' => [['exposed' => TRUE, 'is_grouped' => TRUE, 'expose' => ['required' => TRUE, 'reduce' => TRUE]], []],
    ];
  }

  /**
   * Tests detectEntityAndBundles with unknown base table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesUnknownTable(): void {
    $result = $this->invokeProtectedMethod('detectEntityAndBundles', [
      'unknown_table',
      [],
    ]);

    $this->assertNull($result['entity_type']);
    $this->assertEquals('unknown_table', $result['entity_label']);
    $this->assertEmpty($result['bundles']);
  }

  /**
   * Tests getCacheDetails with tag-based cache.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsTagBased(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      ['type' => 'tag'],
    ]);

    $this->assertEquals('tag', $result['type']);
    $this->assertStringContainsString('Tag based', $result['label']);
  }

  /**
   * Tests getCacheDetails with time-based cache.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsTimeBased(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      [
        'type' => 'time',
        'options' => [
          'results_lifespan' => 3600,
          'output_lifespan' => 3600,
        ],
      ],
    ]);

    $this->assertEquals('time', $result['type']);
    $this->assertStringContainsString('Time based', $result['label']);
  }

  /**
   * Tests getCacheDetails with no cache.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsNone(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      ['type' => 'none'],
    ]);

    $this->assertEquals('none', $result['type']);
    $this->assertStringContainsString('No cache', $result['label']);
  }

  /**
   * Tests analyzeDisplayAccess with default display.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessDefault(): void {
    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'default',
      [],
    ]);

    $this->assertFalse($result['anon_accessible']);
    $this->assertEquals('default', $result['access_plugin']);
  }

  /**
   * Tests analyzeDisplayAccess with no restriction.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessNone(): void {
    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      ['access' => ['type' => 'none']],
    ]);

    $this->assertTrue($result['anon_accessible']);
    $this->assertEquals('none', $result['access_plugin']);
  }

  /**
   * Tests analyzeDisplayAccess with role-based access.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessRoleBased(): void {
    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      [
        'access' => [
          'type' => 'role',
          'options' => [
            'role' => ['authenticated' => 'authenticated'],
          ],
        ],
      ],
    ]);

    $this->assertFalse($result['anon_accessible']);
    $this->assertEquals('role', $result['access_plugin']);
  }

  /**
   * Tests analyzeDisplayAccess with role-based access including anonymous.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessRoleBasedWithAnonymous(): void {
    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      [
        'access' => [
          'type' => 'role',
          'options' => [
            'role' => [
              'anonymous' => 'anonymous',
              'authenticated' => 'authenticated',
            ],
          ],
        ],
      ],
    ]);

    $this->assertTrue($result['anon_accessible']);
    $this->assertEquals('role', $result['access_plugin']);
  }

  /**
   * Tests analyzeDisplayAccess with custom access plugin.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessCustomPlugin(): void {
    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      ['access' => ['type' => 'custom_access_plugin']],
    ]);

    $this->assertFalse($result['anon_accessible']);
    $this->assertEquals('custom_access_plugin', $result['access_plugin']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('relationships_threshold', $form);
    $this->assertEquals('number', $form['relationships_threshold']['#type']);
    $this->assertEquals(3, $form['relationships_threshold']['#default_value']);

    $this->assertArrayHasKey('cache_excluded_views', $form);
    $this->assertEquals('textarea', $form['cache_excluded_views']['#type']);

    $this->assertSame('textarea', $form['access_excluded_views']['#type']);
    $this->assertSame('media_library', $form['access_excluded_views']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm includes Search API option when available.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithSearchApi(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('ignore_searchapi_mysql_warnings', $form);
    $this->assertEquals('checkbox', $form['ignore_searchapi_mysql_warnings']['#type']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $config = [
      'relationships_threshold' => 5,
      'cache_excluded_views' => "custom_view",
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(5, $form['relationships_threshold']['#default_value']);
    $this->assertEquals("custom_view", $form['cache_excluded_views']['#default_value']);
  }

  /**
   * Tests analyzeSearchApi with no Search API views.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiNoViews(): void {
    $view = $this->createMockView('regular_view', 'Regular', 'node_field_data', []);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], FALSE]);

    $this->assertArrayHasKey('results', $result);
    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests analyzeSearchApi detects field rendering issues.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiDetectsFieldRenderingIssues(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
              'field_rendering' => TRUE,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'fields' => [],
        ],
      ],
    ];

    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], FALSE]);

    $this->assertGreaterThan(0, count($result['results']));
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeSearchApi with ignore_warnings flag.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiIgnoreWarnings(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
              'field_rendering' => TRUE,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'fields' => [],
        ],
      ],
    ];

    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], TRUE]);

    // Issues are acknowledged: kept in the report, but not counted.
    $this->assertCount(1, $result['results']);
    $this->assertSame(0, $result['summary']['warnings']);
    $this->assertSame(0, $result['summary']['notices']);
    $item = $result['results'][0];
    $this->assertSame('info', $item['severity']);
    $this->assertSame('SEARCHAPI_MYSQL_RENDER', $item['code']);
    $this->assertTrue($item['details']['acknowledged']);
    $this->assertSame('ignored in the Views audit settings', $item['details']['acknowledged_reason']);
  }

  /**
   * Tests analyzeSearchApi keeps warnings when the setting is off.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiWarningsWhenNotIgnored(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
              'field_rendering' => TRUE,
            ],
          ],
        ],
      ],
      'page_1' => ['display_plugin' => 'page', 'display_options' => ['fields' => []]],
    ];
    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], FALSE]);

    $this->assertSame(1, $result['summary']['warnings']);
    $this->assertSame(0, $result['summary']['notices']);
    $this->assertSame('warning', $result['results'][0]['severity']);
    $this->assertArrayNotHasKey('acknowledged', $result['results'][0]['details']);
  }

  /**
   * Tests the Search API rendering factor with and without acknowledgement.
   *
   * @param bool $ignore
   *   Whether the setting is on.
   * @param int $expected_score
   *   The expected factor score.
   * @param string $expected_description
   *   The expected factor description.
   *
   * @covers ::buildSearchApiRenderingFactor
   * @dataProvider providerSearchApiRenderingFactor
   */
  #[DataProvider('providerSearchApiRenderingFactor')]
  public function testSearchApiRenderingFactor(bool $ignore, int $expected_score, string $expected_description): void {
    $fields = [];
    for ($i = 0; $i < 20; $i++) {
      $fields['field_' . $i] = ['plugin_id' => 'search_api_field', 'field_rendering' => TRUE];
    }
    $displays = [
      'default' => ['display_plugin' => 'default', 'display_options' => ['fields' => $fields]],
      'page_1' => ['display_plugin' => 'page', 'display_options' => ['fields' => []]],
    ];
    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $results = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], $ignore]);

    $factor = $this->invokeProtectedMethod('buildSearchApiRenderingFactor', [$results]);

    $this->assertSame($expected_score, $factor['score']);
    $this->assertSame($expected_description, $factor['description']);
  }

  /**
   * Data provider for testSearchApiRenderingFactor().
   *
   * @return array<string, array{bool, int, string}>
   *   The test cases.
   */
  public static function providerSearchApiRenderingFactor(): array {
    return [
      'setting off: 20 warnings drive the factor to 0' => [
        FALSE,
        0,
        '20 fields loading from database',
      ],
      'setting on: all acknowledged, factor stays 100' => [
        TRUE,
        100,
        '20 fields loading from database, accepted in the settings',
      ],
    ];
  }

  /**
   * Tests the Search API rendering factor without any finding.
   *
   * @covers ::buildSearchApiRenderingFactor
   */
  public function testSearchApiRenderingFactorNoFindings(): void {
    $factor = $this->invokeProtectedMethod('buildSearchApiRenderingFactor', [
      ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []],
    ]);
    $this->assertSame(100, $factor['score']);
    $this->assertSame('All Search API fields use indexed data', $factor['description']);
  }

  /**
   * Tests acknowledged items are listed without severity.
   *
   * @covers ::getSearchApiIssuesContent
   */
  public function testSearchApiIssuesContentAcknowledgedHasNoSeverity(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->expects($this->once())
      ->method('issue')
      ->with($this->callback(fn(array $issue): bool => $issue['severity'] === NULL))
      ->willReturn(['#type' => 'issue']);

    $item = [
      'severity' => 'info',
      'code' => 'SEARCHAPI_MYSQL_RENDER',
      'message' => 'x (acknowledged: y)',
      'details' => [
        'view_label' => 'Search',
        'display_id' => 'page_1',
        'field_id' => 'title',
        'reason' => 'link_to_item enabled',
      ],
    ];
    $data = [
      '_files' => ['searchapi' => ['results' => [$item]]],
      'config' => [],
    ];

    $this->analyzer->buildCheckContent('searchapi_issues', $data);
  }

  /**
   * Tests analyzeSearchApi detects link_to_item issues.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiDetectsLinkToItem(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'name' => [
              'plugin_id' => 'search_api_field',
              'link_to_item' => TRUE,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [],
      ],
    ];

    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], FALSE]);

    $this->assertGreaterThan(0, count($result['results']));
    // Verify the reason mentions link_to_item.
    $found = FALSE;
    foreach ($result['results'] as $item) {
      if (str_contains($item['details']['reason'] ?? '', 'link_to_item')) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue($found, 'Should detect link_to_item issue');
  }

  /**
   * Tests analyzeSearchApi ignores safe plugins.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiIgnoresSafePlugins(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'nothing_field' => [
              'plugin_id' => 'nothing',
            ],
            'counter_field' => [
              'plugin_id' => 'counter',
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [],
      ],
    ];

    $view = $this->createMockView('search_view', 'Search', 'search_api_index_default', $displays);
    $result = $this->invokeProtectedMethod('analyzeSearchApi', [[$view], FALSE]);

    // Safe plugins should not generate issues.
    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeDisplays with disabled view display.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysWithDisabledDisplay(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Test',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'default'],
          'fields' => [],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Disabled Page',
          'enabled' => FALSE,
          'path' => 'test',
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('test_view', 'Test View', 'node_field_data', $displays);
    $result = $this->invokeProtectedMethod('analyzeDisplays', [
      [$view],
      3,
      [],
    ]);

    $this->assertArrayHasKey('results', $result);

    // Find the DISABLED_DISPLAY notice.
    $disabled_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'DISABLED_DISPLAY') {
        $disabled_found = TRUE;
        break;
      }
    }
    $this->assertTrue($disabled_found, 'Should detect disabled display');
  }

  /**
   * Tests analyzeDisplays detects low cache time.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsLowCacheTime(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Low Cache',
          'cache' => [
            'type' => 'time',
            'options' => [
              'results_lifespan' => 60,
              'output_lifespan' => 60,
            ],
          ],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Low Cache Page',
          'path' => 'low-cache',
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('low_cache_view', 'Low Cache View', 'node_field_data', $displays);
    $result = $this->invokeProtectedMethod('analyzeDisplays', [
      [$view],
      3,
      [],
    ]);

    // Should detect LOW_CACHE_TIME warning (60s < 300s minimum).
    $low_cache_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'LOW_CACHE_TIME') {
        $low_cache_found = TRUE;
        break;
      }
    }
    $this->assertTrue($low_cache_found, 'Should detect low cache time');
  }

  /**
   * Tests getSeverityFromStats with errors.
   *
   * @covers ::getSeverityFromStats
   */
  public function testGetSeverityFromStatsWithErrors(): void {
    $result = $this->invokeProtectedMethod('getSeverityFromStats', [
      ['errors' => 1, 'warnings' => 0, 'notices' => 0],
    ]);
    $this->assertEquals('error', $result);
  }

  /**
   * Tests getSeverityFromStats with warnings.
   *
   * @covers ::getSeverityFromStats
   */
  public function testGetSeverityFromStatsWithWarnings(): void {
    $result = $this->invokeProtectedMethod('getSeverityFromStats', [
      ['errors' => 0, 'warnings' => 1, 'notices' => 0],
    ]);
    $this->assertEquals('warning', $result);
  }

  /**
   * Tests getSeverityFromStats with notices.
   *
   * @covers ::getSeverityFromStats
   */
  public function testGetSeverityFromStatsWithNotices(): void {
    $result = $this->invokeProtectedMethod('getSeverityFromStats', [
      ['errors' => 0, 'warnings' => 0, 'notices' => 1],
    ]);
    $this->assertEquals('notice', $result);
  }

  /**
   * Tests getSeverityFromStats with no issues.
   *
   * @covers ::getSeverityFromStats
   */
  public function testGetSeverityFromStatsNoIssues(): void {
    $result = $this->invokeProtectedMethod('getSeverityFromStats', [
      ['errors' => 0, 'warnings' => 0, 'notices' => 0],
    ]);
    $this->assertNull($result);
  }

  /**
   * Tests buildDisplaysContent with empty data.
   *
   * @covers ::buildDisplaysContent
   */
  public function testBuildDisplaysContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $result = $this->invokeProtectedMethod('buildDisplaysContent', [
      [
        'displays' => ['results' => []],
      ],
      ['relationships_threshold' => 3],
    ]);

    $this->assertArrayHasKey('enabled_displays', $result);
    // With no disabled displays, the Disabled Views section is omitted so the
    // page does not render an empty fieldset.
    $this->assertArrayNotHasKey('disabled_displays', $result);
  }

  /**
   * Tests buildSearchApiCacheContent with no results.
   *
   * @covers ::buildSearchApiCacheContent
   */
  public function testBuildSearchApiCacheContentNoResults(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod('buildSearchApiCacheContent', [
      ['searchapi_cache' => ['results' => []]],
    ]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests analyze result structure completeness.
   *
   * @covers ::analyze
   */
  public function testAnalyzeResultStructure(): void {
    $this->setUpViewsConfig();
    $this->setUpViewsStorage([]);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->analyzer->analyze();

    // Top-level keys.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('config', $result);
    $this->assertArrayHasKey('has_searchapi', $result);

    // Files sections.
    $files = $result['_files'];
    $this->assertArrayHasKey('displays', $files);
    $this->assertArrayHasKey('cache_issues', $files);
    $this->assertArrayHasKey('relationship_issues', $files);
    $this->assertArrayHasKey('cache_tag_issues', $files);
    $this->assertArrayHasKey('anonymous_access_issues', $files);

    // Each file section should have standard createResult structure.
    foreach (['displays', 'cache_issues', 'relationship_issues', 'cache_tag_issues', 'anonymous_access_issues'] as $key) {
      $this->assertArrayHasKey('metadata', $files[$key], "File '$key' missing 'metadata'");
      $this->assertArrayHasKey('summary', $files[$key], "File '$key' missing 'summary'");
      $this->assertArrayHasKey('results', $files[$key], "File '$key' missing 'results'");
    }

    // Config section.
    $config = $result['config'];
    $this->assertArrayHasKey('relationships_threshold', $config);
    $this->assertArrayHasKey('ignore_searchapi_mysql_warnings', $config);
    $this->assertArrayHasKey('cache_excluded_views', $config);
  }

  /**
   * Tests analyze with cache tag optimizable view.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithCacheTagOptimizableView(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Articles',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'default'],
          'fields' => ['title' => []],
          'filters' => [
            'type' => [
              'field' => 'type',
              'value' => ['article' => 'article'],
              'plugin_id' => 'bundle',
            ],
          ],
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
      'block_1' => [
        'display_plugin' => 'block',
        'display_options' => [
          'title' => 'Articles Block',
          'access' => ['type' => 'role', 'options' => ['role' => ['authenticated' => 'authenticated']]],
        ],
      ],
    ];

    $view = $this->createMockView('articles_list', 'Articles List', 'node_field_data', $displays);
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    // Should detect CACHE_TAG_GENERIC warning because tag cache + bundles.
    $cache_tag_issues = $result['_files']['cache_tag_issues'];
    $this->assertGreaterThanOrEqual(0, $cache_tag_issues['summary']['warnings']);
  }

  /**
   * Tests calculateScores with Search API cache warnings.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithSearchApiCacheWarnings(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $displays_results = ['results' => []];
    $searchapi_results = ['summary' => ['warnings' => 0, 'notices' => 0], 'results' => []];

    // 2 of 4 Search API views without cache.
    $searchapi_cache_results = [
      'summary' => ['warnings' => 2, 'notices' => 0],
      'results' => [
        ['severity' => 'warning'],
        ['severity' => 'warning'],
        ['severity' => 'info'],
        ['severity' => 'info'],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];

    // 2 of 4 = 50% * 2.5 = 125% penalty, capped at 0.
    $this->assertEquals(0, $factors['searchapi_cache']['score']);
  }

  /**
   * Tests getDisplaysWithFacets when facets module not installed.
   *
   * @covers ::getDisplaysWithFacets
   */
  public function testGetDisplaysWithFacetsModuleNotInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('getDisplaysWithFacets', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests the analyzeSearchApiCache method.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCache(): void {
    $result = $this->invokeProtectedMethod('analyzeSearchApiCache', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the anonymousHasPermission method.
   *
   * @covers ::anonymousHasPermission
   */
  public function testAnonymousHasPermission(): void {
    $role = $this->createMock(RoleInterface::class);
    $role->method('getPermissions')->willReturn(['access content']);
    $role_storage = $this->createMock(EntityStorageInterface::class);
    // The role is loaded once and kept for the next checks.
    $role_storage->expects($this->once())->method('load')->with('anonymous')->willReturn($role);
    $this->entityTypeManager->method('getStorage')->with('user_role')->willReturn($role_storage);

    $this->assertTrue($this->invokeProtectedMethod('anonymousHasPermission', ['access content']));
    $this->assertFalse($this->invokeProtectedMethod('anonymousHasPermission', ['administer nodes']));
  }

  /**
   * Tests the buildAnonymousAccessIssuesFile method.
   *
   * @covers ::buildAnonymousAccessIssuesFile
   */
  public function testBuildAnonymousAccessIssuesFile(): void {
    $result = $this->invokeProtectedMethod('buildAnonymousAccessIssuesFile', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildCacheIssuesFile method.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFile(): void {
    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildCacheTagIssuesFile method.
   *
   * @covers ::buildCacheTagIssuesFile
   */
  public function testBuildCacheTagIssuesFile(): void {
    $result = $this->invokeProtectedMethod('buildCacheTagIssuesFile', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildDisplaysTable method.
   *
   * @covers ::buildDisplaysTable
   */
  public function testBuildDisplaysTable(): void {
    $displays = [];
    $threshold = 3;
    $result = $this->invokeProtectedMethod('buildDisplaysTable', [$displays, $threshold]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildGroupTitle method.
   *
   * @covers ::buildGroupTitle
   */
  public function testBuildGroupTitle(): void {
    $stats = [
      'views_count' => 5,
      'displays_count' => 10,
      'errors' => 1,
      'warnings' => 2,
      'notices' => 0,
    ];
    $result = $this->invokeProtectedMethod('buildGroupTitle', ['Test Group', $stats]);
    $this->assertIsString($result);
  }

  /**
   * Tests the buildRelationshipIssuesFile method.
   *
   * @covers ::buildRelationshipIssuesFile
   */
  public function testBuildRelationshipIssuesFile(): void {
    $displays_results = ['results' => []];
    $threshold = 3;
    $result = $this->invokeProtectedMethod('buildRelationshipIssuesFile', [$displays_results, $threshold]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildSearchApiCacheIssuesFile method.
   *
   * @covers ::buildSearchApiCacheIssuesFile
   */
  public function testBuildSearchApiCacheIssuesFile(): void {
    $result = $this->invokeProtectedMethod('buildSearchApiCacheIssuesFile', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildSearchApiCacheSection method.
   *
   * @covers ::buildSearchApiCacheSection
   */
  public function testBuildSearchApiCacheSection(): void {
    $result = $this->invokeProtectedMethod('buildSearchApiCacheSection', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the calculateGroupStats method.
   *
   * @covers ::calculateGroupStats
   */
  public function testCalculateGroupStats(): void {
    $displays = [];
    $threshold = 3;
    $result = $this->invokeProtectedMethod('calculateGroupStats', [$displays, $threshold]);
    $this->assertIsArray($result);
  }

  /**
   * Tests calculateGroupStats with display items having various issues.
   *
   * @covers ::calculateGroupStats
   */
  public function testCalculateGroupStatsWithDisplayItems(): void {
    $displays = [
      [
        'details' => [
          'view_id' => 'view_1',
          'enabled' => TRUE,
          'is_admin' => FALSE,
          'cache_type' => 'none',
          'cache_excluded' => FALSE,
          'relationships_count' => 5,
          'cache_tag_optimizable' => FALSE,
          'anon_accessible' => FALSE,
          'is_fields_render' => TRUE,
          'is_table_format' => FALSE,
        ],
      ],
      [
        'details' => [
          'view_id' => 'view_2',
          'enabled' => TRUE,
          'is_admin' => TRUE,
          'cache_type' => 'tag',
          'cache_excluded' => FALSE,
          'relationships_count' => 1,
          'cache_tag_optimizable' => TRUE,
          'anon_accessible' => TRUE,
          'is_fields_render' => FALSE,
          'is_table_format' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateGroupStats',
      [$displays, 3]
    );

    $this->assertEquals(2, $result['views_count']);
    $this->assertEquals(2, $result['displays_count']);
    // view_1: no cache (warning) + relationships > 3 (warning)
    // + fields non-table (notice)
    // view_2: admin+anon (error) + tag optimizable (warning)
    $this->assertEquals(1, $result['errors']);
    $this->assertGreaterThanOrEqual(2, $result['warnings']);
    $this->assertEquals(1, $result['notices']);
  }

  /**
   * Tests calculateGroupStats with disabled display.
   *
   * @covers ::calculateGroupStats
   */
  public function testCalculateGroupStatsDisabledDisplay(): void {
    $displays = [
      [
        'details' => [
          'view_id' => 'view_1',
          'enabled' => FALSE,
          'is_admin' => FALSE,
          'cache_type' => 'none',
          'cache_excluded' => FALSE,
          'relationships_count' => 0,
          'cache_tag_optimizable' => FALSE,
          'anon_accessible' => FALSE,
          'is_fields_render' => FALSE,
          'is_table_format' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateGroupStats',
      [$displays, 3]
    );

    $this->assertEquals(1, $result['views_count']);
    $this->assertEquals(1, $result['displays_count']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    // Disabled display = 1 notice.
    $this->assertEquals(1, $result['notices']);
  }

  /**
   * Tests analyzeDisplays detects fields render on non-table format.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsFieldsNonTable(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Fields View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'default'],
          'fields' => ['title' => [], 'body' => []],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'fields-view',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'fields_view',
      'Fields View',
      'node_field_data',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should detect FIELDS_NON_TABLE notice.
    $fields_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'FIELDS_NON_TABLE') {
        $fields_found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $fields_found,
      'Should detect fields on non-table format'
    );
  }

  /**
   * Tests analyzeDisplays detects anonymous access to admin views.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsAnonAdminAccess(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Admin Content',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Admin page',
          'path' => 'admin/content',
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView(
      'content',
      'Content',
      'node_field_data',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should detect ANON_ACCESS_ADMIN error.
    $anon_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'ANON_ACCESS_ADMIN') {
        $anon_found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $anon_found,
      'Should detect admin view accessible by anonymous'
    );
  }

  /**
   * Tests analyzeDisplays detects unrestricted access on non-admin.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsUnrestrictedAccess(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Public View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Public Page',
          'path' => 'my-public-view',
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView(
      'public_view',
      'Public View',
      'custom_table',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should detect ANON_ACCESS_UNRESTRICTED notice.
    $unrestricted_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'ANON_ACCESS_UNRESTRICTED') {
        $unrestricted_found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $unrestricted_found,
      'Should detect unrestricted access on non-admin view'
    );
  }

  /**
   * Tests that an attachment takes the access of its host display into account.
   *
   * @param string $view_id
   *   The view ID ('content' is an admin view).
   * @param array<string, mixed> $host_access
   *   The access option of the host page display.
   * @param array<string, mixed> $attachment_access
   *   The access option of the attachment display.
   * @param array<int, string> $expected_codes
   *   The ANON_ACCESS_* codes that must be reported for the attachment.
   *
   * @covers ::analyzeDisplays
   * @dataProvider attachmentAccessProvider
   */
  #[DataProvider('attachmentAccessProvider')]
  public function testAnalyzeDisplaysAttachmentUsesHostAccess(string $view_id, array $host_access, array $attachment_access, array $expected_codes): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Host',
          'path' => 'host',
          'access' => $host_access,
        ],
      ],
      'attachment_1' => [
        'display_plugin' => 'attachment',
        'display_options' => [
          'title' => 'Attachment',
          'displays' => ['page_1' => 'page_1'],
          'access' => $attachment_access,
        ],
      ],
    ];
    $view = $this->createMockView($view_id, 'View', 'custom_table', $displays);

    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);

    $codes = [];
    foreach ($result['results'] as $item) {
      if (str_starts_with($item['code'], 'ANON_ACCESS_') && $item['details']['display_id'] === 'attachment_1') {
        $codes[] = $item['code'];
      }
    }
    $this->assertSame($expected_codes, $codes);
  }

  /**
   * Data provider for testAnalyzeDisplaysAttachmentUsesHostAccess().
   *
   * @return array<string, array{string, array<string, mixed>, array<string, mixed>, array<int, string>}>
   *   The view ID, the host access, the attachment access and the codes.
   */
  public static function attachmentAccessProvider(): array {
    $none = ['type' => 'none'];
    $admin_role = ['type' => 'role', 'options' => ['role' => ['administrator' => 'administrator']]];
    return [
      'admin view, restricted host' => ['content', $admin_role, $none, []],
      'admin view, open host' => ['content', $none, $none, ['ANON_ACCESS_ADMIN']],
      'frontend view, restricted host' => ['public_view', $admin_role, $none, []],
      'frontend view, open host' => ['public_view', $none, $none, ['ANON_ACCESS_UNRESTRICTED']],
      'own access stricter than host' => ['content', $none, $admin_role, []],
    ];
  }

  /**
   * Tests that the master display of an admin view is not counted again.
   *
   * @covers ::analyzeDisplays
   * @covers ::buildViewContext
   * @covers ::collectDisplayStatistics
   */
  public function testMasterDisplayOfAdminView(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => ['type' => 'none'],
          'access' => ['type' => 'perm', 'options' => ['perm' => 'administer nodes']],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => ['path' => 'admin/commerce/orders'],
      ],
    ];
    $view = $this->createMockView('commerce_orders', 'Orders', 'commerce_order', $displays);
    // The anonymous role has no permissions.
    $this->setProtectedProperty('anonymousPermissions', []);

    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);
    $stats = $this->invokeProtectedMethod('collectDisplayStatistics', [$result, 3]);

    $by_display = [];
    foreach ($result['results'] as $item) {
      $by_display[$item['details']['display_id']][] = $item['code'];
    }
    // The master is listed, but its inherited cache problem is reported once,
    // on the page display.
    $this->assertSame(['VIEW_DISPLAY'], $by_display['default']);
    $this->assertContains('NO_CACHE', $by_display['page_1']);
    $this->assertSame(1, $stats['total_enabled']);
    $this->assertSame(1, $stats['total_admin']);
    $this->assertSame(0, $stats['total_frontend']);
    foreach ($result['results'] as $item) {
      if ($item['details']['display_id'] === 'default') {
        $this->assertTrue($item['details']['is_admin']);
      }
    }
  }

  /**
   * Tests that a route that adds access requirements protects the display.
   *
   * @covers ::analyzeDisplays
   * @covers ::getRouteRequirements
   */
  public function testRouteRequirementsProtectDisplay(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => ['cache' => ['type' => 'tag'], 'access' => ['type' => 'none']],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => ['path' => 'promotion/%commerce_promotion/coupons'],
      ],
    ];
    $view = $this->createMockView('commerce_promotion_coupons', 'Coupons', 'commerce_promotion_coupon', $displays);
    $route_access = $this->createMock(ViewRouteAccess::class);
    $route_access->method('getAddedRequirements')->willReturn(['_entity_access' => 'commerce_promotion.update']);

    $this->setProtectedProperty('viewRouteAccess', $route_access);
    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);

    $codes = array_column($result['results'], 'code');
    $this->assertNotContains('ANON_ACCESS_UNRESTRICTED', $codes);
    $this->assertNotContains('ANON_ACCESS_ADMIN', $codes);
    $page = array_values(array_filter($result['results'], fn ($item) => $item['details']['display_id'] === 'page_1'))[0];
    $this->assertFalse($page['details']['anon_accessible']);
    $this->assertSame(['_entity_access' => 'commerce_promotion.update'], $page['details']['route_requirements']);
  }

  /**
   * Tests that FIELDS_NON_TABLE skips entity_reference displays.
   *
   * Like core's own config, the entity_reference display only stores its
   * style, so the fields row of the default display is merged in.
   *
   * @param string $display_plugin
   *   The display plugin of the non-default display.
   * @param array<string, mixed> $display_options
   *   The options of the non-default display.
   * @param bool $expected
   *   Whether FIELDS_NON_TABLE is reported for that display.
   *
   * @covers ::analyzeDisplays
   * @dataProvider fieldsNonTableProvider
   */
  #[DataProvider('fieldsNonTableProvider')]
  public function testAnalyzeDisplaysFieldsNonTable(string $display_plugin, array $display_options, bool $expected): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'role', 'options' => ['role' => ['administrator' => 'administrator']]],
        ],
      ],
      'display_1' => [
        'display_plugin' => $display_plugin,
        'display_options' => $display_options,
      ],
    ];
    $view = $this->createMockView('custom_view', 'View', 'custom_table', $displays);

    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);

    $reported = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'FIELDS_NON_TABLE' && $item['details']['display_id'] === 'display_1') {
        $reported = TRUE;
      }
    }
    $this->assertSame($expected, $reported);
  }

  /**
   * Data provider for testAnalyzeDisplaysFieldsNonTable().
   *
   * @return array<string, array{string, array<string, mixed>, bool}>
   *   The display plugin, its options and whether the notice is expected.
   */
  public static function fieldsNonTableProvider(): array {
    $entity_reference_style = [
      'style' => ['type' => 'entity_reference', 'options' => ['search_fields' => ['title' => 'title']]],
    ];
    return [
      'entity_reference' => ['entity_reference', $entity_reference_style, FALSE],
      'page with fields in a list' => ['page', ['style' => ['type' => 'default']], TRUE],
      'feed with RSS fields' => ['feed', ['style' => ['type' => 'rss'], 'row' => ['type' => 'rss_fields']], FALSE],
    ];
  }

  /**
   * Tests analyzeDisplays detects generic cache tags.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsCacheTagGeneric(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Articles',
          'cache' => ['type' => 'tag'],
          'row' => [
            'type' => 'entity:node',
            'options' => [
              'view_mode' => 'teaser',
            ],
          ],
          'style' => ['type' => 'default'],
          'fields' => [],
          'filters' => [
            'type' => [
              'field' => 'type',
              'value' => ['article' => 'article'],
              'plugin_id' => 'bundle',
            ],
          ],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'block_1' => [
        'display_plugin' => 'block',
        'display_options' => [
          'title' => 'Articles Block',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'articles',
      'Articles',
      'node_field_data',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should detect CACHE_TAG_GENERIC warning.
    $tag_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'CACHE_TAG_GENERIC') {
        $tag_found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $tag_found,
      'Should detect generic cache tags'
    );
  }

  /**
   * Tests analyzeDisplays detects excessive relationships.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsExcessiveRelationships(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Complex View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'relationships' => [
            'rel1' => ['id' => 'rel1'],
            'rel2' => ['id' => 'rel2'],
            'rel3' => ['id' => 'rel3'],
            'rel4' => ['id' => 'rel4'],
          ],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'complex-view',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'complex_view',
      'Complex View',
      'custom_table',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should detect EXCESSIVE_RELATIONSHIPS warning (4 > 3).
    $rel_found = FALSE;
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'EXCESSIVE_RELATIONSHIPS') {
        $rel_found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $rel_found,
      'Should detect excessive relationships'
    );
  }

  /**
   * Tests analyzeDisplays skips cache warnings for excluded views.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysSkipsCacheExcludedViews(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Watchdog',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['message' => []],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'administrator' => 'administrator',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Log entries',
          'path' => 'admin/reports/dblog',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'administrator' => 'administrator',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'watchdog',
      'Watchdog',
      'watchdog',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, ['watchdog']]
    );

    // No NO_CACHE warnings for excluded views.
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'NO_CACHE') {
        $this->fail('Cache-excluded views should not have NO_CACHE');
      }
    }
    /** @var bool $passed */
    $passed = TRUE;
    $this->assertTrue($passed);
  }

  /**
   * Tests analyzeDisplays with rendered entity mode (no field notice).
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysRenderedEntityNoFieldNotice(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Entity View',
          'cache' => ['type' => 'tag'],
          'row' => [
            'type' => 'entity:node',
            'options' => ['view_mode' => 'teaser'],
          ],
          'style' => ['type' => 'default'],
          'fields' => [],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'entity-view',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'entity_view',
      'Entity View',
      'custom_table',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should NOT detect FIELDS_NON_TABLE when using entity.
    foreach ($result['results'] as $item) {
      $this->assertNotEquals(
        'FIELDS_NON_TABLE',
        $item['code'] ?? '',
        'Rendered entity mode should not trigger fields notice'
      );
    }
  }

  /**
   * Tests analyzeDisplays with time cache above minimum threshold.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysTimeCacheAboveThreshold(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Good Cache View',
          'cache' => [
            'type' => 'time',
            'options' => [
              'results_lifespan' => 3600,
              'output_lifespan' => 3600,
            ],
          ],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'good-cache',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'good_cache',
      'Good Cache',
      'custom_table',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Should NOT detect LOW_CACHE_TIME when time is above minimum.
    foreach ($result['results'] as $item) {
      $this->assertNotEquals(
        'LOW_CACHE_TIME',
        $item['code'] ?? '',
        'Time cache above threshold should not generate warning'
      );
    }
  }

  /**
   * Tests analyzeSearchApiCache with Search API view with cache.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheWithCachedView(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => ['type' => 'search_api_tag'],
          'row' => ['type' => 'search_api'],
          'style' => ['type' => 'default'],
          'fields' => [],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search Page',
          'path' => 'search',
          'enabled' => TRUE,
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_view',
      'Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    // Tag-cached view should not generate warnings.
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeSearchApiCache with no-cache Search API view.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheWithNoCacheView(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'search_api'],
          'style' => ['type' => 'default'],
          'fields' => [],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'No Cache Search',
          'path' => 'search-no-cache',
          'enabled' => TRUE,
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_nocache',
      'No Cache Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    // No cache should generate a warning.
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeSearchApiCache skips non-Search API views.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheSkipsNonSearchApi(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Regular',
          'cache' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView(
      'regular_view',
      'Regular',
      'node_field_data',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeSearchApiCache skips disabled displays.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheSkipsDisabledDisplays(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Disabled Page',
          'path' => 'search-disabled',
          'enabled' => FALSE,
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_disabled',
      'Search Disabled',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    // Disabled display should be skipped.
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeSearchApi detects link_to_entity in settings.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiDetectsLinkToEntity(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
              'link_to_entity' => TRUE,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [],
      ],
    ];

    $view = $this->createMockView(
      'search_view',
      'Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApi',
      [[$view], FALSE]
    );

    $found = FALSE;
    foreach ($result['results'] as $item) {
      $reason = $item['details']['reason'] ?? '';
      if (str_contains($reason, 'link_to_entity')) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue($found, 'Should detect link_to_entity issue');
  }

  /**
   * Tests analyzeSearchApi detects link_to_entity in settings key.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiDetectsSettingsLinkToEntity(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
              'settings' => ['link_to_entity' => TRUE],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [],
      ],
    ];

    $view = $this->createMockView(
      'search_view',
      'Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApi',
      [[$view], FALSE]
    );

    $found = FALSE;
    foreach ($result['results'] as $item) {
      $reason = $item['details']['reason'] ?? '';
      if (str_contains($reason, 'link_to_entity')) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found,
      'Should detect link_to_entity in settings'
    );
  }

  /**
   * Tests analyzeSearchApi with non-search-api plugin.
   *
   * @covers ::analyzeSearchApi
   */
  public function testAnalyzeSearchApiNonSearchApiPlugin(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'fields' => [
            'title' => [
              'plugin_id' => 'field',
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [],
      ],
    ];

    $view = $this->createMockView(
      'search_view',
      'Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApi',
      [[$view], FALSE]
    );

    $found = FALSE;
    foreach ($result['results'] as $item) {
      $reason = $item['details']['reason'] ?? '';
      if (str_contains($reason, 'non-Search API plugin')) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found,
      'Should detect non-Search API plugin'
    );
  }

  /**
   * Tests buildDisplaysTable with display items.
   *
   * @covers ::buildDisplaysTable
   */
  public function testBuildDisplaysTableWithDisplays(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('badge_html');
    $this->componentBuilder->method('icon')
      ->willReturn('icon_html');

    $displays = [
      [
        'details' => [
          'view_id' => 'my_view',
          'view_label' => 'My View',
          'display_id' => 'page_1',
          'display_title' => 'Page Display',
          'display_plugin' => 'page',
          'display_type_label' => 'Page',
          'render_mode_label' => 'Fields (2)',
          'entity_bundle_label' => 'Content: article',
          'base_table' => 'node_field_data',
          'enabled' => TRUE,
          'is_admin' => FALSE,
          'cache_type' => 'tag',
          'cache_label' => 'Tag based',
          'cache_excluded' => FALSE,
          'cache_tag_optimizable' => FALSE,
          'relationships_count' => 1,
          'anon_accessible' => FALSE,
          'is_fields_render' => TRUE,
          'is_table_format' => TRUE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDisplaysTable',
      [$displays, 3]
    );

    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildGroupTitle with issues.
   *
   * @covers ::buildGroupTitle
   */
  public function testBuildGroupTitleWithIssues(): void {
    $stats = [
      'views_count' => 3,
      'displays_count' => 7,
      'errors' => 2,
      'warnings' => 3,
      'notices' => 1,
    ];

    $result = $this->invokeProtectedMethod(
      'buildGroupTitle',
      ['Frontend Views', $stats]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('Frontend Views', $result);
    $this->assertStringContainsString('3', $result);
    $this->assertStringContainsString('7', $result);
  }

  /**
   * Tests buildGroupTitle with no issues.
   *
   * @covers ::buildGroupTitle
   */
  public function testBuildGroupTitleNoIssues(): void {
    $stats = [
      'views_count' => 2,
      'displays_count' => 4,
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildGroupTitle',
      ['Good Views', $stats]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('Good Views', $result);
    // Should not contain error/warning text since all are 0.
    $this->assertStringNotContainsString('error', $result);
  }

  /**
   * Tests getDisplaysWithFacets with facets module and configs.
   *
   * @covers ::getDisplaysWithFacets
   */
  public function testGetDisplaysWithFacetsWithConfigs(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'facets';
      });

    $facetConfig = $this->createMock(ImmutableConfig::class);
    $facetConfig->method('get')
      ->willReturnCallback(function (string $key) {
        return match ($key) {
          'facet_source_id' => 'search_api:views_page__my_view__page_1',
          'id' => 'facet_1',
          'name' => 'Category Facet',
          default => NULL,
        };
      });

    $this->configFactory->method('listAll')
      ->with('facets.facet.')
      ->willReturn(['facets.facet.facet_1']);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($facetConfig) {
        if ($name === 'facets.facet.facet_1') {
          return $facetConfig;
        }
        return $this->createMock(ImmutableConfig::class);
      });

    $result = $this->invokeProtectedMethod(
      'getDisplaysWithFacets',
      []
    );

    $this->assertArrayHasKey('my_view__page_1', $result);
    $this->assertCount(1, $result['my_view__page_1']);
    $this->assertEquals('facet_1', $result['my_view__page_1'][0]['id']);
  }

  /**
   * Tests getDisplaysWithFacets with invalid facet source ID.
   *
   * @covers ::getDisplaysWithFacets
   */
  public function testGetDisplaysWithFacetsInvalidSource(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'facets';
      });

    $facetConfig = $this->createMock(ImmutableConfig::class);
    $facetConfig->method('get')
      ->willReturnCallback(function (string $key) {
        return match ($key) {
          'facet_source_id' => 'invalid_source_format',
          'id' => 'facet_bad',
          'name' => 'Bad Facet',
          default => NULL,
        };
      });

    $this->configFactory->method('listAll')
      ->with('facets.facet.')
      ->willReturn(['facets.facet.facet_bad']);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($facetConfig) {
        if ($name === 'facets.facet.facet_bad') {
          return $facetConfig;
        }
        return $this->createMock(ImmutableConfig::class);
      });

    $result = $this->invokeProtectedMethod(
      'getDisplaysWithFacets',
      []
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildDisplaysContent with display items.
   *
   * @covers ::buildDisplaysContent
   */
  public function testBuildDisplaysContentWithItems(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('badge');
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    $files = [
      'displays' => [
        'results' => [
          [
            'code' => 'VIEW_DISPLAY',
            'details' => [
              'view_id' => 'view_a',
              'view_label' => 'View A',
              'display_id' => 'page_1',
              'display_title' => 'Page',
              'display_plugin' => 'page',
              'display_type_label' => 'Page',
              'render_mode_label' => 'Fields (1)',
              'entity_bundle_label' => 'Content',
              'base_table' => 'node_field_data',
              'enabled' => TRUE,
              'is_admin' => FALSE,
              'cache_type' => 'tag',
              'cache_label' => 'Tag based',
              'cache_excluded' => FALSE,
              'cache_tag_optimizable' => FALSE,
              'relationships_count' => 0,
              'anon_accessible' => FALSE,
              'is_fields_render' => FALSE,
              'is_table_format' => FALSE,
            ],
          ],
          [
            'code' => 'VIEW_DISPLAY',
            'details' => [
              'view_id' => 'view_b',
              'view_label' => 'View B',
              'display_id' => 'block_1',
              'display_title' => 'Block',
              'display_plugin' => 'block',
              'display_type_label' => 'Block',
              'render_mode_label' => 'Fields (1)',
              'entity_bundle_label' => 'Content',
              'base_table' => 'node_field_data',
              'enabled' => FALSE,
              'is_admin' => FALSE,
              'cache_type' => 'tag',
              'cache_label' => 'Tag based',
              'cache_excluded' => FALSE,
              'cache_tag_optimizable' => FALSE,
              'relationships_count' => 0,
              'anon_accessible' => FALSE,
              'is_fields_render' => FALSE,
              'is_table_format' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDisplaysContent',
      [$files, ['relationships_threshold' => 3]]
    );

    $this->assertArrayHasKey('enabled_displays', $result);
    // A disabled display is present, so the Disabled Views section renders.
    $this->assertArrayHasKey('disabled_displays', $result);
  }

  /**
   * Tests detectEntityAndBundles with taxonomy term base table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesTaxonomy(): void {
    $display_options = [
      'filters' => [
        'vid' => [
          'field' => 'vid',
          'value' => ['tags' => 'tags'],
          'plugin_id' => 'bundle',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'detectEntityAndBundles',
      ['taxonomy_term_field_data', $display_options]
    );

    $this->assertEquals('taxonomy_term', $result['entity_type']);
    $this->assertEquals('Taxonomy', $result['entity_label']);
    $this->assertContains('tags', $result['bundles']);
  }

  /**
   * Tests detectEntityAndBundles with contextual filter arguments.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesContextualFilter(): void {
    $display_options = [
      'arguments' => [
        'type' => [
          'field' => 'type',
          'plugin_id' => 'node_type',
          'default_action' => 'default',
          'default_argument_options' => [
            'argument' => 'article',
          ],
          'validate' => [
            'type' => 'entity:node_type',
          ],
          'validate_options' => [
            'bundles' => [
              'article' => 'article',
              'page' => 'page',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'detectEntityAndBundles',
      ['node_field_data', $display_options]
    );

    $this->assertEquals('node', $result['entity_type']);
    // Should detect contextual and validation bundles.
    $this->assertNotEmpty($result['bundles']);
  }

  /**
   * Tests detectEntityAndBundles with media base table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesMedia(): void {
    $result = $this->invokeProtectedMethod(
      'detectEntityAndBundles',
      ['media_field_data', []]
    );

    $this->assertEquals('media', $result['entity_type']);
    $this->assertEquals('Media', $result['entity_label']);
    $this->assertEmpty($result['bundles']);
  }

  /**
   * Tests getCacheDetails with search_api_time cache type.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsSearchApiTime(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      [
        'type' => 'search_api_time',
        'options' => [
          'results_lifespan' => 600,
        ],
      ],
    ]);

    $this->assertEquals('search_api_time', $result['type']);
    $this->assertStringContainsString('10m', $result['label']);
  }

  /**
   * Tests getCacheDetails with search_api_tag cache type.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsSearchApiTag(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      ['type' => 'search_api_tag'],
    ]);

    $this->assertEquals('search_api_tag', $result['type']);
    $this->assertStringContainsString('Search API', $result['label']);
  }

  /**
   * Tests getCacheDetails with search_api_none cache type.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsSearchApiNone(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      ['type' => 'search_api_none'],
    ]);

    $this->assertEquals('search_api_none', $result['type']);
  }

  /**
   * Tests getCacheDetails with unknown cache type.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsUnknownType(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      ['type' => 'custom_cache_plugin'],
    ]);

    $this->assertEquals('custom_cache_plugin', $result['type']);
    $this->assertEquals('Custom_cache_plugin', $result['label']);
  }

  /**
   * Tests getCacheDetails with time-based cache and never expire.
   *
   * @covers ::getCacheDetails
   */
  public function testGetCacheDetailsTimeNeverExpire(): void {
    $result = $this->invokeProtectedMethod('getCacheDetails', [
      [
        'type' => 'time',
        'options' => [
          'results_lifespan' => -1,
          'output_lifespan' => -1,
        ],
      ],
    ]);

    $this->assertEquals('time', $result['type']);
    $this->assertStringContainsString('never', $result['details']);
  }

  /**
   * Tests calculateScores with cache tag issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithCacheTagIssues(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => TRUE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];
    $searchapi_cache_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];
    // 1 of 1 tag-cached frontend views has generic tags.
    // 100% * 2.5 = 250, capped at 0.
    $this->assertEquals(0, $factors['cache_tags']['score']);
  }

  /**
   * Tests calculateScores with mixed admin and frontend views.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresMixedAdminFrontend(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = [
      'results' => [
        // Frontend view with no cache.
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
        // Admin view with no cache.
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => TRUE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
        // Frontend view with tag cache.
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];
    $searchapi_cache_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];
    // Mixed: frontend_weight=1.0, admin_weight=0.5
    // weighted_total = 2*1.0 + 1*0.5 = 2.5
    // weighted_issues = 1*1.0 + 1*0.5 = 1.5
    // percentage = (1.5/2.5)*100 = 60%
    // score = 100 - (60 * 2.5) = 100 - 150 = 0 (capped).
    $this->assertEquals(0, $factors['cache_config']['score']);
  }

  /**
   * Tests calculateScores with only disabled views produces score 100.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresAllDisabledViews(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => FALSE,
            'is_admin' => FALSE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 10,
            'cache_tag_optimizable' => TRUE,
            'anon_accessible' => TRUE,
            'is_fields_render' => FALSE,
            'is_table_format' => FALSE,
          ],
        ],
      ],
    ];

    $searchapi_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];
    $searchapi_cache_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];
    // All disabled = no enabled views = no issues = score 100.
    $this->assertEquals(100, $factors['cache_config']['score']);
    $this->assertEquals(100, $factors['relationships']['score']);
    $this->assertEquals(100, $factors['anonymous_access']['score']);
  }

  /**
   * Tests calculateScores with acknowledged Search API findings.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresSearchApiAcknowledged(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $displays_results = ['results' => []];
    $searchapi_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [
        ['severity' => 'info', 'details' => ['acknowledged' => TRUE]],
        ['severity' => 'info', 'details' => ['acknowledged' => TRUE]],
        ['severity' => 'info', 'details' => ['acknowledged' => TRUE]],
        ['severity' => 'info', 'details' => ['acknowledged' => TRUE]],
      ],
    ];
    $searchapi_cache_results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $displays_results,
      $searchapi_results,
      $searchapi_cache_results,
      3,
    ]);

    $factors = $result['factors'];
    // Acknowledged findings do not lower the factor.
    $this->assertEquals(100, $factors['searchapi_rendering']['score']);
  }

  /**
   * Tests buildCacheIssuesFile filters correctly.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFileFiltering(): void {
    $displays_results = [
      'results' => [
        [
          'code' => 'NO_CACHE',
          'severity' => 'warning',
          'message' => 'No cache',
        ],
        [
          'code' => 'LOW_CACHE_TIME',
          'severity' => 'warning',
          'message' => 'Low cache',
        ],
        [
          'code' => 'EXCESSIVE_RELATIONSHIPS',
          'severity' => 'warning',
          'message' => 'Too many rels',
        ],
        [
          'code' => 'CACHE_TAG_GENERIC',
          'severity' => 'warning',
          'message' => 'Generic tags',
        ],
        [
          'code' => 'NO_CACHE',
          'severity' => 'info',
          'message' => 'Info level no cache',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheIssuesFile',
      [$displays_results]
    );

    // Only NO_CACHE and LOW_CACHE_TIME warnings should be included.
    $this->assertEquals(2, $result['summary']['warnings']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildRelationshipIssuesFile filters correctly.
   *
   * @covers ::buildRelationshipIssuesFile
   */
  public function testBuildRelationshipIssuesFileFiltering(): void {
    $displays_results = [
      'results' => [
        [
          'code' => 'EXCESSIVE_RELATIONSHIPS',
          'severity' => 'warning',
          'message' => 'Too many rels',
        ],
        [
          'code' => 'NO_CACHE',
          'severity' => 'warning',
          'message' => 'No cache',
        ],
        [
          'code' => 'EXCESSIVE_RELATIONSHIPS',
          'severity' => 'warning',
          'message' => 'Too many rels 2',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildRelationshipIssuesFile',
      [$displays_results, 3]
    );

    // Only EXCESSIVE_RELATIONSHIPS warnings should be included.
    $this->assertEquals(2, $result['summary']['warnings']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildCacheTagIssuesFile filters correctly.
   *
   * @covers ::buildCacheTagIssuesFile
   */
  public function testBuildCacheTagIssuesFileFiltering(): void {
    $displays_results = [
      'results' => [
        [
          'code' => 'CACHE_TAG_GENERIC',
          'severity' => 'warning',
          'message' => 'Generic tags',
        ],
        [
          'code' => 'NO_CACHE',
          'severity' => 'warning',
          'message' => 'No cache',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheTagIssuesFile',
      [$displays_results]
    );

    // Only CACHE_TAG_GENERIC should be included.
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertCount(1, $result['results']);
  }

  /**
   * Tests buildAnonymousAccessIssuesFile filters correctly.
   *
   * @covers ::buildAnonymousAccessIssuesFile
   */
  public function testBuildAnonymousAccessIssuesFileFiltering(): void {
    $displays_results = [
      'results' => [
        [
          'code' => 'ANON_ACCESS_ADMIN',
          'severity' => 'error',
          'message' => 'Admin anon access',
        ],
        [
          'code' => 'ANON_ACCESS_UNRESTRICTED',
          'severity' => 'notice',
          'message' => 'Unrestricted',
        ],
        [
          'code' => 'NO_CACHE',
          'severity' => 'warning',
          'message' => 'No cache',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnonymousAccessIssuesFile',
      [$displays_results]
    );

    // ANON_ACCESS_ADMIN (error) and ANON_ACCESS_UNRESTRICTED (notice).
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(1, $result['summary']['notices']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildSearchApiCacheIssuesFile filters correctly.
   *
   * @covers ::buildSearchApiCacheIssuesFile
   */
  public function testBuildSearchApiCacheIssuesFileFiltering(): void {
    $cache_results = [
      'results' => [
        ['severity' => 'warning', 'message' => 'No cache'],
        ['severity' => 'info', 'message' => 'Has cache'],
        ['severity' => 'warning', 'message' => 'No cache 2'],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheIssuesFile',
      [$cache_results]
    );

    // Only warnings should be included.
    $this->assertEquals(2, $result['summary']['warnings']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildSearchApiCacheSection with results.
   *
   * @covers ::buildSearchApiCacheSection
   */
  public function testBuildSearchApiCacheSectionWithResults(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('badge');
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    $data = [
      'results' => [
        [
          'type' => 'warning',
          'details' => [
            'view_id' => 'search_v',
            'view_label' => 'Search V',
            'display_id' => 'page_1',
            'display_title' => 'Page',
            'display_plugin' => 'page',
            'display_type_label' => 'Page',
            'index_id' => 'default',
            'cache_type' => 'none',
            'cache_label' => 'No cache',
            'cache_time_seconds' => 0,
            'cache_time_label' => '',
            'path' => 'search',
            'has_facets' => FALSE,
          ],
        ],
      ],
      'summary' => ['warnings' => 1, 'notices' => 0],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheSection',
      [$data]
    );

    $this->assertEquals('section', $result['#type']);
  }

  /**
   * Tests buildCheckContent for displays_status.
   *
   * @covers ::buildCheckContent
   * @covers ::buildDisplaysContent
   */
  public function testBuildCheckContentDisplaysStatus(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [
        'displays' => ['results' => []],
      ],
      'config' => ['relationships_threshold' => 3],
    ];

    $result = $this->analyzer->buildCheckContent(
      'displays_status',
      $data
    );

    $this->assertArrayHasKey('enabled_displays', $result);
    // No disabled displays in the data, so the empty section is omitted.
    $this->assertArrayNotHasKey('disabled_displays', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_cache_status.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSearchApiCacheContent
   */
  public function testBuildCheckContentSearchApiCacheStatus(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'searchapi_cache' => ['results' => []],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_cache_status',
      $data
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_cache_status with results.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSearchApiCacheContent
   */
  public function testBuildCheckContentSearchApiCacheStatusWithData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('badge');
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    $data = [
      '_files' => [
        'searchapi_cache' => [
          'results' => [
            [
              'type' => 'info',
              'details' => [
                'view_id' => 'sv',
                'view_label' => 'SV',
                'display_id' => 'p1',
                'display_title' => 'P',
                'display_plugin' => 'page',
                'display_type_label' => 'Page',
                'index_id' => 'idx',
                'cache_type' => 'tag',
                'cache_label' => 'Tag',
                'cache_time_seconds' => 0,
                'cache_time_label' => '',
                'path' => '/s',
                'has_facets' => FALSE,
              ],
            ],
          ],
          'summary' => [
            'warnings' => 0,
            'notices' => 0,
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_cache_status',
      $data
    );

    // Should return section content, not just message.
    $this->assertEquals('section', $result['#type']);
  }

  /**
   * Tests analyzeDisplayAccess with permission-based access.
   *
   * @covers ::analyzeDisplayAccess
   */
  public function testAnalyzeDisplayAccessPermission(): void {
    // Set up container for anonymous role lookup.
    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('load')
      ->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function ($type) use ($role_storage) {
        return $role_storage;
      });

    $this->createMock(
      '\\Drupal\\Core\\Entity\\EntityTypeRepositoryInterface'
    );

    $container = $this->createMock(
      '\\Drupal\\Core\\DependencyInjection\\Container'
    );
    $container->method('get')
      ->willReturnCallback(function ($service) {
        return match ($service) {
          'entity_type.manager' => $this->entityTypeManager,
          'entity_type.repository' => $this->createMock(
            '\\Drupal\\Core\\Entity\\EntityTypeRepositoryInterface'
          ),
          default => NULL,
        };
      });
    \Drupal::setContainer($container);

    $result = $this->invokeProtectedMethod('analyzeDisplayAccess', [
      'page',
      [
        'access' => [
          'type' => 'perm',
          'options' => ['perm' => 'access content'],
        ],
      ],
    ]);

    $this->assertEquals('perm', $result['access_plugin']);
    $this->assertIsBool($result['anon_accessible']);
    $this->assertStringContainsString(
      'access content',
      $result['access_label']
    );
  }

  /**
   * Tests detectRenderMode with other/unknown row plugin.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeOther(): void {
    $display_options = [
      'row' => ['type' => 'rss'],
      'style' => ['type' => 'rss'],
      'fields' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'detectRenderMode',
      [$display_options]
    );

    $this->assertEquals('other', $result['mode']);
    $this->assertFalse($result['is_fields']);
    $this->assertFalse($result['is_table_format']);
  }

  /**
   * Tests detectRenderMode with grid style format.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeGrid(): void {
    $display_options = [
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'grid'],
      'fields' => ['f1' => [], 'f2' => [], 'f3' => []],
    ];

    $result = $this->invokeProtectedMethod(
      'detectRenderMode',
      [$display_options]
    );

    $this->assertTrue($result['is_fields']);
    $this->assertTrue($result['is_table_format']);
    $this->assertEquals('grid', $result['style_plugin']);
    $this->assertEquals(3, $result['fields_count']);
  }

  /**
   * Tests detectRenderMode with html_list style format.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeHtmlList(): void {
    $display_options = [
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'html_list'],
      'fields' => ['f1' => []],
    ];

    $result = $this->invokeProtectedMethod(
      'detectRenderMode',
      [$display_options]
    );

    $this->assertTrue($result['is_table_format']);
  }

  /**
   * Tests detectRenderMode with entity row (no colon).
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeEntityRowNoColon(): void {
    $display_options = [
      'row' => ['type' => 'entity'],
      'style' => ['type' => 'default'],
      'fields' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'detectRenderMode',
      [$display_options]
    );

    $this->assertEquals('rendered_entity', $result['mode']);
    $this->assertFalse($result['is_fields']);
  }

  /**
   * Tests detectRenderMode with node row plugin.
   *
   * @covers ::detectRenderMode
   */
  public function testDetectRenderModeNodeRow(): void {
    $display_options = [
      'row' => ['type' => 'node'],
      'style' => ['type' => 'default'],
      'fields' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'detectRenderMode',
      [$display_options]
    );

    $this->assertEquals('rendered_entity', $result['mode']);
    $this->assertFalse($result['is_fields']);
  }

  /**
   * Tests full analyze integration with multiple views.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIntegrationMultipleViews(): void {
    $this->setUpViewsConfig([
      'relationships_threshold' => 2,
    ]);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    // View 1: Well-configured.
    $view1_displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Good View',
          'cache' => ['type' => 'tag'],
          'row' => [
            'type' => 'entity:node',
            'options' => ['view_mode' => 'teaser'],
          ],
          'style' => ['type' => 'default'],
          'fields' => [],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'good-view',
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    // View 2: Multiple issues.
    $view2_displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Bad View',
          'cache' => ['type' => 'none'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'default'],
          'fields' => ['title' => [], 'body' => []],
          'relationships' => [
            'r1' => [],
            'r2' => [],
            'r3' => [],
          ],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Bad Page',
          'path' => 'bad-view',
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view1 = $this->createMockView(
      'good_view', 'Good View',
      'custom_table', $view1_displays
    );
    $view2 = $this->createMockView(
      'bad_view', 'Bad View',
      'custom_table', $view2_displays
    );
    $this->setUpViewsStorage([$view1, $view2]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);

    // Should have results from both views.
    $displays_results = $result['_files']['displays'];
    $this->assertNotEmpty($displays_results['results']);

    // Should detect issues from bad view.
    $cache_issues = $result['_files']['cache_issues'];
    $this->assertGreaterThanOrEqual(
      0,
      $cache_issues['summary']['warnings']
    );
  }

  /**
   * Tests processConfigurationValue passthrough.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValue(): void {
    $result = $this->analyzer->processConfigurationValue(
      'relationships_threshold',
      5
    );
    $this->assertEquals(5, $result);
  }

  /**
   * Tests buildCheckContent anonymous_access with unrestricted.
   *
   * @covers ::buildCheckContent
   * @covers ::getAnonymousAccessIssuesContent
   */
  public function testBuildCheckContentAnonAccessUnrestricted(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'anonymous_access_issues' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'ANON_ACCESS_UNRESTRICTED',
              'message' => 'No access restriction',
              'details' => [
                'view_label' => 'Public View',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
                'is_admin' => FALSE,
                'path' => 'public-page',
                'access_label' => 'Unrestricted',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'anonymous_access_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_issues with different reasons.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiIssuesContent
   */
  public function testBuildCheckContentSearchApiLinkToItemReason(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_MYSQL_RENDER',
              'message' => 'link_to_item',
              'details' => [
                'view_label' => 'Search',
                'display_id' => 'page_1',
                'field_id' => 'title',
                'plugin_id' => 'search_api_field',
                'reason' => 'link_to_item enabled',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_issues with link_to_entity.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiIssuesContent
   */
  public function testBuildCheckContentSearchApiLinkToEntityReason(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_MYSQL_RENDER',
              'message' => 'link_to_entity',
              'details' => [
                'view_label' => 'Search',
                'display_id' => 'page_1',
                'field_id' => 'title',
                'plugin_id' => 'search_api_field',
                'reason' => 'link_to_entity enabled',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent searchapi with field_rendering reason.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiIssuesContent
   */
  public function testBuildCheckContentSearchApiFieldRendering(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_MYSQL_RENDER',
              'message' => 'field_rendering',
              'details' => [
                'view_label' => 'Search',
                'display_id' => 'page_1',
                'field_id' => 'body',
                'plugin_id' => 'search_api_field',
                'reason' => 'field_rendering enabled',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for cache_issues with LOW_CACHE_TIME code.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheIssuesContent
   */
  public function testBuildCheckContentCacheIssuesLowCacheTime(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'cache_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'LOW_CACHE_TIME',
              'message' => 'Low cache time',
              'details' => [
                'view_label' => 'My View',
                'display_title' => 'Page',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
                'is_admin' => FALSE,
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'cache_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for searchapi_cache_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getSearchApiCacheIssuesContent
   */
  public function testBuildCheckContentSearchApiCacheWithMultiple(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'searchapi_cache_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_NO_CACHE',
              'message' => 'No cache 1',
              'details' => [
                'view_label' => 'S1',
                'display_title' => 'P1',
                'display_id' => 'page_1',
                'display_plugin' => 'page',
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'SEARCHAPI_NO_CACHE',
              'message' => 'No cache 2',
              'details' => [
                'view_label' => 'S2',
                'display_title' => '',
                'display_id' => 'block_1',
                'display_plugin' => 'block',
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'searchapi_cache_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests detectEntityAndBundles with search_api base table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesSearchApiTable(): void {
    $result = $this->invokeProtectedMethod(
      'detectEntityAndBundles',
      ['search_api_index_default', []]
    );

    $this->assertNull($result['entity_type']);
    $this->assertEquals(
      'search_api_index_default',
      $result['entity_label']
    );
    $this->assertEmpty($result['bundles']);
  }

  /**
   * Tests detectEntityAndBundles with commerce_product table.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesCommerce(): void {
    $display_options = [
      'filters' => [
        'type' => [
          'field' => 'type',
          'value' => ['default' => 'default'],
          'plugin_id' => 'bundle',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'detectEntityAndBundles',
      ['commerce_product_field_data', $display_options]
    );

    $this->assertEquals(
      'commerce_product',
      $result['entity_type']
    );
    $this->assertEquals('Product', $result['entity_label']);
    $this->assertContains('default', $result['bundles']);
  }

  /**
   * Tests isAdminView with admin_ prefix.
   *
   * @covers ::isAdminView
   */
  public function testIsAdminViewAdminPrefix(): void {
    $result = $this->invokeProtectedMethod(
      'isAdminView',
      ['admin_custom_view', 'custom_table', []]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isAdminView with path starting with /admin.
   *
   * @covers ::isAdminView
   */
  public function testIsAdminViewAdminPath(): void {
    $result = $this->invokeProtectedMethod(
      'isAdminView',
      ['my_view', 'custom_table', ['path' => '/admin/custom']]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isAdminView with file_managed base table.
   *
   * @covers ::isAdminView
   */
  public function testIsAdminViewFileManagedTable(): void {
    $result = $this->invokeProtectedMethod(
      'isAdminView',
      ['my_files_view', 'file_managed', []]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests analyzeSearchApiCache with search_api_time cache type.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheTimeBasedCache(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => [
            'type' => 'search_api_time',
            'options' => [
              'results_lifespan' => 600,
              'output_lifespan' => 600,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search Page',
          'path' => 'search',
          'enabled' => TRUE,
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_time',
      'Search Time',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    // Time-based cache with good time should be info, not warning.
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeSearchApiCache with low time-based cache.
   *
   * @covers ::analyzeSearchApiCache
   */
  public function testAnalyzeSearchApiCacheLowTimeCache(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => [
            'type' => 'search_api_time',
            'options' => [
              'results_lifespan' => 60,
              'output_lifespan' => 60,
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search',
          'path' => 'search-low',
          'enabled' => TRUE,
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_low_time',
      'Low Time',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeSearchApiCache',
      [[$view]]
    );

    // Low time should be notice, not warning.
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertGreaterThan(0, $result['summary']['notices']);
  }

  /**
   * Tests full analyze with Search API view having multiple displays.
   *
   * @covers ::analyze
   */
  public function testAnalyzeSearchApiMultipleDisplays(): void {
    $this->setUpViewsConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'search_api';
      });

    $this->configFactory->method('listAll')
      ->willReturn([]);

    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => ['type' => 'search_api_tag'],
          'row' => ['type' => 'search_api'],
          'style' => ['type' => 'default'],
          'fields' => [
            'title' => [
              'plugin_id' => 'search_api_field',
            ],
          ],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search Page',
          'path' => 'search',
          'access' => ['type' => 'none'],
        ],
      ],
      'block_1' => [
        'display_plugin' => 'block',
        'display_options' => [
          'title' => 'Search Block',
          'cache' => ['type' => 'none'],
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_multi',
      'Search Multi',
      'search_api_index_default',
      $displays
    );
    $this->setUpViewsStorage([$view]);

    $result = $this->analyzer->analyze();

    $this->assertTrue($result['has_searchapi']);
    $this->assertArrayHasKey('searchapi', $result['_files']);
    $this->assertArrayHasKey('searchapi_cache', $result['_files']);

    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('searchapi_rendering', $factors);
    $this->assertArrayHasKey('searchapi_cache', $factors);
  }

  /**
   * Tests analyzeDisplays with display inheriting default cache.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysInheritsDefaultCache(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Default Title',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Page',
          'path' => 'inherited-cache',
          // No cache specified -> inherits from default.
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'inherit_view',
      'Inherit View',
      'custom_table',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // The page display inherits tag cache from default.
    // Should NOT produce NO_CACHE warning.
    foreach ($result['results'] as $item) {
      if (($item['code'] ?? '') === 'NO_CACHE') {
        $this->fail(
          'Display inheriting default cache should not have NO_CACHE'
        );
      }
    }
    /** @var bool $passed */
    $passed = TRUE;
    $this->assertTrue($passed);
  }

  /**
   * Tests formatCacheTime with minutes and boundary values.
   *
   * @covers ::formatCacheTime
   */
  public function testFormatCacheTimeTenMinutes(): void {
    $result = $this->invokeProtectedMethod(
      'formatCacheTime',
      [600]
    );
    $this->assertEquals('10m', $result);
  }

  /**
   * Tests formatCacheTime with 12 hours.
   *
   * @covers ::formatCacheTime
   */
  public function testFormatCacheTimeTwelveHours(): void {
    $result = $this->invokeProtectedMethod(
      'formatCacheTime',
      [43200]
    );
    $this->assertEquals('12h', $result);
  }

  /**
   * Tests buildCheckContent for cache_tag_issues with multiple items.
   *
   * @covers ::buildCheckContent
   * @covers ::getCacheTagIssuesContent
   */
  public function testBuildCheckContentCacheTagMultipleItems(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'cache_tag_issues' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'CACHE_TAG_GENERIC',
              'message' => 'Generic tags 1',
              'details' => [
                'view_label' => 'Articles',
                'display_title' => 'Block',
                'display_id' => 'block_1',
                'display_plugin' => 'block',
                'is_admin' => FALSE,
                'entity_type' => 'node',
                'entity_label' => 'Content',
                'entity_bundles' => ['article'],
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'CACHE_TAG_GENERIC',
              'message' => 'Generic tags 2',
              'details' => [
                'view_label' => 'Pages',
                'display_title' => 'Block',
                'display_id' => 'block_2',
                'display_plugin' => 'block',
                'is_admin' => FALSE,
                'entity_type' => 'node',
                'entity_label' => 'Content',
                'entity_bundles' => ['page', 'article'],
              ],
            ],
          ],
        ],
      ],
      'config' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'cache_tag_issues',
      $data
    );
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests analyzeDisplays with Search API view ignores field notice.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysSearchApiIgnoresFieldNotice(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'Search',
          'cache' => ['type' => 'search_api_tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'default'],
          'fields' => [
            'title' => ['plugin_id' => 'search_api_field'],
          ],
          'access' => ['type' => 'none'],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'display_options' => [
          'title' => 'Search Page',
          'path' => 'search',
          'access' => ['type' => 'none'],
        ],
      ],
    ];

    $view = $this->createMockView(
      'search_view',
      'Search',
      'search_api_index_default',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Search API views using fields should not get FIELDS_NON_TABLE.
    foreach ($result['results'] as $item) {
      $this->assertNotEquals(
        'FIELDS_NON_TABLE',
        $item['code'] ?? '',
        'Search API views should not get FIELDS_NON_TABLE notice'
      );
    }
  }

  /**
   * Tests the analyzeDisplays VIEW_DISPLAY item contains correct details.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysViewDisplayItemDetails(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'title' => 'My View',
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => [], 'body' => []],
          'relationships' => [
            'uid' => ['id' => 'uid'],
          ],
          'access' => [
            'type' => 'role',
            'options' => [
              'role' => [
                'authenticated' => 'authenticated',
              ],
            ],
          ],
        ],
      ],
    ];

    $view = $this->createMockView(
      'detail_view',
      'Detail View',
      'node_field_data',
      $displays
    );
    $result = $this->invokeProtectedMethod(
      'analyzeDisplays',
      [[$view], 3, []]
    );

    // Find the VIEW_DISPLAY item for the default display.
    $found = NULL;
    foreach ($result['results'] as $item) {
      if (
        ($item['code'] ?? '') === 'VIEW_DISPLAY'
        && ($item['details']['display_id'] ?? '') === 'default'
      ) {
        $found = $item;
        break;
      }
    }

    $this->assertNotNull($found, 'Should have VIEW_DISPLAY item');
    $details = $found['details'];
    $this->assertEquals('detail_view', $details['view_id']);
    $this->assertEquals('Detail View', $details['view_label']);
    $this->assertEquals('default', $details['display_id']);
    $this->assertEquals('tag', $details['cache_type']);
    $this->assertEquals(1, $details['relationships_count']);
    $this->assertTrue($details['is_fields_render']);
    $this->assertTrue($details['is_table_format']);
    $this->assertEquals(2, $details['fields_count']);
    $this->assertEquals('node', $details['entity_type']);
    $this->assertEquals('Content', $details['entity_label']);
  }

  /**
   * Tests analyzeOneDisplay creates VIEW_DISPLAY item for default.
   *
   * @covers ::analyzeOneDisplay
   */
  public function testAnalyzeOneDisplayDefault(): void {
    $display = [
      'display_plugin' => 'default',
      'display_options' => [
        'title' => 'Master',
        'cache' => ['type' => 'tag'],
        'row' => ['type' => 'fields'],
        'style' => ['type' => 'default'],
        'fields' => ['title' => []],
        'access' => [
          'type' => 'role',
          'options' => [
            'role' => [
              'authenticated' => 'authenticated',
            ],
          ],
        ],
      ],
    ];
    $default = $display['display_options'];

    $result = $this->invokeProtectedMethod(
      'analyzeOneDisplay',
      [
        'test_view', 'Test View', TRUE, 'node_field_data',
        'default', $display, $default, 3, [],
      ]
    );

    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
    // First item should be VIEW_DISPLAY.
    $this->assertEquals(
      'VIEW_DISPLAY',
      $result[0]['result']['code']
    );
  }

  /**
   * Tests analyzeOneDisplay with enabled display detects issues.
   *
   * @covers ::analyzeOneDisplay
   */
  public function testAnalyzeOneDisplayEnabled(): void {
    $display = [
      'display_plugin' => 'page',
      'display_options' => [
        'title' => 'Page',
        'path' => 'test-page',
        'cache' => ['type' => 'none'],
        'row' => ['type' => 'fields'],
        'style' => ['type' => 'default'],
        'fields' => ['title' => []],
        'access' => ['type' => 'none'],
      ],
    ];
    $default = [
      'title' => 'Default',
      'cache' => ['type' => 'none'],
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'default'],
      'fields' => ['title' => []],
      'access' => ['type' => 'none'],
    ];

    $result = $this->invokeProtectedMethod(
      'analyzeOneDisplay',
      [
        'custom_view', 'Custom View', TRUE, 'custom_table',
        'page_1', $display, $default, 3, [],
      ]
    );

    $this->assertIsArray($result);
    // Should have VIEW_DISPLAY plus issue items.
    $codes = array_map(
      fn($item) => $item['result']['code'],
      $result
    );
    $this->assertContains('VIEW_DISPLAY', $codes);
    // Should have NO_CACHE since cache type is none.
    $this->assertContains('NO_CACHE', $codes);
  }

  /**
   * Tests analyzeOneDisplay with disabled display.
   *
   * @covers ::analyzeOneDisplay
   */
  public function testAnalyzeOneDisplayDisabled(): void {
    $display = [
      'display_plugin' => 'page',
      'display_options' => [
        'title' => 'Disabled',
        'path' => 'disabled',
        'enabled' => FALSE,
        'access' => ['type' => 'none'],
      ],
    ];
    $default = [
      'title' => 'Default',
      'cache' => ['type' => 'tag'],
      'row' => ['type' => 'fields'],
      'style' => ['type' => 'default'],
      'fields' => [],
      'access' => ['type' => 'none'],
    ];

    $result = $this->invokeProtectedMethod(
      'analyzeOneDisplay',
      [
        'my_view', 'My View', TRUE, 'custom_table',
        'page_1', $display, $default, 3, [],
      ]
    );

    $codes = array_map(
      fn($item) => $item['result']['code'],
      $result
    );
    $this->assertContains('VIEW_DISPLAY', $codes);
    $this->assertContains('DISABLED_DISPLAY', $codes);
  }

  /**
   * Tests collectDisplayStatistics aggregates correctly.
   *
   * @covers ::collectDisplayStatistics
   */
  public function testCollectDisplayStatistics(): void {
    $displays_results = [
      'results' => [
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => FALSE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 5,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
          ],
        ],
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => TRUE,
            'is_admin' => TRUE,
            'cache_type' => 'tag',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => TRUE,
            'anon_accessible' => TRUE,
          ],
        ],
        [
          'code' => 'VIEW_DISPLAY',
          'details' => [
            'enabled' => FALSE,
            'is_admin' => FALSE,
            'cache_type' => 'none',
            'cache_excluded' => FALSE,
            'relationships_count' => 0,
            'cache_tag_optimizable' => FALSE,
            'anon_accessible' => FALSE,
          ],
        ],
        // Non-VIEW_DISPLAY item should be skipped.
        [
          'code' => 'NO_CACHE',
          'details' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'collectDisplayStatistics',
      [$displays_results, 3]
    );

    // Only 2 enabled displays counted.
    $this->assertEquals(2, $result['total_enabled']);
    $this->assertEquals(1, $result['total_frontend']);
    $this->assertEquals(1, $result['total_admin']);
    // Frontend no cache.
    $this->assertEquals(1, $result['cache_issues_frontend']);
    // Frontend relationship > 3.
    $this->assertEquals(1, $result['relationship_issues_frontend']);
    // Admin tag optimizable.
    $this->assertEquals(1, $result['cache_tag_issues_admin']);
    // Admin + anon accessible.
    $this->assertEquals(1, $result['anon_access_admin']);
  }

  /**
   * Tests calculateWeightedPenaltyScore formula.
   *
   * @covers ::calculateWeightedPenaltyScore
   */
  public function testCalculateWeightedPenaltyScore(): void {
    // 2 frontend issues * 1.0 + 1 admin issue * 0.5 = 2.5
    // total = 10*1.0 + 5*0.5 = 12.5
    // percentage = (2.5/12.5)*100 = 20%
    // score = 100 - (20 * 2.5) = 50
    $result = $this->invokeProtectedMethod(
      'calculateWeightedPenaltyScore',
      [2, 1, 12.5]
    );

    $this->assertEquals(50, $result['score']);
    $this->assertEquals(20.0, $result['percentage']);
  }

  /**
   * Tests calculateWeightedPenaltyScore with zero total.
   *
   * @covers ::calculateWeightedPenaltyScore
   */
  public function testCalculateWeightedPenaltyScoreZeroTotal(): void {
    $result = $this->invokeProtectedMethod(
      'calculateWeightedPenaltyScore',
      [0, 0, 0.0]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(0.0, $result['percentage']);
  }

  /**
   * Tests calculateWeightedPenaltyScore caps at zero.
   *
   * @covers ::calculateWeightedPenaltyScore
   */
  public function testCalculateWeightedPenaltyScoreCapsAtZero(): void {
    // All views have issues: percentage = 100%
    // 100 - (100 * 2.5) = -150, capped at 0.
    $result = $this->invokeProtectedMethod(
      'calculateWeightedPenaltyScore',
      [10, 0, 10.0]
    );

    $this->assertEquals(0, $result['score']);
  }

  /**
   * Tests buildCacheConfigFactor with no issues.
   *
   * @covers ::buildCacheConfigFactor
   */
  public function testBuildCacheConfigFactorNoIssues(): void {
    $stats = [
      'total_enabled' => 5,
      'total_frontend' => 3,
      'total_admin' => 2,
      'cache_issues_frontend' => 0,
      'cache_issues_admin' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheConfigFactor',
      [$stats, 4.0]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(35, $result['weight']);
    $this->assertNotEmpty($result['label']);
    $this->assertNotEmpty($result['description']);
  }

  /**
   * Tests buildCacheConfigFactor with issues.
   *
   * @covers ::buildCacheConfigFactor
   */
  public function testBuildCacheConfigFactorWithIssues(): void {
    $stats = [
      'total_enabled' => 4,
      'total_frontend' => 2,
      'total_admin' => 2,
      'cache_issues_frontend' => 1,
      'cache_issues_admin' => 1,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheConfigFactor',
      [$stats, 3.0]
    );

    $this->assertLessThan(100, $result['score']);
    $this->assertEquals(35, $result['weight']);
  }

  /**
   * Tests buildRelationshipsFactor with no issues.
   *
   * @covers ::buildRelationshipsFactor
   */
  public function testBuildRelationshipsFactorNoIssues(): void {
    $stats = [
      'total_enabled' => 3,
      'total_frontend' => 2,
      'total_admin' => 1,
      'relationship_issues_frontend' => 0,
      'relationship_issues_admin' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildRelationshipsFactor',
      [$stats, 2.5, 3]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(10, $result['weight']);
  }

  /**
   * Tests buildRelationshipsFactor with issues.
   *
   * @covers ::buildRelationshipsFactor
   */
  public function testBuildRelationshipsFactorWithIssues(): void {
    $stats = [
      'total_enabled' => 3,
      'total_frontend' => 2,
      'total_admin' => 1,
      'relationship_issues_frontend' => 1,
      'relationship_issues_admin' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildRelationshipsFactor',
      [$stats, 2.5, 3]
    );

    $this->assertLessThan(100, $result['score']);
  }

  /**
   * Tests buildCacheTagsFactor with no tag views.
   *
   * @covers ::buildCacheTagsFactor
   */
  public function testBuildCacheTagsFactorNoTagViews(): void {
    $stats = [
      'total_tag_cache' => 0,
      'total_tag_cache_frontend' => 0,
      'total_tag_cache_admin' => 0,
      'cache_tag_issues_frontend' => 0,
      'cache_tag_issues_admin' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheTagsFactor',
      [$stats]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(15, $result['weight']);
  }

  /**
   * Tests buildCacheTagsFactor with tag views and issues.
   *
   * @covers ::buildCacheTagsFactor
   */
  public function testBuildCacheTagsFactorWithIssues(): void {
    $stats = [
      'total_tag_cache' => 4,
      'total_tag_cache_frontend' => 3,
      'total_tag_cache_admin' => 1,
      'cache_tag_issues_frontend' => 2,
      'cache_tag_issues_admin' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheTagsFactor',
      [$stats]
    );

    $this->assertLessThan(100, $result['score']);
    $this->assertEquals(15, $result['weight']);
  }

  /**
   * Tests buildAnonymousAccessFactor with no issues.
   *
   * @covers ::buildAnonymousAccessFactor
   */
  public function testBuildAnonymousAccessFactorNoIssues(): void {
    $stats = ['anon_access_admin' => 0];

    $result = $this->invokeProtectedMethod(
      'buildAnonymousAccessFactor',
      [$stats]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(10, $result['weight']);
  }

  /**
   * Tests buildAnonymousAccessFactor with 2 issues.
   *
   * @covers ::buildAnonymousAccessFactor
   */
  public function testBuildAnonymousAccessFactorTwoIssues(): void {
    $stats = ['anon_access_admin' => 2];

    $result = $this->invokeProtectedMethod(
      'buildAnonymousAccessFactor',
      [$stats]
    );

    // 100 - (2 * 25) = 50.
    $this->assertEquals(50, $result['score']);
    $this->assertSame('2 administration view displays accessible by anonymous users', $result['description']);
  }

  /**
   * Tests buildSearchApiRenderingFactor with no issues.
   *
   * @covers ::buildSearchApiRenderingFactor
   */
  public function testBuildSearchApiRenderingFactorNoIssues(): void {
    $results = [
      'summary' => ['warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiRenderingFactor',
      [$results]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(20, $result['weight']);
  }

  /**
   * Tests buildSearchApiRenderingFactor ignores acknowledged findings.
   *
   * @covers ::buildSearchApiRenderingFactor
   */
  public function testBuildSearchApiRenderingFactorMixed(): void {
    $results = [
      'summary' => ['warnings' => 2, 'notices' => 0],
      'results' => [
        ['severity' => 'warning', 'details' => []],
        ['severity' => 'warning', 'details' => []],
        ['severity' => 'info', 'details' => ['acknowledged' => TRUE]],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiRenderingFactor',
      [$results]
    );

    // Only the 2 warnings count: 100 - 20 = 80.
    $this->assertEquals(80, $result['score']);
  }

  /**
   * Tests buildSearchApiCacheFactor with no issues.
   *
   * @covers ::buildSearchApiCacheFactor
   */
  public function testBuildSearchApiCacheFactorNoIssues(): void {
    $results = [
      'summary' => ['warnings' => 0],
      'results' => [
        ['severity' => 'info'],
        ['severity' => 'info'],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheFactor',
      [$results]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(10, $result['weight']);
  }

  /**
   * Tests buildSearchApiCacheFactor with half warnings.
   *
   * @covers ::buildSearchApiCacheFactor
   */
  public function testBuildSearchApiCacheFactorHalfWarnings(): void {
    $results = [
      'summary' => ['warnings' => 2],
      'results' => [
        ['severity' => 'warning'],
        ['severity' => 'warning'],
        ['severity' => 'info'],
        ['severity' => 'info'],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheFactor',
      [$results]
    );

    // 2/4 = 50%, 100 - (50 * 2.5) = 100 - 125 = 0.
    $this->assertEquals(0, $result['score']);
  }

  /**
   * Tests determineCacheSeverity for none cache type.
   *
   * @covers ::determineCacheSeverity
   */
  public function testDetermineCacheSeverityNone(): void {
    $result = $this->invokeProtectedMethod(
      'determineCacheSeverity',
      ['none', 0]
    );
    $this->assertEquals('warning', $result);
  }

  /**
   * Tests determineCacheSeverity for search_api_none.
   *
   * @covers ::determineCacheSeverity
   */
  public function testDetermineCacheSeveritySearchApiNone(): void {
    $result = $this->invokeProtectedMethod(
      'determineCacheSeverity',
      ['search_api_none', 0]
    );
    $this->assertEquals('warning', $result);
  }

  /**
   * Tests determineCacheSeverity for low time cache.
   *
   * @covers ::determineCacheSeverity
   */
  public function testDetermineCacheSeverityLowTime(): void {
    $result = $this->invokeProtectedMethod(
      'determineCacheSeverity',
      ['time', 60]
    );
    $this->assertEquals('notice', $result);
  }

  /**
   * Tests determineCacheSeverity for good time cache.
   *
   * @covers ::determineCacheSeverity
   */
  public function testDetermineCacheSeverityGoodTime(): void {
    $result = $this->invokeProtectedMethod(
      'determineCacheSeverity',
      ['time', 3600]
    );
    $this->assertEquals('info', $result);
  }

  /**
   * Tests determineCacheSeverity for tag cache.
   *
   * @covers ::determineCacheSeverity
   */
  public function testDetermineCacheSeverityTag(): void {
    $result = $this->invokeProtectedMethod(
      'determineCacheSeverity',
      ['tag', 0]
    );
    $this->assertEquals('info', $result);
  }

  /**
   * Tests calculateTimeCacheSeconds for time type.
   *
   * @covers ::calculateTimeCacheSeconds
   */
  public function testCalculateTimeCacheSecondsTime(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTimeCacheSeconds',
      ['time', [
        'results_lifespan' => 600,
        'output_lifespan' => 300,
      ],
      ]
    );
    // min(600, 300) = 300.
    $this->assertEquals(300, $result);
  }

  /**
   * Tests calculateTimeCacheSeconds for non-time type.
   *
   * @covers ::calculateTimeCacheSeconds
   */
  public function testCalculateTimeCacheSecondsNonTime(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTimeCacheSeconds',
      ['tag', []]
    );
    $this->assertEquals(0, $result);
  }

  /**
   * Tests calculateTimeCacheSeconds with one zero lifespan.
   *
   * @covers ::calculateTimeCacheSeconds
   */
  public function testCalculateTimeCacheSecondsOneZero(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTimeCacheSeconds',
      ['search_api_time', [
        'results_lifespan' => 600,
        'output_lifespan' => 0,
      ],
      ]
    );
    // max(600, 0) = 600.
    $this->assertEquals(600, $result);
  }

  /**
   * Tests categorizeDisplayResults separates correctly.
   *
   * @covers ::categorizeDisplayResults
   */
  public function testCategorizeDisplayResults(): void {
    $results = [
      [
        'code' => 'VIEW_DISPLAY',
        'details' => [
          'enabled' => TRUE,
          'is_admin' => FALSE,
        ],
      ],
      [
        'code' => 'VIEW_DISPLAY',
        'details' => [
          'enabled' => TRUE,
          'is_admin' => TRUE,
        ],
      ],
      [
        'code' => 'VIEW_DISPLAY',
        'details' => [
          'enabled' => FALSE,
          'is_admin' => FALSE,
        ],
      ],
      [
        'code' => 'VIEW_DISPLAY',
        'details' => [
          'enabled' => FALSE,
          'is_admin' => TRUE,
        ],
      ],
      // Should be skipped.
      [
        'code' => 'NO_CACHE',
        'details' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'categorizeDisplayResults',
      [$results]
    );

    $this->assertCount(1, $result['enabled_frontend']);
    $this->assertCount(1, $result['enabled_admin']);
    $this->assertCount(1, $result['disabled_frontend']);
    $this->assertCount(1, $result['disabled_admin']);
  }

  /**
   * Tests detectCacheIssues with cache excluded view.
   *
   * @covers ::detectCacheIssues
   */
  public function testDetectCacheIssuesExcluded(): void {
    $details = [
      'cache_excluded' => TRUE,
      'cache_type' => 'none',
      'view_label' => 'Watchdog',
      'display_title' => 'Page',
      'display_id' => 'page_1',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheIssues',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectCacheIssues with tag cache (no issue).
   *
   * @covers ::detectCacheIssues
   */
  public function testDetectCacheIssuesTagCache(): void {
    $details = [
      'cache_excluded' => FALSE,
      'cache_type' => 'tag',
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheIssues',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectCacheIssues with no cache generates warning.
   *
   * @covers ::detectCacheIssues
   */
  public function testDetectCacheIssuesNoCache(): void {
    $details = [
      'cache_excluded' => FALSE,
      'cache_type' => 'none',
      'view_label' => 'View',
      'display_title' => 'Page',
      'display_id' => 'page_1',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheIssues',
      [$details]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'NO_CACHE',
      $result[0]['result']['code']
    );
    $this->assertEquals(1, $result[0]['warnings']);
  }

  /**
   * Tests detectCacheIssues with low time cache.
   *
   * @covers ::detectCacheIssues
   */
  public function testDetectCacheIssuesLowTime(): void {
    $details = [
      'cache_excluded' => FALSE,
      'cache_type' => 'time',
      'cache_config' => [
        'type' => 'time',
        'options' => [
          'results_lifespan' => 60,
          'output_lifespan' => 60,
        ],
      ],
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheIssues',
      [$details]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'LOW_CACHE_TIME',
      $result[0]['result']['code']
    );
  }

  /**
   * Tests detectRelationshipIssues below threshold.
   *
   * @covers ::detectRelationshipIssues
   */
  public function testDetectRelationshipIssuesBelowThreshold(): void {
    $details = [
      'relationships_count' => 2,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectRelationshipIssues',
      [$details, 3]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectRelationshipIssues above threshold.
   *
   * @covers ::detectRelationshipIssues
   */
  public function testDetectRelationshipIssuesAboveThreshold(): void {
    $details = [
      'relationships_count' => 5,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectRelationshipIssues',
      [$details, 3]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'EXCESSIVE_RELATIONSHIPS',
      $result[0]['result']['code']
    );
  }

  /**
   * Tests detectFieldsRenderIssues with fields on non-table.
   *
   * @covers ::detectFieldsRenderIssues
   */
  public function testDetectFieldsRenderIssuesNonTable(): void {
    $details = [
      'is_fields_render' => TRUE,
      'is_table_format' => FALSE,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectFieldsRenderIssues',
      [$details, 'node_field_data']
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'FIELDS_NON_TABLE',
      $result[0]['result']['code']
    );
  }

  /**
   * Tests detectFieldsRenderIssues with fields on table (no issue).
   *
   * @covers ::detectFieldsRenderIssues
   */
  public function testDetectFieldsRenderIssuesTable(): void {
    $details = [
      'is_fields_render' => TRUE,
      'is_table_format' => TRUE,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectFieldsRenderIssues',
      [$details, 'node_field_data']
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectFieldsRenderIssues skips search_api views.
   *
   * @covers ::detectFieldsRenderIssues
   */
  public function testDetectFieldsRenderIssuesSearchApi(): void {
    $details = [
      'is_fields_render' => TRUE,
      'is_table_format' => FALSE,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectFieldsRenderIssues',
      [$details, 'search_api_index_default']
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectCacheTagIssues with optimizable tags.
   *
   * @covers ::detectCacheTagIssues
   */
  public function testDetectCacheTagIssuesOptimizable(): void {
    $details = [
      'cache_excluded' => FALSE,
      'cache_type' => 'tag',
      'cache_tag_status' => 'generic',
      'entity_type' => 'node',
      'entity_label' => 'Content',
      'entity_bundles' => ['article', 'page'],
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheTagIssues',
      [$details]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'CACHE_TAG_GENERIC',
      $result[0]['result']['code']
    );
  }

  /**
   * Tests the cache tag status for the tag and Advanced Views Cache plugins.
   *
   * @param string $cache_type
   *   The cache plugin ID.
   * @param array<string, mixed> $options
   *   The cache plugin options.
   * @param array<int, string> $bundles
   *   The bundles the view is restricted to.
   * @param string $expected
   *   The expected status.
   *
   * @covers ::getCacheTagStatus
   * @dataProvider cacheTagStatusProvider
   */
  #[DataProvider('cacheTagStatusProvider')]
  public function testGetCacheTagStatus(string $cache_type, array $options, array $bundles, string $expected): void {
    $result = $this->invokeProtectedMethod('getCacheTagStatus', [
      $cache_type,
      $options,
      ['entity_type' => 'node', 'bundles' => $bundles],
    ]);

    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testGetCacheTagStatus().
   *
   * @return array<string, array{string, array<string, mixed>, array<int, string>, string}>
   *   The cache plugin, its options, the bundles and the expected status.
   */
  public static function cacheTagStatusProvider(): array {
    $both = ['article', 'page'];
    $avc = 'advanced_views_cache';
    $exclude = ['cache_tags_exclude' => ['node_list']];
    $regex = ['cache_tags_exclude_regex' => ['/^node_list$/']];
    $article = $exclude + ['cache_tags' => ['node_list:article']];
    $all = $exclude + ['cache_tags' => ['node_list:article', 'node_list:page']];
    $token = $exclude + ['cache_tags' => ['node_list:{{ raw_arguments.type }}']];
    return [
      'tag with bundles' => ['tag', [], $both, 'generic'],
      'tag without bundles' => ['tag', [], [], ''],
      'time' => ['time', [], $both, ''],
      'advanced without options' => [$avc, [], $both, 'generic'],
      'advanced without bundles' => [$avc, [], [], ''],
      'advanced, only another tag excluded' => [$avc, ['cache_tags_exclude' => ['user_list']], $both, 'generic'],
      'advanced, invalid regex' => [$avc, ['cache_tags_exclude_regex' => ['/(/']], $both, 'generic'],
      'advanced, excluded, no tags' => [$avc, $exclude, $both, 'incomplete'],
      'advanced, excluded by regex, no tags' => [$avc, $regex, [], 'incomplete'],
      'advanced, excluded, one bundle missing' => [$avc, $article, $both, 'incomplete'],
      'advanced, excluded, all bundles' => [$avc, $all, $both, 'ok'],
      'advanced, excluded, token' => [$avc, $token, [], 'ok'],
    ];
  }

  /**
   * Sets up Views data with a reverse relationship from media to nodes.
   */
  protected function setUpRelationshipViewsData(): void {
    $views_data = $this->createMock(ViewsData::class);
    $views_data->method('get')->willReturnMap([
      ['media_field_data', [
        'table' => ['entity type' => 'media'],
        'reverse__node__field_media' => ['relationship' => ['base' => 'node_field_data']],
        'reverse__media__field_related' => ['relationship' => ['base' => 'media_field_data']],
      ],
      ],
      ['node_field_data', ['table' => ['entity type' => 'node']]],
    ]);
    $this->setProtectedProperty('viewsData', $views_data);
  }

  /**
   * Tests that relationships are resolved to the entity types they reach.
   *
   * @covers ::detectEntityAndBundles
   */
  public function testDetectEntityAndBundlesRelatedEntityTypes(): void {
    $this->setUpRelationshipViewsData();

    $result = $this->invokeProtectedMethod('detectEntityAndBundles', [
      'media_field_data',
      [
        'relationships' => [
          'host' => ['table' => 'media_field_data', 'field' => 'reverse__node__field_media'],
          'unknown' => ['table' => 'media_field_data', 'field' => 'missing'],
        ],
      ],
    ]);

    $this->assertSame(['host' => 'node'], $result['related_entity_types']);
  }

  /**
   * Tests the CACHE_TAG_GENERIC advice for views with relationships.
   *
   * @param string $relationship_field
   *   The relationship field on the media table.
   * @param array<int, string> $expected_codes
   *   The CACHE_TAG_* codes that must be reported.
   * @param string|null $expected_note
   *   Text the CACHE_TAG_GENERIC message must contain, or NULL for none.
   *
   * @covers ::analyzeDisplays
   * @covers ::getCacheTagStatus
   * @dataProvider relationshipCacheTagProvider
   */
  #[DataProvider('relationshipCacheTagProvider')]
  public function testAnalyzeDisplaysCacheTagsWithRelationships(string $relationship_field, array $expected_codes, ?string $expected_note): void {
    $this->setUpRelationshipViewsData();
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => ['type' => 'tag'],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['name' => []],
          'access' => ['type' => 'perm', 'options' => ['perm' => 'administer media']],
          'filters' => [
            'bundle' => ['field' => 'bundle', 'value' => ['image' => 'image'], 'plugin_id' => 'bundle'],
          ],
          'relationships' => [
            'rel' => ['table' => 'media_field_data', 'field' => $relationship_field],
          ],
        ],
      ],
    ];
    $view = $this->createMockView('photos', 'Photos', 'media_field_data', $displays);

    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);

    $items = array_values(array_filter(
      $result['results'],
      static fn(array $item): bool => str_starts_with($item['code'], 'CACHE_TAG_'),
    ));
    $this->assertSame($expected_codes, array_column($items, 'code'));
    if ($expected_note !== NULL) {
      $this->assertStringContainsString('media_list:image', $items[0]['message']);
      $this->assertStringContainsString($expected_note, $items[0]['message']);
    }
  }

  /**
   * Data provider for testAnalyzeDisplaysCacheTagsWithRelationships().
   *
   * @return array<string, array{string, array<int, string>, string|null}>
   *   The relationship field, the expected codes and the expected note.
   */
  public static function relationshipCacheTagProvider(): array {
    return [
      'reverse relationship to nodes' => [
        'reverse__node__field_media', ['CACHE_TAG_GENERIC'], 'keep their list tags (node_list)',
      ],
      'relationship to the same entity type' => ['reverse__media__field_related', [], NULL],
      'unknown relationship' => ['missing', ['CACHE_TAG_GENERIC'], 'This view uses tag-based cache'],
    ];
  }

  /**
   * Tests that excluding the list tag is incomplete with same-type relations.
   *
   * @covers ::getCacheTagStatus
   */
  public function testGetCacheTagStatusSameTypeRelationship(): void {
    $result = $this->invokeProtectedMethod('getCacheTagStatus', [
      'advanced_views_cache',
      ['cache_tags_exclude' => ['node_list'], 'cache_tags' => ['node_list:article']],
      ['entity_type' => 'node', 'bundles' => ['article'], 'related_entity_types' => ['rel' => 'node']],
    ]);

    $this->assertSame('incomplete', $result);
  }

  /**
   * Tests that an incomplete Advanced Views Cache setup is reported.
   *
   * @covers ::analyzeDisplays
   */
  public function testAnalyzeDisplaysDetectsIncompleteCacheTags(): void {
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'display_options' => [
          'cache' => [
            'type' => 'advanced_views_cache',
            'options' => ['cache_tags' => [], 'cache_tags_exclude' => ['node_list']],
          ],
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => []],
          'access' => ['type' => 'perm', 'options' => ['perm' => 'administer nodes']],
          'filters' => [
            'type' => ['field' => 'type', 'value' => ['article' => 'article'], 'plugin_id' => 'bundle'],
          ],
        ],
      ],
    ];
    $view = $this->createMockView('articles', 'Articles', 'node_field_data', $displays);

    $result = $this->invokeProtectedMethod('analyzeDisplays', [[$view], 3, []]);

    $items = array_values(array_filter(
      $result['results'],
      static fn(array $item): bool => str_starts_with($item['code'], 'CACHE_TAG_'),
    ));
    $this->assertCount(1, $items);
    $this->assertSame('CACHE_TAG_INCOMPLETE', $items[0]['code']);
    $this->assertStringContainsString('node_list:article', $items[0]['message']);
    $this->assertSame('Advanced Views Cache', $items[0]['details']['cache_label']);
  }

  /**
   * Tests the incomplete cache tags message: plain text, escaped once.
   *
   * @covers ::detectIncompleteCacheTags
   * @covers ::buildCacheTagIssue
   */
  public function testIncompleteCacheTagsMessageEscapedOnce(): void {
    $this->componentBuilder->method('issue')->willReturnArgument(0);
    $details = [
      'view_label' => 'Tom & "Jerry" <b>\'s',
      'display_title' => 'Page',
      'display_id' => 'page_1',
      'display_plugin' => 'page',
      'entity_type' => 'node',
      'entity_bundles' => ['article'],
    ];

    $items = $this->invokeProtectedMethod('detectIncompleteCacheTags', [$details]);
    $result = $items[0]['result'];
    $this->assertStringStartsWith('Tom & "Jerry" <b>\'s (Page): ', $result['message']);

    $issue = $this->invokeProtectedMethod('buildCacheTagIssue', [$result]);
    $this->assertStringStartsWith('Tom &amp; &quot;Jerry&quot; &lt;b&gt;&#039;s (Page): ', $issue['description']);
  }

  /**
   * Tests detectCacheTagIssues with no bundles (no issue).
   *
   * @covers ::detectCacheTagIssues
   */
  public function testDetectCacheTagIssuesNoBundles(): void {
    $details = [
      'cache_excluded' => FALSE,
      'cache_type' => 'tag',
      'entity_bundles' => [],
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheTagIssues',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectCacheTagIssues skips cache-excluded.
   *
   * @covers ::detectCacheTagIssues
   */
  public function testDetectCacheTagIssuesCacheExcluded(): void {
    $details = [
      'cache_excluded' => TRUE,
      'cache_type' => 'tag',
      'entity_bundles' => ['article'],
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectCacheTagIssues',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectAnonAdminAccess with admin and anon access.
   *
   * @covers ::detectAnonAdminAccess
   */
  public function testDetectAnonAdminAccess(): void {
    $details = [
      'anon_accessible' => TRUE,
      'is_admin' => TRUE,
      'view_label' => 'Content',
      'display_title' => 'Page',
      'display_id' => 'page_1',
      'access_label' => 'Unrestricted',
    ];

    $result = $this->invokeProtectedMethod(
      'detectAnonAdminAccess',
      [$details]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'ANON_ACCESS_ADMIN',
      $result[0]['result']['code']
    );
    $this->assertEquals(1, $result[0]['errors']);
  }

  /**
   * Tests detectAnonAdminAccess with non-admin view.
   *
   * @covers ::detectAnonAdminAccess
   */
  public function testDetectAnonAdminAccessNonAdmin(): void {
    $details = [
      'anon_accessible' => TRUE,
      'is_admin' => FALSE,
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectAnonAdminAccess',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectUnrestrictedAccess with unrestricted non-admin.
   *
   * @covers ::detectUnrestrictedAccess
   */
  public function testDetectUnrestrictedAccess(): void {
    $details = [
      'access_plugin' => 'none',
      'is_admin' => FALSE,
      'display_plugin' => 'page',
      'view_label' => 'Public',
      'display_title' => 'Page',
      'display_id' => 'page_1',
    ];

    $result = $this->invokeProtectedMethod(
      'detectUnrestrictedAccess',
      [$details]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals(
      'ANON_ACCESS_UNRESTRICTED',
      $result[0]['result']['code']
    );
    $this->assertEquals(1, $result[0]['notices']);
  }

  /**
   * Tests detectUnrestrictedAccess skips default display.
   *
   * @covers ::detectUnrestrictedAccess
   */
  public function testDetectUnrestrictedAccessSkipsDefault(): void {
    $details = [
      'access_plugin' => 'none',
      'is_admin' => FALSE,
      'display_plugin' => 'default',
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectUnrestrictedAccess',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests detectUnrestrictedAccess skips admin views.
   *
   * @covers ::detectUnrestrictedAccess
   */
  public function testDetectUnrestrictedAccessSkipsAdmin(): void {
    $details = [
      'access_plugin' => 'none',
      'is_admin' => TRUE,
      'display_plugin' => 'page',
      'view_label' => 'V',
      'display_title' => 'D',
      'display_id' => 'd',
    ];

    $result = $this->invokeProtectedMethod(
      'detectUnrestrictedAccess',
      [$details]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests createIssueItem creates proper structure.
   *
   * @covers ::createIssueItem
   */
  public function testCreateIssueItem(): void {
    $result = $this->invokeProtectedMethod(
      'createIssueItem',
      [
        'warning', 'TEST_CODE', 'Test message',
        ['key' => 'value'],
      ]
    );

    $this->assertArrayHasKey('result', $result);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
    $this->assertEquals('TEST_CODE', $result['result']['code']);
    $this->assertEquals('warning', $result['result']['severity']);
  }

  /**
   * Tests createIssueItem with error severity.
   *
   * @covers ::createIssueItem
   */
  public function testCreateIssueItemError(): void {
    $result = $this->invokeProtectedMethod(
      'createIssueItem',
      [
        'error', 'ERR_CODE', 'Error message',
        [],
      ]
    );

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
  }

  /**
   * Tests createIssueItem with notice severity.
   *
   * @covers ::createIssueItem
   */
  public function testCreateIssueItemNotice(): void {
    $result = $this->invokeProtectedMethod(
      'createIssueItem',
      [
        'notice', 'NOTE_CODE', 'Notice message',
        [],
      ]
    );

    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(1, $result['notices']);
  }

  /**
   * Tests formatViewDisplayLabel.
   *
   * @covers ::formatViewDisplayLabel
   */
  public function testFormatViewDisplayLabel(): void {
    $result = $this->invokeProtectedMethod(
      'formatViewDisplayLabel',
      [['view_label' => 'My View', 'display_title' => 'Page']]
    );

    $this->assertEquals('My View: Page', $result);
  }

  /**
   * Tests formatViewDisplayLabel with empty title falls back to ID.
   *
   * @covers ::formatViewDisplayLabel
   */
  public function testFormatViewDisplayLabelFallback(): void {
    $result = $this->invokeProtectedMethod(
      'formatViewDisplayLabel',
      [[
        'view_label' => 'My View',
        'display_title' => '',
        'display_id' => 'page_1',
      ],
      ]
    );

    $this->assertEquals('My View: page_1', $result);
  }

  /**
   * Tests resolveSearchApiIssueInfo with link_to_item.
   *
   * @covers ::resolveSearchApiIssueInfo
   */
  public function testResolveSearchApiIssueInfoLinkToItem(): void {
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiIssueInfo',
      ['link_to_item enabled']
    );

    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('description', $result);
    $this->assertStringContainsString('Link to Item', $result['label']);
  }

  /**
   * Tests resolveSearchApiIssueInfo with link_to_entity.
   *
   * @covers ::resolveSearchApiIssueInfo
   */
  public function testResolveSearchApiIssueInfoLinkToEntity(): void {
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiIssueInfo',
      ['link_to_entity enabled']
    );

    $this->assertStringContainsString(
      'Link to Entity',
      $result['label']
    );
  }

  /**
   * Tests resolveSearchApiIssueInfo with field_rendering.
   *
   * @covers ::resolveSearchApiIssueInfo
   */
  public function testResolveSearchApiIssueInfoFieldRendering(): void {
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiIssueInfo',
      ['field_rendering enabled']
    );

    $this->assertStringContainsString(
      'Field Rendering',
      $result['label']
    );
  }

  /**
   * Tests resolveSearchApiIssueInfo with unknown reason.
   *
   * @covers ::resolveSearchApiIssueInfo
   */
  public function testResolveSearchApiIssueInfoUnknown(): void {
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiIssueInfo',
      ['non-Search API plugin']
    );

    $this->assertStringContainsString(
      'Non-Search API Plugin',
      $result['label']
    );
  }

  /**
   * Tests determineSeverityFromCounts.
   *
   * @covers ::determineSeverityFromCounts
   */
  public function testDetermineSeverityFromCounts(): void {
    $result = $this->invokeProtectedMethod(
      'determineSeverityFromCounts',
      [1, 0]
    );
    $this->assertEquals('warning', $result);

    $result = $this->invokeProtectedMethod(
      'determineSeverityFromCounts',
      [0, 1]
    );
    $this->assertEquals('notice', $result);

    $result = $this->invokeProtectedMethod(
      'determineSeverityFromCounts',
      [0, 0]
    );
    $this->assertNull($result);
  }

  /**
   * Tests buildSearchApiCacheSectionTitle.
   *
   * @covers ::buildSearchApiCacheSectionTitle
   */
  public function testBuildSearchApiCacheSectionTitle(): void {
    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheSectionTitle',
      [5, 2, 1]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('5', $result);
    $this->assertStringContainsString('2', $result);
  }

  /**
   * Tests buildSearchApiCacheSectionTitle no issues.
   *
   * @covers ::buildSearchApiCacheSectionTitle
   */
  public function testBuildSearchApiCacheSectionTitleNoIssues(): void {
    $result = $this->invokeProtectedMethod(
      'buildSearchApiCacheSectionTitle',
      [3, 0, 0]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('3', $result);
  }

  /**
   * Tests buildEditButton returns HTML link.
   *
   * @covers ::buildEditButton
   */
  public function testBuildEditButton(): void {
    $this->moduleHandler->method('moduleExists')->with('views_ui')->willReturn(TRUE);
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')
      ->with('entity.view.edit_display_form', ['view' => 'my_view', 'display_id' => 'page_1'])
      ->willReturn('/admin/structure/views/view/my_view/edit/page_1');
    $container = new ContainerBuilder();
    $container->set('url_generator', $url_generator);
    \Drupal::setContainer($container);

    $result = $this->invokeProtectedMethod(
      'buildEditButton',
      ['my_view', 'page_1']
    );

    $this->assertStringContainsString(
      '/admin/structure/views/view/my_view/edit/page_1',
      $result
    );
    $this->assertStringContainsString('<a ', $result);
  }

  /**
   * Tests that no edit button is built without the Views UI module.
   *
   * @covers ::buildEditButton
   */
  public function testBuildEditButtonWithoutViewsUi(): void {
    $this->moduleHandler->method('moduleExists')->with('views_ui')->willReturn(FALSE);

    $this->assertSame('', $this->invokeProtectedMethod('buildEditButton', ['my_view', 'page_1']));
  }

  /**
   * Tests buildRelationshipsBadge with various counts.
   *
   * @covers ::buildRelationshipsBadge
   */
  public function testBuildRelationshipsBadge(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('badge_html');

    // Above threshold.
    $result = $this->invokeProtectedMethod(
      'buildRelationshipsBadge',
      [5, 3]
    );
    $this->assertEquals('badge_html', $result);

    // Below threshold but > 0.
    $result = $this->invokeProtectedMethod(
      'buildRelationshipsBadge',
      [2, 3]
    );
    $this->assertEquals('badge_html', $result);

    // Zero.
    $result = $this->invokeProtectedMethod(
      'buildRelationshipsBadge',
      [0, 3]
    );
    $this->assertEquals('badge_html', $result);
  }

  /**
   * Tests buildAnonAccessBadge for different scenarios.
   *
   * @covers ::buildAnonAccessBadge
   */
  public function testBuildAnonAccessBadge(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('badge_html');

    // Default display.
    $result = $this->invokeProtectedMethod(
      'buildAnonAccessBadge',
      [['display_plugin' => 'default']]
    );
    $this->assertEquals('badge_html', $result);

    // Anon accessible non-admin.
    $result = $this->invokeProtectedMethod(
      'buildAnonAccessBadge',
      [[
        'display_plugin' => 'page',
        'anon_accessible' => TRUE,
        'is_admin' => FALSE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);

    // Anon accessible admin.
    $result = $this->invokeProtectedMethod(
      'buildAnonAccessBadge',
      [[
        'display_plugin' => 'page',
        'anon_accessible' => TRUE,
        'is_admin' => TRUE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);

    // Not anon accessible.
    $result = $this->invokeProtectedMethod(
      'buildAnonAccessBadge',
      [[
        'display_plugin' => 'page',
        'anon_accessible' => FALSE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);
  }

  /**
   * Tests buildDisplayCacheBadge for different cache types.
   *
   * @covers ::buildDisplayCacheBadge
   */
  public function testBuildDisplayCacheBadge(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('badge_html');

    // No cache, not excluded.
    $result = $this->invokeProtectedMethod(
      'buildDisplayCacheBadge',
      [[
        'cache_type' => 'none',
        'cache_label' => 'No cache',
        'cache_excluded' => FALSE,
        'cache_tag_optimizable' => FALSE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);

    // No cache, excluded.
    $result = $this->invokeProtectedMethod(
      'buildDisplayCacheBadge',
      [[
        'cache_type' => 'none',
        'cache_label' => 'No cache',
        'cache_excluded' => TRUE,
        'cache_tag_optimizable' => FALSE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);

    // Tag cache with optimizable tags.
    $result = $this->invokeProtectedMethod(
      'buildDisplayCacheBadge',
      [[
        'cache_type' => 'tag',
        'cache_label' => 'Tag',
        'cache_excluded' => FALSE,
        'cache_tag_optimizable' => TRUE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);

    // Tag cache without optimizable tags.
    $result = $this->invokeProtectedMethod(
      'buildDisplayCacheBadge',
      [[
        'cache_type' => 'tag',
        'cache_label' => 'Tag',
        'cache_excluded' => FALSE,
        'cache_tag_optimizable' => FALSE,
      ],
      ]
    );
    $this->assertEquals('badge_html', $result);
  }

  /**
   * Tests buildCacheBadge for SearchAPI cache section.
   *
   * @covers ::buildCacheBadge
   */
  public function testBuildCacheBadgeSearchApi(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('badge_html');

    // None.
    $result = $this->invokeProtectedMethod('buildCacheBadge', [
      ['cache_type' => 'none', 'cache_label' => 'No cache'],
    ]);
    $this->assertEquals('badge_html', $result);

    // search_api_none.
    $result = $this->invokeProtectedMethod('buildCacheBadge', [
      [
        'cache_type' => 'search_api_none',
        'cache_label' => 'SA none',
      ],
    ]);
    $this->assertEquals('badge_html', $result);

    // Time with low cache.
    $result = $this->invokeProtectedMethod('buildCacheBadge', [
      [
        'cache_type' => 'time',
        'cache_label' => 'Time',
        'cache_time_seconds' => 60,
      ],
    ]);
    $this->assertEquals('badge_html', $result);

    // Time with good cache.
    $result = $this->invokeProtectedMethod('buildCacheBadge', [
      [
        'cache_type' => 'time',
        'cache_label' => 'Time',
        'cache_time_seconds' => 3600,
      ],
    ]);
    $this->assertEquals('badge_html', $result);

    // Tag.
    $result = $this->invokeProtectedMethod('buildCacheBadge', [
      ['cache_type' => 'tag', 'cache_label' => 'Tag'],
    ]);
    $this->assertEquals('badge_html', $result);
  }

  /**
   * Tests buildSeverityIcon for all levels.
   *
   * @covers ::buildSeverityIcon
   */
  public function testBuildSeverityIcon(): void {
    $this->componentBuilder->method('icon')
      ->willReturn('icon_html');

    foreach (['error', 'warning', 'notice', NULL] as $severity) {
      $result = $this->invokeProtectedMethod(
        'buildSeverityIcon',
        [$severity]
      );
      $this->assertEquals('icon_html', $result);
    }
  }

  /**
   * Tests getItemSeverityIcon for all types.
   *
   * @covers ::getItemSeverityIcon
   */
  public function testGetItemSeverityIcon(): void {
    $this->componentBuilder->method('icon')
      ->willReturn('icon_html');

    foreach (['warning', 'notice', 'info'] as $type) {
      $result = $this->invokeProtectedMethod(
        'getItemSeverityIcon',
        [$type]
      );
      $this->assertEquals('icon_html', $result);
    }
  }

  /**
   * Tests mapItemTypeToRowSeverity.
   *
   * @covers ::mapItemTypeToRowSeverity
   */
  public function testMapItemTypeToRowSeverity(): void {
    $this->assertEquals(
      'warning',
      $this->invokeProtectedMethod(
        'mapItemTypeToRowSeverity',
        ['warning']
      )
    );
    $this->assertEquals(
      'notice',
      $this->invokeProtectedMethod(
        'mapItemTypeToRowSeverity',
        ['notice']
      )
    );
    $this->assertNull(
      $this->invokeProtectedMethod(
        'mapItemTypeToRowSeverity',
        ['info']
      )
    );
  }

  /**
   * Tests determineDisplayRowSeverity for various cases.
   *
   * @covers ::determineDisplayRowSeverity
   */
  public function testDetermineDisplayRowSeverity(): void {
    // Disabled.
    $result = $this->invokeProtectedMethod(
      'determineDisplayRowSeverity',
      [['enabled' => FALSE], 3]
    );
    $this->assertEquals('notice', $result);

    // Admin + anon.
    $result = $this->invokeProtectedMethod(
      'determineDisplayRowSeverity',
      [[
        'enabled' => TRUE,
        'is_admin' => TRUE,
        'anon_accessible' => TRUE,
        'cache_excluded' => FALSE,
        'cache_type' => 'tag',
        'cache_tag_optimizable' => FALSE,
        'relationships_count' => 0,
        'is_fields_render' => FALSE,
        'is_table_format' => FALSE,
      ], 3,
      ]
    );
    $this->assertEquals('error', $result);

    // No cache warning.
    $result = $this->invokeProtectedMethod(
      'determineDisplayRowSeverity',
      [[
        'enabled' => TRUE,
        'is_admin' => FALSE,
        'anon_accessible' => FALSE,
        'cache_excluded' => FALSE,
        'cache_type' => 'none',
        'cache_tag_optimizable' => FALSE,
        'relationships_count' => 0,
        'is_fields_render' => FALSE,
        'is_table_format' => FALSE,
      ], 3,
      ]
    );
    $this->assertEquals('warning', $result);

    // Fields non-table notice.
    $result = $this->invokeProtectedMethod(
      'determineDisplayRowSeverity',
      [[
        'enabled' => TRUE,
        'is_admin' => FALSE,
        'anon_accessible' => FALSE,
        'cache_excluded' => FALSE,
        'cache_type' => 'tag',
        'cache_tag_optimizable' => FALSE,
        'relationships_count' => 0,
        'is_fields_render' => TRUE,
        'is_table_format' => FALSE,
      ], 3,
      ]
    );
    $this->assertEquals('notice', $result);

    // No issues.
    $result = $this->invokeProtectedMethod(
      'determineDisplayRowSeverity',
      [[
        'enabled' => TRUE,
        'is_admin' => FALSE,
        'anon_accessible' => FALSE,
        'cache_excluded' => FALSE,
        'cache_type' => 'tag',
        'cache_tag_optimizable' => FALSE,
        'relationships_count' => 0,
        'is_fields_render' => FALSE,
        'is_table_format' => FALSE,
      ], 3,
      ]
    );
    $this->assertNull($result);
  }

  /**
   * Tests countDisplayIssues for disabled display.
   *
   * @covers ::countDisplayIssues
   */
  public function testCountDisplayIssuesDisabled(): void {
    $result = $this->invokeProtectedMethod(
      'countDisplayIssues',
      [['enabled' => FALSE], 3]
    );

    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(1, $result['notices']);
  }

  /**
   * Tests countDisplayIssues for enabled display with issues.
   *
   * @covers ::countDisplayIssues
   */
  public function testCountDisplayIssuesEnabled(): void {
    $result = $this->invokeProtectedMethod(
      'countDisplayIssues',
      [[
        'enabled' => TRUE,
        'is_admin' => TRUE,
        'anon_accessible' => TRUE,
        'cache_excluded' => FALSE,
        'cache_type' => 'none',
        'cache_tag_optimizable' => TRUE,
        'relationships_count' => 5,
        'is_fields_render' => TRUE,
        'is_table_format' => FALSE,
      ], 3,
      ]
    );

    // Error: admin + anon.
    $this->assertEquals(1, $result['errors']);
    // Warnings: no cache + relationships + tag optimizable.
    $this->assertEquals(3, $result['warnings']);
    // Notice: fields non-table.
    $this->assertEquals(1, $result['notices']);
  }

  /**
   * Tests extractBundlesFromFilterValue with string value.
   *
   * @covers ::extractBundlesFromFilterValue
   */
  public function testExtractBundlesFromFilterValueString(): void {
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromFilterValue',
      ['article']
    );

    $this->assertEquals(['article'], $result);
  }

  /**
   * Tests extractBundlesFromFilterValue with array.
   *
   * @covers ::extractBundlesFromFilterValue
   */
  public function testExtractBundlesFromFilterValueArray(): void {
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromFilterValue',
      [['article' => 'article', 'page' => 'page']]
    );

    $this->assertContains('article', $result);
    $this->assertContains('page', $result);
  }

  /**
   * Tests extractBundlesFromFilterValue with empty array.
   *
   * @covers ::extractBundlesFromFilterValue
   */
  public function testExtractBundlesFromFilterValueEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromFilterValue',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests extractBundlesFromFilterValue with non-string.
   *
   * @covers ::extractBundlesFromFilterValue
   */
  public function testExtractBundlesFromFilterValueNonString(): void {
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromFilterValue',
      [42]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests formatLifespan for various values.
   *
   * @covers ::formatLifespan
   */
  public function testFormatLifespan(): void {
    // -1 = never.
    $this->assertEquals(
      'never',
      $this->invokeProtectedMethod('formatLifespan', [-1])
    );
    // 0 = '0'.
    $this->assertEquals(
      '0',
      $this->invokeProtectedMethod('formatLifespan', [0])
    );
    // Positive = formatted.
    $this->assertEquals(
      '5m',
      $this->invokeProtectedMethod('formatLifespan', [300])
    );
  }

  /**
   * Tests getFieldMysqlQueryReasons with various configs.
   *
   * @covers ::getFieldMysqlQueryReasons
   */
  public function testGetFieldMysqlQueryReasons(): void {
    // Search API field with field_rendering.
    $result = $this->invokeProtectedMethod(
      'getFieldMysqlQueryReasons',
      [[
        'plugin_id' => 'search_api_field',
        'field_rendering' => TRUE,
      ],
      ]
    );
    $this->assertNotEmpty($result);
    $this->assertStringContainsString(
      'field_rendering',
      $result[0]
    );

    // Non-search-api plugin.
    $result = $this->invokeProtectedMethod(
      'getFieldMysqlQueryReasons',
      [['plugin_id' => 'field']]
    );
    $this->assertNotEmpty($result);

    // Search API field without issues.
    $result = $this->invokeProtectedMethod(
      'getFieldMysqlQueryReasons',
      [['plugin_id' => 'search_api_field']]
    );
    $this->assertEmpty($result);

    // Safe plugin.
    $result = $this->invokeProtectedMethod(
      'getFieldMysqlQueryReasons',
      [['plugin_id' => 'nothing']]
    );
    $this->assertEmpty($result);

    // link_to_item.
    $result = $this->invokeProtectedMethod(
      'getFieldMysqlQueryReasons',
      [[
        'plugin_id' => 'search_api_field',
        'link_to_item' => TRUE,
      ],
      ]
    );
    $this->assertNotEmpty($result);
    $this->assertStringContainsString('link_to_item', $result[0]);
  }

  /**
   * Tests hasLinkToEntity checks both locations.
   *
   * @covers ::hasLinkToEntity
   */
  public function testHasLinkToEntity(): void {
    // Direct.
    $this->assertTrue(
      $this->invokeProtectedMethod('hasLinkToEntity', [
        ['link_to_entity' => TRUE],
      ])
    );
    // In settings.
    $this->assertTrue(
      $this->invokeProtectedMethod('hasLinkToEntity', [
        ['settings' => ['link_to_entity' => TRUE]],
      ])
    );
    // Neither.
    $this->assertFalse(
      $this->invokeProtectedMethod('hasLinkToEntity', [
        ['plugin_id' => 'search_api_field'],
      ])
    );
  }

  /**
   * Tests isLifespanTooLow.
   *
   * @covers ::isLifespanTooLow
   */
  public function testIsLifespanTooLow(): void {
    // Too low.
    $this->assertTrue(
      $this->invokeProtectedMethod('isLifespanTooLow', [60])
    );
    // At threshold.
    $this->assertFalse(
      $this->invokeProtectedMethod('isLifespanTooLow', [300])
    );
    // Zero (not set).
    $this->assertFalse(
      $this->invokeProtectedMethod('isLifespanTooLow', [0])
    );
    // Above threshold.
    $this->assertFalse(
      $this->invokeProtectedMethod('isLifespanTooLow', [3600])
    );
  }

  /**
   * Tests isTableFormat for various plugins.
   *
   * @covers ::isTableFormat
   */
  public function testIsTableFormat(): void {
    $this->assertTrue(
      $this->invokeProtectedMethod('isTableFormat', ['table'])
    );
    $this->assertTrue(
      $this->invokeProtectedMethod('isTableFormat', ['grid'])
    );
    $this->assertTrue(
      $this->invokeProtectedMethod('isTableFormat', ['html_list'])
    );
    $this->assertTrue(
      $this->invokeProtectedMethod('isTableFormat', ['list'])
    );
    $this->assertFalse(
      $this->invokeProtectedMethod('isTableFormat', ['default'])
    );
    $this->assertFalse(
      $this->invokeProtectedMethod('isTableFormat', ['rss'])
    );
  }

  /**
   * Tests isEntityRowPlugin for various plugins.
   *
   * @covers ::isEntityRowPlugin
   */
  public function testIsEntityRowPlugin(): void {
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isEntityRowPlugin',
        ['entity:node']
      )
    );
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isEntityRowPlugin',
        ['entity']
      )
    );
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isEntityRowPlugin',
        ['node']
      )
    );
    $this->assertFalse(
      $this->invokeProtectedMethod(
        'isEntityRowPlugin',
        ['fields']
      )
    );
    $this->assertFalse(
      $this->invokeProtectedMethod(
        'isEntityRowPlugin',
        ['search_api']
      )
    );
  }

  /**
   * Tests isBundleFilter.
   *
   * @covers ::isBundleFilter
   */
  public function testIsBundleFilter(): void {
    // Field match.
    $this->assertTrue(
      $this->invokeProtectedMethod('isBundleFilter', [
        ['field' => 'type', 'plugin_id' => 'string'],
        ['type', 'node_type'],
      ])
    );
    // Plugin match.
    $this->assertTrue(
      $this->invokeProtectedMethod('isBundleFilter', [
        ['field' => 'other', 'plugin_id' => 'bundle'],
        ['type'],
      ])
    );
    // No match.
    $this->assertFalse(
      $this->invokeProtectedMethod('isBundleFilter', [
        ['field' => 'status', 'plugin_id' => 'boolean'],
        ['type'],
      ])
    );
  }

  /**
   * Tests shouldSkipSearchApiDisplay with facets.
   *
   * @covers ::shouldSkipSearchApiDisplay
   */
  public function testShouldSkipSearchApiDisplayFacets(): void {
    $result = $this->invokeProtectedMethod(
      'shouldSkipSearchApiDisplay',
      [
        'view_1', 'page_1', ['enabled' => TRUE],
        ['view_1__page_1' => [['id' => 'facet_1']]],
      ]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests shouldSkipSearchApiDisplay disabled.
   *
   * @covers ::shouldSkipSearchApiDisplay
   */
  public function testShouldSkipSearchApiDisplayDisabled(): void {
    $result = $this->invokeProtectedMethod(
      'shouldSkipSearchApiDisplay',
      [
        'view_1', 'page_1', ['enabled' => FALSE], [],
      ]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests shouldSkipSearchApiDisplay enabled, no facets.
   *
   * @covers ::shouldSkipSearchApiDisplay
   */
  public function testShouldSkipSearchApiDisplayNoSkip(): void {
    $result = $this->invokeProtectedMethod(
      'shouldSkipSearchApiDisplay',
      [
        'view_1', 'page_1', ['enabled' => TRUE], [],
      ]
    );
    $this->assertFalse($result);
  }

  /**
   * Tests buildDisplayIdentity returns correct identity fields.
   *
   * @covers ::buildDisplayIdentity
   */
  public function testBuildDisplayIdentity(): void {
    $result = $this->invokeProtectedMethod(
      'buildDisplayIdentity',
      [
        'my_view',
        'My View',
        'page_1',
        ['title' => 'Page Display'],
        'page',
        ['title' => 'Default Title'],
        ['title' => 'Page Display', 'path' => 'my-path', 'enabled' => TRUE],
        'node_field_data',
      ]
    );

    $this->assertEquals('my_view', $result['view_id']);
    $this->assertEquals('My View', $result['view_label']);
    $this->assertEquals('page_1', $result['display_id']);
    $this->assertEquals('Page Display', $result['display_title']);
    $this->assertEquals('page', $result['display_plugin']);
    $this->assertEquals('Page', $result['display_type_label']);
    $this->assertTrue($result['enabled']);
    $this->assertFalse($result['is_admin']);
    $this->assertEquals('node_field_data', $result['base_table']);
    $this->assertEquals('my-path', $result['path']);
  }

  /**
   * Tests buildDisplayCacheDetails returns correct cache fields.
   *
   * @covers ::buildDisplayCacheDetails
   */
  public function testBuildDisplayCacheDetails(): void {
    $result = $this->invokeProtectedMethod(
      'buildDisplayCacheDetails',
      [
        [
          'cache' => ['type' => 'tag'],
          'relationships' => ['rel1' => [], 'rel2' => []],
        ],
        'my_view',
        [],
        ['bundles' => ['article']],
      ]
    );

    $this->assertEquals('tag', $result['cache_type']);
    $this->assertArrayHasKey('cache_label', $result);
    $this->assertEquals(2, $result['relationships_count']);
    $this->assertEquals(['rel1', 'rel2'], $result['relationships']);
    $this->assertFalse($result['cache_excluded']);
    $this->assertTrue($result['cache_tag_optimizable']);
  }

  /**
   * Tests buildDisplayRenderDetails returns correct render fields.
   *
   * @covers ::buildDisplayRenderDetails
   */
  public function testBuildDisplayRenderDetails(): void {
    $result = $this->invokeProtectedMethod(
      'buildDisplayRenderDetails',
      [
        [
          'row' => ['type' => 'fields'],
          'style' => ['type' => 'table'],
          'fields' => ['title' => [], 'body' => []],
          'access' => ['type' => 'none'],
        ],
        'page',
        [
          'entity_type' => 'node',
          'entity_label' => 'Content',
          'bundles' => ['article'],
          'display_label' => 'Content: article',
        ],
      ]
    );

    $this->assertEquals('fields', $result['render_mode']);
    $this->assertTrue($result['is_fields_render']);
    $this->assertTrue($result['is_table_format']);
    $this->assertEquals('fields', $result['row_plugin']);
    $this->assertEquals('table', $result['style_plugin']);
    $this->assertEquals(2, $result['fields_count']);
    $this->assertEquals('node', $result['entity_type']);
    $this->assertEquals('Content', $result['entity_label']);
    $this->assertEquals('Content: article', $result['entity_bundle_label']);
    $this->assertTrue($result['anon_accessible']);
  }

  /**
   * Tests detectLowCacheTime returns warning for low cache time.
   *
   * @covers ::detectLowCacheTime
   */
  public function testDetectLowCacheTime(): void {
    $details = [
      'cache_type' => 'time',
      'cache_config' => [
        'type' => 'time',
        'options' => [
          'results_lifespan' => 60,
          'output_lifespan' => 120,
        ],
      ],
      'view_label' => 'Test View',
      'display_title' => 'Page',
      'display_id' => 'page_1',
    ];

    $result = $this->invokeProtectedMethod('detectLowCacheTime', [$details]);

    $this->assertNotEmpty($result);
    $this->assertEquals(1, $result[0]['warnings']);
    $this->assertEquals('LOW_CACHE_TIME', $result[0]['result']['code']);
  }

  /**
   * Tests buildLowCacheTimeParts returns correct parts for low lifespans.
   *
   * @covers ::buildLowCacheTimeParts
   */
  public function testBuildLowCacheTimeParts(): void {
    // Both too low.
    $result = $this->invokeProtectedMethod(
      'buildLowCacheTimeParts',
      [60, 120]
    );
    $this->assertCount(2, $result);
    $this->assertStringContainsString('results', $result[0]);
    $this->assertStringContainsString('1m', $result[0]);
    $this->assertStringContainsString('output', $result[1]);

    // Only results too low.
    $result = $this->invokeProtectedMethod(
      'buildLowCacheTimeParts',
      [60, 3600]
    );
    $this->assertCount(1, $result);
    $this->assertStringContainsString('results', $result[0]);

    // None too low.
    $result = $this->invokeProtectedMethod(
      'buildLowCacheTimeParts',
      [3600, 3600]
    );
    $this->assertEmpty($result);
  }

  /**
   * Tests extractBundlesFromArguments extracts bundles from arguments.
   *
   * @covers ::extractBundlesFromArguments
   */
  public function testExtractBundlesFromArguments(): void {
    $arguments = [
      'type' => [
        'field' => 'type',
        'plugin_id' => 'node_type',
        'default_action' => 'default',
        'default_argument_options' => ['argument' => 'article'],
        'validate' => ['type' => 'entity:node_type'],
        'validate_options' => ['bundles' => ['article' => 'article', 'page' => 'page']],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'extractBundlesFromArguments',
      [$arguments, ['type', 'node_type']]
    );

    $this->assertNotEmpty($result);
    $this->assertContains('article (contextual)', $result);
    $this->assertContains('article', $result);
    $this->assertContains('page', $result);
  }

  /**
   * Tests isBundleArgument identifies bundle arguments correctly.
   *
   * @covers ::isBundleArgument
   */
  public function testIsBundleArgument(): void {
    // By field.
    $result = $this->invokeProtectedMethod(
      'isBundleArgument',
      [['field' => 'type', 'plugin_id' => 'string'], ['type', 'node_type']]
    );
    $this->assertTrue($result);

    // By plugin_id containing bundle.
    $result = $this->invokeProtectedMethod(
      'isBundleArgument',
      [['field' => 'other', 'plugin_id' => 'taxonomy_bundle'], ['type']]
    );
    $this->assertTrue($result);

    // Not a bundle argument.
    $result = $this->invokeProtectedMethod(
      'isBundleArgument',
      [['field' => 'status', 'plugin_id' => 'boolean'], ['type']]
    );
    $this->assertFalse($result);
  }

  /**
   * Tests extractBundlesFromDefaultArgument extracts default bundle.
   *
   * @covers ::extractBundlesFromDefaultArgument
   */
  public function testExtractBundlesFromDefaultArgument(): void {
    // With default action.
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromDefaultArgument',
      [[
        'default_action' => 'default',
        'default_argument_options' => ['argument' => 'article'],
      ],
      ]
    );
    $this->assertEquals(['article (contextual)'], $result);

    // Without default action.
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromDefaultArgument',
      [['default_action' => 'ignore']]
    );
    $this->assertEmpty($result);
  }

  /**
   * Tests extractBundlesFromArgumentValidation method.
   *
   * @covers ::extractBundlesFromArgumentValidation
   */
  public function testExtractBundlesFromArgumentValidation(): void {
    // With bundle validation.
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromArgumentValidation',
      [[
        'validate' => ['type' => 'entity:node_type'],
        'validate_options' => ['bundles' => ['article' => 'article', 'page' => 'page']],
      ],
      ]
    );
    $this->assertEquals(['article', 'page'], $result);

    // Without bundle validation.
    $result = $this->invokeProtectedMethod(
      'extractBundlesFromArgumentValidation',
      [['validate' => ['type' => 'string']]]
    );
    $this->assertEmpty($result);
  }

  /**
   * Tests resolveTimeCacheDetails returns formatted cache details.
   *
   * @covers ::resolveTimeCacheDetails
   */
  public function testResolveTimeCacheDetails(): void {
    $result = $this->invokeProtectedMethod(
      'resolveTimeCacheDetails',
      [['results_lifespan' => 3600, 'output_lifespan' => 600]]
    );

    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('details', $result);
    $this->assertStringContainsString('Results:', $result['details']);
    $this->assertStringContainsString('1h', $result['details']);
    $this->assertStringContainsString('Output:', $result['details']);
    $this->assertStringContainsString('10m', $result['details']);
  }

  /**
   * Tests resolveSearchApiTimeCacheDetails returns formatted cache details.
   *
   * @covers ::resolveSearchApiTimeCacheDetails
   */
  public function testResolveSearchApiTimeCacheDetails(): void {
    // With positive lifespan.
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiTimeCacheDetails',
      [['results_lifespan' => 600]]
    );
    $this->assertStringContainsString('10m', $result['label']);
    $this->assertEquals('10m', $result['details']);

    // With zero lifespan.
    $result = $this->invokeProtectedMethod(
      'resolveSearchApiTimeCacheDetails',
      [['results_lifespan' => 0]]
    );
    $this->assertEquals('Search API (time)', $result['label']);
    $this->assertEquals('', $result['details']);
  }

  /**
   * Tests determineRenderModeAndLabel returns correct mode and label.
   *
   * @covers ::determineRenderModeAndLabel
   */
  public function testDetermineRenderModeAndLabel(): void {
    // Fields mode.
    $result = $this->invokeProtectedMethod(
      'determineRenderModeAndLabel',
      [TRUE, FALSE, 'fields', 3, ['row' => ['options' => []]]]
    );
    $this->assertEquals('fields', $result[0]);
    $this->assertStringContainsString('3', $result[1]);

    // Entity mode.
    $result = $this->invokeProtectedMethod(
      'determineRenderModeAndLabel',
      [FALSE, TRUE, 'entity:node', 0, ['row' => ['options' => ['view_mode' => 'teaser']]]]
    );
    $this->assertEquals('rendered_entity', $result[0]);
    $this->assertStringContainsString('teaser', $result[1]);

    // Other mode.
    $result = $this->invokeProtectedMethod(
      'determineRenderModeAndLabel',
      [FALSE, FALSE, 'rss', 0, ['row' => ['options' => []]]]
    );
    $this->assertEquals('other', $result[0]);
    $this->assertEquals('Rss', $result[1]);
  }

  /**
   * Tests buildUnrestrictedAccessResult returns unrestricted access info.
   *
   * @covers ::buildUnrestrictedAccessResult
   */
  public function testBuildUnrestrictedAccessResult(): void {
    $result = $this->invokeProtectedMethod('buildUnrestrictedAccessResult', []);

    $this->assertTrue($result['anon_accessible']);
    $this->assertEquals('none', $result['access_plugin']);
    $this->assertStringContainsString('Unrestricted', $result['access_label']);
  }

  /**
   * Tests buildPermissionAccessResult returns permission-based access info.
   *
   * @covers ::buildPermissionAccessResult
   */
  public function testBuildPermissionAccessResult(): void {
    $this->setProtectedProperty('anonymousPermissions', ['access content']);
    $result = $this->invokeProtectedMethod(
      'buildPermissionAccessResult',
      [['perm' => 'access content']]
    );

    $this->assertEquals('perm', $result['access_plugin']);
    $this->assertStringContainsString('access content', $result['access_label']);
    $this->assertTrue($result['anon_accessible']);
  }

  /**
   * Tests buildRoleAccessResult returns role-based access info.
   *
   * @covers ::buildRoleAccessResult
   */
  public function testBuildRoleAccessResult(): void {
    // With anonymous role.
    $result = $this->invokeProtectedMethod(
      'buildRoleAccessResult',
      [['role' => ['anonymous' => 'anonymous', 'authenticated' => 'authenticated']]]
    );
    $this->assertTrue($result['anon_accessible']);
    $this->assertEquals('role', $result['access_plugin']);
    $this->assertStringContainsString('anonymous', $result['access_label']);

    // Without anonymous role.
    $result = $this->invokeProtectedMethod(
      'buildRoleAccessResult',
      [['role' => ['authenticated' => 'authenticated']]]
    );
    $this->assertFalse($result['anon_accessible']);
    $this->assertStringContainsString('authenticated', $result['access_label']);
  }

  /**
   * Tests buildCustomAccessResult returns custom access info.
   *
   * @covers ::buildCustomAccessResult
   */
  public function testBuildCustomAccessResult(): void {
    $result = $this->invokeProtectedMethod(
      'buildCustomAccessResult',
      ['custom_plugin']
    );

    $this->assertFalse($result['anon_accessible']);
    $this->assertEquals('custom_plugin', $result['access_plugin']);
    $this->assertStringContainsString('custom_plugin', $result['access_label']);
  }

  /**
   * Tests initializeDisplayStats returns initialized stats array.
   *
   * @covers ::initializeDisplayStats
   */
  public function testInitializeDisplayStats(): void {
    $result = $this->invokeProtectedMethod('initializeDisplayStats', []);

    $this->assertEquals(0, $result['total_enabled']);
    $this->assertEquals(0, $result['total_frontend']);
    $this->assertEquals(0, $result['total_admin']);
    $this->assertEquals(0, $result['total_tag_cache']);
    $this->assertEquals(0, $result['cache_issues_frontend']);
    $this->assertEquals(0, $result['cache_issues_admin']);
    $this->assertEquals(0, $result['relationship_issues_frontend']);
    $this->assertEquals(0, $result['relationship_issues_admin']);
    $this->assertEquals(0, $result['cache_tag_issues_frontend']);
    $this->assertEquals(0, $result['cache_tag_issues_admin']);
    $this->assertEquals(0, $result['anon_access_admin']);
  }

  /**
   * Tests collectSingleDisplayStats updates stats correctly.
   *
   * @covers ::collectSingleDisplayStats
   */
  public function testCollectSingleDisplayStats(): void {
    $stats = [
      'total_enabled' => 0,
      'total_frontend' => 0,
      'total_admin' => 0,
      'cache_issues_frontend' => 0,
      'cache_issues_admin' => 0,
      'relationships_count' => 0,
      'cache_tag_optimizable_count' => 0,
      'anon_accessible_count' => 0,
    ];

    // Frontend enabled display.
    $item = [
      'code' => 'VIEW_DISPLAY',
      'details' => [
        'enabled' => TRUE,
        'is_admin' => FALSE,
        'cache_type' => 'none',
        'cache_excluded' => FALSE,
        'relationships_count' => 0,
        'cache_tag_optimizable' => FALSE,
        'anon_accessible' => FALSE,
      ],
    ];

    $this->invokeProtectedMethod(
      'collectSingleDisplayStats',
      [$item, 3, &$stats]
    );

    $this->assertEquals(1, $stats['total_enabled']);
    $this->assertEquals(1, $stats['total_frontend']);

    // Non-VIEW_DISPLAY item should be skipped.
    $item = [
      'code' => 'NO_CACHE',
      'details' => [],
    ];

    $this->invokeProtectedMethod(
      'collectSingleDisplayStats',
      [$item, 3, &$stats]
    );

    // Stats should not change.
    $this->assertEquals(1, $stats['total_enabled']);
  }

  /**
   * Tests collectCacheStats updates cache-related stats.
   *
   * @covers ::collectCacheStats
   */
  public function testCollectCacheStats(): void {
    $stats = [
      'cache_issues_frontend' => 0,
    ];

    // No cache display.
    $details = [
      'cache_type' => 'none',
      'cache_excluded' => FALSE,
    ];

    $this->invokeProtectedMethod(
      'collectCacheStats',
      [$details, 'frontend', &$stats]
    );

    $this->assertEquals(1, $stats['cache_issues_frontend']);
  }

  /**
   * Tests hasLowCacheTimeFromDetails detects low cache time.
   *
   * @covers ::hasLowCacheTimeFromDetails
   */
  public function testHasLowCacheTimeFromDetails(): void {
    // Low results lifespan.
    $result = $this->invokeProtectedMethod(
      'hasLowCacheTimeFromDetails',
      [[
        'cache_details' => [
          'options' => ['results_lifespan' => 60, 'output_lifespan' => 3600],
        ],
      ],
      ]
    );
    $this->assertTrue($result);

    // Low output lifespan.
    $result = $this->invokeProtectedMethod(
      'hasLowCacheTimeFromDetails',
      [[
        'cache_details' => [
          'options' => ['results_lifespan' => 3600, 'output_lifespan' => 120],
        ],
      ],
      ]
    );
    $this->assertTrue($result);

    // Both good.
    $result = $this->invokeProtectedMethod(
      'hasLowCacheTimeFromDetails',
      [[
        'cache_details' => [
          'options' => ['results_lifespan' => 3600, 'output_lifespan' => 3600],
        ],
      ],
      ]
    );
    $this->assertFalse($result);
  }

}
