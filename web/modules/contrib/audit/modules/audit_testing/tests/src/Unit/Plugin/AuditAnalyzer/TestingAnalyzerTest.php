<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_testing\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_testing\Plugin\AuditAnalyzer\TestingAnalyzer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Tests the TestingAnalyzer plugin.
 *
 * Tests pure-logic protected/private methods via reflection.
 *
 * @coversDefaultClass \Drupal\audit_testing\Plugin\AuditAnalyzer\TestingAnalyzer
 * @group audit_testing
 */
#[Group('audit_testing')]
class TestingAnalyzerTest extends UnitTestCase {

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_testing\Plugin\AuditAnalyzer\TestingAnalyzer
   */
  protected TestingAnalyzer $analyzer;

  /**
   * Temporary scan directory created by a fixture test.
   */
  protected string $tmpRoot = '';

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->tmpRoot !== '' && is_dir($this->tmpRoot)) {
      (new Filesystem())->remove($this->tmpRoot);
    }
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $configuration = [];
    $plugin_id = 'testing';
    $plugin_definition = [
      'id' => 'testing',
      'label' => 'Testing',
      'description' => 'Test description',
      'provider' => 'audit_testing',
    ];

    $this->analyzer = new TestingAnalyzer(
      $configuration,
      $plugin_id,
      $plugin_definition,
    );
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translation */
    $translation = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Invokes a protected or private method.
   *
   * @param string $method
   *   The method name.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The return value.
   */
  protected function invokeMethod(string $method, array $args = []): mixed {
    $ref = new \ReflectionClass($this->analyzer);
    $m = $ref->getMethod($method);
    return $m->invokeArgs($this->analyzer, $args);
  }

  /**
   * Sets a protected/private property value.
   *
   * @param string $name
   *   The property name.
   * @param mixed $value
   *   The value to set.
   */
  protected function setProperty(string $name, mixed $value): void {
    $ref = new \ReflectionClass($this->analyzer);
    $p = $ref->getProperty($name);
    $p->setValue($this->analyzer, $value);
  }

  /**
   * Tests computeHealthScore without custom modules.
   *
   * @covers ::computeHealthScore
   */
  public function testComputeHealthScoreNoModules(): void {
    $result = $this->invokeMethod('computeHealthScore', [[]]);
    $this->assertSame(0, $result);
  }

  /**
   * Tests computeHealthScore when every module has tests.
   *
   * @covers ::computeHealthScore
   */
  public function testComputeHealthScoreAllHealthy(): void {
    $result = $this->invokeMethod('computeHealthScore', [
      ['total_modules' => 5, 'modules_without_tests' => []],
    ]);
    $this->assertSame(100, $result);
  }

  /**
   * Tests computeHealthScore with untested modules.
   *
   * @covers ::computeHealthScore
   */
  public function testComputeHealthScoreWithUntestedModules(): void {
    $result = $this->invokeMethod('computeHealthScore', [
      [
        'total_modules' => 6,
        'modules_without_tests' => ['module_a', 'module_b', 'module_c'],
      ],
    ]);
    // 100 - min(3*5, 40) = 100 - 15 = 85.
    $this->assertSame(85, $result);
  }

  /**
   * Tests computeHealthScore caps the untested modules penalty.
   *
   * @covers ::computeHealthScore
   */
  public function testComputeHealthScorePenaltyCapped(): void {
    $result = $this->invokeMethod('computeHealthScore', [
      [
        'total_modules' => 12,
        'modules_without_tests' => array_map(static fn(int $i): string => 'module_' . $i, range(1, 12)),
      ],
    ]);
    // 100 - min(12*5, 40) = 60.
    $this->assertSame(60, $result);
  }

  /**
   * Tests buildHealthDescription without custom modules.
   *
   * @covers ::buildHealthDescription
   */
  public function testBuildHealthDescriptionNoModules(): void {
    $result = $this->invokeMethod('buildHealthDescription', [[]]);
    $this->assertSame('No custom modules found to analyze.', $result);
  }

  /**
   * Tests buildHealthDescription when every module has tests.
   *
   * @covers ::buildHealthDescription
   */
  public function testBuildHealthDescriptionAllHealthy(): void {
    $result = $this->invokeMethod('buildHealthDescription', [
      ['total_modules' => 2, 'modules_without_tests' => []],
    ]);
    $this->assertSame('All custom modules have tests', $result);
  }

  /**
   * Tests buildHealthDescription with untested modules.
   *
   * @covers ::buildHealthDescription
   */
  public function testBuildHealthDescriptionWithUntestedModules(): void {
    $result = $this->invokeMethod('buildHealthDescription', [
      ['total_modules' => 3, 'modules_without_tests' => ['mod_a', 'mod_b']],
    ]);
    $this->assertStringContainsString('2 modules without tests', $result);
  }

  /**
   * Tests calculateScores exposes only the test health factor.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $result = $this->invokeMethod('calculateScores', [
      ['total_modules' => 5, 'modules_without_tests' => ['m1']],
    ]);

    $this->assertSame(['test_health'], array_keys($result['factors']));
    // health: 100 - 5 (1 untested module) = 95.
    $this->assertSame(95, $result['factors']['test_health']['score']);
    $this->assertSame(100, $result['factors']['test_health']['weight']);
    $this->assertSame(95, $result['overall']);
  }

  /**
   * Tests calculateScores without custom modules.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresZeroState(): void {
    $result = $this->invokeMethod('calculateScores', [[]]);
    $this->assertSame(0, $result['overall']);
    $this->assertSame(0, $result['factors']['test_health']['score']);
  }

  /**
   * Tests buildHealthItems when every module has tests.
   *
   * @covers ::buildHealthItems
   */
  public function testBuildHealthItemsNoIssues(): void {
    $items = $this->invokeMethod('buildHealthItems', [
      ['modules_without_tests' => []],
    ]);
    $this->assertCount(0, $items);
  }

  /**
   * Tests buildHealthItems flags each module without tests.
   *
   * @covers ::buildHealthItems
   */
  public function testBuildHealthItemsModulesWithoutTests(): void {
    $items = $this->invokeMethod('buildHealthItems', [
      ['modules_without_tests' => ['mod_a', 'mod_b']],
    ]);
    $this->assertCount(2, $items);
    $this->assertSame('warning', $items[0]['severity']);
    $this->assertSame('MODULE_NO_TESTS', $items[0]['code']);
    $this->assertStringContainsString('mod_a', $items[0]['message']);
    $this->assertSame('mod_b', $items[1]['details']['module']);
  }

  /**
   * Tests buildConfigurationForm only exposes the exclude list.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);
    $this->assertSame(['exclude_modules'], array_keys($form));
    $this->assertSame('textarea', $form['exclude_modules']['#type']);
    $this->assertSame('', $form['exclude_modules']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided defaults.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithDefaults(): void {
    $form = $this->analyzer->buildConfigurationForm([
      'exclude_modules' => "module_a\nmodule_b",
    ]);
    $this->assertSame(
      "module_a\nmodule_b",
      $form['exclude_modules']['#default_value']
    );
  }

  /**
   * Tests buildAnalyzeOutput returns the health and structure sections.
   *
   * @covers ::buildAnalyzeOutput
   */
  public function testBuildAnalyzeOutputComplete(): void {
    $structure = [
      'total_modules' => 5,
      'modules_with_tests' => 3,
      'modules_without_tests' => ['mod_x', 'mod_y'],
    ];

    $result = $this->invokeMethod('buildAnalyzeOutput', [$structure]);

    $this->assertSame(['test_health', 'test_structure'], array_keys($result['_files']));
    $health = $result['_files']['test_health'];
    $this->assertSame(2, $health['summary']['warnings']);
    $this->assertCount(2, $health['results']);
    $this->assertSame($structure, $result['_files']['test_structure']['data']);

    $this->assertSame(['test_health'], array_keys($result['score']['factors']));
    $this->assertSame(90, $result['score']['overall']);

    $this->assertSame([
      'available' => TRUE,
      'modules_total' => 5,
      'modules_with_tests' => 3,
      'modules_without_tests' => 2,
    ], $result['stats']);
  }

  /**
   * Tests isModuleExcluded with no exclusions.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedNone(): void {
    $this->setProperty('excludeModules', []);
    $result = $this->invokeMethod(
      'isModuleExcluded',
      ['my_module', '/path/to/my_module']
    );
    $this->assertFalse($result);
  }

  /**
   * Tests isModuleExcluded with exact match.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedExactMatch(): void {
    $this->setProperty('excludeModules', ['my_module']);
    $result = $this->invokeMethod(
      'isModuleExcluded',
      ['my_module', '/path/to/my_module']
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isModuleExcluded with path match.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedPathMatch(): void {
    $this->setProperty('excludeModules', ['/path/to']);
    $result = $this->invokeMethod(
      'isModuleExcluded',
      ['other_module', '/path/to/other_module']
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isModuleExcluded with empty pattern.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedEmptyPattern(): void {
    $this->setProperty('excludeModules', ['']);
    $result = $this->invokeMethod(
      'isModuleExcluded',
      ['my_module', '/path/to/my_module']
    );
    $this->assertFalse($result);
  }

  /**
   * Tests getAuditChecks returns required keys.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksStructure(): void {
    $checks = $this->analyzer->getAuditChecks();
    $this->assertArrayHasKey('test_health', $checks);
    $this->assertArrayHasKey('test_structure', $checks);

    // Verify each check has required keys.
    foreach ($checks as $check) {
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('file_key', $check);
      $this->assertArrayHasKey('affects_score', $check);
    }
  }

  /**
   * Tests buildTestStructureSummary with no untested modules.
   *
   * @covers ::buildTestStructureSummary
   */
  public function testBuildTestStructureSummaryNoUntested(): void {
    $result = $this->invokeMethod('buildTestStructureSummary', [[
      'modules_without_tests' => [],
    ],
    ]);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
  }

  /**
   * Tests buildTestStructureSummary with untested modules.
   *
   * @covers ::buildTestStructureSummary
   */
  public function testBuildTestStructureSummaryWithUntested(): void {
    $result = $this->invokeMethod('buildTestStructureSummary', [[
      'modules_without_tests' => ['mod_a', 'mod_b'],
    ],
    ]);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(2, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
  }

  /**
   * Tests isModuleExcluded no match.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedNoMatch(): void {
    $this->setProperty('excludeModules', ['other_module', 'another']);
    $result = $this->invokeMethod(
      'isModuleExcluded',
      ['my_module', '/path/to/my_module']
    );
    $this->assertFalse($result);
  }

  /**
   * Tests getAuditChecks score weights match constants.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeights(): void {
    $checks = $this->analyzer->getAuditChecks();
    $this->assertEquals(100, $checks['test_health']['weight']);
    // Informational sections have affects_score FALSE.
    $this->assertFalse($checks['test_structure']['affects_score']);
  }

  /**
   * Tests countPhpFiles with non-existent directory.
   *
   * @covers ::countPhpFiles
   */
  public function testCountPhpFilesNonExistent(): void {
    $result = $this->invokeMethod('countPhpFiles', [
      '/nonexistent/directory',
    ]);
    $this->assertEquals(0, $result);
  }

  /**
   * Tests countPhpFiles with temp directory.
   *
   * @covers ::countPhpFiles
   */
  public function testCountPhpFilesWithFiles(): void {
    $tmp = sys_get_temp_dir() . '/phpunit_php_' . uniqid();
    mkdir($tmp);
    file_put_contents($tmp . '/File1.php', '<?php');
    file_put_contents($tmp . '/File2.php', '<?php');
    file_put_contents($tmp . '/readme.txt', 'text');

    $result = $this->invokeMethod('countPhpFiles', [$tmp]);
    $this->assertEquals(2, $result);

    // Cleanup.
    unlink($tmp . '/File1.php');
    unlink($tmp . '/File2.php');
    unlink($tmp . '/readme.txt');
    rmdir($tmp);
  }

  /**
   * Tests isModuleExcluded with multiple patterns.
   *
   * @covers ::isModuleExcluded
   */
  public function testIsModuleExcludedMultiplePatterns(): void {
    $this->setProperty('excludeModules', ['alpha', 'beta', '']);
    $this->assertTrue($this->invokeMethod(
      'isModuleExcluded',
      ['alpha', '/path/to/alpha']
    ));
    $this->assertTrue($this->invokeMethod(
      'isModuleExcluded',
      ['beta', '/path/to/beta']
    ));
    $this->assertFalse($this->invokeMethod(
      'isModuleExcluded',
      ['gamma', '/path/to/gamma']
    ));
  }

  /**
   * Tests that health item messages hold the module name as plain text.
   *
   * Translated placeholders are escaped for HTML; the stored message must
   * keep the characters so it is escaped exactly once when rendered.
   *
   * @covers ::buildHealthItems
   */
  public function testHealthItemMessageIsPlainText(): void {
    $items = $this->invokeMethod('buildHealthItems', [
      ['modules_without_tests' => ['a&b"c\'<d']],
    ]);

    $this->assertSame('Module a&b"c\'<d has no automated tests. Add Kernel tests for code that uses entities, services or configuration, and Unit tests for pure logic.', $items[0]['message']);
  }

  /**
   * Installs a component builder stub that returns its arguments as arrays.
   */
  protected function setUpEchoUi(): void {
    $ui = $this->createStub(AuditComponentBuilder::class);
    $ui->method('message')->willReturnCallback(
      fn(string $text, string $type = 'info'): array => ['message' => $text, 'type' => $type]
    );
    $ui->method('header')->willReturnCallback(fn(string $text): array => ['header' => $text]);
    $ui->method('cell')->willReturnCallback(fn(string $text, array $options = []): array => ['cell' => $text]);
    $ui->method('row')->willReturnCallback(
      fn(array $cells, ?string $severity = NULL): array => ['cells' => $cells, 'severity' => $severity]
    );
    $ui->method('table')->willReturnCallback(
      fn(array $headers, array $rows, array $options = []): array => ['headers' => $headers, 'rows' => $rows]
    );
    $this->setProperty('ui', $ui);
  }

  /**
   * Creates a temporary scan directory holding one module with given files.
   *
   * @param array<int, string> $test_files
   *   Paths relative to the module directory to create.
   *
   * @return string
   *   The scan directory.
   */
  protected function createModuleFixture(array $test_files): string {
    $this->tmpRoot = sys_get_temp_dir() . '/audit_testing_' . uniqid();
    $module = $this->tmpRoot . '/foo';
    mkdir($module . '/src', 0777, TRUE);
    file_put_contents($module . '/foo.info.yml', "name: Foo\ntype: module\n");
    file_put_contents($module . '/src/Foo.php', '<?php');
    foreach ($test_files as $relative) {
      $path = $module . '/' . $relative;
      if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, TRUE);
      }
      file_put_contents($path, '<?php');
    }
    return $this->tmpRoot;
  }

  /**
   * Provides module fixtures and whether the module must be flagged.
   *
   * @return array<string, array{0: array<int, string>, 1: bool}>
   *   Test files and the expected flag.
   */
  public static function moduleTestDetectionProvider(): array {
    return [
      'only Kernel' => [['tests/src/Kernel/FooTest.php'], FALSE],
      'only Functional' => [['tests/src/Functional/FooTest.php'], FALSE],
      'only FunctionalJavascript' => [['tests/src/FunctionalJavascript/FooTest.php'], FALSE],
      'only Unit' => [['tests/src/Unit/FooTest.php'], FALSE],
      'no tests directory' => [[], TRUE],
      'tests directory without a test class' => [
        [
          'tests/README.md',
          'tests/src/Kernel/FooKernelTestBase.php',
          'tests/src/Unit/Fixture.php',
        ],
        TRUE,
      ],
    ];
  }

  /**
   * Tests a module counts as tested when it has a test file of any type.
   *
   * @param array<int, string> $test_files
   *   Test files created in the fixture module.
   * @param bool $flagged
   *   Whether the module must be reported as without tests.
   *
   * @covers ::analyzeTestStructure
   * @dataProvider moduleTestDetectionProvider
   */
  #[DataProvider('moduleTestDetectionProvider')]
  public function testModuleTestDetection(array $test_files, bool $flagged): void {
    $dir = $this->createModuleFixture($test_files);

    $structure = $this->invokeMethod('analyzeTestStructure', [
      ['scan_directories' => [$dir]],
    ]);

    $this->assertSame($flagged ? ['foo'] : [], $structure['modules_without_tests']);
    $this->assertSame(!$flagged, $structure['modules']['foo']['has_tests']);
  }

  /**
   * Tests a module without any test yields a MODULE_NO_TESTS finding.
   *
   * @covers ::buildHealthItems
   */
  public function testUntestedModuleProducesNoTestsFinding(): void {
    $dir = $this->createModuleFixture([]);
    $structure = $this->invokeMethod('analyzeTestStructure', [
      ['scan_directories' => [$dir]],
    ]);

    $items = $this->invokeMethod('buildHealthItems', [$structure]);

    $this->assertCount(1, $items);
    $this->assertSame('MODULE_NO_TESTS', $items[0]['code']);
    $this->assertSame('foo', $items[0]['details']['module']);
  }

  /**
   * Tests buildTestStructureContent with no modules returns only a message.
   *
   * @covers ::buildTestStructureContent
   */
  public function testBuildTestStructureContentEmptyModules(): void {
    $this->setUpEchoUi();
    $result = $this->invokeMethod('buildTestStructureContent', [
      ['_files' => ['test_structure' => ['data' => ['modules' => []]]]],
    ]);

    $this->assertSame([
      'message' => ['message' => 'No custom modules found to analyze.', 'type' => 'info'],
    ], $result);
  }

  /**
   * Tests buildTestStructureContent with modules, warning, summary and rows.
   *
   * @covers ::buildTestStructureContent
   */
  public function testBuildTestStructureContentWithModules(): void {
    $this->setUpEchoUi();
    $structure = [
      'modules' => [
        'alpha' => [
          'source_files' => 10,
          'test_files' => 3,
          'has_tests' => TRUE,
          'test_types' => ['unit' => 2, 'kernel' => 1],
        ],
        'beta' => [
          'source_files' => 4,
          'test_files' => 0,
          'has_tests' => FALSE,
          'test_types' => [],
        ],
      ],
      'modules_without_tests' => ['beta', 'gamma'],
      'type_counts' => ['Unit' => 2, 'Kernel' => 1, 'Functional' => 0],
      'total_test_files' => 3,
      'total_source_files' => 14,
    ];

    $result = $this->invokeMethod('buildTestStructureContent', [
      ['_files' => ['test_structure' => ['data' => $structure]]],
    ]);

    $this->assertSame(['warning', 'type_summary', 'table'], array_keys($result));
    $this->assertSame([
      'message' => '2 module(s) have no tests: <strong>beta, gamma</strong>',
      'type' => 'warning',
    ], $result['warning']);
    $this->assertSame([
      'message' => 'Test type distribution: Unit: 2, Kernel: 1 — 3 test file(s) across 14 source file(s).',
      'type' => 'info',
    ], $result['type_summary']);
    $this->assertSame([
      ['header' => 'Module'],
      ['header' => 'Source Files'],
      ['header' => 'Test Files'],
      ['header' => 'Test Types'],
    ], $result['table']['headers']);
    $this->assertSame([
      [
        'cells' => [['cell' => 'alpha'], ['cell' => '10'], ['cell' => '3'], ['cell' => 'unit (2), kernel (1)']],
        'severity' => NULL,
      ],
      [
        'cells' => [['cell' => 'beta'], ['cell' => '4'], ['cell' => '0'], ['cell' => '—']],
        'severity' => 'warning',
      ],
    ], $result['table']['rows']);
  }

  /**
   * Tests no warning and no summary when all modules are tested, no types.
   *
   * @covers ::buildTestStructureContent
   */
  public function testBuildTestStructureContentOmitsWarningAndSummary(): void {
    $this->setUpEchoUi();
    $structure = [
      'modules' => [
        'alpha' => ['source_files' => 1, 'test_files' => 1, 'has_tests' => TRUE, 'test_types' => ['unit' => 1]],
      ],
      'modules_without_tests' => [],
      'type_counts' => ['Unit' => 0, 'Kernel' => 0],
    ];

    $result = $this->invokeMethod('buildTestStructureContent', [
      ['_files' => ['test_structure' => ['data' => $structure]]],
    ]);

    $this->assertSame(['table'], array_keys($result));
  }

}
