<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_url\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_url\Plugin\AuditAnalyzer\UrlAnalyzer;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Route;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;

/**
 * Unit tests for the UrlAnalyzer plugin.
 *
 * @coversDefaultClass \Drupal\audit_url\Plugin\AuditAnalyzer\UrlAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class UrlAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_url\Plugin\AuditAnalyzer\UrlAnalyzer
   */
  protected $analyzer;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked route provider.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Routing\RouteProviderInterface
   */
  protected $routeProvider;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->database = $this->createMock(Connection::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->routeProvider = $this->createMock(RouteProviderInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $this->componentBuilder->method('header')->willReturnCallback(
      fn (string $label, ?string $align = 'left') => ['header' => $label, 'align' => $align]
    );
    $this->componentBuilder->method('cell')->willReturnCallback(
      fn ($content, array $options = []) => ['cell' => $content, 'options' => $options]
    );
    $this->componentBuilder->method('row')->willReturnCallback(
      fn (array $cells, ?string $severity = NULL) => ['row' => $cells, 'severity' => $severity]
    );
    $this->componentBuilder->method('table')->willReturnCallback(
      fn (array $headers, array $rows, array $options = []) => [
        '#type' => 'table',
        '#headers' => $headers,
        '#rows' => $rows,
      ]
    );

    $plugin_definition = [
      'id' => 'url',
      'label' => 'URL Audit',
      'description' => 'Detects redirect / alias issues.',
      'menu_title' => 'URL',
      'output_directory' => 'url',
      'weight' => 3,
    ];

    $this->analyzer = new UrlAnalyzer([], 'url', $plugin_definition);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('routeProvider', $this->routeProvider);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(
      fn ($string) => $string->getUntranslatedString()
    );
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Invokes a protected method on the analyzer.
   *
   * @param string $name
   *   Method name.
   * @param array<int, mixed> $args
   *   Positional arguments.
   *
   * @return mixed
   *   Method return value.
   */
  protected function invoke(string $name, array $args = []): mixed {
    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($this->analyzer, $args);
  }

  /**
   * Builds a StatementInterface double that iterates over the given rows.
   *
   * StatementInterface extends \Traversable, so PHPUnit's mock implements
   * \Iterator; the iteration methods are delegated to a backing ArrayIterator.
   *
   * @param array<int, object> $rows
   *   Rows to yield when the statement is iterated.
   *
   * @return \Drupal\Core\Database\StatementInterface<object>
   *   A mock statement iterating over the provided rows.
   */
  protected function mockStatement(array $rows): StatementInterface {
    $iterator = new \ArrayIterator($rows);
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('rewind')->willReturnCallback($iterator->rewind(...));
    $statement->method('valid')->willReturnCallback($iterator->valid(...));
    $statement->method('current')->willReturnCallback($iterator->current(...));
    $statement->method('key')->willReturnCallback($iterator->key(...));
    $statement->method('next')->willReturnCallback($iterator->next(...));
    return $statement;
  }

  /**
   * Convenience: makes moduleHandler->moduleExists return per-module results.
   *
   * @param array<string, bool> $map
   *   Module name → enabled state.
   */
  protected function setModulePresence(array $map): void {
    $this->moduleHandler->method('moduleExists')->willReturnCallback(
      fn (string $module): bool => $map[$module] ?? FALSE
    );
  }

  /* ------------------------------------------------------------------ */
  /* Requirements & weight redistribution                               */
  /* ------------------------------------------------------------------ */

  /**
   * Tests checkRequirements warns when both modules are missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsBothMissing(): void {
    $this->setModulePresence(['redirect' => FALSE, 'path_alias' => FALSE]);
    $warnings = $this->analyzer->checkRequirements();
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('Redirect', $warnings[0]);
  }

  /**
   * Tests checkRequirements stays silent when at least one module is present.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsAtLeastOnePresent(): void {
    $this->setModulePresence(['redirect' => TRUE, 'path_alias' => FALSE]);
    $this->assertEmpty($this->analyzer->checkRequirements());
  }

  /**
   * Tests activeChecks reflects module availability.
   *
   * @covers ::activeChecks
   */
  public function testActiveChecksByModulePresence(): void {
    $this->setModulePresence(['redirect' => TRUE, 'path_alias' => TRUE]);
    $checks = $this->invoke('activeChecks');
    $this->assertContains(UrlAnalyzer::CHECK_REDIRECT_LOOPS, $checks);
    $this->assertContains(UrlAnalyzer::CHECK_ALIAS_DUPLICATES, $checks);
    $this->assertContains(UrlAnalyzer::CHECK_CROSS_CONFLICTS, $checks);
  }

  /**
   * Tests activeChecks excludes alias group when path_alias is missing.
   *
   * @covers ::activeChecks
   */
  public function testActiveChecksAliasMissing(): void {
    $this->setModulePresence(['redirect' => TRUE, 'path_alias' => FALSE]);
    $checks = $this->invoke('activeChecks');
    $this->assertContains(UrlAnalyzer::CHECK_REDIRECT_LOOPS, $checks);
    $this->assertNotContains(UrlAnalyzer::CHECK_ALIAS_DUPLICATES, $checks);
    $this->assertNotContains(UrlAnalyzer::CHECK_CROSS_CONFLICTS, $checks);
  }

  /**
   * Tests activeWeights renormalizes to sum exactly 100.
   *
   * @covers ::activeWeights
   */
  public function testActiveWeightsSumToHundred(): void {
    foreach ([
      ['redirect' => TRUE, 'path_alias' => TRUE],
      ['redirect' => TRUE, 'path_alias' => FALSE],
      ['redirect' => FALSE, 'path_alias' => TRUE],
    ] as $combo) {
      $analyzer = $this->cloneAnalyzerWithModules($combo);
      $reflection = new \ReflectionClass($analyzer);
      $weights = $reflection->getMethod('activeWeights')->invoke($analyzer);
      $this->assertNotEmpty($weights, 'Weights should not be empty for combo: ' . json_encode($combo));
      $this->assertSame(100, array_sum($weights), 'Weights must sum to 100 for combo: ' . json_encode($combo));
    }
  }

  /**
   * Tests activeWeights returns empty when no module is present.
   *
   * @covers ::activeWeights
   */
  public function testActiveWeightsEmptyWhenNoModule(): void {
    $this->setModulePresence(['redirect' => FALSE, 'path_alias' => FALSE]);
    $this->assertSame([], $this->invoke('activeWeights'));
  }

  /**
   * Builds a fresh analyzer wired with a custom module-presence map.
   *
   * @param array<string, bool> $map
   *   Module name → enabled state.
   */
  protected function cloneAnalyzerWithModules(array $map): UrlAnalyzer {
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturnCallback(
      fn (string $module): bool => $map[$module] ?? FALSE
    );
    $analyzer = new UrlAnalyzer([], 'url', [
      'id' => 'url',
      'label' => 'URL Audit',
      'description' => 'd',
      'menu_title' => 'URL',
      'output_directory' => 'url',
      'weight' => 3,
    ]);
    $reflection = new \ReflectionClass($analyzer);
    foreach ([
      'database' => $this->database,
      'entityTypeManager' => $this->entityTypeManager,
      'routeProvider' => $this->routeProvider,
      'moduleHandler' => $module_handler,
      'ui' => $this->componentBuilder,
    ] as $name => $value) {
      $property = $reflection->getProperty($name);
      $property->setValue($analyzer, $value);
    }
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(
      fn ($s) => $s->getUntranslatedString()
    );
    $analyzer->setStringTranslation($translation);
    return $analyzer;
  }

  /* ------------------------------------------------------------------ */
  /* URI resolution                                                     */
  /* ------------------------------------------------------------------ */

  /**
   * Tests path normalization.
   *
   * @covers ::normalizePath
   */
  public function testNormalizePath(): void {
    $this->assertSame('foo', $this->invoke('normalizePath', ['/foo']));
    $this->assertSame('foo', $this->invoke('normalizePath', ['foo']));
    $this->assertSame('foo/bar', $this->invoke('normalizePath', ['  /foo/bar  ']));
    $this->assertSame('', $this->invoke('normalizePath', ['']));
    $this->assertSame('', $this->invoke('normalizePath', ['/']));
  }

  /**
   * Tests resolveAllRedirects classifies every URI scheme.
   *
   * @covers ::resolveAllRedirects
   */
  public function testResolveAllRedirectsSchemes(): void {
    $redirects = [
      ['rid' => 1, 'source' => 'a', 'uri' => 'https://example.com/x', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 2, 'source' => 'b', 'uri' => 'internal:/news', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 3, 'source' => 'c', 'uri' => 'base:something', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 4, 'source' => 'd', 'uri' => '', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 5, 'source' => 'e', 'uri' => 'weird:something', 'status_code' => 301, 'language' => 'und'],
    ];

    $resolutions = $this->invoke('resolveAllRedirects', [$redirects]);

    $this->assertSame('external', $resolutions[1]['type']);
    $this->assertSame('internal', $resolutions[2]['type']);
    $this->assertSame('news', $resolutions[2]['path']);
    $this->assertSame('internal', $resolutions[3]['type']);
    $this->assertSame('something', $resolutions[3]['path']);
    $this->assertSame('broken', $resolutions[4]['type']);
    $this->assertSame('unknown', $resolutions[5]['type']);
  }

  /**
   * Tests resolveAllRedirects validates entity URIs in batch.
   *
   * Two entity:node/<id> URIs are resolved with a SINGLE base-table
   * SELECT — never via entity load. Existing IDs become "entity"; missing
   * IDs become "broken / entity not found".
   *
   * @covers ::resolveAllRedirects
   * @covers ::checkEntityIdsExist
   */
  public function testResolveAllRedirectsBatchEntityCheck(): void {
    $redirects = [
      ['rid' => 10, 'source' => 'one', 'uri' => 'entity:node/1', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 11, 'source' => 'two', 'uri' => 'entity:node/2', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 12, 'source' => 'three', 'uri' => 'entity:node/abc', 'status_code' => 301, 'language' => 'und'],
    ];

    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('getDataTable')->willReturn('node_field_data');
    $definition->method('getBaseTable')->willReturn('node');
    $definition->method('getKey')->with('id')->willReturn('nid');
    $this->entityTypeManager->method('hasDefinition')->with('node')->willReturn(TRUE);
    $this->entityTypeManager->method('getDefinition')->with('node')->willReturn($definition);

    $statement = $this->mockStatement([
      (object) ['nid' => 1],
    ]);

    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $this->database->expects($this->once())
      ->method('select')
      ->with('node_field_data', 't')
      ->willReturn($select);

    $resolutions = $this->invoke('resolveAllRedirects', [$redirects]);

    $this->assertSame('entity', $resolutions[10]['type']);
    $this->assertSame('node/1', $resolutions[10]['path']);
    $this->assertSame('broken', $resolutions[11]['type']);
    $this->assertSame('entity not found', $resolutions[11]['reason']);
    // Non-numeric id rejected without hitting the database.
    $this->assertSame('broken', $resolutions[12]['type']);
    $this->assertSame('malformed entity URI', $resolutions[12]['reason']);
  }

  /**
   * Tests resolveAllRedirects validates route names once per distinct name.
   *
   * @covers ::resolveAllRedirects
   */
  public function testResolveAllRedirectsRouteNames(): void {
    $redirects = [
      ['rid' => 20, 'source' => 's1', 'uri' => 'route:system.admin', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 21, 'source' => 's2', 'uri' => 'route:does.not.exist', 'status_code' => 301, 'language' => 'und'],
    ];

    $this->routeProvider->method('getRouteByName')->willReturnCallback(
      function (string $name) {
        if ($name === 'system.admin') {
          return new Route('/admin');
        }
        throw new RouteNotFoundException();
      }
    );

    $resolutions = $this->invoke('resolveAllRedirects', [$redirects]);
    $this->assertSame('internal', $resolutions[20]['type']);
    $this->assertSame('broken', $resolutions[21]['type']);
    $this->assertSame('route not found', $resolutions[21]['reason']);
  }

  /**
   * Tests buildItemsPerCheck maps every finding kind to its result item.
   *
   * @covers ::buildItemsPerCheck
   */
  public function testBuildItemsPerCheckMapsEveryFindingKind(): void {
    $loop = ['cycle' => ['a', 'b'], 'length' => 2];
    $self_loop = ['cycle' => ['a'], 'length' => 1];
    $broken = ['rid' => 3, 'source' => 'x', 'uri' => '', 'reason' => 'empty URI'];
    $duplicate = ['source' => 'dup', 'count' => 3];
    $collision = ['alias' => '/a', 'path_count' => 2, 'paths' => ['/node/1', '/node/2']];
    $per_entity = ['path' => '/node/1', 'alias_count' => 2, 'aliases' => ['/a', '/b']];
    $shadow = ['alias' => '/admin', 'route_name' => 'system.admin'];
    $stale = ['alias' => '/gone', 'path' => '/node/9', 'entity_type' => 'node', 'entity_id' => 9];
    $malformed = ['alias' => 'bad', 'issues' => ['no leading slash', 'trailing slash']];
    $conflict = ['normalized_path' => 'p', 'rid' => 4];
    $conflict_same = ['normalized_path' => 'q', 'rid' => 5, 'same_target' => TRUE];

    $details = [
      UrlAnalyzer::CHECK_REDIRECT_LOOPS => [$loop, $self_loop],
      UrlAnalyzer::CHECK_REDIRECT_BROKEN => [$broken],
      UrlAnalyzer::CHECK_REDIRECT_DUPLICATES => [$duplicate],
      UrlAnalyzer::CHECK_ALIAS_DUPLICATES => ['collisions' => [$collision], 'per_entity' => [$per_entity]],
      UrlAnalyzer::CHECK_ALIAS_SHADOWING => [$shadow],
      UrlAnalyzer::CHECK_ALIAS_BROKEN => [$stale],
      UrlAnalyzer::CHECK_ALIAS_MALFORMED => [$malformed],
      UrlAnalyzer::CHECK_CROSS_CONFLICTS => [$conflict, $conflict_same],
    ];

    $item = static fn (string $severity, string $code, string $message, array $details): array => [
      'severity' => $severity,
      'code' => $code,
      'message' => $message,
      'details' => $details,
    ];
    $conflict_message = 'Path "%s" exists as both a redirect source (rid %d) and a path alias%s; '
      . 'the alias wins and the redirect never fires';

    $this->assertSame([
      UrlAnalyzer::CHECK_REDIRECT_LOOPS => [
        $item('error', 'REDIRECT_LOOP', 'Redirect loop (2 nodes): a → b → a', $loop),
        $item('error', 'REDIRECT_LOOP', 'Redirect loop (1 node): a → a', $self_loop),
      ],
      UrlAnalyzer::CHECK_REDIRECT_BROKEN => [
        $item('error', 'REDIRECT_BROKEN', 'Redirect from "x" →  (empty URI)', $broken),
      ],
      UrlAnalyzer::CHECK_REDIRECT_DUPLICATES => [
        $item('warning', 'REDIRECT_DUPLICATE_SOURCE', 'Source "dup" used by 3 redirect rows', $duplicate),
      ],
      UrlAnalyzer::CHECK_ALIAS_DUPLICATES => [
        $item('error', 'ALIAS_COLLISION', 'Alias "/a" maps to 2 paths: /node/1, /node/2', $collision),
        $item('warning', 'ALIAS_DUPLICATE_PER_ENTITY', 'System path "/node/1" has 2 aliases: /a, /b', $per_entity),
      ],
      UrlAnalyzer::CHECK_ALIAS_SHADOWING => [
        $item('error', 'ALIAS_ROUTE_SHADOW', 'Alias "/admin" shadows route "system.admin"', $shadow),
      ],
      UrlAnalyzer::CHECK_ALIAS_BROKEN => [
        $item('error', 'ALIAS_STALE', 'Alias "/gone" → /node/9 (node 9 not found)', $stale),
      ],
      UrlAnalyzer::CHECK_ALIAS_MALFORMED => [
        $item('notice', 'ALIAS_MALFORMED', 'Alias "bad": no leading slash, trailing slash', $malformed),
      ],
      UrlAnalyzer::CHECK_CROSS_CONFLICTS => [
        $item('warning', 'ALIAS_REDIRECT_CONFLICT', sprintf($conflict_message, 'p', 4, ''), $conflict),
        $item('notice', 'ALIAS_REDIRECT_CONFLICT', sprintf($conflict_message, 'q', 5, ' to the same target'), $conflict_same),
      ],
    ], $this->invoke('buildItemsPerCheck', [$details]));
    $this->assertSame([], $this->invoke('buildItemsPerCheck', [[]]));
  }

  /* ------------------------------------------------------------------ */
  /* Redirect-graph algorithms                                          */
  /* ------------------------------------------------------------------ */

  /**
   * Tests self-loop (A → A) detection.
   *
   * @covers ::findRedirectLoops
   */
  public function testFindRedirectLoopsSelfLoop(): void {
    $loops = $this->invoke('findRedirectLoops', [['a' => 'a']]);
    $this->assertCount(1, $loops);
    $this->assertSame(['a'], $loops[0]['cycle']);
    $this->assertSame(1, $loops[0]['length']);
  }

  /**
   * Tests two-node cycle deduplication via canonical signature.
   *
   * @covers ::findRedirectLoops
   * @covers ::cycleSignature
   */
  public function testFindRedirectLoopsTwoNodeCycle(): void {
    $loops = $this->invoke('findRedirectLoops', [['a' => 'b', 'b' => 'a']]);
    $this->assertCount(1, $loops);
    $this->assertSame(['a', 'b'], $loops[0]['cycle']);
  }

  /**
   * Tests detection of a three-node cycle (A → B → C → A).
   *
   * @covers ::findRedirectLoops
   */
  public function testFindRedirectLoopsThreeNodeCycle(): void {
    $loops = $this->invoke('findRedirectLoops', [['a' => 'b', 'b' => 'c', 'c' => 'a']]);
    $this->assertCount(1, $loops);
    $this->assertSame(3, $loops[0]['length']);
  }

  /**
   * Tests linear chains never trigger loop detection.
   *
   * @covers ::findRedirectLoops
   */
  public function testFindRedirectLoopsIgnoresLinear(): void {
    $this->assertSame([], $this->invoke('findRedirectLoops', [['a' => 'b', 'b' => 'c', 'c' => 'd']]));
  }

  /**
   * Tests classifyBroken accepts paths matching a static Drupal route.
   *
   * @covers ::classifyBroken
   * @covers ::getStaticRoutePaths
   */
  public function testClassifyBrokenInternalValidRoute(): void {
    $this->setProtectedProperty('staticRoutePaths', ['/real-page' => 'some.route']);
    $resolution = ['type' => 'internal', 'path' => 'real-page', 'reason' => NULL];
    $this->assertNull($this->invoke('classifyBroken', [$resolution, []]));
  }

  /**
   * Tests classifyBroken accepts paths matching a known alias.
   *
   * @covers ::classifyBroken
   */
  public function testClassifyBrokenInternalValidAlias(): void {
    $this->setProtectedProperty('staticRoutePaths', []);
    $this->setProtectedProperty('aliasPathSet', ['/news' => TRUE]);
    $resolution = ['type' => 'internal', 'path' => 'news', 'reason' => NULL];
    $this->assertNull($this->invoke('classifyBroken', [$resolution, []]));
  }

  /**
   * Tests classifyBroken treats matching sources as chain destinations.
   *
   * @covers ::classifyBroken
   */
  public function testClassifyBrokenInternalChained(): void {
    $this->setProtectedProperty('staticRoutePaths', []);
    $this->setProtectedProperty('aliasPathSet', []);
    $resolution = ['type' => 'internal', 'path' => 'next', 'reason' => NULL];
    $this->assertNull($this->invoke('classifyBroken', [$resolution, ['next' => TRUE]]));
  }

  /**
   * Tests classifyBroken flags invalid internal paths.
   *
   * @covers ::classifyBroken
   */
  public function testClassifyBrokenInternalInvalid(): void {
    $this->setProtectedProperty('staticRoutePaths', []);
    $this->setProtectedProperty('aliasPathSet', []);
    $resolution = ['type' => 'internal', 'path' => 'ghost', 'reason' => NULL];
    $this->assertSame(
      'internal path does not resolve',
      $this->invoke('classifyBroken', [$resolution, []])
    );
  }

  /**
   * Tests buildSourceToTargetMap excludes external destinations.
   *
   * @covers ::buildSourceToTargetMap
   */
  public function testBuildSourceToTargetMapSkipsExternal(): void {
    $redirects = [
      ['rid' => 1, 'source' => 'a', 'uri' => 'internal:/b', 'status_code' => 301, 'language' => 'und'],
      ['rid' => 2, 'source' => 'c', 'uri' => 'https://x.com', 'status_code' => 301, 'language' => 'und'],
    ];
    $resolutions = [
      1 => ['type' => 'internal', 'path' => 'b', 'reason' => NULL],
      2 => ['type' => 'external', 'path' => NULL, 'reason' => NULL],
    ];
    $this->assertSame(['a' => 'b'], $this->invoke('buildSourceToTargetMap', [$redirects, $resolutions]));
  }

  /* ------------------------------------------------------------------ */
  /* Alias logic                                                        */
  /* ------------------------------------------------------------------ */

  /**
   * Tests aliasFormatIssues only flags actionable anomalies.
   *
   * The previous mixed-case / whitespace / percent-encoded heuristics were
   * dropped because they produced findings that maintainers routinely
   * ignore as noise — only structural problems (missing slash, double
   * slashes, excessive length) are reported now.
   *
   * @covers ::aliasFormatIssues
   */
  public function testAliasFormatIssues(): void {
    $this->assertSame([], $this->invoke('aliasFormatIssues', ['/clean-path/here']));
    $this->assertSame([], $this->invoke('aliasFormatIssues', ['/Foo']));
    $this->assertSame([], $this->invoke('aliasFormatIssues', ['/foo bar']));
    $this->assertSame([], $this->invoke('aliasFormatIssues', ['/foo%20bar']));

    $this->assertContains(
      'missing leading slash',
      $this->invoke('aliasFormatIssues', ['no-slash'])
    );
    $this->assertContains(
      'consecutive slashes',
      $this->invoke('aliasFormatIssues', ['/foo//bar'])
    );
    $this->assertContains(
      'excessive length',
      $this->invoke('aliasFormatIssues', ['/' . str_repeat('a', 200)])
    );
    $this->assertSame(['empty alias'], $this->invoke('aliasFormatIssues', ['']));
  }

  /**
   * Tests parseEntityPath matches canonical entity patterns.
   *
   * @covers ::parseEntityPath
   */
  public function testParseEntityPath(): void {
    $this->assertSame(['type' => 'node', 'id' => '123'], $this->invoke('parseEntityPath', ['/node/123']));
    $this->assertSame(['type' => 'user', 'id' => '5'], $this->invoke('parseEntityPath', ['/user/5']));
    $this->assertSame(['type' => 'taxonomy_term', 'id' => '7'], $this->invoke('parseEntityPath', ['/taxonomy/term/7']));
    $this->assertNull($this->invoke('parseEntityPath', ['/node/abc']));
    $this->assertNull($this->invoke('parseEntityPath', ['/some/path']));
  }

  /**
   * Tests findStaleAliasTargets only flags missing entities.
   *
   * Unpublished entities are intentionally not flagged: keeping their alias
   * is a legitimate authoring pattern. The check now goes straight to the
   * entity's data table — no entity hydration.
   *
   * @covers ::findStaleAliasTargets
   * @covers ::checkEntityIdsExist
   */
  public function testFindStaleAliasTargets(): void {
    $aliases = [
      ['id' => 1, 'alias' => '/a', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 2, 'alias' => '/b', 'path' => '/node/2', 'langcode' => 'und'],
      ['id' => 3, 'alias' => '/c', 'path' => '/node/3', 'langcode' => 'und'],
    ];

    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('getDataTable')->willReturn('node_field_data');
    $definition->method('getBaseTable')->willReturn('node');
    $definition->method('getKey')->with('id')->willReturn('nid');
    $this->entityTypeManager->method('hasDefinition')->willReturn(TRUE);
    $this->entityTypeManager->method('getDefinition')->with('node')->willReturn($definition);

    // Only nodes 1 and 2 exist; node 3 returns no row → reported as stale.
    $statement = $this->mockStatement([
      (object) ['nid' => 1],
      (object) ['nid' => 2],
    ]);
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $this->database->method('select')->with('node_field_data', 't')->willReturn($select);

    $stale = $this->invoke('findStaleAliasTargets', [$aliases]);
    $this->assertCount(1, $stale);
    $this->assertSame('/c', $stale[0]['alias']);
  }

  /**
   * Tests findAliasRouteShadows reports static-route collisions.
   *
   * Driven by the cached path => route_name map produced by
   * getStaticRoutePaths(); each alias is a single hash lookup.
   *
   * @covers ::findAliasRouteShadows
   * @covers ::getStaticRoutePaths
   */
  public function testFindAliasRouteShadows(): void {
    $aliases = [
      ['id' => 1, 'alias' => '/admin', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 2, 'alias' => '/projects/foo', 'path' => '/node/2', 'langcode' => 'und'],
      ['id' => 3, 'alias' => '/node/42', 'path' => '/node/3', 'langcode' => 'und'],
    ];

    $admin = new Route('/admin');
    // Parameterized route must not appear in the static set.
    $node_canonical = new Route('/node/{node}');

    $this->routeProvider->method('getAllRoutes')->willReturn(new \ArrayIterator([
      'system.admin' => $admin,
      'node.canonical' => $node_canonical,
    ]));

    $shadows = $this->invoke('findAliasRouteShadows', [$aliases]);
    $this->assertCount(1, $shadows);
    $this->assertSame('/admin', $shadows[0]['alias']);
    $this->assertSame('system.admin', $shadows[0]['route_name']);
  }

  /* ------------------------------------------------------------------ */
  /* PHP-side aggregations                                              */
  /* ------------------------------------------------------------------ */

  /**
   * Tests findDuplicateRedirectSources orders by count, ties by appearance.
   *
   * @covers ::findDuplicateRedirectSources
   */
  public function testFindDuplicateRedirectSources(): void {
    // Sources in order of first appearance => rid of the last row.
    $sources = ['first' => 5, 'unique' => 2, 'shared' => 4, 'later' => 7];
    $dup_counts = ['shared' => 3, 'later' => 2, 'first' => 2];
    $dups = $this->invoke('findDuplicateRedirectSources', [$sources, $dup_counts]);
    $this->assertSame([
      ['source' => 'shared', 'count' => 3],
      ['source' => 'first', 'count' => 2],
      ['source' => 'later', 'count' => 2],
    ], $dups);
  }

  /**
   * Tests findAliasCollisions detects same alias on multiple paths.
   *
   * @covers ::findAliasCollisions
   */
  public function testFindAliasCollisions(): void {
    $aliases = [
      ['id' => 1, 'alias' => '/x', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 2, 'alias' => '/x', 'path' => '/node/2', 'langcode' => 'und'],
      ['id' => 3, 'alias' => '/y', 'path' => '/node/3', 'langcode' => 'und'],
    ];
    $collisions = $this->invoke('findAliasCollisions', [$aliases]);
    $this->assertCount(1, $collisions);
    $this->assertSame('/x', $collisions[0]['alias']);
    $this->assertSame(2, $collisions[0]['path_count']);
  }

  /**
   * Tests findDuplicateAliasesPerEntity detects multiple aliases per path.
   *
   * @covers ::findDuplicateAliasesPerEntity
   */
  public function testFindDuplicateAliasesPerEntity(): void {
    $aliases = [
      ['id' => 1, 'alias' => '/a1', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 2, 'alias' => '/a2', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 3, 'alias' => '/a3', 'path' => '/node/2', 'langcode' => 'und'],
    ];
    $dups = $this->invoke('findDuplicateAliasesPerEntity', [$aliases]);
    $this->assertCount(1, $dups);
    $this->assertSame('/node/1', $dups[0]['path']);
    $this->assertSame(2, $dups[0]['alias_count']);
  }

  /**
   * Tests findAliasRedirectConflicts only pairs overlapping languages.
   *
   * @covers ::findAliasRedirectConflicts
   * @covers ::languagesOverlap
   * @covers ::aliasTargetKey
   */
  public function testFindAliasRedirectConflicts(): void {
    $sources = [
      'overlap' => ['und' => ['rid' => 1, 'target' => 'node/9']],
      'unique' => ['und' => ['rid' => 2, 'target' => NULL]],
      'family-history' => ['en' => ['rid' => 3, 'target' => 'node/3']],
      'both' => [
        'en' => ['rid' => 4, 'target' => 'node/4'],
        'es' => ['rid' => 5, 'target' => 'other'],
      ],
    ];
    $aliases = [
      ['id' => 10, 'alias' => '/overlap', 'path' => '/node/1', 'langcode' => 'und'],
      ['id' => 11, 'alias' => '/elsewhere', 'path' => '/node/2', 'langcode' => 'und'],
      // Different languages never meet on a request.
      ['id' => 12, 'alias' => '/family-history', 'path' => '/node/3', 'langcode' => 'es'],
      ['id' => 13, 'alias' => '/family-history', 'path' => '/node/3', 'langcode' => 'zxx'],
      // Same language and same target.
      ['id' => 14, 'alias' => '/family-history', 'path' => '/node/3', 'langcode' => 'en'],
      // A language-neutral alias meets the redirect of every language.
      ['id' => 15, 'alias' => '/both', 'path' => '/node/4', 'langcode' => 'und'],
    ];
    $conflicts = $this->invoke('findAliasRedirectConflicts', [$sources, $aliases]);
    $summary = array_map(
      static fn (array $c): array => [
        $c['alias_id'],
        $c['rid'],
        $c['langcode'],
        $c['redirect_langcode'],
        $c['same_target'],
      ],
      $conflicts,
    );
    $this->assertSame([
      [10, 1, 'und', 'und', FALSE],
      [14, 3, 'en', 'en', TRUE],
      [15, 4, 'und', 'en', TRUE],
      [15, 5, 'und', 'es', FALSE],
    ], $summary);
    $this->assertSame('overlap', $conflicts[0]['normalized_path']);
    $this->assertSame('/node/1', $conflicts[0]['alias_target']);
  }

  /* ------------------------------------------------------------------ */
  /* Scoring                                                            */
  /* ------------------------------------------------------------------ */

  /**
   * Tests scoring boundaries.
   *
   * @covers ::computeLoopsScore
   * @covers ::computeBrokenScore
   * @covers ::computeCountScore
   */
  public function testScoring(): void {
    $this->assertSame(100, $this->invoke('computeLoopsScore', [0, 0]));
    $this->assertSame(50, $this->invoke('computeLoopsScore', [1, 0]));
    $this->assertSame(30, $this->invoke('computeLoopsScore', [3, 0]));
    $this->assertSame(10, $this->invoke('computeLoopsScore', [50, 0]));

    $this->assertSame(100, $this->invoke('computeBrokenScore', [0, 100]));
    $this->assertSame(85, $this->invoke('computeBrokenScore', [3, 100]));
    $this->assertSame(70, $this->invoke('computeBrokenScore', [5, 100]));
    $this->assertSame(50, $this->invoke('computeBrokenScore', [10, 100]));
    $this->assertSame(30, $this->invoke('computeBrokenScore', [30, 100]));

    $this->assertSame(100, $this->invoke('computeCountScore', [0, [2, 9]]));
    $this->assertSame(80, $this->invoke('computeCountScore', [2, [2, 9]]));
    $this->assertSame(60, $this->invoke('computeCountScore', [9, [2, 9]]));
    $this->assertSame(40, $this->invoke('computeCountScore', [50, [2, 9]]));
  }

  /* ------------------------------------------------------------------ */
  /* Audit-module structures                                            */
  /* ------------------------------------------------------------------ */

  /**
   * Tests getAuditChecks excludes alias group when path_alias is missing.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksAliasMissing(): void {
    $analyzer = $this->cloneAnalyzerWithModules(['redirect' => TRUE, 'path_alias' => FALSE]);
    $checks = $analyzer->getAuditChecks();
    $this->assertArrayHasKey(UrlAnalyzer::CHECK_REDIRECT_LOOPS, $checks);
    $this->assertArrayNotHasKey(UrlAnalyzer::CHECK_ALIAS_DUPLICATES, $checks);
    $this->assertArrayNotHasKey(UrlAnalyzer::CHECK_CROSS_CONFLICTS, $checks);
    $this->assertArrayHasKey(UrlAnalyzer::CHECK_OVERVIEW, $checks);
  }

  /**
   * Tests getAuditChecks includes everything when both modules are on.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksBothPresent(): void {
    $analyzer = $this->cloneAnalyzerWithModules(['redirect' => TRUE, 'path_alias' => TRUE]);
    $checks = $analyzer->getAuditChecks();
    foreach ([
      UrlAnalyzer::CHECK_REDIRECT_LOOPS,
      UrlAnalyzer::CHECK_REDIRECT_BROKEN,
      UrlAnalyzer::CHECK_REDIRECT_DUPLICATES,
      UrlAnalyzer::CHECK_ALIAS_DUPLICATES,
      UrlAnalyzer::CHECK_ALIAS_SHADOWING,
      UrlAnalyzer::CHECK_ALIAS_BROKEN,
      UrlAnalyzer::CHECK_ALIAS_MALFORMED,
      UrlAnalyzer::CHECK_CROSS_CONFLICTS,
      UrlAnalyzer::CHECK_OVERVIEW,
    ] as $check_id) {
      $this->assertArrayHasKey($check_id, $checks);
    }
  }

  /**
   * Tests buildCheckContent unknown id returns empty.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUnknownReturnsEmpty(): void {
    $this->assertSame([], $this->analyzer->buildCheckContent('nope', []));
  }

  /**
   * Tests buildCheckContent does not query the database (renderer purity).
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentDoesNotQueryDatabase(): void {
    $this->setModulePresence(['redirect' => TRUE, 'path_alias' => TRUE]);
    $this->database->expects($this->never())->method('select');
    $this->database->expects($this->never())->method('query');
    $data = [
      'totals' => [],
      'sub_scores' => [],
      'weights' => [],
      'modules' => ['redirect' => TRUE, 'path_alias' => TRUE],
      'details' => [
        UrlAnalyzer::CHECK_REDIRECT_LOOPS => ['direct' => [], 'cyclic' => []],
        UrlAnalyzer::CHECK_REDIRECT_BROKEN => [],
        UrlAnalyzer::CHECK_REDIRECT_DUPLICATES => [],
        UrlAnalyzer::CHECK_ALIAS_DUPLICATES => ['collisions' => [], 'per_entity' => []],
        UrlAnalyzer::CHECK_ALIAS_SHADOWING => [],
        UrlAnalyzer::CHECK_ALIAS_BROKEN => [],
        UrlAnalyzer::CHECK_ALIAS_MALFORMED => [],
        UrlAnalyzer::CHECK_CROSS_CONFLICTS => [],
      ],
    ];
    foreach ([
      UrlAnalyzer::CHECK_OVERVIEW,
      UrlAnalyzer::CHECK_REDIRECT_LOOPS,
      UrlAnalyzer::CHECK_REDIRECT_BROKEN,
      UrlAnalyzer::CHECK_REDIRECT_DUPLICATES,
      UrlAnalyzer::CHECK_ALIAS_DUPLICATES,
      UrlAnalyzer::CHECK_ALIAS_SHADOWING,
      UrlAnalyzer::CHECK_ALIAS_BROKEN,
      UrlAnalyzer::CHECK_ALIAS_MALFORMED,
      UrlAnalyzer::CHECK_CROSS_CONFLICTS,
    ] as $check_id) {
      $this->assertNotSame([], $this->analyzer->buildCheckContent($check_id, $data));
    }
  }

  /**
   * Tests that site-derived finding values are HTML-escaped in table cells.
   *
   * @covers ::renderFindingsTable
   * @covers ::buildAliasBrokenContent
   */
  public function testFindingsTableEscapesSiteValues(): void {
    $payload = '<img src="https://attacker.example/x.png">';
    $data = [
      'details' => [
        UrlAnalyzer::CHECK_ALIAS_BROKEN => [
          [
            'alias' => $payload,
            'path' => '/node/1',
            'entity_type' => 'node',
            'entity_id' => 1,
          ],
        ],
      ],
    ];
    $result = $this->analyzer->buildCheckContent(UrlAnalyzer::CHECK_ALIAS_BROKEN, $data);
    $first_cell = $result['#rows'][0]['row'][0]['cell'];
    $this->assertStringContainsString('&lt;img', $first_cell);
    $this->assertStringNotContainsString('<img', $first_cell);
  }

  /**
   * Tests the streamed redirect group gives the whole-table results.
   *
   * Rows arrive in three pages. A chain whose next hop only appears on a
   * later page must not be reported broken, duplicates are counted across
   * pages and broken entries come out in rid order.
   *
   * @covers ::runRedirectGroup
   */
  public function testRunRedirectGroupAcrossPages(): void {
    $row = fn (int $rid, string $source, string $uri): object => (object) [
      'rid' => $rid,
      'redirect_source__path' => $source,
      'redirect_redirect__uri' => $uri,
      'status_code' => 301,
      'language' => 'und',
    ];
    $pages = [
      [
        $row(1, '/a', 'internal:/b'),
        $row(2, 'dup', 'internal:/ghost'),
        $row(3, 'x', ''),
      ],
      [
        $row(4, 'b', 'internal:/a'),
        $row(5, 'dup', 'https://example.com'),
        $row(6, 'x', 'internal:/news'),
      ],
      [
        $row(7, 'dup', 'route:missing.route'),
        $row(8, '', 'internal:/'),
      ],
    ];

    $analyzer = $this->getMockBuilder(UrlAnalyzer::class)
      ->setConstructorArgs([[], 'url', ['id' => 'url']])
      ->onlyMethods(['iterateEnabledRows', 'loadExistingAliases'])
      ->getMock();
    $analyzer->method('iterateEnabledRows')
      ->with('redirect', 'rid', 'enabled')
      ->willReturnCallback(function () use ($pages): \Generator {
        yield from $pages;
      });
    $analyzer->method('loadExistingAliases')
      ->willReturnCallback(fn (array $paths): array => in_array('/news', $paths, TRUE) ? ['/news' => TRUE] : []);
    $this->analyzer = $analyzer;
    $this->setProtectedProperty('routeProvider', $this->routeProvider);
    $this->setProtectedProperty('staticRoutePaths', []);
    $this->routeProvider->method('getRouteByName')->willThrowException(new RouteNotFoundException());

    // Filled by reference by runRedirectGroup().
    /** @var array<string, int> $totals */
    $totals = [];
    /** @var array<string, mixed> $details */
    $details = [];
    $sub_scores = [];
    $sources = $this->invoke('runRedirectGroup', [TRUE, &$totals, &$details, &$sub_scores]);

    $this->assertSame([
      'a' => ['und' => ['rid' => 1, 'target' => 'b']],
      'dup' => ['und' => ['rid' => 7, 'target' => NULL]],
      'x' => ['und' => ['rid' => 6, 'target' => 'news']],
      'b' => ['und' => ['rid' => 4, 'target' => 'a']],
      '' => ['und' => ['rid' => 8, 'target' => '']],
    ], $sources);
    $this->assertSame(8, $totals['redirects']);
    $this->assertSame([['cycle' => ['a', 'b'], 'length' => 2]], $details[UrlAnalyzer::CHECK_REDIRECT_LOOPS]);
    $this->assertSame([
      ['rid' => 2, 'source' => 'dup', 'uri' => 'internal:/ghost', 'reason' => 'internal path does not resolve'],
      ['rid' => 3, 'source' => 'x', 'uri' => '', 'reason' => 'empty URI'],
      ['rid' => 7, 'source' => 'dup', 'uri' => 'route:missing.route', 'reason' => 'route not found'],
    ], $details[UrlAnalyzer::CHECK_REDIRECT_BROKEN]);
    $this->assertSame([
      ['source' => 'dup', 'count' => 3],
      ['source' => 'x', 'count' => 2],
    ], $details[UrlAnalyzer::CHECK_REDIRECT_DUPLICATES]);
  }

  /**
   * Tests checkEntityIdsExist splits large ID lists into IN chunks.
   *
   * @covers ::checkEntityIdsExist
   */
  public function testCheckEntityIdsExistChunksInList(): void {
    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('getDataTable')->willReturn('node_field_data');
    $definition->method('getKey')->with('id')->willReturn('nid');
    $this->entityTypeManager->method('hasDefinition')->willReturn(TRUE);
    $this->entityTypeManager->method('getDefinition')->willReturn($definition);

    $chunk_sizes = [];
    $this->database->expects($this->exactly(3))
      ->method('select')
      ->willReturnCallback(function () use (&$chunk_sizes): SelectInterface {
        $select = $this->createMock(SelectInterface::class);
        $select->method('fields')->willReturnSelf();
        $select->method('condition')->willReturnCallback(
          function (string $field, array $ids) use ($select, &$chunk_sizes): SelectInterface {
            $chunk_sizes[] = count($ids);
            return $select;
          }
        );
        $select->method('execute')->willReturn($this->mockStatement([(object) ['nid' => 7]]));
        return $select;
      });

    $exists = $this->invoke('checkEntityIdsExist', ['node', range(1, 2500)]);
    $this->assertSame([1000, 1000, 500], $chunk_sizes);
    $this->assertSame([7 => TRUE], $exists);
  }

  /**
   * Tests findings tables are capped with an exact "more" note.
   *
   * @covers ::renderFindingsTable
   */
  public function testFindingsTableIsCapped(): void {
    $entries = [];
    for ($i = 0; $i < 103; $i++) {
      $entries[] = ['alias' => 'a' . $i, 'path' => '/node/' . $i, 'issues' => ['missing leading slash']];
    }
    $data = ['details' => [UrlAnalyzer::CHECK_ALIAS_MALFORMED => $entries]];

    $result = $this->analyzer->buildCheckContent(UrlAnalyzer::CHECK_ALIAS_MALFORMED, $data);
    $this->assertCount(100, $result['table']['#rows']);
    $this->assertSame('a99', $result['table']['#rows'][99]['row'][0]['cell']);
    $this->assertSame(
      'Showing the first 100 of 103 findings; 3 more are not listed. Run "drush audit:run url --format=json" for the complete list.',
      (string) $result['more']['#value']
    );

    // At the limit the table is returned as before, without a note.
    $data['details'][UrlAnalyzer::CHECK_ALIAS_MALFORMED] = array_slice($entries, 0, 100);
    $result = $this->analyzer->buildCheckContent(UrlAnalyzer::CHECK_ALIAS_MALFORMED, $data);
    $this->assertSame('table', $result['#type']);
    $this->assertCount(100, $result['#rows']);
  }

  /**
   * Tests plugin definition accessors.
   *
   * @covers ::label
   * @covers ::description
   * @covers ::getOutputDirectory
   */
  public function testPluginDefinitionAccessors(): void {
    $this->assertSame('URL Audit', $this->analyzer->label());
    $this->assertSame('Detects redirect / alias issues.', $this->analyzer->description());
    $this->assertSame('url', $this->analyzer->getOutputDirectory());
  }

  /**
   * Tests factor descriptions are plain text and escaped once in the overview.
   *
   * The description is stored in the score factors (escaped when rendered)
   * and also put in an overview table cell, which does not escape.
   *
   * @covers ::getFactorDescription
   * @covers ::buildOverviewContent
   */
  public function testFactorDescriptionIsPlainTextAndEscapedOnceInCell(): void {
    $totals = ['redirect_broken' => '<b>&"', 'redirects' => 3];

    $description = $this->invokeProtectedMethod('getFactorDescription', ['redirect_broken', $totals]);
    $this->assertSame('<b>&" broken of 3', $description);

    $cells = [];
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function (string $content) use (&$cells): array {
        $cells[] = $content;
        return ['content' => $content];
      });

    $this->invokeProtectedMethod('buildOverviewContent', [[
      'totals' => $totals,
      'weights' => ['redirect_broken' => 10],
    ],
    ]);

    $this->assertContains('&lt;b&gt;&amp;&quot; broken of 3', $cells);
  }

  /**
   * Tests that a redirect loop through numeric paths is identified.
   *
   * @covers ::cycleSignature
   */
  public function testCycleSignatureAcceptsNumericPaths(): void {
    $this->assertSame('123|abc', $this->invokeProtectedMethod('cycleSignature', [[123, 'abc']]));
    $this->assertSame('123|abc', $this->invokeProtectedMethod('cycleSignature', [['abc', 123]]));
  }

}
