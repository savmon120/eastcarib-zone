<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Unit tests for the pure logic of DeprecationsAnalyzer.
 *
 * Only protected methods that need no Drupal service are called, with literal
 * arrays. The container wiring is covered by the Kernel smoke test.
 *
 * @coversDefaultClass \Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer
 * @group audit
 */
#[Group('audit')]
class DeprecationsAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  protected const ROOT = '/var/www/html/app/app/web';

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer
   */
  protected $analyzer;

  /**
   * The translation stub.
   *
   * @var \Drupal\Core\StringTranslation\TranslationInterface
   */
  protected $translation;

  /**
   * Directories created by a test, removed in tearDown().
   *
   * @var array<int, string>
   */
  protected array $temporaryDirectories = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->translation = $this->getStringTranslationStub();
    assert($this->translation instanceof TranslationInterface);
    $this->analyzer = $this->createAnalyzer(DeprecationsAnalyzer::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->temporaryDirectories as $directory) {
      $this->removeDirectory($directory);
    }
    parent::tearDown();
  }

  /**
   * Creates an analyzer with a real component builder.
   *
   * @param string $class
   *   The analyzer class.
   *
   * @return \Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer
   *   The analyzer.
   */
  protected function createAnalyzer(string $class): DeprecationsAnalyzer {
    $analyzer = new $class([], 'deprecations', [
      'id' => 'deprecations',
      'label' => 'Deprecations',
      'description' => 'Deprecations.',
      'menu_title' => 'Deprecations',
      'output_directory' => 'deprecations',
      'weight' => 2,
    ]);
    assert($analyzer instanceof DeprecationsAnalyzer);
    $analyzer->setStringTranslation($this->translation);
    $reflection = new \ReflectionProperty(DeprecationsAnalyzer::class, 'ui');
    $reflection->setValue($analyzer, new AuditComponentBuilder($this->translation));
    return $analyzer;
  }

  /**
   * Creates a temporary directory.
   *
   * @return string
   *   The absolute path.
   */
  protected function createTemporaryDirectory(): string {
    $directory = sys_get_temp_dir() . '/audit_dep_' . bin2hex(random_bytes(6));
    mkdir($directory, 0700, TRUE);
    $this->temporaryDirectories[] = $directory;
    return $directory;
  }

  /**
   * Removes a directory recursively.
   *
   * @param string $directory
   *   The directory.
   */
  protected function removeDirectory(string $directory): void {
    if (!is_dir($directory)) {
      return;
    }
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
      $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
  }

  /**
   * Builds a PHPStan finding as the analyzer produces it.
   *
   * @param string $code
   *   The code.
   * @param string $file
   *   The file.
   * @param int $line
   *   The line.
   * @param string $function
   *   The deprecated function.
   *
   * @return array<string, mixed>
   *   The result item.
   */
  protected function finding(string $code, string $file, int $line, string $function = 'x'): array {
    return [
      'severity' => 'warning',
      'code' => $code,
      'message' => 'Call to deprecated function ' . $function . '().',
      'details' => [
        'file' => $file,
        'line' => $line,
        'source' => 'phpstan',
        'auto_fixable' => FALSE,
        'rector_rules' => [],
        'fix_command' => NULL,
      ],
    ];
  }

  /**
   * Builds the Rector file entry for a file.
   *
   * @param array<int, array{0: int, 1: int}> $blocks
   *   The change blocks.
   * @param string|array<int, string> $removed_function
   *   The function that every block removes, or the function of each block by
   *   block index.
   *
   * @return array<string, mixed>
   *   The entry.
   */
  protected function rectorFile(array $blocks, string|array $removed_function = 'x'): array {
    $diff = "--- Original\n+++ New\n";
    foreach ($blocks as $index => [$start, $end]) {
      $name = is_array($removed_function) ? $removed_function[$index] : $removed_function;
      $count = $end - $start + 1;
      $diff .= '@@ -' . $start . ',' . $count . ' +' . $start . ',' . $count . " @@\n";
      $diff .= str_repeat('-  ' . $name . "();\n", $count) . str_repeat("+  y();\n", $count);
    }
    return [
      'file' => 'modules/custom/foo/foo.module',
      'rules' => ['Rule\\One', 'Rule\\Two'],
      'diff' => $diff,
      'blocks' => $blocks,
      'fix_command' => 'fix foo',
    ];
  }

  /**
   * Tests a finding inside a change block is marked as fixable.
   *
   * @covers ::mergeFindings
   */
  public function testMergeMatchesLineInsideBlock(): void {
    $items = [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/foo.module', 15)];

    $merged = $this->invokeProtectedMethod('mergeFindings', [$items, [$this->rectorFile([[14, 16]])]]);

    // A matched block emits no Rector-only finding.
    $this->assertCount(1, $merged);
    $this->assertTrue($merged[0]['details']['auto_fixable']);
    $this->assertSame(['Rule\\One', 'Rule\\Two'], $merged[0]['details']['rector_rules']);
    $this->assertSame('fix foo', $merged[0]['details']['fix_command']);
  }

  /**
   * Tests the tolerance: a block starting 3 lines later matches, 4 does not.
   *
   * @covers ::mergeFindings
   * @covers ::findMatchingBlock
   */
  public function testMergeTolerance(): void {
    $file = 'modules/custom/foo/foo.module';

    $near = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', $file, 17)],
      [$this->rectorFile([[20, 20]])],
    ]);
    $far = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', $file, 16)],
      [$this->rectorFile([[20, 20]])],
    ]);

    $this->assertCount(1, $near);
    $this->assertTrue($near[0]['details']['auto_fixable']);
    // No match: the finding stays, and the block becomes its own finding.
    $this->assertCount(2, $far);
    $this->assertFalse($far[0]['details']['auto_fixable']);
    $this->assertSame('rector', $far[1]['details']['source']);
    $this->assertSame(20, $far[1]['details']['line']);
  }

  /**
   * Tests a block within the tolerance needs the symbol in the removed text.
   *
   * A deprecated call that Rector cannot fix, a few lines above an unrelated
   * change, must not be marked as fixable.
   *
   * @covers ::mergeFindings
   * @covers ::findMatchingBlock
   */
  public function testMergeToleranceRequiresSymbolInRemovedText(): void {
    $merged = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/foo.module', 17)],
      [$this->rectorFile([[20, 20]], 'other')],
    ]);

    $this->assertFalse($merged[0]['details']['auto_fixable']);
    $this->assertCount(2, $merged);
    $this->assertSame('rector', $merged[1]['details']['source']);
  }

  /**
   * Tests a line after the end of a block does not match.
   *
   * @covers ::mergeFindings
   */
  public function testMergeDoesNotMatchLineAfterBlock(): void {
    $merged = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/foo.module', 21)],
      [$this->rectorFile([[20, 20]])],
    ]);

    $this->assertFalse($merged[0]['details']['auto_fixable']);
    $this->assertCount(2, $merged);
  }

  /**
   * Tests a PHP deprecation on a changed line is never marked as fixable.
   *
   * @covers ::mergeFindings
   */
  public function testMergeSkipsPhpDeprecations(): void {
    $merged = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('PHP_DEPRECATION', 'modules/custom/foo/foo.module', 15)],
      [$this->rectorFile([[14, 16]])],
    ]);

    $this->assertFalse($merged[0]['details']['auto_fixable']);
    $this->assertSame([], $merged[0]['details']['rector_rules']);
    $this->assertNull($merged[0]['details']['fix_command']);
    $this->assertSame('rector', $merged[1]['details']['source']);
  }

  /**
   * Tests an unmatched block becomes one Rector finding.
   *
   * @covers ::mergeFindings
   * @covers ::createRectorOnlyItem
   */
  public function testMergeUnmatchedBlockBecomesFinding(): void {
    $merged = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/other.module', 5)],
      [$this->rectorFile([[7, 9], [30, 30]])],
    ]);

    $this->assertCount(3, $merged);
    $this->assertSame('other.module', basename($merged[0]['details']['file']));
    $this->assertFalse($merged[0]['details']['auto_fixable']);

    $rector_item = $merged[1];
    $this->assertSame('DRUPAL_DEPRECATION', $rector_item['code']);
    $this->assertSame('warning', $rector_item['severity']);
    $this->assertSame('Rector proposes a change at this line. Rules applied to the file: One, Two', $rector_item['message']);
    $this->assertSame(['Rule\\One', 'Rule\\Two'], $rector_item['details']['rector_rules']);
    $this->assertSame('rector', $rector_item['details']['source']);
    $this->assertSame('modules/custom/foo/foo.module', $rector_item['details']['file']);
    $this->assertSame(7, $rector_item['details']['line']);
    $this->assertTrue($rector_item['details']['auto_fixable']);
    $this->assertSame('fix foo', $rector_item['details']['fix_command']);
    $this->assertSame('compatibility', $rector_item['details']['category']);
    $this->assertSame('foo', $rector_item['details']['module']);
    $this->assertSame('custom', $rector_item['details']['module_type']);
    $this->assertSame(30, $merged[2]['details']['line']);
  }

  /**
   * Tests the symbol must be in the removed lines of the candidate block.
   *
   * A block elsewhere in the file removes "id", and the candidate block only
   * removes "valid", which contains "id" but not as a word.
   *
   * @covers ::mergeFindings
   * @covers ::findMatchingBlock
   * @covers ::getRemovedTextByBlock
   */
  public function testMergeSymbolMustBeInTheCandidateBlock(): void {
    $merged = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/foo.module', 15, 'id')],
      [$this->rectorFile([[18, 18], [40, 40]], ['valid', 'id'])],
    ]);

    $this->assertFalse($merged[0]['details']['auto_fixable']);
    $this->assertCount(3, $merged);
    $this->assertSame('rector', $merged[1]['details']['source']);
    $this->assertSame(18, $merged[1]['details']['line']);
    $this->assertSame(40, $merged[2]['details']['line']);

    $own_block = $this->invokeProtectedMethod('mergeFindings', [
      [$this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/foo.module', 15, 'id')],
      [$this->rectorFile([[18, 18], [40, 40]], ['id', 'valid'])],
    ]);
    $this->assertTrue($own_block[0]['details']['auto_fixable']);
    $this->assertCount(2, $own_block);
  }

  /**
   * Tests a report-level PHPStan error fails the run.
   *
   * @covers ::parsePhpstanReport
   */
  public function testReportLevelErrorFailsTheRun(): void {
    $json = '{"totals":{"errors":1,"file_errors":0},"files":[],"errors":["Internal error: boom"]}';

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('PHPStan reported an error: Internal error: boom');
    $this->invokeProtectedMethod('parsePhpstanReport', [$json, '', 1]);
  }

  /**
   * Tests a clean report is returned, and a missing report fails.
   *
   * @covers ::parsePhpstanReport
   */
  public function testReportWithoutErrorsIsAccepted(): void {
    $json = '{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}';
    $report = $this->invokeProtectedMethod('parsePhpstanReport', [$json, '', 0]);
    $this->assertSame([], $report['files']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('PHPStan exited with code 255 without producing a report: Fatal');
    $this->invokeProtectedMethod('parsePhpstanReport', ['', 'Fatal', 255]);
  }

  /**
   * Tests the PHPStan identifier decides, and the message only without one.
   *
   * @covers ::buildPhpstanItems
   */
  public function testPhpstanFilterDecidesByIdentifier(): void {
    $file = self::ROOT . '/modules/custom/foo/foo.module';
    $context_key_message = 'Providing context definitions via the "context" key is deprecated in Drupal 8.7.x.';
    $messages = [
      ['message' => 'Call to an undefined method Foo::isDeprecated().', 'line' => 1, 'identifier' => 'method.notFound'],
      ['message' => 'Call to deprecated function bar().', 'line' => 2, 'identifier' => ''],
      [
        'message' => $context_key_message,
        'line' => 3,
        'identifier' => 'pluginAnnotationContextDefinitions.useContextDefinitionsKey',
      ],
      ['message' => 'Call to deprecated function baz().', 'line' => 4],
      ['message' => 'Something else.', 'line' => 5, 'identifier' => 'argument.type'],
      ['message' => 'Call to deprecated method run() of class Foo.', 'line' => 6, 'identifier' => 'method.deprecated'],
    ];
    $report = ['files' => [$file => ['messages' => $messages]]];

    $items = $this->invokeProtectedMethod('buildPhpstanItems', [$report, self::ROOT, 11]);

    $this->assertSame([2, 3, 4, 6], array_column(array_column($items, 'details'), 'line'));
  }

  /**
   * Creates an analyzer wired to a stub module handler and a container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerBuilder $container
   *   The container with the fake Upgrade Status services.
   *
   * @return \Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer
   *   The analyzer, which scans one extension: modules/custom/audit.
   */
  protected function createAssetAnalyzer(ContainerBuilder $container): DeprecationsAnalyzer {
    $handler = $this->createStub(ModuleHandlerInterface::class);
    $handler->method('moduleExists')->willReturn(TRUE);
    $analyzer = new class([], 'deprecations', ['id' => 'deprecations']) extends DeprecationsAnalyzer {

      /**
       * Sets the services the asset collection uses.
       */
      public function wire(ModuleHandlerInterface $handler, ContainerBuilder $container): void {
        $this->moduleHandler = $handler;
        $this->container = $container;
      }

      /**
       * {@inheritdoc}
       */
      protected function findScannedExtensions(array $directories, array $excludes): array {
        return [new Extension(DRUPAL_ROOT, 'module', 'modules/custom/audit/audit.info.yml')];
      }

    };
    $analyzer->setStringTranslation($this->translation);
    $analyzer->wire($handler, $container);
    return $analyzer;
  }

  /**
   * Runs the asset collection of an analyzer.
   *
   * @param \Drupal\audit_deprecations\Plugin\AuditAnalyzer\DeprecationsAnalyzer $analyzer
   *   The analyzer.
   *
   * @return array<string, mixed>
   *   The stats and the items.
   */
  protected function collectAssets(DeprecationsAnalyzer $analyzer): array {
    return (new \ReflectionMethod($analyzer, 'collectAssetFindings'))->invoke($analyzer, [], []);
  }

  /**
   * Creates a fake Upgrade Status message.
   *
   * @return object
   *   An object with the four getters of an Upgrade Status message.
   */
  protected function fakeMessage(): object {
    return new class() {

      /**
       * Gets the message text.
       */
      public function getMessage(): string {
        return 'Twig template foo is deprecated: use bar.';
      }

      /**
       * Gets the file.
       */
      public function getFile(): string {
        return 'templates/foo.html.twig';
      }

      /**
       * Gets the line.
       */
      public function getLine(): int {
        return 12;
      }

      /**
       * Gets the analyzer name.
       */
      public function getAnalyzer(): string {
        return 'twig';
      }

    };
  }

  /**
   * Tests an analyzer that leaves its error handler behind is cleaned up.
   *
   * @covers ::collectAssetFindings
   */
  public function testAssetAnalyzerThatLeavesAnErrorHandlerIsRestored(): void {
    $fake = new class() {

      /**
       * Installs an error handler and fails before restoring it.
       *
       * @return array<int, object>
       *   Never returns.
       */
      public function analyze(Extension $extension): array {
        set_error_handler(static fn(): bool => FALSE);
        throw new \RuntimeException('boom');
      }

    };
    $container = new ContainerBuilder();
    $container->set('upgrade_status.twig_deprecation_analyzer', $fake);
    $analyzer = $this->createAssetAnalyzer($container);
    $sentinel = static fn(): bool => FALSE;

    set_error_handler($sentinel);
    try {
      $result = $this->collectAssets($analyzer);
      $active = set_error_handler(NULL);
      restore_error_handler();
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame($sentinel, $active);
    $this->assertSame('failed', $result['stats']['status']);
    $this->assertSame('upgrade_status.twig_deprecation_analyzer: boom', $result['stats']['reason']);
    $this->assertSame([], $result['items']);
  }

  /**
   * Tests a service that cannot be instantiated marks the stats as failed.
   *
   * @covers ::collectAssetFindings
   */
  public function testAssetServiceThatFailsToInstantiateIsContained(): void {
    $factory = new class() {

      /**
       * Fails like a service whose dependency is broken.
       */
      public function create(): object {
        throw new \RuntimeException('cannot instantiate');
      }

    };
    $container = new ContainerBuilder();
    $container->register('upgrade_status.twig_deprecation_analyzer', \stdClass::class)->setFactory([$factory, 'create']);

    $result = $this->collectAssets($this->createAssetAnalyzer($container));

    $this->assertSame('failed', $result['stats']['status']);
    $this->assertSame('upgrade_status.twig_deprecation_analyzer: cannot instantiate', $result['stats']['reason']);
    $this->assertSame([], $result['items']);
  }

  /**
   * Tests the item built from a message, and that a repeated one is dropped.
   *
   * @covers ::collectAssetFindings
   */
  public function testAssetMessageBecomesOneItem(): void {
    $message = $this->fakeMessage();
    $fake = new class($message) {

      /**
       * Creates the fake with the message it returns, twice.
       */
      public function __construct(protected object $message) {}

      /**
       * Returns the same message twice.
       *
       * @return array<int, object>
       *   The messages.
       */
      public function analyze(Extension $extension): array {
        return [$this->message, $this->message];
      }

    };
    $container = new ContainerBuilder();
    $container->set('upgrade_status.twig_deprecation_analyzer', $fake);

    $result = $this->collectAssets($this->createAssetAnalyzer($container));

    $this->assertSame('ok', $result['stats']['status']);
    $this->assertCount(1, $result['items']);
    $this->assertEquals([
      'severity' => 'warning',
      'code' => 'ASSET_DEPRECATION',
      'message' => 'Twig template foo is deprecated: use bar.',
      'details' => [
        'file' => 'modules/custom/audit/templates/foo.html.twig',
        'line' => 12,
        'source' => 'upgrade_status',
        'identifier' => 'twig',
        'project' => NULL,
        'deprecated_in' => NULL,
        'removed_in' => NULL,
        'replacement' => NULL,
        'auto_fixable' => FALSE,
        'rector_rules' => [],
        'fix_command' => NULL,
        'category' => 'compatibility',
        'message' => 'Twig template foo is deprecated: use bar.',
        'module' => 'audit',
        'module_type' => 'custom',
      ],
    ], $result['items'][0]);
  }

  /**
   * Tests the shape of the result when the tool is missing.
   *
   * @covers ::createFailureResult
   * @covers ::createStats
   */
  public function testFailureResultShape(): void {
    $result = $this->invokeProtectedMethod('createFailureResult', [
      'DEPRECATIONS_TOOL_MISSING',
      'PHPStan is not installed.',
      'not_installed',
      'PHPStan is not installed.',
      80400,
    ]);

    $this->assertSame(
      ['drupal_deprecations', 'php_deprecations', 'asset_deprecations', 'rector_fixes', 'coverage'],
      array_keys($result['_files'])
    );
    $drupal = $result['_files']['drupal_deprecations'];
    $this->assertSame(['errors' => 1, 'warnings' => 0, 'notices' => 0], $drupal['summary']);
    $this->assertCount(1, $drupal['results']);
    $item = $drupal['results'][0];
    $this->assertSame('error', $item['severity']);
    $this->assertSame('DEPRECATIONS_TOOL_MISSING', $item['code']);
    $this->assertSame('PHPStan is not installed.', $item['message']);
    $this->assertEquals([
      'file' => '',
      'line' => 0,
      'source' => 'phpstan',
      'identifier' => NULL,
      'project' => NULL,
      'deprecated_in' => NULL,
      'removed_in' => NULL,
      'replacement' => NULL,
      'auto_fixable' => FALSE,
      'rector_rules' => [],
      'fix_command' => NULL,
      'category' => 'compatibility',
      'message' => 'PHPStan is not installed.',
      'install_command' => 'composer require --dev phpstan/phpstan phpstan/extension-installer mglaman/phpstan-drupal phpstan/phpstan-deprecation-rules',
    ], $item['details']);
    $this->assertSame(0, $result['score']['factors']['drupal_deprecations']['score']);
    $this->assertSame(0, $result['score']['factors']['php_deprecations']['score']);
    $this->assertSame(0, $result['score']['overall']);
    $this->assertFalse($result['stats']['available']);
    $this->assertSame(0, $result['stats']['files_analyzed']);
    $this->assertSame(['status' => 'not_installed', 'reason' => 'PHPStan is not installed.'], $result['stats']['phpstan']);
    $this->assertSame($result['stats'], $result['_files']['coverage']['data']);
  }

  /**
   * Tests the shape of the result when there is no code to analyze.
   *
   * @covers ::createNoCodeResult
   */
  public function testNoCodeResultShape(): void {
    $result = $this->invokeProtectedMethod('createNoCodeResult', [80400]);

    $this->assertSame(
      ['drupal_deprecations', 'php_deprecations', 'asset_deprecations', 'rector_fixes', 'coverage'],
      array_keys($result['_files'])
    );
    foreach (['drupal_deprecations', 'php_deprecations', 'asset_deprecations'] as $section) {
      $this->assertSame([], $result['_files'][$section]['results']);
      $this->assertSame(['errors' => 0, 'warnings' => 0, 'notices' => 0], $result['_files'][$section]['summary']);
    }
    $this->assertSame(100, $result['score']['factors']['drupal_deprecations']['score']);
    $this->assertSame(100, $result['score']['factors']['php_deprecations']['score']);
    $this->assertSame(100, $result['score']['overall']);
    $this->assertTrue($result['stats']['available']);
    $this->assertSame(0, $result['stats']['files_analyzed']);
    $this->assertSame(80400, $result['stats']['php_version_id']);
    $this->assertSame(['status' => 'ok', 'reason' => ''], $result['stats']['phpstan']);
  }

  /**
   * Tests only the deprecation messages of a real PHPStan report are kept.
   *
   * @covers ::buildPhpstanItems
   */
  public function testPhpstanFilterOnRealReport(): void {
    $report = json_decode((string) file_get_contents(__DIR__ . '/../../../../fixtures/phpstan-report.json'), TRUE);
    $file = self::ROOT . '/modules/custom/audit_dep_fixture/audit_dep_fixture.module';
    $report['files'][$file]['messages'][] = [
      'message' => 'Parameter #1 $x of function foo expects int, string given.',
      'line' => 20,
      'ignorable' => TRUE,
      'identifier' => 'argument.type',
    ];

    $items = $this->invokeProtectedMethod('buildPhpstanItems', [$report, self::ROOT, 11]);

    $this->assertSame(
      ['DRUPAL_DEPRECATION', 'DRUPAL_DEPRECATION', 'PHP_DEPRECATION', 'PHP_DEPRECATION'],
      array_column($items, 'code')
    );
    $this->assertSame(['warning', 'error', 'warning', 'warning'], array_column($items, 'severity'));
    $this->assertSame([14, 15, 16, 17], array_column(array_column($items, 'details'), 'line'));
    $first = $items[0]['details'];
    $this->assertSame('modules/custom/audit_dep_fixture/audit_dep_fixture.module', $first['file']);
    $this->assertSame('phpstan', $first['source']);
    $this->assertSame('function.deprecated', $first['identifier']);
    $this->assertSame('13.0.0', $first['removed_in']);
    $this->assertFalse($first['auto_fixable']);
    $this->assertSame('audit_dep_fixture', $first['module']);
    $this->assertStringStartsWith('Call to deprecated function hide():', $first['message']);
    $this->assertStringStartsWith('Call to deprecated function hide(): in drupal:11.4.0', $items[0]['message']);
  }

  /**
   * Tests the target PHP version setting becomes an integer version id.
   *
   * @covers ::phpVersionId
   * @dataProvider phpVersionProvider
   */
  #[DataProvider('phpVersionProvider')]
  public function testPhpVersionId(string $setting, int $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('phpVersionId', [$setting]));
  }

  /**
   * Provides settings with the version id.
   *
   * @return array<string, array{0: string, 1: int}>
   *   The cases.
   */
  public static function phpVersionProvider(): array {
    $runtime = PHP_MAJOR_VERSION * 10000 + PHP_MINOR_VERSION * 100;
    return [
      'valid' => ['8.5', 80500],
      'empty uses the running PHP' => ['', $runtime],
      'letters use the running PHP' => ['abc', $runtime],
      'injection uses the running PHP' => ["8.5\nlevel: 9", $runtime],
    ];
  }

  /**
   * Tests the score of a factor.
   *
   * @covers ::calculateFactorScore
   * @dataProvider factorScoreProvider
   */
  #[DataProvider('factorScoreProvider')]
  public function testCalculateFactorScore(int $count, int $files, int $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('calculateFactorScore', [$count, $files]));
  }

  /**
   * Provides counts, files and the score.
   *
   * @return array<string, array{0: int, 1: int, 2: int}>
   *   The cases.
   */
  public static function factorScoreProvider(): array {
    return [
      'no findings' => [0, 10, 100],
      'one in ten files' => [1, 10, 75],
      'half of the files' => [5, 10, 0],
    ];
  }

  /**
   * Tests the overall score is weighted 65/35.
   *
   * @covers ::calculateOverallScore
   */
  public function testCalculateOverallScore(): void {
    $this->assertSame(84, $this->invokeProtectedMethod('calculateOverallScore', [75, 100]));
    $this->assertSame(91, $this->invokeProtectedMethod('calculateOverallScore', [100, 75]));
  }

  /**
   * Tests the sections, the summary counts and the scores of a run.
   *
   * @covers ::buildResult
   */
  public function testBuildResult(): void {
    $items = [
      $this->finding('PHP_DEPRECATION', 'modules/custom/foo/b.module', 3),
      $this->finding('DRUPAL_DEPRECATION', 'modules/custom/foo/b.module', 9),
      array_replace($this->finding('LIBRARY_DEPRECATION', 'modules/custom/foo/a.module', 4), ['severity' => 'error']),
    ];
    $files = [['file' => 'a.module', 'rules' => ['R'], 'diff' => 'd', 'blocks' => [[1, 1]], 'fix_command' => 'fix']];
    $stats = ['available' => TRUE, 'files_analyzed' => 10];

    $result = $this->invokeProtectedMethod('buildResult', [$items, $files, [], $stats]);

    $this->assertSame(
      ['drupal_deprecations', 'php_deprecations', 'asset_deprecations', 'rector_fixes', 'coverage'],
      array_keys($result['_files'])
    );
    $drupal = $result['_files']['drupal_deprecations'];
    $this->assertSame(['errors' => 1, 'warnings' => 1, 'notices' => 0], $drupal['summary']);
    $this->assertSame(['LIBRARY_DEPRECATION', 'DRUPAL_DEPRECATION'], array_column($drupal['results'], 'code'));
    $php = $result['_files']['php_deprecations'];
    $this->assertSame(['errors' => 0, 'warnings' => 1, 'notices' => 0], $php['summary']);
    $this->assertCount(1, $php['results']);
    $this->assertSame([['file' => 'a.module', 'rules' => ['R'], 'diff' => 'd', 'fix_command' => 'fix']], $result['_files']['rector_fixes']['data']['files']);
    $this->assertSame($stats, $result['_files']['coverage']['data']);
    $this->assertSame($stats, $result['stats']);
    // The Rector section shows its number of files in the header, without
    // result items: the totals and the score do not change.
    $this->assertSame(['errors' => 0, 'warnings' => 0, 'notices' => 1], $result['_files']['rector_fixes']['summary']);
    $this->assertSame([], $result['_files']['rector_fixes']['results']);
    $this->assertSame(50, $result['score']['factors']['drupal_deprecations']['score']);
    $this->assertSame(75, $result['score']['factors']['php_deprecations']['score']);
    $this->assertSame(65, $result['score']['factors']['drupal_deprecations']['weight']);
    $this->assertSame(59, $result['score']['overall']);
    $this->assertSame('2 deprecated usages', $result['score']['factors']['drupal_deprecations']['description']);
  }

  /**
   * Tests audit-ignore markers acknowledge PHPStan and Rector findings.
   *
   * A Rector-only finding on a deliberate backward-compatibility branch is
   * acknowledged by the marker above it and stops counting, like the
   * acknowledged findings of the other analyzers. Findings without a covering
   * marker (or with a marker for another code) still count.
   *
   * @covers ::acknowledgeFindings
   * @covers ::buildResult
   */
  public function testAuditIgnoreMarkersAcknowledgeFindings(): void {
    $root = $this->createTemporaryDirectory();
    mkdir($root . '/modules/custom/foo', 0700, TRUE);
    file_put_contents($root . '/modules/custom/foo/foo.module', implode("\n", [
      '<?php',
      'if (class_exists(RequirementSeverity::class)) {',
      '  $s = RequirementSeverity::OK;',
      '}',
      'else {',
      '  // audit-ignore: DRUPAL_DEPRECATION -- BC for Drupal < 11.2.',
      '  $s = REQUIREMENT_OK;',
      '}',
      'other_deprecated();',
      '// audit-ignore-next-line: LIBRARY_DEPRECATION',
      'other_deprecated();',
    ]));
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn(NULL);
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);
    $this->setProtectedProperty('configFactory', $config_factory);

    $file = 'modules/custom/foo/foo.module';
    $rector_item = $this->invokeProtectedMethod('createRectorOnlyItem', [$file, 7, $this->rectorFile([[7, 7]])]);
    $items = [
      $rector_item,
      $this->finding('DRUPAL_DEPRECATION', $file, 7, 'REQUIREMENT_OK'),
      $this->finding('DRUPAL_DEPRECATION', $file, 9),
      $this->finding('DRUPAL_DEPRECATION', $file, 11),
    ];

    $acknowledged = $this->invokeProtectedMethod('acknowledgeFindings', [$items, $root]);

    $this->assertCount(4, $acknowledged);
    $this->assertSame(['info', 'info', 'warning', 'warning'], array_column($acknowledged, 'severity'));
    $this->assertSame('rector', $acknowledged[0]['details']['source']);
    $this->assertTrue($acknowledged[0]['details']['acknowledged']);
    $this->assertSame('BC for Drupal < 11.2.', $acknowledged[0]['details']['acknowledged_reason']);
    $this->assertStringEndsWith('(acknowledged: BC for Drupal < 11.2.)', $acknowledged[0]['message']);
    $this->assertSame('phpstan', $acknowledged[1]['details']['source']);
    $this->assertTrue($acknowledged[1]['details']['acknowledged']);
    $this->assertArrayNotHasKey('acknowledged', $acknowledged[2]['details']);
    // The marker names LIBRARY_DEPRECATION, not the code of line 11.
    $this->assertArrayNotHasKey('acknowledged', $acknowledged[3]['details']);

    $stats = ['available' => TRUE, 'files_analyzed' => 10];
    $result = $this->invokeProtectedMethod('buildResult', [$acknowledged, [], [], $stats]);
    $section = $result['_files']['drupal_deprecations'];
    $this->assertSame(['errors' => 0, 'warnings' => 2, 'notices' => 0], $section['summary']);
    $this->assertCount(4, $section['results']);
    $this->assertSame(50, $result['score']['factors']['drupal_deprecations']['score']);
    $this->assertSame('2 deprecated usages', $result['score']['factors']['drupal_deprecations']['description']);
  }

  /**
   * Tests informational items are not counted in the summary.
   *
   * @covers ::countSeverities
   */
  public function testCountSeveritiesIgnoresInfo(): void {
    $items = [
      ['severity' => 'error'],
      ['severity' => 'warning'],
      ['severity' => 'info'],
    ];

    $this->assertSame([1, 1], $this->invokeProtectedMethod('countSeverities', [$items]));
  }

  /**
   * Tests the Rector command quotes every argument.
   *
   * @covers ::buildFixCommand
   */
  public function testFixCommandIsShellEscaped(): void {
    $command = $this->invokeProtectedMethod('buildFixCommand', [
      '/proj root',
      '/proj root/vendor/bin/rector',
      "/proj root/web/modules/custom/a b'c.module",
      '/proj root/web/modules/custom/audit/modules/audit_deprecations',
    ]);

    $this->assertSame(
      "cd '/proj root' && '/proj root/vendor/bin/rector' process '/proj root/web/modules/custom/a b'\\''c.module' --config='/proj root/web/modules/custom/audit/modules/audit_deprecations/rector.php'",
      $command
    );
  }

  /**
   * Tests the PHPStan configuration has the documented keys only.
   *
   * @covers ::buildNeonConfig
   */
  public function testNeonConfig(): void {
    $neon = $this->invokeProtectedMethod('buildNeonConfig', [['/a/custom'], ['tests/'], '/t/cache', 80400]);

    $this->assertSame(
      "parameters:\n"
      . "    tmpDir: \"/t/cache\"\n"
      . "    paths:\n"
      . "        - \"/a/custom\"\n"
      . "    excludePaths:\n"
      . "        - \"/a/custom/*/tests/*\"\n"
      . "    customRulesetUsed: true\n"
      . "    reportUnmatchedIgnoredErrors: false\n"
      . "    phpVersion: 80400\n",
      $neon
    );
  }

  /**
   * Tests a path with NEON syntax characters cannot add configuration.
   *
   * @covers ::buildNeonConfig
   */
  public function testNeonConfigEscapesPaths(): void {
    $neon = $this->invokeProtectedMethod('buildNeonConfig', [['/a/"x", level: 9 #'], [], '/t', 80400]);

    $this->assertStringContainsString("        - \"/a/\\\"x\\\", level: 9 #\"\n", $neon);
    $this->assertStringNotContainsString("\n    level:", $neon);
  }

  /**
   * Tests the exclude patterns become Rector skip patterns.
   *
   * @covers ::buildRectorSkipPatterns
   */
  public function testRectorSkipPatterns(): void {
    $this->assertSame(
      ['*/tests/*', '*/*Test.php', '*/*Test.php/*'],
      $this->invokeProtectedMethod('buildRectorSkipPatterns', [['tests/', '*Test.php', '']])
    );
  }

  /**
   * Tests files are counted with the extensions and the excludes.
   *
   * @covers ::countScanFiles
   */
  public function testCountScanFiles(): void {
    $directory = $this->createTemporaryDirectory();
    mkdir($directory . '/tests', 0700);
    mkdir($directory . '/sub', 0700);
    foreach (['a.php', 'b.module', 'c.txt', 'tests/d.php', 'sub/e.inc', 'sub/FooTest.php'] as $name) {
      file_put_contents($directory . '/' . $name, '<?php');
    }

    $count = $this->invokeProtectedMethod('countScanFiles', [[$directory], ['tests/', '*Test.php']]);

    $this->assertSame(3, $count);
  }

  /**
   * Tests a diff is cut to its first lines with an ellipsis.
   *
   * @covers ::buildDiffLines
   */
  public function testDiffLinesAreCut(): void {
    $long = implode("\n", array_map(static fn(int $i): string => '+line ' . $i, range(1, 250))) . "\n";

    $lines = $this->invokeProtectedMethod('buildDiffLines', [$long]);

    $this->assertCount(201, $lines);
    $this->assertSame('+line 200', $lines[199]['content']);
    $this->assertSame('…', $lines[200]['content']);

    $short = $this->invokeProtectedMethod('buildDiffLines', ["--- Original\n+++ New\n-a\n"]);
    $this->assertSame(['--- Original', '+++ New', '-a'], array_column($short, 'content'));
    $this->assertSame([FALSE, FALSE, TRUE], array_column($short, 'is_highlight'));
  }

  /**
   * Tests the requirements warn about the missing PHPStan packages only.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirements(): void {
    $vendor = $this->createTemporaryDirectory();
    mkdir($vendor . '/phpstan/extension-installer', 0700, TRUE);
    mkdir($vendor . '/mglaman/phpstan-drupal', 0700, TRUE);
    $analyzer = new class([], 'deprecations', ['id' => 'deprecations']) extends DeprecationsAnalyzer {

      /**
       * The vendor directories.
       *
       * @var array<int, string>
       */
      public array $vendors = [];

      /**
       * {@inheritdoc}
       */
      protected function findVendorBinary(string $name): ?string {
        return $name === 'phpstan' ? '/x/vendor/bin/phpstan' : NULL;
      }

      /**
       * {@inheritdoc}
       */
      protected function getVendorDirectories(): array {
        return $this->vendors;
      }

    };
    $analyzer->setStringTranslation($this->translation);
    $analyzer->vendors = [$vendor];

    $warnings = $analyzer->checkRequirements();

    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('phpstan/phpstan-deprecation-rules', $warnings[0]);
    $this->assertStringNotContainsString('mglaman/phpstan-drupal.', $warnings[0]);
    $this->assertStringNotContainsStringIgnoringCase('rector', $warnings[0]);
    $this->assertStringNotContainsStringIgnoringCase('upgrade', $warnings[0]);

    mkdir($vendor . '/phpstan/phpstan-deprecation-rules', 0700);
    $this->assertSame([], $analyzer->checkRequirements());
  }

  /**
   * Tests the Rector section shows the diff as text, never as markup.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRectorFixesContent
   */
  public function testRectorSectionEscapesTheDiff(): void {
    $file = [
      'file' => 'modules/custom/foo/<b>x</b>.module',
      'rules' => ['Rule\\One'],
      'diff' => "--- Original\n+++ New\n@@ -1 +1 @@\n-a\n+<img src=x onerror=1>\n",
      'fix_command' => "cd '/p' && rector",
    ];
    $data = ['_files' => ['rector_fixes' => ['data' => ['files' => [$file]]]]];

    $build = $this->analyzer->buildCheckContent('rector_fixes', $data);

    $lines = [];
    $markup = [];
    $this->walk($build, $lines, $markup);
    $this->assertContains('+<img src=x onerror=1>', array_column($lines, 'content'));
    $this->assertNotEmpty($markup);
    $this->assertCount(2, $build['#headers']);
    $this->assertCount(2, $build['#rows'][0]['#cells']);
    $this->assertStringContainsString('One', (string) $build['#rows'][0]['#cells'][0]['#content']);
    $this->assertStringNotContainsString('Rule\\One', (string) $build['#rows'][0]['#cells'][0]['#content']);
    foreach ($markup as $value) {
      $this->assertStringNotContainsString('<img', $value);
      $this->assertStringNotContainsString('<b>', $value);
    }
  }

  /**
   * Collects the code lines and the string markup of a render array.
   *
   * @param array<mixed> $build
   *   The render array.
   * @param array<int, mixed> $lines
   *   The lines of the code blocks (output).
   * @param array<int, string> $markup
   *   The '#markup' and '#content' strings (output).
   */
  protected function walk(array $build, array &$lines, array &$markup): void {
    foreach ($build as $key => $value) {
      if ($key === '#lines') {
        array_push($lines, ...$value);
      }
      elseif (($key === '#markup' || $key === '#content') && !is_array($value)) {
        $markup[] = (string) $value;
      }
      elseif (is_array($value)) {
        $this->walk($value, $lines, $markup);
      }
    }
  }

}
