<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_entity\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the exact findings of the EntityAnalyzer on a fixed dataset.
 *
 * The expected values were recorded by running this test against the
 * analyzer before its queries were rewritten into per entity type
 * aggregates, so the rewrite must not change any finding, count or score.
 *
 * @coversDefaultClass \Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class EntityAnalyzerEquivalenceKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'language',
    'node',
    'audit',
    'audit_entity',
  ];

  /**
   * Node IDs keyed by a stable name, used to build the expected values.
   *
   * @var array<string, int>
   */
  protected array $nids = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'language', 'node', 'audit', 'audit_entity']);

    ConfigurableLanguage::createFromLangcode('es')->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();

    Role::create(['id' => 'anonymous', 'label' => 'Anonymous'])
      ->grantPermission('access content')
      ->save();

    $this->config('audit_entity.settings')
      ->set('revision_threshold_node', 3)
      ->set('ignored_bundles', "node:ghost\n")
      ->save();

    foreach ([
      'article' => 'Article',
      'ghost' => 'Ghost',
      'empty_two' => 'Q&A "Tips" <b>',
      'draft_only' => 'Draft only',
      'mixed' => 'Mixed',
      'spanish' => 'Spanish only',
    ] as $type => $name) {
      NodeType::create(['type' => $type, 'name' => $name])->save();
    }

    // Four English articles: two translated to Spanish (50%), one to French
    // (25%).
    for ($i = 1; $i <= 4; $i++) {
      $node = $this->createNode('article', 'Article ' . $i, 1);
      if ($i <= 2) {
        $node->addTranslation('es', ['title' => 'Translated article ' . $i, 'status' => 1])->save();
      }
      if ($i === 1) {
        $node->addTranslation('fr', ['title' => 'Article fr', 'status' => 1])->save();
      }
    }

    // Revision bloat with the threshold set to 3: 8 revisions (error, label
    // hidden because unpublished), 4 and 3 revisions (warnings), 2 (fine).
    $this->nids['bloated'] = $this->createRevisedNode('article', 'Hidden draft', 0, 8);
    $this->nids['revised'] = $this->createRevisedNode('article', 'Fish & <Chips> "quoted"', 1, 4);
    $this->nids['at_threshold'] = $this->createRevisedNode('mixed', 'At threshold', 1, 3);
    $this->nids['below'] = $this->createRevisedNode('article', 'Below threshold', 1, 2);

    $this->createNode('draft_only', 'Unpublished draft', 0);
    $this->createNode('draft_only', 'Second draft', 0);

    // Published in English, unpublished Spanish translation: the entity
    // counts both as published and as unpublished.
    $mixed = $this->createNode('mixed', 'Mixed', 1);
    $mixed->addTranslation('es', ['title' => 'Mixed translation', 'status' => 0])->save();

    // Content created in Spanish only: no default language count.
    $spanish = Node::create([
      'type' => 'spanish',
      'title' => 'Spanish only',
      'status' => 1,
      'langcode' => 'es',
    ]);
    $spanish->save();

    // Orphan revisions whose entity row is gone: still counted as bloat.
    $database = \Drupal::database();
    for ($i = 0; $i < 5; $i++) {
      $database->insert('node_revision')
        ->fields([
          'nid' => 9999,
          'langcode' => 'en',
          'revision_default' => 0,
        ])
        ->execute();
    }

    // Users: entity type without bundle key and without published key.
    User::create(['name' => 'active', 'status' => 1, 'langcode' => 'en'])->save();
    User::create(['name' => 'blocked', 'status' => 0, 'langcode' => 'es'])->save();
  }

  /**
   * Creates and saves a node.
   */
  protected function createNode(string $type, string $title, int $status): NodeInterface {
    $node = Node::create([
      'type' => $type,
      'title' => $title,
      'status' => $status,
      'langcode' => 'en',
    ]);
    $node->save();
    return $node;
  }

  /**
   * Creates a node with the given number of revisions.
   */
  protected function createRevisedNode(string $type, string $title, int $status, int $revisions): int {
    $node = $this->createNode($type, $title, $status);
    for ($i = 1; $i < $revisions; $i++) {
      $node->setNewRevision(TRUE);
      $node->save();
    }
    return (int) $node->id();
  }

  /**
   * Runs the analyzer and normalizes the volatile parts of its output.
   *
   * Revision table sizes come from information_schema and depend on the
   * database server, so they are checked separately.
   *
   * @return array<string, mixed>
   *   The normalized output.
   */
  protected function runAnalyzer(): array {
    $instance = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('entity');
    assert($instance instanceof EntityAnalyzer);
    $result = json_decode((string) json_encode($instance->analyze()), TRUE);
    foreach ($result['_files'] as &$file) {
      unset($file['metadata']['timestamp']);
    }
    unset($file);
    unset(
      $result['_files']['revision_table_sizes']['table_sizes'],
      $result['_files']['revision_analysis']['table_sizes'],
      $result['score']['factors']['revision_table_size'],
    );
    return $result;
  }

  /**
   * Tests that the analyzer returns exactly the recorded findings.
   *
   * @covers ::analyze
   */
  public function testAnalyzeMatchesRecordedOutput(): void {
    $actual = $this->runAnalyzer();
    $expected = $this->expectedOutput();
    $this->assertSame($expected, $actual);
  }

  /**
   * Tests that the per-entity revision scan only runs when it can find bloat.
   *
   * With 18 revisions of 7 articles, no article can have more than 12
   * revisions, which is also the bound for the other bundles and orphans.
   *
   * @covers ::getTopRevisions
   * @covers ::collectRevisionCountsByBundle
   */
  public function testRevisionScanIsSkippedBelowPossibleMaximum(): void {
    foreach ([12 => TRUE, 13 => FALSE] as $threshold => $scanExpected) {
      $this->config('audit_entity.settings')->set('revision_threshold_node', $threshold)->save();
      Database::startLog('revision_scan_' . $threshold);
      $result = $this->runAnalyzer();
      $log = Database::getLog('revision_scan_' . $threshold);

      $this->assertSame([], $result['_files']['revision_analysis']['results']);
      $this->assertSame(100, $result['score']['factors']['revision_bloat']['score']);
      $this->assertSame(25, $result['_files']['entity_summary']['totals']['revisions']);
      $scans = array_filter($log, fn(array $entry): bool => str_contains($entry['query'], 'HAVING'));
      $this->assertSame($scanExpected, $scans !== [], "Revision scan with threshold $threshold.");
    }
  }

  /**
   * Tests that only this site's revision tables are measured.
   *
   * @covers ::queryRevisionTableSizes
   */
  public function testRevisionTableSizesAreScopedToPrefix(): void {
    $database = \Drupal::database();
    if ($database->driver() !== 'mysql') {
      $this->markTestSkipped('Revision table sizes are only read on MySQL.');
    }
    $instance = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('entity');
    assert($instance instanceof EntityAnalyzer);
    $sizes = $instance->analyze()['_files']['revision_table_sizes']['table_sizes'];

    $prefix = $database->getPrefix();
    $this->assertNotSame('', $prefix);
    $sql = 'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE :pattern';
    $own = (int) $database->query($sql, [':pattern' => $database->escapeLike($prefix) . '%revision%'])?->fetchField();
    $this->assertGreaterThan(0, $own);
    $this->assertSame($own, $sizes['total_size_bytes']);
  }

  /**
   * The output recorded with the original implementation.
   *
   * @return array<string, mixed>
   *   The expected normalized output.
   */
  protected function expectedOutput(): array {
    return [
      '_files' => [
        'content_inventory' => [
          'metadata' => [
            'analyzer' => 'entity',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 2,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'info',
              'code' => 'BUNDLE_EMPTY',
              'message' => 'Ghost has no content (0 items) (acknowledged: allowed to be empty in the Entity audit settings)',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'ghost',
                'bundle_label' => 'Ghost',
                'count' => 0,
                'acknowledged' => TRUE,
                'acknowledged_reason' => 'allowed to be empty in the Entity audit settings',
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'BUNDLE_EMPTY',
              'message' => 'Q&A "Tips" <b> has no content (0 items)',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'empty_two',
                'bundle_label' => 'Q&A "Tips" <b>',
                'count' => 0,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'BUNDLE_ALL_UNPUBLISHED',
              'message' => 'Draft only has 2 items but all are unpublished',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'draft_only',
                'bundle_label' => 'Draft only',
                'total' => 2,
                'unpublished' => 2,
              ],
            ],
          ],
          'entity_data' => [
            'user' => [
              'user' => [
                'label' => 'User',
                'counts' => [
                  'total' => 2,
                  'published' => 2,
                  'unpublished' => 0,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
            ],
            'node' => [
              'article' => [
                'label' => 'Article',
                'counts' => [
                  'total' => 7,
                  'published' => 6,
                  'unpublished' => 1,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 7,
                    'published' => 7,
                    'unpublished' => 0,
                  ],
                  'fr' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'ghost' => [
                'label' => 'Ghost',
                'counts' => [
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                ],
                'language_counts' => [],
              ],
              'empty_two' => [
                'label' => 'Q&A "Tips" <b>',
                'counts' => [
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                ],
                'language_counts' => [],
              ],
              'draft_only' => [
                'label' => 'Draft only',
                'counts' => [
                  'total' => 2,
                  'published' => 0,
                  'unpublished' => 2,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'mixed' => [
                'label' => 'Mixed',
                'counts' => [
                  'total' => 3,
                  'published' => 2,
                  'unpublished' => 1,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'spanish' => [
                'label' => 'Spanish only',
                'counts' => [
                  'total' => 1,
                  'published' => 1,
                  'unpublished' => 0,
                ],
                'language_counts' => [
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
            ],
          ],
        ],
        'revision_analysis' => [
          'metadata' => [
            'analyzer' => 'entity',
          ],
          'summary' => [
            'errors' => 1,
            'warnings' => 3,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'error',
              'code' => 'REVISION_EXCESSIVE',
              'message' => 'Entity #5 has 8 revisions',
              'details' => [
                'entity_type' => 'node',
                'entity_id' => 5,
                'label' => 'Entity #5',
                'bundle' => 'article',
                'revision_count' => 8,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'REVISION_EXCESSIVE',
              'message' => 'Entity #9999 has 5 revisions',
              'details' => [
                'entity_type' => 'node',
                'entity_id' => 9999,
                'label' => 'Entity #9999',
                'bundle' => 'unknown',
                'revision_count' => 5,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'REVISION_EXCESSIVE',
              'message' => 'Fish & <Chips> "quoted" has 4 revisions',
              'details' => [
                'entity_type' => 'node',
                'entity_id' => 6,
                'label' => 'Fish & <Chips> "quoted"',
                'bundle' => 'article',
                'revision_count' => 4,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'REVISION_EXCESSIVE',
              'message' => 'At threshold has 3 revisions',
              'details' => [
                'entity_type' => 'node',
                'entity_id' => 7,
                'label' => 'At threshold',
                'bundle' => 'mixed',
                'revision_count' => 3,
              ],
            ],
          ],
          'revision_data' => [
            'node' => [
              [
                'entity_id' => 5,
                'entity_type' => 'node',
                'label' => 'Entity #5',
                'bundle' => 'article',
                'revision_count' => 8,
                'severity' => 'error',
              ],
              [
                'entity_id' => 9999,
                'entity_type' => 'node',
                'label' => 'Entity #9999',
                'bundle' => 'unknown',
                'revision_count' => 5,
                'severity' => 'warning',
              ],
              [
                'entity_id' => 6,
                'entity_type' => 'node',
                'label' => 'Fish & <Chips> "quoted"',
                'bundle' => 'article',
                'revision_count' => 4,
                'severity' => 'warning',
              ],
              [
                'entity_id' => 7,
                'entity_type' => 'node',
                'label' => 'At threshold',
                'bundle' => 'mixed',
                'revision_count' => 3,
                'severity' => 'warning',
              ],
            ],
          ],
        ],
        'translation_coverage' => [
          'metadata' => [
            'analyzer' => 'entity',
          ],
          'summary' => [
            'errors' => 2,
            'warnings' => 1,
            'notices' => 0,
          ],
          'results' => [
            [
              'severity' => 'error',
              'code' => 'TRANSLATION_INCOMPLETE',
              'message' => 'Article: fr has 14.3% coverage (1 of 7)',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'language' => 'fr',
                'percentage' => 14.3,
                'count' => 1,
                'default_count' => 7,
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'TRANSLATION_INCOMPLETE',
              'message' => 'Article: es has 28.6% coverage (2 of 7)',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'language' => 'es',
                'percentage' => 28.6,
                'count' => 2,
                'default_count' => 7,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'TRANSLATION_INCOMPLETE',
              'message' => 'Mixed: es has 50% coverage (1 of 2)',
              'details' => [
                'entity_type' => 'node',
                'bundle' => 'mixed',
                'bundle_label' => 'Mixed',
                'language' => 'es',
                'percentage' => 50,
                'count' => 1,
                'default_count' => 2,
              ],
            ],
          ],
          'entity_data' => [
            'user' => [
              'user' => [
                'label' => 'User',
                'counts' => [
                  'total' => 2,
                  'published' => 2,
                  'unpublished' => 0,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
            ],
            'node' => [
              'article' => [
                'label' => 'Article',
                'counts' => [
                  'total' => 7,
                  'published' => 6,
                  'unpublished' => 1,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 7,
                    'published' => 7,
                    'unpublished' => 0,
                  ],
                  'fr' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'ghost' => [
                'label' => 'Ghost',
                'counts' => [
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                ],
                'language_counts' => [],
              ],
              'empty_two' => [
                'label' => 'Q&A "Tips" <b>',
                'counts' => [
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                ],
                'language_counts' => [],
              ],
              'draft_only' => [
                'label' => 'Draft only',
                'counts' => [
                  'total' => 2,
                  'published' => 0,
                  'unpublished' => 2,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'mixed' => [
                'label' => 'Mixed',
                'counts' => [
                  'total' => 3,
                  'published' => 2,
                  'unpublished' => 1,
                ],
                'language_counts' => [
                  'en' => [
                    'total' => 2,
                    'published' => 2,
                    'unpublished' => 0,
                  ],
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
              'spanish' => [
                'label' => 'Spanish only',
                'counts' => [
                  'total' => 1,
                  'published' => 1,
                  'unpublished' => 0,
                ],
                'language_counts' => [
                  'es' => [
                    'total' => 1,
                    'published' => 1,
                    'unpublished' => 0,
                  ],
                ],
              ],
            ],
          ],
        ],
        'entity_summary' => [
          'metadata' => [
            'analyzer' => 'entity',
          ],
          'summary' => [
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
          'results' => [],
          'entity_summary' => [
            'user' => [
              'label' => 'User',
              'is_revisionable' => FALSE,
              'bundles' => [
                'user' => [
                  'label' => 'User',
                  'total' => 2,
                  'published' => 2,
                  'unpublished' => 0,
                  'revisions' => 0,
                ],
              ],
              'totals' => [
                'total' => 2,
                'published' => 2,
                'unpublished' => 0,
                'revisions' => 0,
              ],
            ],
            'node' => [
              'label' => 'Content',
              'is_revisionable' => TRUE,
              'bundles' => [
                'article' => [
                  'label' => 'Article',
                  'total' => 7,
                  'published' => 6,
                  'unpublished' => 1,
                  'revisions' => 18,
                ],
                'ghost' => [
                  'label' => 'Ghost',
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                  'revisions' => 0,
                ],
                'empty_two' => [
                  'label' => 'Q&A "Tips" <b>',
                  'total' => 0,
                  'published' => 0,
                  'unpublished' => 0,
                  'revisions' => 0,
                ],
                'draft_only' => [
                  'label' => 'Draft only',
                  'total' => 2,
                  'published' => 0,
                  'unpublished' => 2,
                  'revisions' => 2,
                ],
                'mixed' => [
                  'label' => 'Mixed',
                  'total' => 3,
                  'published' => 2,
                  'unpublished' => 1,
                  'revisions' => 4,
                ],
                'spanish' => [
                  'label' => 'Spanish only',
                  'total' => 1,
                  'published' => 1,
                  'unpublished' => 0,
                  'revisions' => 1,
                ],
              ],
              'totals' => [
                'total' => 13,
                'published' => 9,
                'unpublished' => 4,
                'revisions' => 25,
              ],
            ],
          ],
          'totals' => [
            'entity_types' => 2,
            'bundles' => 7,
            'total_items' => 15,
            'published' => 11,
            'unpublished' => 4,
            'revisions' => 25,
          ],
        ],
        'revision_table_sizes' => [
          'metadata' => [
            'analyzer' => 'entity',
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
          'empty_bundles' => [
            'score' => 83,
            'weight' => 25,
            'label' => 'Empty Bundles',
            'description' => '1 of 6 bundles have no content',
          ],
          'unpublished_bundles' => [
            'score' => 93,
            'weight' => 20,
            'label' => 'Unpublished-Only Bundles',
            'description' => '1 bundles have only unpublished content',
          ],
          'revision_bloat' => [
            'score' => 80,
            'weight' => 25,
            'label' => 'Revision Bloat',
            'description' => '4 entities exceed revision thresholds',
          ],
          'translation_coverage' => [
            'score' => 50,
            'weight' => 15,
            'label' => 'Translation Coverage',
            'description' => '2 of 4 bundles have incomplete translations',
          ],
        ],
      ],
    ];
  }

}
