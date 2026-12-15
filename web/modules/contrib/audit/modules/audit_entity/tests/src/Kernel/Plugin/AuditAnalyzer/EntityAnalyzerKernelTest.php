<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_entity\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the EntityAnalyzer plugin.
 *
 * Exercises the analyzer against real entities, entity queries and the
 * test database, replacing the former unit tests that simulated the entity
 * query and statement APIs with anonymous classes.
 *
 * @coversDefaultClass \Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class EntityAnalyzerKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'audit',
    'audit_entity',
  ];

  /**
   * The entity analyzer plugin instance.
   */
  protected EntityAnalyzer $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'audit']);

    // Bundle with published content.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // Bundle without any content at all.
    NodeType::create(['type' => 'ghost', 'name' => 'Ghost'])->save();
    // Bundle whose only content is unpublished.
    NodeType::create(['type' => 'draft_only', 'name' => 'Draft only'])->save();

    Node::create([
      'type' => 'article',
      'title' => 'Published article',
      'status' => 1,
    ])->save();
    Node::create([
      'type' => 'article',
      'title' => 'Second article',
      'status' => 1,
    ])->save();
    Node::create([
      'type' => 'draft_only',
      'title' => 'Unpublished draft',
      'status' => 0,
    ])->save();

    $instance = \Drupal::service('plugin.manager.audit_analyzer')
      ->createInstance('entity');
    assert($instance instanceof EntityAnalyzer);
    $this->analyzer = $instance;
  }

  /**
   * Tests that analyze() returns the full expected structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedStructure(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    foreach ([
      'content_inventory',
      'revision_analysis',
      'translation_coverage',
      'entity_summary',
      'revision_table_sizes',
    ] as $section) {
      $this->assertArrayHasKey($section, $result['_files'], "Missing section '$section'.");
      $this->assertArrayHasKey('summary', $result['_files'][$section]);
      $this->assertArrayHasKey('results', $result['_files'][$section]);
    }

    $this->assertArrayHasKey('score', $result);
    foreach ([
      'empty_bundles',
      'unpublished_bundles',
      'revision_bloat',
      'revision_table_size',
      'translation_coverage',
    ] as $factor) {
      $this->assertArrayHasKey($factor, $result['score']['factors'], "Missing factor '$factor'.");
    }
  }

  /**
   * Tests that empty bundles are detected from real entity queries.
   *
   * @covers ::analyze
   * @covers ::analyzeEntityType
   * @covers ::getBundleCounts
   */
  public function testAnalyzeDetectsEmptyBundle(): void {
    $result = $this->analyzer->analyze();

    $inventory = $result['_files']['content_inventory']['results'];
    $empty = array_filter($inventory, fn(array $item): bool =>
      ($item['code'] ?? '') === 'BUNDLE_EMPTY'
      && ($item['details']['bundle'] ?? '') === 'ghost');

    $this->assertNotEmpty($empty, 'The bundle without content must be flagged as BUNDLE_EMPTY.');
  }

  /**
   * Tests that bundles with only unpublished content are detected.
   *
   * @covers ::analyze
   * @covers ::analyzeEntityType
   * @covers ::getBundleCounts
   */
  public function testAnalyzeDetectsUnpublishedOnlyBundle(): void {
    $result = $this->analyzer->analyze();

    $inventory = $result['_files']['content_inventory']['results'];
    $unpublished = array_filter($inventory, fn(array $item): bool =>
      ($item['code'] ?? '') === 'BUNDLE_ALL_UNPUBLISHED'
      && ($item['details']['bundle'] ?? '') === 'draft_only');

    $this->assertNotEmpty($unpublished, 'The bundle with only unpublished content must be flagged.');

    $flagged_article = array_filter($inventory, fn(array $item): bool =>
      ($item['details']['bundle'] ?? '') === 'article');
    $this->assertEmpty($flagged_article, 'The bundle with published content must not be flagged.');
  }

  /**
   * Tests that the entity summary counts real content correctly.
   *
   * @covers ::analyze
   */
  public function testEntitySummaryCountsContent(): void {
    $result = $this->analyzer->analyze();

    $summary_data = $result['_files']['entity_summary'];
    $encoded = json_encode($summary_data);
    $this->assertIsString($encoded);
    $this->assertStringContainsString('article', $encoded);
  }

  /**
   * Tests revision analysis against real node revisions.
   *
   * Creates enough revisions on one node to exercise the revision counting
   * queries against the real node_revision table.
   *
   * @covers ::analyze
   * @covers ::collectRevisionData
   */
  public function testRevisionAnalysisRunsAgainstRealTables(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Heavily revised',
      'status' => 1,
    ]);
    $node->save();
    for ($i = 0; $i < 5; $i++) {
      $node->setNewRevision(TRUE);
      $node->setTitle('Revision ' . $i);
      $node->save();
    }

    $result = $this->analyzer->analyze();

    $revision_section = $result['_files']['revision_analysis'];
    $this->assertArrayHasKey('summary', $revision_section);

    $factor = $result['score']['factors']['revision_bloat'];
    $this->assertGreaterThanOrEqual(0, $factor['score']);
    $this->assertLessThanOrEqual(100, $factor['score']);
  }

  /**
   * Tests that revision table sizes are read from the real database.
   *
   * @covers ::analyze
   */
  public function testRevisionTableSizesAreCollected(): void {
    $result = $this->analyzer->analyze();

    $factor = $result['score']['factors']['revision_table_size'];
    $this->assertGreaterThanOrEqual(0, $factor['score']);
    $this->assertLessThanOrEqual(100, $factor['score']);
  }

  /**
   * Tests translation coverage on a single-language site scores 100.
   *
   * @covers ::analyze
   * @covers ::calculateTranslationCoverageScore
   */
  public function testTranslationCoverageSingleLanguage(): void {
    $result = $this->analyzer->analyze();

    $factor = $result['score']['factors']['translation_coverage'];
    $this->assertSame(100, (int) $factor['score']);
  }

  /**
   * Tests translation coverage with a second language and no translations.
   *
   * @covers ::analyze
   * @covers ::calculateTranslationCoverageScore
   */
  public function testTranslationCoverageMultipleLanguages(): void {
    $this->enableModules(['language']);
    $this->installConfig(['language']);
    \Drupal::service('entity_type.manager')
      ->getStorage('configurable_language')
      ->create(['id' => 'es', 'label' => 'Spanish'])
      ->save();

    $result = $this->analyzer->analyze();

    $factor = $result['score']['factors']['translation_coverage'];
    $this->assertGreaterThanOrEqual(0, $factor['score']);
    $this->assertLessThanOrEqual(100, $factor['score']);
  }

  /**
   * Tests that the whole analyze() output is JSON-serializable.
   *
   * @covers ::analyze
   */
  public function testAnalyzeOutputIsJsonSafe(): void {
    $result = $this->analyzer->analyze();

    $encoded = json_encode($result['_files']);
    $this->assertIsString($encoded, 'The _files structure must be JSON-serializable.');
  }

}
