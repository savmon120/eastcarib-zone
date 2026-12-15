<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_duplication\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_duplication\Plugin\AuditAnalyzer\DuplicationAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for DuplicationAnalyzer plugin.
 *
 * Tests plugin metadata, check definitions, configuration handling,
 * and score calculation logic.
 *
 * @coversDefaultClass \Drupal\audit_duplication\Plugin\AuditAnalyzer\DuplicationAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class DuplicationAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_duplication\Plugin\AuditAnalyzer\DuplicationAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'duplication',
      'label' => 'Code Duplication',
      'description' => 'Detects duplicated code (clones / copy-paste) in custom modules and themes using jscpd.',
      'menu_title' => 'Code Duplication',
      'output_directory' => 'duplication',
      'weight' => 3,
    ];

    $this->analyzer = new DuplicationAnalyzer(
      [],
      'duplication',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $stub */
    $stub = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($stub);
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $duplication_values
   *   Duplication configuration key-value pairs.
   * @param array<string, mixed> $audit_values
   *   Audit configuration key-value pairs.
   */
  protected function setUpConfig(array $duplication_values = [], array $audit_values = []): void {
    $duplication_config = $this->createMock(ImmutableConfig::class);
    $duplication_config->method('get')
      ->willReturnCallback(fn(string $key) => $duplication_values[$key] ?? NULL);

    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')
      ->willReturnCallback(fn(string $key) => $audit_values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($duplication_config, $audit_config) {
        return match ($name) {
          'audit_duplication.settings' => $duplication_config,
          'audit.settings' => $audit_config,
          default => NULL,
        };
      });
  }

  /**
   * Tests that the plugin definition exposes the correct ID and label.
   *
   * @covers ::label
   */
  public function testPluginDefinitionIdAndLabel(): void {
    $definition = $this->analyzer->getPluginDefinition();

    $this->assertIsArray($definition);
    $this->assertSame('duplication', $definition['id']);
    $this->assertSame('Code Duplication', $definition['label']);
    $this->assertSame('duplication', $definition['output_directory']);
    $this->assertSame(3, $definition['weight']);
  }

  /**
   * Tests label() returns the plugin label string.
   *
   * @covers ::label
   */
  public function testLabelReturnsString(): void {
    $label = $this->analyzer->label();
    $this->assertNotEmpty($label);
    $this->assertStringContainsString('Duplication', $label);
  }

  /**
   * Tests getAuditChecks returns the expected check keys.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedKeys(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = ['clones', 'language_breakdown', 'overview'];
    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
    }

    $this->assertCount(3, $checks, 'Expected exactly 3 audit checks.');
  }

  /**
   * Tests that the clones check affects the score.
   *
   * @covers ::getAuditChecks
   */
  public function testClonesCheckAffectsScore(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertTrue($checks['clones']['affects_score']);
    $this->assertSame('duplication_ratio', $checks['clones']['score_factor_key']);
    $this->assertSame(100, $checks['clones']['weight']);
  }

  /**
   * Tests that informational checks do not affect the score.
   *
   * @covers ::getAuditChecks
   */
  public function testInformationalChecksDoNotAffectScore(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertFalse($checks['language_breakdown']['affects_score']);
    $this->assertFalse($checks['overview']['affects_score']);
  }

  /**
   * Tests that each check has required structural keys.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksHaveRequiredStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    foreach ($checks as $check_id => $check) {
      $this->assertArrayHasKey('label', $check, "Check '$check_id' missing label.");
      $this->assertArrayHasKey('description', $check, "Check '$check_id' missing description.");
      $this->assertArrayHasKey('file_key', $check, "Check '$check_id' missing file_key.");
      $this->assertArrayHasKey('affects_score', $check, "Check '$check_id' missing affects_score.");
    }
  }

  /**
   * Tests processConfigurationValue returns NULL for info-only items.
   *
   * @covers ::processConfigurationValue
   * @dataProvider providerInfoOnlyConfigKeys
   */
  #[DataProvider('providerInfoOnlyConfigKeys')]
  public function testProcessConfigurationValueReturnsNullForInfoItems(string $key): void {
    $result = $this->analyzer->processConfigurationValue($key, 'some_value');
    $this->assertNull($result, "Expected NULL for info-only key '$key'.");
  }

  /**
   * Data provider for info-only configuration keys.
   *
   * @return array<string, array<int, string>>
   *   The test data.
   */
  public static function providerInfoOnlyConfigKeys(): array {
    return [
      'paths_info' => ['paths_info'],
      'timeout_info' => ['timeout_info'],
    ];
  }

  /**
   * Tests processConfigurationValue passes through regular values unchanged.
   *
   * @covers ::processConfigurationValue
   * @dataProvider providerRegularConfigKeys
   */
  #[DataProvider('providerRegularConfigKeys')]
  public function testProcessConfigurationValuePassesThroughRegularValues(string $key, mixed $value): void {
    $result = $this->analyzer->processConfigurationValue($key, $value);
    $this->assertSame($value, $result, "Expected value pass-through for key '$key'.");
  }

  /**
   * Data provider for regular configuration keys.
   *
   * @return array<string, array<int, mixed>>
   *   The test data.
   */
  public static function providerRegularConfigKeys(): array {
    return [
      'min_lines' => ['min_lines', 5],
      'min_tokens' => ['min_tokens', 50],
      'format_php' => ['format_php', TRUE],
      'format_twig' => ['format_twig', FALSE],
      'max_clones_display' => ['max_clones_display', 50],
    ];
  }

  /**
   * Tests buildCheckContent returns empty array for unknown check ID.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent_check', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests findJscpdBinary returns NULL or string.
   *
   * @covers ::findJscpdBinary
   */
  public function testFindJscpdBinaryReturnsNullOrString(): void {
    $result = $this->invokeProtectedMethod('findJscpdBinary', []);
    // In the test environment, jscpd may or may not be installed.
    // We just verify the return type is correct.
    $this->assertTrue($result === NULL || is_string($result));
  }

  /**
   * Tests calculateDuplicationScore produces expected values.
   *
   * @covers ::calculateDuplicationScore
   * @dataProvider providerDuplicationScores
   */
  #[DataProvider('providerDuplicationScores')]
  public function testCalculateDuplicationScore(float $percentage, int $expected_min, int $expected_max): void {
    $score = $this->invokeProtectedMethod('calculateDuplicationScore', [$percentage]);
    $this->assertGreaterThanOrEqual($expected_min, $score);
    $this->assertLessThanOrEqual($expected_max, $score);
  }

  /**
   * Data provider for duplication score calculation tests.
   *
   * @return array<string, array<int, mixed>>
   *   The test data.
   */
  public static function providerDuplicationScores(): array {
    return [
      'zero percent' => [0.0, 100, 100],
      'excellent (1.5%)' => [1.5, 90, 100],
      'good (5%)' => [5.0, 70, 90],
      'acceptable (15%)' => [15.0, 50, 70],
      'poor (30%)' => [30.0, 20, 50],
      'very poor (100%)' => [100.0, 0, 20],
    ];
  }

  /**
   * Tests buildEmptyResults returns a valid structure.
   *
   * @covers ::buildEmptyResults
   */
  public function testBuildEmptyResultsReturnsValidStructure(): void {
    $result = $this->invokeProtectedMethod('buildEmptyResults', []);

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('clones', $result['_files']);
    $this->assertArrayHasKey('language_breakdown', $result['_files']);
    $this->assertArrayHasKey('overview', $result['_files']);
    $this->assertArrayHasKey('duplication_ratio', $result['score']['factors']);
    $this->assertSame(100, $result['score']['factors']['duplication_ratio']['score']);
  }

  /**
   * Tests buildErrorResults returns a valid structure with the error message.
   *
   * @covers ::buildErrorResults
   */
  public function testBuildErrorResultsReturnsValidStructure(): void {
    $error = 'jscpd not found';
    $result = $this->invokeProtectedMethod('buildErrorResults', [$error]);

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('error', $result);
    $this->assertSame($error, $result['error']);
    $this->assertSame(0, $result['score']['factors']['duplication_ratio']['score']);

    // Should have one warning result item.
    $clones_results = $result['_files']['clones']['results'] ?? [];
    $this->assertCount(1, $clones_results);
    $this->assertSame('warning', $clones_results[0]['severity']);
    $this->assertSame('JSCPD_ERROR', $clones_results[0]['code']);
  }

  /**
   * Tests makeRelativePath strips DRUPAL_ROOT prefix.
   *
   * @covers ::makeRelativePath
   */
  public function testMakeRelativePathStripsRoot(): void {
    $absolute = DRUPAL_ROOT . '/modules/custom/mymodule/src/MyClass.php';
    $result = $this->invokeProtectedMethod('makeRelativePath', [$absolute]);
    $this->assertSame('modules/custom/mymodule/src/MyClass.php', $result);
  }

  /**
   * Tests makeRelativePath returns unchanged path for non-root paths.
   *
   * @covers ::makeRelativePath
   */
  public function testMakeRelativePathReturnsUnchangedForNonRootPath(): void {
    $path = '/some/other/directory/file.php';
    $result = $this->invokeProtectedMethod('makeRelativePath', [$path]);
    $this->assertSame($path, $result);
  }

  /**
   * Tests resolveFormats returns all formats when all config flags are true.
   *
   * @covers ::resolveFormats
   */
  public function testResolveFormatsReturnsAllFormatsWhenAllEnabled(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturn(TRUE);

    $formats = $this->invokeProtectedMethod('resolveFormats', [$config]);

    $this->assertContains('php', $formats);
    $this->assertContains('twig', $formats);
    $this->assertContains('javascript', $formats);
    $this->assertContains('css', $formats);
    $this->assertCount(4, $formats);
  }

  /**
   * Tests resolveFormats excludes disabled formats.
   *
   * @covers ::resolveFormats
   */
  public function testResolveFormatsExcludesDisabledFormats(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => match ($key) {
        'format_php' => TRUE,
        'format_twig' => FALSE,
        'format_javascript' => TRUE,
        'format_css' => FALSE,
        default => NULL,
      });

    $formats = $this->invokeProtectedMethod('resolveFormats', [$config]);

    $this->assertContains('php', $formats);
    $this->assertNotContains('twig', $formats);
    $this->assertContains('javascript', $formats);
    $this->assertNotContains('css', $formats);
    $this->assertCount(2, $formats);
  }

  /**
   * Tests buildFormatsExts lists only the enabled formats.
   *
   * @param array<int, string> $formats
   *   Enabled formats.
   * @param string $expected
   *   Expected --formats-exts value.
   *
   * @covers ::buildFormatsExts
   * @dataProvider providerFormatsExts
   */
  #[DataProvider('providerFormatsExts')]
  public function testBuildFormatsExts(array $formats, string $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('buildFormatsExts', [$formats]));
  }

  /**
   * Data provider for testBuildFormatsExts.
   *
   * @return array<string, array{0: array<int, string>, 1: string}>
   *   Formats and the expected value.
   */
  public static function providerFormatsExts(): array {
    return [
      'all formats' => [
        ['php', 'twig', 'javascript', 'css'],
        'php:php,phtml,module,install,theme,inc,profile,engine;twig:twig;javascript:js,es,es6,mjs,cjs;css:css,gss',
      ],
      'php only' => [
        ['php'],
        'php:php,phtml,module,install,theme,inc,profile,engine',
      ],
      'twig and javascript' => [
        ['twig', 'javascript'],
        'twig:twig;javascript:js,es,es6,mjs,cjs',
      ],
    ];
  }

  /**
   * Tests buildIgnoreGlobs builds one comma-separated jscpd glob list.
   *
   * @param array<int, string> $patterns
   *   Exclude patterns.
   * @param string $expected
   *   Expected --ignore value.
   *
   * @covers ::buildIgnoreGlobs
   * @dataProvider providerIgnoreGlobs
   */
  #[DataProvider('providerIgnoreGlobs')]
  public function testBuildIgnoreGlobs(array $patterns, string $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('buildIgnoreGlobs', [$patterns]));
  }

  /**
   * Data provider for testBuildIgnoreGlobs.
   *
   * @return array<string, array{0: array<int, string>, 1: string}>
   *   Patterns and the expected value.
   */
  public static function providerIgnoreGlobs(): array {
    return [
      'default patterns' => [
        ['*Test.php', '*TestBase.php', 'tests/', 'node_modules/', '*.js', '*.css'],
        '**/*Test.php,**/*Test.php/**,**/*TestBase.php,**/*TestBase.php/**,**/tests,**/tests/**,**/node_modules,**/node_modules/**,**/*.js,**/*.js/**,**/*.css,**/*.css/**',
      ],
      'leading slash and spaces' => [
        ['/vendor/', '  tests/  '],
        '**/vendor,**/vendor/**,**/tests,**/tests/**',
      ],
      'empty lines are skipped' => [
        ['', '  ', '/', 'node_modules/'],
        '**/node_modules,**/node_modules/**',
      ],
      'pattern with a comma is skipped' => [
        ['a,b', 'vendor'],
        '**/vendor,**/vendor/**',
      ],
      'path globs also cover nested files' => [
        ['vendor/*', '*/tests/*'],
        '**/vendor/*,**/vendor/*/**,**/*/tests/*,**/*/tests/*/**',
      ],
      'no patterns' => [[], ''],
    ];
  }

  /**
   * Tests that a jscpd error is plain text when stored and escaped once.
   *
   * The error is stored in the score factor description as plain text and
   * escaped before it goes into the message markup.
   *
   * @covers ::buildErrorResults
   * @covers ::buildClonesContent
   */
  public function testErrorTextIsPlainAndEscapedOnce(): void {
    $error = 'jscpd error: a&b"c\'<d';
    $results = $this->invokeProtectedMethod('buildErrorResults', [$error]);
    $this->assertSame('Analysis failed: jscpd error: a&b"c\'<d', $results['score']['factors']['duplication_ratio']['description']);
    $this->assertSame($error, $results['_files']['clones']['results'][0]['message']);

    $message = NULL;
    $this->componentBuilder->method('message')
      ->willReturnCallback(function (string $text) use (&$message): array {
        $message = $text;
        return [];
      });
    $this->invokeProtectedMethod('buildClonesContent', [$results]);
    $this->assertSame('jscpd error: a&amp;b&quot;c&#039;&lt;d', $message);
  }

  /**
   * Tests severity split, counts and the literal item of buildCloneResults.
   *
   * @covers ::buildCloneResults
   */
  public function testBuildCloneResultsSeverityAndItemDetails(): void {
    $root = DRUPAL_ROOT;
    $duplicates = [
      [
        'format' => 'php',
        'lines' => 10,
        'tokens' => 80,
        'firstFile' => ['name' => $root . '/modules/custom/a/src/A.php', 'start' => 5, 'end' => 15],
        'secondFile' => ['name' => '/other/B.php', 'start' => 20, 'end' => 30],
      ],
      [
        'format' => 'twig',
        'lines' => 9,
        'tokens' => 40,
        'firstFile' => ['name' => '/x/one.twig', 'start' => 1, 'end' => 9],
        'secondFile' => ['name' => '/x/two.twig', 'start' => 2, 'end' => 10],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCloneResults', [$duplicates, 5, 10]);

    $this->assertSame(1, $result['warnings']);
    $this->assertSame(1, $result['notices']);
    $this->assertCount(2, $result['results']);

    $this->assertSame('warning', $result['results'][0]['severity']);
    $this->assertSame('DUPLICATED_CODE', $result['results'][0]['code']);
    $this->assertSame('A.php:5 <-> B.php:20 (10 lines, 80 tokens)', $result['results'][0]['message']);
    $this->assertSame([
      'first_file' => $root . '/modules/custom/a/src/A.php',
      'first_start' => 5,
      'first_end' => 15,
      'second_file' => '/other/B.php',
      'second_start' => 20,
      'second_end' => 30,
      'lines' => 10,
      'tokens' => 80,
      'format' => 'php',
      'relative_first' => 'modules/custom/a/src/A.php',
      'relative_second' => '/other/B.php',
    ], $result['results'][0]['details']);

    // 9 lines < 2 * 5: notice.
    $this->assertSame('notice', $result['results'][1]['severity']);
    $this->assertSame('one.twig:1 <-> two.twig:2 (9 lines, 40 tokens)', $result['results'][1]['message']);
  }

  /**
   * Tests the warning threshold is exactly twice the minimum lines.
   *
   * @covers ::buildCloneResults
   */
  public function testBuildCloneResultsThresholdBoundary(): void {
    $duplicates = [
      ['lines' => 10],
      ['lines' => 9],
    ];
    $result = $this->invokeProtectedMethod('buildCloneResults', [$duplicates, 5, 10]);
    $this->assertSame(['warning', 'notice'], array_column($result['results'], 'severity'));
    $this->assertSame(1, $result['warnings']);
    $this->assertSame(1, $result['notices']);
  }

  /**
   * Tests max_display limits the items and zero gives no results.
   *
   * @covers ::buildCloneResults
   */
  public function testBuildCloneResultsMaxDisplay(): void {
    $duplicates = [['lines' => 100], ['lines' => 1], ['lines' => 100]];

    $limited = $this->invokeProtectedMethod('buildCloneResults', [$duplicates, 5, 2]);
    $this->assertCount(2, $limited['results']);
    $this->assertSame(1, $limited['warnings']);
    $this->assertSame(1, $limited['notices']);

    $none = $this->invokeProtectedMethod('buildCloneResults', [$duplicates, 5, 0]);
    $this->assertSame(['results' => [], 'warnings' => 0, 'notices' => 0], $none);
  }

  /**
   * Tests location fallbacks: startLoc/endLoc, end to start, default start 1.
   *
   * @covers ::buildCloneResults
   */
  public function testBuildCloneResultsLocationFallbacks(): void {
    $duplicates = [
      [
        'lines' => 3,
        'tokens' => 7,
        'firstFile' => ['name' => '/p/f.php', 'startLoc' => ['line' => 12], 'endLoc' => ['line' => 20]],
        'secondFile' => ['name' => '/p/g.php', 'start' => 4],
      ],
      [
        'lines' => 3,
        'firstFile' => ['name' => '/p/h.php'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCloneResults', [$duplicates, 5, 10]);

    $details = $result['results'][0]['details'];
    $this->assertSame(12, $details['first_start']);
    $this->assertSame(20, $details['first_end']);
    $this->assertSame(4, $details['second_start']);
    $this->assertSame(4, $details['second_end']);
    $this->assertSame('f.php:12 <-> g.php:4 (3 lines, 7 tokens)', $result['results'][0]['message']);

    $defaults = $result['results'][1]['details'];
    $this->assertSame('/p/h.php', $defaults['first_file']);
    $this->assertSame(1, $defaults['first_start']);
    $this->assertSame(1, $defaults['first_end']);
    $this->assertSame('', $defaults['second_file']);
    $this->assertSame(1, $defaults['second_start']);
    $this->assertSame(0, $defaults['tokens']);
    $this->assertSame('', $defaults['format']);
  }

}
