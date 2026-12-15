<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;

/**
 * Unit tests for AuditAnalyzerBase abstract class.
 *
 * @coversDefaultClass \Drupal\audit\AuditAnalyzerBase
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditAnalyzerBaseTest extends UnitTestCase {

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The test analyzer instance.
   *
   * @var \Drupal\Tests\audit\Unit\TestAuditAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);
  }

  /**
   * Creates a test analyzer with the given plugin definition.
   *
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   * @param string $plugin_id
   *   The plugin ID.
   *
   * @return \Drupal\Tests\audit\Unit\TestAuditAnalyzer
   *   The test analyzer instance.
   */
  protected function createAnalyzer(array $plugin_definition, string $plugin_id = 'test_analyzer'): TestAuditAnalyzer {
    $analyzer = new TestAuditAnalyzer([], $plugin_id, $plugin_definition);

    // Inject the component builder via reflection.
    $reflection = new \ReflectionClass($analyzer);
    $property = $reflection->getProperty('ui');
    $property->setValue($analyzer, $this->componentBuilder);

    return $analyzer;
  }

  /**
   * Tests that label() returns value from plugin definition.
   *
   * @covers ::label
   */
  public function testLabelReturnsDefinitionValue(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer Label',
      'description' => 'Test description.',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->assertEquals('Test Analyzer Label', $this->analyzer->label());
  }

  /**
   * Tests description() with description key defined.
   *
   * @covers ::description
   */
  public function testDescriptionReturnsDefinitionValue(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
      'description' => 'Expected description text.',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->assertEquals('Expected description text.', $this->analyzer->description());
  }

  /**
   * Tests description() without description key returns empty string.
   *
   * @covers ::description
   */
  public function testDescriptionReturnsEmptyStringWhenNotDefined(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->assertEquals('', $this->analyzer->description());
  }

  /**
   * Tests getOutputDirectory() when defined in plugin definition.
   *
   * @covers ::getOutputDirectory
   */
  public function testGetOutputDirectoryWithDefinedValue(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
      'output_directory' => 'custom_directory',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->assertEquals('custom_directory', $this->analyzer->getOutputDirectory());
  }

  /**
   * Tests getOutputDirectory() defaults to plugin ID when not defined.
   *
   * @covers ::getOutputDirectory
   */
  public function testGetOutputDirectoryDefaultsToPluginId(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition, 'my_custom_plugin_id');

    $this->assertEquals('my_custom_plugin_id', $this->analyzer->getOutputDirectory());
  }

  /**
   * Tests buildConfigurationForm() returns empty array.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsEmptyArray(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $result = $this->analyzer->buildConfigurationForm([]);
    $this->assertEmpty($result);
  }

  /**
   * Tests checkRequirements() returns empty array.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmptyArray(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $result = $this->analyzer->checkRequirements();
    $this->assertEmpty($result);
  }

  /**
   * Tests createResult() returns correct structure.
   *
   * @covers ::createResult
   */
  public function testCreateResultStructure(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition, 'my_test_analyzer');

    // Use reflection to call protected method.
    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResult');

    $results = [
      ['severity' => 'error', 'code' => 'TEST_ERROR', 'message' => 'Test error'],
    ];

    $result = $method->invoke($this->analyzer, $results, 1, 2, 3);

    // Verify top-level structure.
    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);

    // Verify metadata structure.
    $this->assertArrayHasKey('analyzer', $result['metadata']);
    $this->assertArrayHasKey('timestamp', $result['metadata']);
    $this->assertEquals('my_test_analyzer', $result['metadata']['analyzer']);
    $this->assertIsString($result['metadata']['timestamp']);

    // Verify timestamp is in ATOM format.
    $this->assertMatchesRegularExpression(
      '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
      $result['metadata']['timestamp']
    );

    // Verify summary structure.
    $this->assertArrayHasKey('errors', $result['summary']);
    $this->assertArrayHasKey('warnings', $result['summary']);
    $this->assertArrayHasKey('notices', $result['summary']);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(2, $result['summary']['warnings']);
    $this->assertEquals(3, $result['summary']['notices']);

    // Verify results.
    $this->assertEquals($results, $result['results']);
  }

  /**
   * Tests createResult() with zero counts.
   *
   * @covers ::createResult
   */
  public function testCreateResultWithZeroCounts(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition, 'empty_analyzer');

    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResult');

    $result = $method->invoke($this->analyzer, [], 0, 0, 0);

    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
    $this->assertEmpty($result['results']);
    $this->assertEquals('empty_analyzer', $result['metadata']['analyzer']);
  }

  /**
   * Tests createResultItem() returns correct structure.
   *
   * @covers ::createResultItem
   */
  public function testCreateResultItemStructure(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    // Use reflection to call protected method.
    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResultItem');

    $details = ['file' => 'test.php', 'line' => 42];
    $result = $method->invoke($this->analyzer, 'error', 'ERR_CODE', 'Error message', $details);

    // Verify structure.
    $this->assertArrayHasKey('severity', $result);
    $this->assertArrayHasKey('code', $result);
    $this->assertArrayHasKey('message', $result);
    $this->assertArrayHasKey('details', $result);

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('ERR_CODE', $result['code']);
    $this->assertEquals('Error message', $result['message']);
    $this->assertEquals($details, $result['details']);
  }

  /**
   * Tests createResultItem() with default empty details.
   *
   * @covers ::createResultItem
   */
  public function testCreateResultItemWithDefaultDetails(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResultItem');

    // Call without details parameter (should default to empty array).
    $result = $method->invoke($this->analyzer, 'warning', 'WARN_CODE', 'Warning message');

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('WARN_CODE', $result['code']);
    $this->assertEquals('Warning message', $result['message']);
    $this->assertIsArray($result['details']);
    $this->assertEmpty($result['details']);
  }

  /**
   * Tests createResultItem() with different severity levels.
   *
   * @covers ::createResultItem
   */
  public function testCreateResultItemWithDifferentSeverities(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResultItem');

    $severities = ['error', 'warning', 'notice', 'info'];

    foreach ($severities as $severity) {
      $result = $method->invoke($this->analyzer, $severity, 'CODE', 'Message');
      $this->assertEquals($severity, $result['severity']);
    }
  }

  /**
   * Tests buildDetailedResults() with no checks defined.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsWithNoChecks(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $data = [
      '_files' => [],
      'score' => [],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertEmpty($result);
  }

  /**
   * Tests buildDetailedResults() with checks defined.
   *
   * @covers ::buildDetailedResults
   * @covers ::buildSectionData
   * @covers ::buildCheckSection
   */
  public function testBuildDetailedResults(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    // Configure the analyzer with test checks.
    $this->analyzer->setAuditChecks([
      'test_check' => [
        'label' => 'Test Check',
        'description' => 'A test check description.',
        'affects_score' => TRUE,
        'weight' => 50,
        'file_key' => 'test_file',
        'score_factor_key' => 'test_factor',
      ],
    ]);

    // Set up component builder mocks.
    $this->componentBuilder->expects($this->once())
      ->method('calculateCounters')
      ->with([])
      ->willReturn([
        'errors' => 0,
        'warnings' => 1,
        'notices' => 0,
        'info' => 0,
        'total' => 1,
      ]);

    $this->componentBuilder->expects($this->once())
      ->method('section')
      ->with(
        'Test Check',
        [],
        $this->callback(function ($options) {
          return $options['severity'] === 'warning'
            && $options['description'] === 'A test check description.'
            && $options['open'] === FALSE
            && $options['counters'] !== NULL
            && $options['file_types'] === NULL;
        })
      )
      ->willReturn(['#type' => 'details', '#title' => 'Test Check']);

    $this->componentBuilder->expects($this->once())
      ->method('counterBadges')
      ->willReturn('<span class="badge">1</span>');

    $this->componentBuilder->expects($this->once())
      ->method('score')
      ->with(75, '', 'small')
      ->willReturn(['#type' => 'score', '#value' => 75]);

    $data = [
      '_files' => [
        'test_file' => [],
      ],
      'score' => [
        'factors' => [
          'test_factor' => [
            'score' => 75,
            'weight' => 50,
            'label' => 'Test Factor',
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertArrayHasKey('test_check', $result);
    $this->assertEquals(['#type' => 'details', '#title' => 'Test Check'], $result['test_check']);
  }

  /**
   * Tests buildDetailedResults() with extra file keys.
   *
   * @covers ::buildDetailedResults
   * @covers ::mergeExtraFileCounters
   */
  public function testBuildDetailedResultsWithExtraFileKeys(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->analyzer->setAuditChecks([
      'multi_file_check' => [
        'label' => 'Multi File Check',
        'description' => 'Check with multiple files.',
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'primary_file',
        'extra_file_keys' => ['extra_file1', 'extra_file2'],
      ],
    ]);

    // Component builder will be called multiple times for counter calculations.
    $this->componentBuilder->expects($this->exactly(3))
      ->method('calculateCounters')
      ->willReturnCallback(function ($file_data) {
        // Return different counters based on which file is being processed.
        if ($file_data === ['primary_file' => 'data']) {
          return [
            'errors' => 1,
            'warnings' => 0,
            'notices' => 0,
            'info' => 0,
            'total' => 1,
          ];
        }
        if ($file_data === ['extra1' => 'data']) {
          return [
            'errors' => 0,
            'warnings' => 2,
            'notices' => 0,
            'info' => 0,
            'total' => 2,
          ];
        }
        return [
          'errors' => 0,
          'warnings' => 0,
          'notices' => 3,
          'info' => 0,
          'total' => 3,
        ];
      });

    $this->componentBuilder->expects($this->once())
      ->method('section')
      ->willReturn(['#type' => 'details']);

    $this->componentBuilder->expects($this->once())
      ->method('counterBadges')
      ->willReturn('<span>badges</span>');

    $data = [
      '_files' => [
        'primary_file' => ['primary_file' => 'data'],
        'extra_file1' => ['extra1' => 'data'],
        'extra_file2' => ['extra2' => 'data'],
      ],
      'score' => ['factors' => []],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertArrayHasKey('multi_file_check', $result);
  }

  /**
   * Tests buildDetailedResults() sorts sections by affects_score priority.
   *
   * @covers ::buildDetailedResults
   * @covers ::compareSections
   * @covers ::compareCounters
   */
  public function testBuildDetailedResultsSortingByAffectsScore(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->analyzer->setAuditChecks([
      'no_score_check' => [
        'label' => 'No Score Check',
        'description' => 'Does not affect score.',
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'file1',
      ],
      'score_check' => [
        'label' => 'Score Check',
        'description' => 'Affects score.',
        'affects_score' => TRUE,
        'weight' => 50,
        'file_key' => 'file2',
        'score_factor_key' => 'factor1',
      ],
    ]);

    $this->componentBuilder->expects($this->exactly(2))
      ->method('calculateCounters')
      ->willReturn([
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'info' => 0,
        'total' => 0,
      ]);

    $this->componentBuilder->expects($this->exactly(2))
      ->method('section')
      ->willReturnCallback(function ($label) {
        return ['#type' => 'details', '#title' => $label];
      });

    $this->componentBuilder->expects($this->exactly(2))
      ->method('counterBadges')
      ->willReturn('<span>0</span>');

    $this->componentBuilder->expects($this->once())
      ->method('score')
      ->willReturn(['#type' => 'score']);

    $data = [
      '_files' => [
        'file1' => [],
        'file2' => [],
      ],
      'score' => [
        'factors' => [
          'factor1' => ['score' => 80, 'weight' => 50],
        ],
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    // Score-affecting check should come first.
    $keys = array_keys($result);
    $this->assertEquals('score_check', $keys[0]);
    $this->assertEquals('no_score_check', $keys[1]);
  }

  /**
   * Tests buildCheckContent() default implementation returns empty array.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyArray(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $result = $this->analyzer->buildCheckContent('any_check', []);

    $this->assertEmpty($result);
  }

  /**
   * Tests processConfigurationValue() returns value as-is.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueReturnsAsIs(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $this->assertEquals('string_value', $this->analyzer->processConfigurationValue('key1', 'string_value'));
    $this->assertEquals(123, $this->analyzer->processConfigurationValue('key2', 123));
    $this->assertEquals(TRUE, $this->analyzer->processConfigurationValue('key3', TRUE));
    $this->assertEquals(['array' => 'value'], $this->analyzer->processConfigurationValue('key4', ['array' => 'value']));
    $this->assertNull($this->analyzer->processConfigurationValue('key5', NULL));
  }

  /**
   * Tests getAuditChecks() default implementation returns empty array.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsEmptyArray(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $result = $this->analyzer->getAuditChecks();

    $this->assertEmpty($result);
  }

  /**
   * Tests create() factory method.
   *
   * @covers ::create
   */
  public function testCreateFactoryMethod(): void {
    $container = $this->createMock(ContainerInterface::class);

    $container->expects($this->once())
      ->method('get')
      ->with('audit.component_builder')
      ->willReturn($this->componentBuilder);

    $configuration = ['setting' => 'value'];
    $plugin_id = 'test_analyzer';
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $analyzer = TestAuditAnalyzer::create($container, $configuration, $plugin_id, $plugin_definition);

    $this->assertInstanceOf(TestAuditAnalyzer::class, $analyzer);
    $this->assertEquals('Test Analyzer', $analyzer->label());
  }

  /**
   * Tests createResult() produces valid timestamps.
   *
   * @covers ::createResult
   */
  public function testCreateResultTimestampsAreValid(): void {
    $plugin_definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $this->analyzer = $this->createAnalyzer($plugin_definition);

    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod('createResult');

    $before = new \DateTime();
    $result = $method->invoke($this->analyzer, [], 0, 0, 0);
    $after = new \DateTime();

    // Verify timestamp is a valid ATOM-format datetime.
    $timestamp = $result['metadata']['timestamp'];
    $this->assertMatchesRegularExpression(
      '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
      $timestamp
    );

    // Verify timestamp is within the expected time range.
    $resultTime = new \DateTime($timestamp);
    $this->assertGreaterThanOrEqual(
      $before->getTimestamp(),
      $resultTime->getTimestamp(),
      'Timestamp should be at or after the time before createResult was called'
    );
    $this->assertLessThanOrEqual(
      $after->getTimestamp(),
      $resultTime->getTimestamp(),
      'Timestamp should be at or before the time after createResult was called'
    );
  }

  /**
   * Tests that translated result messages are stored as plain text.
   *
   * @covers ::createResultItem
   * @covers ::plainText
   */
  public function testResultMessagesArePlainText(): void {
    $analyzer = $this->createAnalyzer(['id' => 'test_analyzer']);
    $method = new \ReflectionMethod($analyzer, 'createResultItem');

    $markup = new FormattableMarkup('Field @label is unused', ['@label' => 'Tom & "Jerry" <b>']);
    $item = $method->invoke($analyzer, 'warning', 'CODE', $markup);
    $this->assertSame('Field Tom & "Jerry" <b> is unused', $item['message']);

    // Plain strings are kept as they are.
    $item = $method->invoke($analyzer, 'warning', 'CODE', 'A &amp; B');
    $this->assertSame('A &amp; B', $item['message']);
  }

  /**
   * Tests which scan directories are accepted.
   *
   * @param string $directory
   *   The configured directory.
   * @param bool $expected
   *   Whether it may be scanned.
   *
   * @covers ::isScanDirectoryAllowed
   * @dataProvider scanDirectoryProvider
   */
  #[DataProvider('scanDirectoryProvider')]
  public function testIsScanDirectoryAllowed(string $directory, bool $expected): void {
    $this->assertSame($expected, TestAuditAnalyzer::isScanDirectoryAllowed($directory));
  }

  /**
   * Data provider for testIsScanDirectoryAllowed().
   *
   * @return array<string, array{string, bool}>
   *   The directory and whether it is allowed.
   */
  public static function scanDirectoryProvider(): array {
    return [
      'relative path' => ['web/modules/custom', TRUE],
      'leading slash read as relative' => ['/web/modules/custom-does-not-exist', TRUE],
      'absolute path inside the project' => [DRUPAL_ROOT, TRUE],
      'parent directory' => ['../private', FALSE],
      'parent directory in the middle' => ['web/modules/../../../etc', FALSE],
      'parent directory with backslashes' => ['web\\..\\..\\etc', FALSE],
      'absolute path outside the project' => ['/etc', FALSE],
      'empty line' => ['  ', FALSE],
    ];
  }

  /**
   * Tests the private working directory for external tools.
   *
   * @covers ::getToolTempDirectory
   */
  public function testToolTempDirectoryIsPrivate(): void {
    $base = sys_get_temp_dir() . '/audit_test_' . bin2hex(random_bytes(6));
    mkdir($base, 0700);
    new Settings(['file_temp_path' => $base]);
    $analyzer = $this->createAnalyzer(['id' => 'test_analyzer']);
    $method = new \ReflectionMethod($analyzer, 'getToolTempDirectory');

    try {
      $directory = $method->invoke($analyzer, 'phpstan');
      $this->assertDirectoryExists($directory);
      $this->assertStringStartsWith($base . '/drupal_audit_', $directory);
      $this->assertSame(0700, fileperms($directory) & 0777);
      $this->assertSame(0700, fileperms(dirname($directory)) & 0777);
      // A second call reuses the directory, so tool caches survive.
      $this->assertSame($directory, $method->invoke($analyzer, 'phpstan'));

      // A directory other users can write to is refused.
      chmod($directory, 0777);
      try {
        $method->invoke($analyzer, 'phpstan');
        $this->fail('A world-writable directory was accepted.');
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('mode 0700', $e->getMessage());
      }
      rmdir($directory);

      // So is a symbolic link planted in its place.
      $target = $base . '/elsewhere';
      mkdir($target, 0700);
      symlink($target, $directory);
      $this->expectException(\RuntimeException::class);
      $method->invoke($analyzer, 'phpstan');
    }
    finally {
      new Settings([]);
      foreach (glob($base . '/drupal_audit_*') ?: [] as $project) {
        $tool = $project . '/phpstan';
        is_link($tool) ? unlink($tool) : @rmdir($tool);
        rmdir($project);
      }
      @rmdir($base . '/elsewhere');
      rmdir($base);
    }
  }

  /**
   * Creates a test analyzer whose audit.settings holds the given patterns.
   *
   * @param string|null $exclude_patterns
   *   The exclude_patterns value, or NULL for a config without that key.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface|null $module_handler
   *   The module handler to inject, if any.
   *
   * @return \Drupal\Tests\audit\Unit\TestAuditAnalyzer
   *   The test analyzer instance.
   */
  protected function createExcludeAnalyzer(?string $exclude_patterns, ?ModuleHandlerInterface $module_handler = NULL): TestAuditAnalyzer {
    $analyzer = $this->createAnalyzer(['id' => 'test_analyzer']);
    $reflection = new \ReflectionClass($analyzer);
    $settings = $exclude_patterns === NULL ? [] : ['exclude_patterns' => $exclude_patterns];
    $reflection->getProperty('configFactory')->setValue($analyzer, $this->getConfigFactoryStub(['audit.settings' => $settings]));
    if ($module_handler !== NULL) {
      $reflection->getProperty('moduleHandler')->setValue($analyzer, $module_handler);
    }
    return $analyzer;
  }

  /**
   * Calls getExcludePatterns() on the analyzer.
   *
   * @param \Drupal\Tests\audit\Unit\TestAuditAnalyzer $analyzer
   *   The analyzer.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return array<int, string>
   *   The patterns.
   */
  protected function callGetExcludePatterns(TestAuditAnalyzer $analyzer, array $args = []): array {
    return (new \ReflectionMethod($analyzer, 'getExcludePatterns'))->invokeArgs($analyzer, $args);
  }

  /**
   * Tests that the reader splits lines, drops blanks and trims.
   *
   * @covers ::getExcludePatterns
   */
  public function testGetExcludePatternsSplitsLines(): void {
    $analyzer = $this->createExcludeAnalyzer("*Test.php\r\ntests/\r\n\r\n  node_modules/  \n");
    $this->assertSame(['*Test.php', 'tests/', 'node_modules/'], $this->callGetExcludePatterns($analyzer));
  }

  /**
   * Tests that a missing config value falls back to the install default.
   *
   * @covers ::getExcludePatterns
   */
  public function testGetExcludePatternsDefaultsWhenConfigIsMissing(): void {
    $analyzer = $this->createExcludeAnalyzer(NULL);
    $this->assertSame(['*Test.php', '*TestBase.php', 'tests/', 'node_modules/', '*.js', '*.css'], $this->callGetExcludePatterns($analyzer));
  }

  /**
   * Tests that an empty saved value means no excludes.
   *
   * @covers ::getExcludePatterns
   */
  public function testGetExcludePatternsEmptyMeansNoExcludes(): void {
    $analyzer = $this->createExcludeAnalyzer('');
    $this->assertSame([], $this->callGetExcludePatterns($analyzer));
  }

  /**
   * Tests that the audit module path is appended when requested.
   *
   * @covers ::getExcludePatterns
   */
  public function testGetExcludePatternsExcludesSelf(): void {
    $extension = $this->createMock(Extension::class);
    $extension->method('getPath')->willReturn('modules/custom/audit');
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->expects($this->once())->method('getModule')->with('audit')->willReturn($extension);
    $analyzer = $this->createExcludeAnalyzer('tests/', $module_handler);

    $this->assertSame(['tests/', 'modules/custom/audit'], $this->callGetExcludePatterns($analyzer, [TRUE]));
  }

  /**
   * Tests that the module handler is not touched unless self-exclusion is on.
   *
   * @covers ::getExcludePatterns
   */
  public function testGetExcludePatternsLeavesModuleHandlerAloneByDefault(): void {
    $analyzer = $this->createExcludeAnalyzer('tests/');
    $this->assertSame(['tests/'], $this->callGetExcludePatterns($analyzer));
  }

  /**
   * Tests that the constant equals the shipped install default.
   *
   * @covers ::getExcludePatterns
   */
  public function testDefaultExcludePatternsMatchInstallConfig(): void {
    $yaml = Yaml::decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/install/audit.settings.yml'));
    $this->assertSame(AuditAnalyzerBase::DEFAULT_EXCLUDE_PATTERNS, rtrim($yaml['exclude_patterns'], "\n"));
  }

  /**
   * Tests the exclude matcher.
   *
   * @param string $path
   *   The path to check.
   * @param string $filename
   *   The file name.
   * @param array<int, string> $excludes
   *   The patterns.
   * @param bool $expected
   *   Whether the path is excluded.
   *
   * @covers ::isExcludedPath
   * @dataProvider isExcludedPathProvider
   */
  #[DataProvider('isExcludedPathProvider')]
  public function testIsExcludedPath(string $path, string $filename, array $excludes, bool $expected): void {
    $analyzer = $this->createAnalyzer(['id' => 'test_analyzer']);
    $result = (new \ReflectionMethod($analyzer, 'isExcludedPath'))->invoke($analyzer, $path, $filename, $excludes);
    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testIsExcludedPath().
   *
   * @return array<string, array{string, string, array<int, string>, bool}>
   *   Path, file name, patterns and the expected result.
   */
  public static function isExcludedPathProvider(): array {
    return [
      'name glob matches' => ['/p/FooTest.php', 'FooTest.php', ['*Test.php'], TRUE],
      'name glob is anchored at the end' => ['/p/FooTest.php.bak', 'FooTest.php.bak', ['*Test.php'], FALSE],
      'bare name matches the file' => ['/p/Foo.php', 'Foo.php', ['Foo.php'], TRUE],
      'bare name does not prefix match' => ['/p/Foo.php.bak', 'Foo.php.bak', ['Foo.php'], FALSE],
      'star in the middle' => ['/p/FooXBar.php', 'FooXBar.php', ['Foo*Bar.php'], TRUE],
      'question mark' => ['/p/Foo1.php', 'Foo1.php', ['Foo?.php'], TRUE],
      'name glob ignores directories' => ['/p/Foo/Bar/XTest.php', 'XTest.php', ['Foo*Test.php'], FALSE],
      'css glob matches' => ['/p/x.css', 'x.css', ['*.css'], TRUE],
      'css glob does not match a directory substring' => ['/p/tailwindcss/x.php', 'x.php', ['*.css'], FALSE],
      'bare name matches a directory' => ['/p/tests/x.php', 'x.php', ['tests'], TRUE],
      'bare name does not match a longer directory' => ['/p/tests_extra/x.php', 'x.php', ['tests'], FALSE],
      'directory segment' => ['/p/tests/x.php', 'x.php', ['tests/'], TRUE],
      'directory segment is whole' => ['/p/integration_tests/x.php', 'x.php', ['tests/'], FALSE],
      'directory segment pruning form' => ['/p/tests/', 'tests', ['tests/'], TRUE],
      'path glob nested file' => ['/p/vendor/a/b.php', 'b.php', ['vendor/*'], TRUE],
      'path glob pruning form' => ['/p/vendor/', 'vendor', ['vendor/*'], TRUE],
      'path glob starts at a boundary' => ['/p/myvendor/a.php', 'a.php', ['vendor/*'], FALSE],
      'path glob with leading star' => ['/p/a/tests/x.php', 'x.php', ['*/tests/*'], TRUE],
      'path glob needs the literal segment' => ['/p/integration_tests/x.php', 'x.php', ['*/tests/*'], FALSE],
      'path glob with extension' => ['/p/src/Legacy/Foo.php', 'Foo.php', ['src/Legacy/*.php'], TRUE],
      'path glob star spans directories' => ['/p/src/Legacy/sub/Foo.php', 'Foo.php', ['src/Legacy/*.php'], TRUE],
      'path glob first segment boundary' => ['/p/mysrc/Legacy/Foo.php', 'Foo.php', ['src/Legacy/*.php'], FALSE],
      'path glob extension is anchored' => ['/p/src/Legacy/Foo.phpx', 'Foo.phpx', ['src/Legacy/*.php'], FALSE],
      'path glob question mark' => ['/p/src/v1/x.php', 'x.php', ['src/v?/*'], TRUE],
      'path glob question mark is one character' => ['/p/src/v10/x.php', 'x.php', ['src/v?/*'], FALSE],
      'inner and trailing slash' => ['/p/src/Legacy/x.php', 'x.php', ['src/Legacy/'], TRUE],
      'relative path starts at the boundary' => ['modules/custom/tests/src/X.php', 'X.php', ['*/tests/*'], TRUE],
      'self exclusion' => ['/p/web/modules/custom/audit/src/X.php', 'X.php', ['modules/custom/audit'], TRUE],
      'self exclusion pruning form' => ['/p/web/modules/custom/audit/', 'audit', ['modules/custom/audit'], TRUE],
      'self exclusion ignores siblings' => [
        '/p/web/modules/custom/audit_extra/X.php',
        'X.php',
        ['modules/custom/audit'],
        FALSE,
      ],
      'empty pattern' => ['/p/x.php', 'x.php', [''], FALSE],
      'no patterns' => ['/p/x.php', 'x.php', [], FALSE],
    ];
  }

  /**
   * Creates an analyzer whose audit.settings holds the given values.
   *
   * @param array<string, mixed> $settings
   *   The audit.settings values.
   *
   * @return \Drupal\Tests\audit\Unit\TestAuditAnalyzer
   *   The test analyzer instance.
   */
  protected function createModuleListAnalyzer(array $settings): TestAuditAnalyzer {
    $analyzer = $this->createAnalyzer(['id' => 'test_analyzer']);
    (new \ReflectionClass($analyzer))->getProperty('configFactory')
      ->setValue($analyzer, $this->getConfigFactoryStub(['audit.settings' => $settings]));
    return $analyzer;
  }

  /**
   * Calls a protected module-list helper on the analyzer.
   *
   * @param \Drupal\Tests\audit\Unit\TestAuditAnalyzer $analyzer
   *   The analyzer.
   * @param string $method
   *   The helper name.
   * @param string $module
   *   The module machine name.
   *
   * @return bool
   *   The helper result.
   */
  protected function callModuleListHelper(TestAuditAnalyzer $analyzer, string $method, string $module): bool {
    return (new \ReflectionMethod($analyzer, $method))->invoke($analyzer, $module);
  }

  /**
   * Tests that not_needed_modules is parsed as a whitespace-separated list.
   *
   * @param array<string, mixed> $settings
   *   The audit.settings values.
   * @param string $module
   *   The module to look up.
   * @param bool $expected
   *   Whether the module is declared as not needed.
   *
   * @covers ::isModuleNotNeeded
   * @dataProvider isModuleNotNeededProvider
   */
  #[DataProvider('isModuleNotNeededProvider')]
  public function testIsModuleNotNeeded(array $settings, string $module, bool $expected): void {
    $analyzer = $this->createModuleListAnalyzer($settings);
    $this->assertSame($expected, $this->callModuleListHelper($analyzer, 'isModuleNotNeeded', $module));
  }

  /**
   * Data provider for testIsModuleNotNeeded().
   *
   * @return array<string, array{array<string, mixed>, string, bool}>
   *   The cases.
   */
  public static function isModuleNotNeededProvider(): array {
    $list = ['not_needed_modules' => "big_pipe\nbig_pipe_sessionless"];
    return [
      'first line' => [$list, 'big_pipe', TRUE],
      'second line' => [$list, 'big_pipe_sessionless', TRUE],
      'unlisted module' => [$list, 'other', FALSE],
      'no prefix match' => [['not_needed_modules' => 'big_pipe_sessionless'], 'big_pipe', FALSE],
      'mixed whitespace' => [['not_needed_modules' => '  big_pipe   redirect '], 'redirect', TRUE],
      'mixed whitespace first' => [['not_needed_modules' => '  big_pipe   redirect '], 'big_pipe', TRUE],
      'empty list' => [['not_needed_modules' => ''], 'big_pipe', FALSE],
      'null value' => [['not_needed_modules' => NULL], 'big_pipe', FALSE],
      'key absent' => [[], 'big_pipe', FALSE],
      'allowed list is not consulted' => [['allowed_modules' => 'big_pipe'], 'big_pipe', FALSE],
    ];
  }

  /**
   * Tests that acknowledging a not-needed module downgrades it to info.
   *
   * @covers ::acknowledgeNotNeededModule
   */
  public function testAcknowledgeNotNeededModule(): void {
    $analyzer = $this->createModuleListAnalyzer([]);
    $analyzer->setStringTranslation($this->getStringTranslationStub());
    $item = [
      'severity' => 'error',
      'code' => 'CACHE_MODULE_MISSING',
      'message' => 'Module big_pipe is not installed.',
      'details' => ['module' => 'big_pipe'],
    ];

    $result = (new \ReflectionMethod($analyzer, 'acknowledgeNotNeededModule'))->invoke($analyzer, $item);

    $this->assertSame('info', $result['severity']);
    $this->assertTrue($result['details']['acknowledged']);
    $this->assertSame('big_pipe', $result['details']['module']);
    $this->assertSame('CACHE_MODULE_MISSING', $result['code']);
    $this->assertStringEndsWith(
      'Module big_pipe is not installed. (acknowledged: declared as not needed in the audit settings)',
      $result['message'],
    );
  }

  /**
   * Tests that allowed_modules keeps parsing whitespace-separated names.
   *
   * @covers ::isModuleAllowed
   */
  public function testIsModuleAllowedStillParsesWhitespace(): void {
    $analyzer = $this->createModuleListAnalyzer(['allowed_modules' => "devel\r\n  kint \twebprofiler\n"]);
    $this->assertTrue($this->callModuleListHelper($analyzer, 'isModuleAllowed', 'devel'));
    $this->assertTrue($this->callModuleListHelper($analyzer, 'isModuleAllowed', 'kint'));
    $this->assertTrue($this->callModuleListHelper($analyzer, 'isModuleAllowed', 'webprofiler'));
    $this->assertFalse($this->callModuleListHelper($analyzer, 'isModuleAllowed', 'devel_generate'));
    // The not-needed list is a separate key.
    $this->assertFalse($this->callModuleListHelper($analyzer, 'isModuleNotNeeded', 'devel'));
  }

}

/**
 * Test double class for AuditAnalyzerBase.
 *
 * Provides concrete implementations of abstract methods for testing.
 */
class TestAuditAnalyzer extends AuditAnalyzerBase {

  /**
   * Custom audit checks for testing.
   *
   * @var array<string, mixed>
   */
  protected array $testChecks = [];

  /**
   * Sets custom audit checks for testing.
   *
   * @param array<string, mixed> $checks
   *   The audit checks to return.
   */
  public function setAuditChecks(array $checks): void {
    $this->testChecks = $checks;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return $this->testChecks;
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return [];
  }

}
