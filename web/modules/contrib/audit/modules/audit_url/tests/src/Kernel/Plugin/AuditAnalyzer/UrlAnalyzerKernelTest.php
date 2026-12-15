<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_url\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit_url\Plugin\AuditAnalyzer\UrlAnalyzer;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the exact findings of the url analyzer on a seeded alias dataset.
 *
 * The expected values were recorded against the analyzer before its checks
 * were moved to SQL, so these tests guard that the rewrite produces identical
 * output. The first dataset only has aliases. The redirect module is not
 * available in the test codebase, so the stress dataset creates a table with
 * the columns of its "redirect" base table and makes the analyzer believe the
 * module is enabled; it targets the places where SQL only yields candidates:
 * case and trailing-space variants, LIKE wildcards, multibyte lengths and
 * external-looking redirect URIs.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class UrlAnalyzerKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'path_alias',
    'audit',
    'audit_url',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'audit']);
    \Drupal::service('router.builder')->rebuild();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // Nodes 1-4 exist; 5, 6 and 999 do not.
    for ($i = 1; $i <= 4; $i++) {
      Node::create(['type' => 'page', 'title' => 'Node ' . $i])->save();
    }
    // Users 1 and 2 exist; 888 does not.
    User::create(['name' => 'first'])->save();
    User::create(['name' => 'second'])->save();

    $rows = [
      // User type appears first, so stale user aliases are listed before
      // stale node aliases even though a stale node row comes earlier.
      ['/me', '/user/1', 'en', 1],
      ['/about', '/node/1', 'en', 1],
      ['/about', '/node/2', 'en', 1],
      // Same alias and path again: the collision still counts 2 paths.
      ['/about', '/node/2', 'en', 1],
      // Other language: not part of the English collision.
      ['/about', '/node/3', 'es', 1],
      ['/node1-alt', '/node/1', 'en', 1],
      // Shadows the static system.admin route.
      ['/admin', '/node/1', 'en', 1],
      ['/gone', '/node/999', 'en', 1],
      ['/gone-user', '/user/888', 'und', 1],
      ['no-slash', '/node/1', 'en', 1],
      ['/a//b', '/node/2', 'en', 1],
      ['/' . str_repeat('ñ', 128), '/node/2', 'en', 1],
      ['', '/node/2', 'en', 1],
      // Disabled aliases are ignored by every check.
      ['/disabled', '/node/1', 'en', 0],
      ['/disabled', '/node/2', 'en', 0],
      // Entity type that is not installed: never reported as stale.
      ['/taxo', '/taxonomy/term/5', 'en', 1],
      // Differs from "/about" only by case: a distinct alias.
      ['/About', '/node/4', 'en', 1],
      // Special characters, colliding, both targets missing.
      ["/quote's & <b>", '/node/5', 'en', 1],
      ["/quote's & <b>", '/node/6', 'en', 1],
      // Differs only by a trailing space: distinct aliases.
      ['/x', '/node/1', 'und', 1],
      ['/x ', '/node/2', 'und', 1],
      // Path differing only by case: not a duplicate of /node/1.
      ['/upper', '/NODE/1', 'en', 1],
      ['/stale-dup', '/node/999', 'en', 1],
      ['/admin', '/node/3', 'es', 1],
    ];
    $id = 0;
    foreach ($rows as [$alias, $path, $langcode, $status]) {
      $id++;
      \Drupal::database()->insert('path_alias')->fields([
        'id' => $id,
        'revision_id' => $id,
        'uuid' => \Drupal::service('uuid')->generate(),
        'langcode' => $langcode,
        'path' => $path,
        'alias' => $alias,
        'status' => $status,
      ])->execute();
    }
  }

  /**
   * Tests that analyze() returns exactly the recorded findings.
   */
  public function testAnalyzeFindingsAreUnchanged(): void {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('url');
    $this->assertInstanceOf(AuditAnalyzerInterface::class, $analyzer);
    $this->assertSame($this->expectedResult(), $this->analyzeWithoutTimestamps($analyzer));
  }

  /**
   * Tests that tiny pages and IN chunks do not change the findings.
   *
   * Every page and IN-list boundary falls inside duplicate groups and
   * per-entity buckets, so ordering and grouping across pages is exercised.
   */
  public function testAnalyzeFindingsAreUnchangedWithTinyPages(): void {
    $definition = \Drupal::service('plugin.manager.audit_analyzer')->getDefinition('url');
    $probe = new class([], 'url', $definition) extends UrlAnalyzer {

      /**
       * {@inheritdoc}
       */
      protected const CHUNK_SIZE = 3;

      /**
       * {@inheritdoc}
       */
      protected const IN_CHUNK_SIZE = 2;

    };
    $analyzer = $probe::create(\Drupal::getContainer(), [], 'url', $definition);
    $this->assertSame($this->expectedResult(), $this->analyzeWithoutTimestamps($analyzer));
  }

  /**
   * Tests the stress dataset gives exactly the recorded findings.
   */
  public function testStressFindingsAreUnchanged(): void {
    $this->seedStressData();
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('url');
    $this->assertInstanceOf(UrlAnalyzer::class, $analyzer);
    $this->assertSame($this->expectedStressResult(), $this->analyzeWithRedirect($analyzer));
  }

  /**
   * Tests the stress dataset with tiny pages and IN chunks.
   */
  public function testStressFindingsAreUnchangedWithTinyPages(): void {
    $this->seedStressData();
    $definition = \Drupal::service('plugin.manager.audit_analyzer')->getDefinition('url');
    $probe = new class([], 'url', $definition) extends UrlAnalyzer {

      /**
       * {@inheritdoc}
       */
      protected const CHUNK_SIZE = 3;

      /**
       * {@inheritdoc}
       */
      protected const IN_CHUNK_SIZE = 2;

    };
    $analyzer = $probe::create(\Drupal::getContainer(), [], 'url', $definition);
    $this->assertSame($this->expectedStressResult(), $this->analyzeWithRedirect($analyzer));
  }

  /**
   * Adds aliases and a simulated redirect table that stress the SQL filters.
   */
  protected function seedStressData(): void {
    $database = \Drupal::database();
    $aliases = [
      // Case and trailing-space variants: one real collision (/dup on
      // /node/2 and /node/4), the others are distinct aliases.
      ['/Dup', '/node/1', 'en'],
      ['/dup', '/node/2', 'en'],
      ['/dup ', '/node/3', 'en'],
      ['/dup', '/node/4', 'en'],
      // Paths differing by case or trailing space: no per-entity duplicate.
      ['/p1', '/node/7', 'fr'],
      ['/p2', '/NODE/7', 'fr'],
      ['/p3', '/node/7 ', 'fr'],
      // Only the exact static route path shadows it.
      ['/Admin', '/node/1', 'fr'],
      ['/admin ', '/node/1', 'de'],
      ['/user/login', '/node/1', 'de'],
      ['/USER/LOGIN', '/node/2', 'de'],
      // Stale candidates: only the exact canonical paths are entity paths;
      // PHP's "$" also matches before a final newline.
      ['/s1', '/NODE/999', 'de'],
      ['/s2', '/node/999 ', 'de'],
      ['/s3', "/node/998\n", 'de'],
      ['/s4', '/user/77', 'de'],
      ['/s5', '/node/1_', 'de'],
      // LIKE wildcards and backslashes inside aliases.
      ['/100%_off', '/node/1', 'it'],
      ['/a%b', '/node/1', 'it'],
      ['x_/y', '/node/1', 'it'],
      ['/back\\slash//', '/node/1', 'it'],
      ['/under_score', '/node/1', 'it'],
      // Lengths around MAX_ALIAS_LENGTH in characters, not bytes.
      ['/' . str_repeat('ñ', 127), '/node/1', 'pt'],
      ['/' . str_repeat('a', 127), '/node/1', 'pt'],
      ['/' . str_repeat('a', 128), '/node/1', 'pt'],
      ['/' . str_repeat('😀', 127), '/node/1', 'pt'],
      ['/' . str_repeat('😀', 128), '/node/1', 'pt'],
      // Surrounding whitespace.
      [' /lead', '/node/1', 'nl'],
      [' ', '/node/1', 'nl'],
      // Normalize like redirect sources (see the redirect rows below).
      [' /padded', '/node/1', 'sv'],
      ['/x', '/node/2', 'sv'],
      ['/X', '/node/3', 'sv'],
      ['/ext', '/node/1', 'da'],
    ];
    $id = 100;
    foreach ($aliases as [$alias, $path, $langcode]) {
      $id++;
      $database->insert('path_alias')->fields([
        'id' => $id,
        'revision_id' => $id,
        'uuid' => \Drupal::service('uuid')->generate(),
        'langcode' => $langcode,
        'path' => $path,
        'alias' => $alias,
        'status' => 1,
      ])->execute();
    }

    $this->createRedirectTable();
    $redirects = [
      ['loop-a', 'internal:/loop-b', 1],
      ['loop-b', 'internal:/loop-a', 1],
      ['self', 'internal:/self', 1],
      ['ext', 'https://example.com', 1],
      // Chains through an external redirect's source: not broken.
      ['chain', 'internal:/ext', 1],
      ['ghost', 'internal:/nowhere', 1],
      // Not external: the scheme check is case-sensitive.
      ['mixed', 'HTTP://Example.com', 1],
      // External once trimmed.
      ['lead', ' https://example.com', 1],
      ['Dup', 'internal:/about', 1],
      ['dup', 'internal:/About', 1],
      ['/dup', 'route:system.admin', 1],
      ['dup ', 'route:missing.route', 1],
      ['dup', 'internal:/nowhere', 0],
      ['', 'internal:/', 1],
      ['about', 'entity:node/1', 1],
      ['About', 'entity:node/999', 1],
      ['x', 'https://example.com/x', 1],
      ['padded', 'http://example.com', 1],
      ['100%_off', 'internal:/100%_off', 1],
      // "EXT" is neither a source nor an alias; only "ext" is.
      ['to-ext-case', 'internal:/EXT', 1],
      ['to-trail', 'internal:/ghost ', 1],
      ['Loop-A', 'internal:/loop-a', 1],
      ["\tx", 'https://example.com/tab', 1],
      ['node/1', 'internal:/node/1', 1],
      ['bad-entity', 'entity:node', 1],
      ['unknown-type', 'entity:nosuch/1', 1],
      ['empty', '', 1],
      ['spaces', '   ', 1],
      ['httpish', 'http:/x', 1],
      ['bare-https', 'https://', 1],
      ['to-disabled', 'internal:/dis', 1],
      ['dis', 'https://example.com', 0],
      ['dup_', 'internal:/dup%', 1],
      // Non-canonical sources: "/x2" normalizes to "x2", so "internal://x2"
      // (path "/x2") does not resolve; "//y" normalizes to "/y", which
      // "internal://y" reaches and "internal:///y" (path "//y") does not;
      // " spaced" normalizes to "spaced", so that chain resolves.
      ['/x2', 'https://example.com', 1],
      ['to-x2', 'internal://x2', 1],
      ['//y', 'https://example.com', 1],
      ['to-y', 'internal:///y', 1],
      ['to-y-resolves', 'internal://y', 1],
      [' spaced', 'https://example.com', 1],
      ['to-spaced', 'internal:/spaced', 1],
      // Matches the alias without a leading slash.
      ['x_/y', 'https://example.com', 1],
    ];
    foreach ($redirects as [$source, $uri, $enabled]) {
      $database->insert('redirect')->fields([
        'redirect_source__path' => $source,
        'redirect_redirect__uri' => $uri,
        'status_code' => 301,
        'language' => 'und',
        'enabled' => $enabled,
      ])->execute();
    }
  }

  /**
   * Creates a table with the columns of the redirect module's base table.
   */
  protected function createRedirectTable(): void {
    \Drupal::database()->schema()->createTable('redirect', [
      'fields' => [
        'rid' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
        'redirect_source__path' => ['type' => 'varchar', 'length' => 2048],
        'redirect_redirect__uri' => ['type' => 'varchar', 'length' => 2048],
        'status_code' => ['type' => 'int'],
        'language' => ['type' => 'varchar_ascii', 'length' => 12],
        'enabled' => ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 1],
      ],
      'primary key' => ['rid'],
      // As in the redirect module's storage schema.
      'indexes' => [
        'source_language' => [['redirect_source__path', 191], 'language'],
      ],
    ]);
  }

  /**
   * Inserts enabled redirect rows into the simulated redirect table.
   *
   * @param array<int, array{0: string, 1: string, 2?: string}> $rows
   *   Rows of source path, destination URI and optional language.
   */
  protected function insertRedirects(array $rows): void {
    foreach ($rows as $row) {
      \Drupal::database()->insert('redirect')->fields([
        'redirect_source__path' => $row[0],
        'redirect_redirect__uri' => $row[1],
        'status_code' => 301,
        'language' => $row[2] ?? 'und',
        'enabled' => 1,
      ])->execute();
    }
  }

  /**
   * Tests a fragment or query in an internal destination is not resolved.
   *
   * Url::fromUri() turns "internal:/#services" into <front> with a fragment,
   * so the redirect works; only the path decides whether it resolves, in the
   * broken check and in the loop graph alike.
   */
  public function testInternalDestinationQueryAndFragmentAreIgnored(): void {
    $this->createRedirectTable();
    $this->insertRedirects([
      // The reported case: front page with a fragment.
      ['services', 'internal:/#services'],
      ['front-query', 'internal:/?utm=x'],
      // Alias, static route and entity path with a fragment or query.
      ['to-alias', 'internal:/me#top'],
      ['to-route', 'internal:/admin?x=1#y'],
      ['to-node', 'internal:/node/1?a=b'],
      ['to-missing-node', 'internal:/node/999#c'],
      // Still broken: the path itself does not exist.
      ['to-nowhere', 'internal:/nowhere#x'],
      // A fragment does not break a loop: the browser requests the path.
      ['frag-loop', 'internal:/frag-loop#top'],
    ]);
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('url');
    $this->assertInstanceOf(UrlAnalyzer::class, $analyzer);
    $details = $this->analyzeWithRedirect($analyzer)['details'];

    $this->assertSame([
      [
        'rid' => 6,
        'source' => 'to-missing-node',
        'uri' => 'internal:/node/999#c',
        'reason' => 'entity not found',
      ],
      [
        'rid' => 7,
        'source' => 'to-nowhere',
        'uri' => 'internal:/nowhere#x',
        'reason' => 'internal path does not resolve',
      ],
    ], $details['redirect_broken']);
    $this->assertSame([['cycle' => ['frag-loop'], 'length' => 1]], $details['redirect_loops']);
  }

  /**
   * Tests an alias and a redirect only conflict in overlapping languages.
   *
   * Reproduces the report: redirect [en] /family-history → /node/3 and alias
   * [es] /family-history → /node/3 answer different requests and must not be
   * reported. In the same language the alias hides the redirect: a notice
   * when both lead to the same entity, a warning otherwise.
   */
  public function testAliasRedirectConflictsRespectLanguage(): void {
    $id = 200;
    foreach ([
      ['/family-history', '/node/3', 'es'],
      ['/home', '/node/2', 'es'],
      ['/shop', '/node/4', 'es'],
      ['/neutral', '/node/1', 'zxx'],
    ] as [$alias, $path, $langcode]) {
      $id++;
      \Drupal::database()->insert('path_alias')->fields([
        'id' => $id,
        'revision_id' => $id,
        'uuid' => \Drupal::service('uuid')->generate(),
        'langcode' => $langcode,
        'path' => $path,
        'alias' => $alias,
        'status' => 1,
      ])->execute();
    }
    $this->createRedirectTable();
    $this->insertRedirects([
      ['family-history', 'internal:/node/3', 'en'],
      ['home', 'entity:node/2', 'es'],
      ['shop', 'internal:/node/1', 'und'],
      ['neutral', 'internal:/node/1', 'en'],
    ]);
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('url');
    $this->assertInstanceOf(UrlAnalyzer::class, $analyzer);
    $module_handler = $this->createStub(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturn(TRUE);
    (new \ReflectionProperty($analyzer, 'moduleHandler'))->setValue($analyzer, $module_handler);
    $result = $analyzer->analyze();

    $this->assertSame([
      [
        'normalized_path' => 'home',
        'rid' => 2,
        'alias_id' => 202,
        'alias_target' => '/node/2',
        'langcode' => 'es',
        'redirect_langcode' => 'es',
        'same_target' => TRUE,
      ],
      [
        'normalized_path' => 'shop',
        'rid' => 3,
        'alias_id' => 203,
        'alias_target' => '/node/4',
        'langcode' => 'es',
        'redirect_langcode' => 'und',
        'same_target' => FALSE,
      ],
    ], $result['details']['cross_conflicts']);
    $this->assertSame(2, $result['totals']['cross_conflicts']);
    // Only the redirect to another target lowers the score.
    $this->assertSame(80, $result['sub_scores']['cross_conflicts']);
    $this->assertSame(
      ['notice', 'warning'],
      array_column($result['_files']['cross_conflicts']['results'], 'severity'),
    );
  }

  /**
   * Runs analyze() as if the redirect module were enabled.
   *
   * @param \Drupal\audit_url\Plugin\AuditAnalyzer\UrlAnalyzer $analyzer
   *   The analyzer.
   *
   * @return array<string, mixed>
   *   The totals, sub-scores and details of the result.
   */
  protected function analyzeWithRedirect(UrlAnalyzer $analyzer): array {
    $module_handler = $this->createStub(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturnCallback(
      fn (string $module): bool => in_array($module, ['redirect', 'path_alias'], TRUE)
    );
    $property = new \ReflectionProperty($analyzer, 'moduleHandler');
    $property->setValue($analyzer, $module_handler);
    $result = $analyzer->analyze();
    return [
      'totals' => $result['totals'],
      'sub_scores' => $result['sub_scores'],
      'details' => $result['details'],
    ];
  }

  /**
   * Returns the stress result recorded with the original analyzer.
   *
   * @return array<string, mixed>
   *   Expected totals, sub-scores and details.
   */
  protected function expectedStressResult(): array {
    return [
      'totals' => [
        'redirects' => 39,
        'aliases' => 54,
        'redirect_loops' => 4,
        'redirect_broken' => 14,
        'redirect_duplicates' => 2,
        'alias_collisions' => 3,
        'alias_dup_per_entity' => 9,
        'alias_shadowing' => 3,
        'alias_stale' => 8,
        'alias_malformed' => 11,
        'cross_conflicts' => 19,
      ],
      'sub_scores' => [
        'redirect_loops' => 30,
        'redirect_broken' => 30,
        'redirect_duplicates' => 80,
        'alias_duplicates' => 40,
        'alias_shadowing' => 60,
        'alias_broken' => 50,
        'alias_malformed' => 60,
        'cross_conflicts' => 40,
      ],
      'details' => [
        'redirect_loops' => [
          [
            'cycle' => [
              'loop-a',
              'loop-b',
            ],
            'length' => 2,
          ],
          [
            'cycle' => [
              'self',
            ],
            'length' => 1,
          ],
          [
            'cycle' => [
              'node/1',
            ],
            'length' => 1,
          ],
          [
            'cycle' => [
              '100%_off',
            ],
            'length' => 1,
          ],
        ],
        'redirect_broken' => [
          [
            'rid' => 6,
            'source' => 'ghost',
            'uri' => 'internal:/nowhere',
            'reason' => 'internal path does not resolve',
          ],
          [
            'rid' => 7,
            'source' => 'mixed',
            'uri' => 'HTTP://Example.com',
            'reason' => 'unrecognized URI scheme',
          ],
          [
            'rid' => 12,
            'source' => 'dup',
            'uri' => 'route:missing.route',
            'reason' => 'route not found',
          ],
          [
            'rid' => 16,
            'source' => 'About',
            'uri' => 'entity:node/999',
            'reason' => 'entity not found',
          ],
          [
            'rid' => 20,
            'source' => 'to-ext-case',
            'uri' => 'internal:/EXT',
            'reason' => 'internal path does not resolve',
          ],
          [
            'rid' => 25,
            'source' => 'bad-entity',
            'uri' => 'entity:node',
            'reason' => 'malformed entity URI',
          ],
          [
            'rid' => 26,
            'source' => 'unknown-type',
            'uri' => 'entity:nosuch/1',
            'reason' => 'unknown entity type',
          ],
          [
            'rid' => 27,
            'source' => 'empty',
            'uri' => '',
            'reason' => 'empty URI',
          ],
          [
            'rid' => 28,
            'source' => 'spaces',
            'uri' => '   ',
            'reason' => 'empty URI',
          ],
          [
            'rid' => 29,
            'source' => 'httpish',
            'uri' => 'http:/x',
            'reason' => 'unrecognized URI scheme',
          ],
          [
            'rid' => 31,
            'source' => 'to-disabled',
            'uri' => 'internal:/dis',
            'reason' => 'internal path does not resolve',
          ],
          [
            'rid' => 33,
            'source' => 'dup_',
            'uri' => 'internal:/dup%',
            'reason' => 'internal path does not resolve',
          ],
          [
            'rid' => 35,
            'source' => 'to-x2',
            'uri' => 'internal://x2',
            'reason' => 'internal path does not resolve',
          ],
          [
            'rid' => 37,
            'source' => 'to-y',
            'uri' => 'internal:///y',
            'reason' => 'internal path does not resolve',
          ],
        ],
        'redirect_duplicates' => [
          [
            'source' => 'dup',
            'count' => 3,
          ],
          [
            'source' => 'x',
            'count' => 2,
          ],
        ],
        'alias_duplicates' => [
          'collisions' => [
            [
              'alias' => '/about',
              'langcode' => 'en',
              'path_count' => 2,
              'paths' => [
                '/node/1',
                '/node/2',
              ],
            ],
            [
              'alias' => '/quote\'s & <b>',
              'langcode' => 'en',
              'path_count' => 2,
              'paths' => [
                '/node/5',
                '/node/6',
              ],
            ],
            [
              'alias' => '/dup',
              'langcode' => 'en',
              'path_count' => 2,
              'paths' => [
                '/node/2',
                '/node/4',
              ],
            ],
          ],
          'per_entity' => [
            [
              'path' => '/node/2',
              'langcode' => 'en',
              'alias_count' => 6,
              'aliases' => [
                '/about',
                '/about',
                '/a//b',
                '/' . str_repeat('ñ', 128),
                '',
                '/dup',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'en',
              'alias_count' => 5,
              'aliases' => [
                '/about',
                '/node1-alt',
                '/admin',
                'no-slash',
                '/Dup',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'it',
              'alias_count' => 5,
              'aliases' => [
                '/100%_off',
                '/a%b',
                'x_/y',
                '/back\\slash//',
                '/under_score',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'pt',
              'alias_count' => 5,
              'aliases' => [
                '/' . str_repeat('ñ', 127),
                '/' . str_repeat('a', 127),
                '/' . str_repeat('a', 128),
                '/' . str_repeat('😀', 127),
                '/' . str_repeat('😀', 128),
              ],
            ],
            [
              'path' => '/node/3',
              'langcode' => 'es',
              'alias_count' => 2,
              'aliases' => [
                '/about',
                '/admin',
              ],
            ],
            [
              'path' => '/node/999',
              'langcode' => 'en',
              'alias_count' => 2,
              'aliases' => [
                '/gone',
                '/stale-dup',
              ],
            ],
            [
              'path' => '/node/4',
              'langcode' => 'en',
              'alias_count' => 2,
              'aliases' => [
                '/About',
                '/dup',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'de',
              'alias_count' => 2,
              'aliases' => [
                '/admin ',
                '/user/login',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'nl',
              'alias_count' => 2,
              'aliases' => [
                ' /lead',
                ' ',
              ],
            ],
          ],
        ],
        'alias_shadowing' => [
          [
            'alias' => '/admin',
            'route_name' => 'system.admin',
            'path' => '/node/1',
            'langcode' => 'en',
          ],
          [
            'alias' => '/admin',
            'route_name' => 'system.admin',
            'path' => '/node/3',
            'langcode' => 'es',
          ],
          [
            'alias' => '/user/login',
            'route_name' => 'user.login',
            'path' => '/node/1',
            'langcode' => 'de',
          ],
        ],
        'alias_broken' => [
          [
            'id' => 9,
            'alias' => '/gone-user',
            'path' => '/user/888',
            'langcode' => 'und',
            'entity_type' => 'user',
            'entity_id' => 888,
          ],
          [
            'id' => 115,
            'alias' => '/s4',
            'path' => '/user/77',
            'langcode' => 'de',
            'entity_type' => 'user',
            'entity_id' => 77,
          ],
          [
            'id' => 8,
            'alias' => '/gone',
            'path' => '/node/999',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 999,
          ],
          [
            'id' => 23,
            'alias' => '/stale-dup',
            'path' => '/node/999',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 999,
          ],
          [
            'id' => 18,
            'alias' => '/quote\'s & <b>',
            'path' => '/node/5',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 5,
          ],
          [
            'id' => 19,
            'alias' => '/quote\'s & <b>',
            'path' => '/node/6',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 6,
          ],
          [
            'id' => 105,
            'alias' => '/p1',
            'path' => '/node/7',
            'langcode' => 'fr',
            'entity_type' => 'node',
            'entity_id' => 7,
          ],
          [
            'id' => 114,
            'alias' => '/s3',
            'path' => "/node/998\n",
            'langcode' => 'de',
            'entity_type' => 'node',
            'entity_id' => 998,
          ],
        ],
        'alias_malformed' => [
          [
            'alias' => 'no-slash',
            'path' => '/node/1',
            'langcode' => 'en',
            'issues' => [
              'missing leading slash',
            ],
          ],
          [
            'alias' => '/a//b',
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'consecutive slashes',
            ],
          ],
          [
            'alias' => '/' . str_repeat('ñ', 128),
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'excessive length',
            ],
          ],
          [
            'alias' => '',
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'empty alias',
            ],
          ],
          [
            'alias' => 'x_/y',
            'path' => '/node/1',
            'langcode' => 'it',
            'issues' => [
              'missing leading slash',
            ],
          ],
          [
            'alias' => '/back\\slash//',
            'path' => '/node/1',
            'langcode' => 'it',
            'issues' => [
              'consecutive slashes',
            ],
          ],
          [
            'alias' => '/' . str_repeat('a', 128),
            'path' => '/node/1',
            'langcode' => 'pt',
            'issues' => [
              'excessive length',
            ],
          ],
          [
            'alias' => '/' . str_repeat('😀', 128),
            'path' => '/node/1',
            'langcode' => 'pt',
            'issues' => [
              'excessive length',
            ],
          ],
          [
            'alias' => ' /lead',
            'path' => '/node/1',
            'langcode' => 'nl',
            'issues' => [
              'missing leading slash',
            ],
          ],
          [
            'alias' => ' ',
            'path' => '/node/1',
            'langcode' => 'nl',
            'issues' => [
              'missing leading slash',
            ],
          ],
          [
            'alias' => ' /padded',
            'path' => '/node/1',
            'langcode' => 'sv',
            'issues' => [
              'missing leading slash',
            ],
          ],
        ],
        'cross_conflicts' => [
          [
            'normalized_path' => 'about',
            'rid' => 15,
            'alias_id' => 2,
            'alias_target' => '/node/1',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => TRUE,
          ],
          [
            'normalized_path' => 'about',
            'rid' => 15,
            'alias_id' => 3,
            'alias_target' => '/node/2',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'about',
            'rid' => 15,
            'alias_id' => 4,
            'alias_target' => '/node/2',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'about',
            'rid' => 15,
            'alias_id' => 5,
            'alias_target' => '/node/3',
            'langcode' => 'es',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => '',
            'rid' => 14,
            'alias_id' => 13,
            'alias_target' => '/node/2',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'About',
            'rid' => 16,
            'alias_id' => 17,
            'alias_target' => '/node/4',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'x',
            'rid' => 23,
            'alias_id' => 20,
            'alias_target' => '/node/1',
            'langcode' => 'und',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'x',
            'rid' => 23,
            'alias_id' => 21,
            'alias_target' => '/node/2',
            'langcode' => 'und',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'Dup',
            'rid' => 9,
            'alias_id' => 101,
            'alias_target' => '/node/1',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'dup',
            'rid' => 12,
            'alias_id' => 102,
            'alias_target' => '/node/2',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'dup',
            'rid' => 12,
            'alias_id' => 103,
            'alias_target' => '/node/3',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'dup',
            'rid' => 12,
            'alias_id' => 104,
            'alias_target' => '/node/4',
            'langcode' => 'en',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => '100%_off',
            'rid' => 19,
            'alias_id' => 117,
            'alias_target' => '/node/1',
            'langcode' => 'it',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'x_/y',
            'rid' => 41,
            'alias_id' => 119,
            'alias_target' => '/node/1',
            'langcode' => 'it',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'lead',
            'rid' => 8,
            'alias_id' => 127,
            'alias_target' => '/node/1',
            'langcode' => 'nl',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => '',
            'rid' => 14,
            'alias_id' => 128,
            'alias_target' => '/node/1',
            'langcode' => 'nl',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'padded',
            'rid' => 18,
            'alias_id' => 129,
            'alias_target' => '/node/1',
            'langcode' => 'sv',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'x',
            'rid' => 23,
            'alias_id' => 130,
            'alias_target' => '/node/2',
            'langcode' => 'sv',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
          [
            'normalized_path' => 'ext',
            'rid' => 4,
            'alias_id' => 132,
            'alias_target' => '/node/1',
            'langcode' => 'da',
            'redirect_langcode' => 'und',
            'same_target' => FALSE,
          ],
        ],
      ],
    ];
  }

  /**
   * Runs analyze() and strips the run timestamps.
   *
   * @param \Drupal\audit\AuditAnalyzerInterface $analyzer
   *   The analyzer.
   *
   * @return array<string, mixed>
   *   The result without timestamps.
   */
  protected function analyzeWithoutTimestamps(AuditAnalyzerInterface $analyzer): array {
    $result = $analyzer->analyze();
    foreach ($result['_files'] as &$file) {
      unset($file['metadata']['timestamp']);
    }
    unset($file);
    return $result;
  }

  /**
   * Returns the analyze() output recorded with the original analyzer.
   *
   * @return array<string, mixed>
   *   Expected result without timestamps.
   */
  protected function expectedResult(): array {
    return [
      '_files' => [
        'overview' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
        ],
        'redirect_loops' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
        ],
        'redirect_broken' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
        ],
        'redirect_duplicates' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
        ],
        'alias_duplicates' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 2,
            'warnings' => 4,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ALIAS_COLLISION',
              'message' => 'Alias "/about" maps to 2 paths: /node/1, /node/2',
              'details' => [
                'alias' => '/about',
                'langcode' => 'en',
                'path_count' => 2,
                'paths' => [
                  '/node/1',
                  '/node/2',
                ],
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_COLLISION',
              'message' => 'Alias "/quote\'s & <b>" maps to 2 paths: /node/5, /node/6',
              'details' => [
                'alias' => '/quote\'s & <b>',
                'langcode' => 'en',
                'path_count' => 2,
                'paths' => [
                  '/node/5',
                  '/node/6',
                ],
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'ALIAS_DUPLICATE_PER_ENTITY',
              'message' => 'System path "/node/2" has 5 aliases: /about, /about, /a//b, /' . str_repeat('ñ', 128) . ', ',
              'details' => [
                'path' => '/node/2',
                'langcode' => 'en',
                'alias_count' => 5,
                'aliases' => [
                  '/about',
                  '/about',
                  '/a//b',
                  '/' . str_repeat('ñ', 128),
                  '',
                ],
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'ALIAS_DUPLICATE_PER_ENTITY',
              'message' => 'System path "/node/1" has 4 aliases: /about, /node1-alt, /admin, no-slash',
              'details' => [
                'path' => '/node/1',
                'langcode' => 'en',
                'alias_count' => 4,
                'aliases' => [
                  '/about',
                  '/node1-alt',
                  '/admin',
                  'no-slash',
                ],
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'ALIAS_DUPLICATE_PER_ENTITY',
              'message' => 'System path "/node/3" has 2 aliases: /about, /admin',
              'details' => [
                'path' => '/node/3',
                'langcode' => 'es',
                'alias_count' => 2,
                'aliases' => [
                  '/about',
                  '/admin',
                ],
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'ALIAS_DUPLICATE_PER_ENTITY',
              'message' => 'System path "/node/999" has 2 aliases: /gone, /stale-dup',
              'details' => [
                'path' => '/node/999',
                'langcode' => 'en',
                'alias_count' => 2,
                'aliases' => [
                  '/gone',
                  '/stale-dup',
                ],
              ],
            ],
          ],
        ],
        'alias_shadowing' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 2,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ALIAS_ROUTE_SHADOW',
              'message' => 'Alias "/admin" shadows route "system.admin"',
              'details' => [
                'alias' => '/admin',
                'route_name' => 'system.admin',
                'path' => '/node/1',
                'langcode' => 'en',
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_ROUTE_SHADOW',
              'message' => 'Alias "/admin" shadows route "system.admin"',
              'details' => [
                'alias' => '/admin',
                'route_name' => 'system.admin',
                'path' => '/node/3',
                'langcode' => 'es',
              ],
            ],
          ],
        ],
        'alias_broken' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 5,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ALIAS_STALE',
              'message' => 'Alias "/gone-user" → /user/888 (user 888 not found)',
              'details' => [
                'id' => 9,
                'alias' => '/gone-user',
                'path' => '/user/888',
                'langcode' => 'und',
                'entity_type' => 'user',
                'entity_id' => 888,
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_STALE',
              'message' => 'Alias "/gone" → /node/999 (node 999 not found)',
              'details' => [
                'id' => 8,
                'alias' => '/gone',
                'path' => '/node/999',
                'langcode' => 'en',
                'entity_type' => 'node',
                'entity_id' => 999,
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_STALE',
              'message' => 'Alias "/stale-dup" → /node/999 (node 999 not found)',
              'details' => [
                'id' => 23,
                'alias' => '/stale-dup',
                'path' => '/node/999',
                'langcode' => 'en',
                'entity_type' => 'node',
                'entity_id' => 999,
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_STALE',
              'message' => 'Alias "/quote\'s & <b>" → /node/5 (node 5 not found)',
              'details' => [
                'id' => 18,
                'alias' => '/quote\'s & <b>',
                'path' => '/node/5',
                'langcode' => 'en',
                'entity_type' => 'node',
                'entity_id' => 5,
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'ALIAS_STALE',
              'message' => 'Alias "/quote\'s & <b>" → /node/6 (node 6 not found)',
              'details' => [
                'id' => 19,
                'alias' => '/quote\'s & <b>',
                'path' => '/node/6',
                'langcode' => 'en',
                'entity_type' => 'node',
                'entity_id' => 6,
              ],
            ],
          ],
        ],
        'alias_malformed' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 4,
          ],
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'ALIAS_MALFORMED',
              'message' => 'Alias "no-slash": missing leading slash',
              'details' => [
                'alias' => 'no-slash',
                'path' => '/node/1',
                'langcode' => 'en',
                'issues' => [
                  'missing leading slash',
                ],
              ],
            ],
            [
              'severity' => 'notice',
              'code' => 'ALIAS_MALFORMED',
              'message' => 'Alias "/a//b": consecutive slashes',
              'details' => [
                'alias' => '/a//b',
                'path' => '/node/2',
                'langcode' => 'en',
                'issues' => [
                  'consecutive slashes',
                ],
              ],
            ],
            [
              'severity' => 'notice',
              'code' => 'ALIAS_MALFORMED',
              'message' => 'Alias "/' . str_repeat('ñ', 128) . '": excessive length',
              'details' => [
                'alias' => '/' . str_repeat('ñ', 128),
                'path' => '/node/2',
                'langcode' => 'en',
                'issues' => [
                  'excessive length',
                ],
              ],
            ],
            [
              'severity' => 'notice',
              'code' => 'ALIAS_MALFORMED',
              'message' => 'Alias "": empty alias',
              'details' => [
                'alias' => '',
                'path' => '/node/2',
                'langcode' => 'en',
                'issues' => [
                  'empty alias',
                ],
              ],
            ],
          ],
        ],
        'cross_conflicts' => [
          'metadata' => [
            'analyzer' => 'url',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
        ],
      ],
      'score' => [
        'factors' => [
          'alias_duplicates' => [
            'score' => 60,
            'weight' => 52,
            'label' => 'Alias duplicates',
            'description' => '2 collisions, 4 per entity',
          ],
          'alias_shadowing' => [
            'score' => 60,
            'weight' => 21,
            'label' => 'Alias shadowing',
            'description' => '2 shadowing route',
          ],
          'alias_broken' => [
            'score' => 30,
            'weight' => 21,
            'label' => 'Alias broken',
            'description' => '5 stale aliases',
          ],
          'alias_malformed' => [
            'score' => 80,
            'weight' => 6,
            'label' => 'Alias malformed',
            'description' => '4 malformed',
          ],
        ],
      ],
      'totals' => [
        'redirects' => 0,
        'aliases' => 22,
        'redirect_loops' => 0,
        'redirect_broken' => 0,
        'redirect_duplicates' => 0,
        'alias_collisions' => 2,
        'alias_dup_per_entity' => 4,
        'alias_shadowing' => 2,
        'alias_stale' => 5,
        'alias_malformed' => 4,
        'cross_conflicts' => 0,
      ],
      'sub_scores' => [
        'alias_duplicates' => 60,
        'alias_shadowing' => 60,
        'alias_broken' => 30,
        'alias_malformed' => 80,
      ],
      'weights' => [
        'alias_duplicates' => 52,
        'alias_shadowing' => 21,
        'alias_broken' => 21,
        'alias_malformed' => 6,
      ],
      'modules' => [
        'redirect' => FALSE,
        'path_alias' => TRUE,
      ],
      'details' => [
        'alias_duplicates' => [
          'collisions' => [
            [
              'alias' => '/about',
              'langcode' => 'en',
              'path_count' => 2,
              'paths' => [
                '/node/1',
                '/node/2',
              ],
            ],
            [
              'alias' => '/quote\'s & <b>',
              'langcode' => 'en',
              'path_count' => 2,
              'paths' => [
                '/node/5',
                '/node/6',
              ],
            ],
          ],
          'per_entity' => [
            [
              'path' => '/node/2',
              'langcode' => 'en',
              'alias_count' => 5,
              'aliases' => [
                '/about',
                '/about',
                '/a//b',
                '/' . str_repeat('ñ', 128),
                '',
              ],
            ],
            [
              'path' => '/node/1',
              'langcode' => 'en',
              'alias_count' => 4,
              'aliases' => [
                '/about',
                '/node1-alt',
                '/admin',
                'no-slash',
              ],
            ],
            [
              'path' => '/node/3',
              'langcode' => 'es',
              'alias_count' => 2,
              'aliases' => [
                '/about',
                '/admin',
              ],
            ],
            [
              'path' => '/node/999',
              'langcode' => 'en',
              'alias_count' => 2,
              'aliases' => [
                '/gone',
                '/stale-dup',
              ],
            ],
          ],
        ],
        'alias_shadowing' => [
          [
            'alias' => '/admin',
            'route_name' => 'system.admin',
            'path' => '/node/1',
            'langcode' => 'en',
          ],
          [
            'alias' => '/admin',
            'route_name' => 'system.admin',
            'path' => '/node/3',
            'langcode' => 'es',
          ],
        ],
        'alias_broken' => [
          [
            'id' => 9,
            'alias' => '/gone-user',
            'path' => '/user/888',
            'langcode' => 'und',
            'entity_type' => 'user',
            'entity_id' => 888,
          ],
          [
            'id' => 8,
            'alias' => '/gone',
            'path' => '/node/999',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 999,
          ],
          [
            'id' => 23,
            'alias' => '/stale-dup',
            'path' => '/node/999',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 999,
          ],
          [
            'id' => 18,
            'alias' => '/quote\'s & <b>',
            'path' => '/node/5',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 5,
          ],
          [
            'id' => 19,
            'alias' => '/quote\'s & <b>',
            'path' => '/node/6',
            'langcode' => 'en',
            'entity_type' => 'node',
            'entity_id' => 6,
          ],
        ],
        'alias_malformed' => [
          [
            'alias' => 'no-slash',
            'path' => '/node/1',
            'langcode' => 'en',
            'issues' => [
              'missing leading slash',
            ],
          ],
          [
            'alias' => '/a//b',
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'consecutive slashes',
            ],
          ],
          [
            'alias' => '/' . str_repeat('ñ', 128),
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'excessive length',
            ],
          ],
          [
            'alias' => '',
            'path' => '/node/2',
            'langcode' => 'en',
            'issues' => [
              'empty alias',
            ],
          ],
        ],
      ],
    ];
  }

}
