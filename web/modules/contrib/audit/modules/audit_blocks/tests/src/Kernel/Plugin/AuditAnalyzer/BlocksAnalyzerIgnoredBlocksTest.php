<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_blocks\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\block\Entity\Block;
use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ignored_blocks setting of the blocks analyzer.
 *
 * Kernel test: the path from config to placements, findings and score needs
 * real block entities, config and schema.
 *
 * @coversDefaultClass \Drupal\audit_blocks\Plugin\AuditAnalyzer\BlocksAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class BlocksAnalyzerIgnoredBlocksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'block',
    'block_test',
    'audit',
    'audit_blocks',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    \Drupal::state()->set('block_test.cache_max_age', 0);
    // Placements need an installed theme with regions, otherwise the blocks
    // are saved disabled and without a region.
    $this->container->get('theme_installer')->install(['stark']);
    // On Drupal 12 block_test ships an optional block for stark, installed
    // along with the theme; it is not part of this fixture.
    Block::load('test_block')?->delete();

    $blocks = [
      'acknowledged_block' => ['test_cache', TRUE],
      'flagged_block' => ['test_cache', TRUE],
      'cached_block_a' => ['test_html', TRUE],
      'cached_block_b' => ['test_html', TRUE],
      'disabled_block' => ['test_html', FALSE],
    ];
    foreach ($blocks as $id => [$plugin, $status]) {
      Block::create([
        'id' => $id,
        'theme' => 'stark',
        'region' => 'content',
        'plugin' => $plugin,
        'status' => $status,
      ])->save();
    }
  }

  /**
   * Runs the blocks analyzer.
   *
   * @return array<string, mixed>
   *   The analysis result.
   */
  private function runAnalyzer(): array {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')
      ->createInstance('blocks');
    assert($analyzer instanceof AuditAnalyzerInterface);
    return $analyzer->analyze();
  }

  /**
   * Sets the ignored_blocks setting.
   */
  private function setIgnored(string $value): void {
    $this->config('audit_blocks.settings')->set('ignored_blocks', $value)->save();
  }

  /**
   * Tests that listed blocks are acknowledged and left out of the score.
   *
   * @param string $ignored
   *   The ignored_blocks value.
   * @param int $warnings
   *   The expected number of cache warnings.
   * @param array<int, string> $severities
   *   The expected severities of the cache results.
   * @param int $noCacheCount
   *   The expected scored uncached block count.
   * @param int $acknowledgedCount
   *   The expected acknowledged block count.
   * @param float|int $percentage
   *   The expected percentage.
   * @param int $score
   *   The expected cache factor score.
   * @param string $description
   *   The expected cache factor description.
   * @param bool $disabledWarning
   *   Whether the disabled block warning is asserted.
   *
   * @covers ::analyze
   * @dataProvider ignoredBlocksProvider
   */
  #[DataProvider('ignoredBlocksProvider')]
  public function testIgnoredBlocksAreAcknowledgedAndNotScored(
    string $ignored,
    int $warnings,
    array $severities,
    int $noCacheCount,
    int $acknowledgedCount,
    float|int $percentage,
    int $score,
    string $description,
    bool $disabledWarning,
  ): void {
    $this->installConfig(['audit_blocks']);
    $this->assertSame('', $this->config('audit_blocks.settings')->get('ignored_blocks'));
    $this->setIgnored($ignored);

    $result = $this->runAnalyzer();
    $files = $result['_files'];

    // Fixture guard: the real max-age of the placements.
    $maxAges = [];
    foreach ($files['block_inventory']['blocks'] as $block) {
      $maxAges[$block['id']] = $block['cache_max_age'];
    }
    $this->assertSame(0, $maxAges['acknowledged_block']);
    $this->assertSame(0, $maxAges['flagged_block']);
    $this->assertSame(Cache::PERMANENT, $maxAges['cached_block_a']);
    $this->assertSame(Cache::PERMANENT, $maxAges['cached_block_b']);
    $this->assertSame(Cache::PERMANENT, $maxAges['disabled_block']);

    $cache = $files['cache_issues'];
    $this->assertSame($warnings, $cache['summary']['warnings']);
    $this->assertSame($severities, array_column($cache['results'], 'severity'));
    $this->assertSame($noCacheCount, $cache['stats']['no_cache_count']);
    $this->assertSame($acknowledgedCount, $cache['stats']['acknowledged_count']);
    $this->assertSame($percentage, $cache['stats']['percentage']);
    $this->assertSame($score, $result['score']['factors']['cache_issues']['score']);
    $this->assertSame($description, $result['score']['factors']['cache_issues']['description']);
    $this->assertSame(2, $files['block_inventory']['totals']['no_cache']);

    if ($disabledWarning) {
      $this->assertSame(1, $files['disabled_blocks']['summary']['warnings']);
      $this->assertCount(1, $files['disabled_blocks']['results']);
      $this->assertSame('BLOCK_DISABLED', $files['disabled_blocks']['results'][0]['code']);
      $this->assertSame('warning', $files['disabled_blocks']['results'][0]['severity']);
      $this->assertSame('disabled_block', $files['disabled_blocks']['results'][0]['details']['id']);
    }
  }

  /**
   * Data provider for testIgnoredBlocksAreAcknowledgedAndNotScored.
   *
   * @return array<string, array<int, mixed>>
   *   Test scenarios.
   */
  public static function ignoredBlocksProvider(): array {
    $two = '2 enabled blocks have no cache configured';
    $warnings = ['warning', 'warning'];
    return [
      'nothing ignored' => [
        '', 2, $warnings, 2, 0, 50.0, 25, $two, FALSE,
      ],
      'one ignored' => [
        'acknowledged_block', 1, ['info', 'warning'], 1, 1, 25.0, 63,
        '1 enabled blocks have no cache configured', FALSE,
      ],
      'both ignored with whitespace and CRLF' => [
        "  acknowledged_block \r\nflagged_block\r\n", 0, ['info', 'info'],
        0, 2, 0.0, 100, 'All enabled blocks have cache configured', TRUE,
      ],
      'plugin ID does not match' => [
        'test_cache', 2, $warnings, 2, 0, 50.0, 25, $two, FALSE,
      ],
      'disabled and cached IDs do not match' => [
        "disabled_block\ncached_block_a", 2, $warnings, 2, 0, 50.0, 25, $two, TRUE,
      ],
    ];
  }

  /**
   * Tests the acknowledged item and its untouched neighbor.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testAcknowledgedItemDetails(): void {
    $this->installConfig(['audit_blocks']);
    $this->setIgnored('acknowledged_block');

    $results = $this->runAnalyzer()['_files']['cache_issues']['results'];
    $byId = [];
    foreach ($results as $item) {
      $byId[$item['details']['id']] = $item;
    }

    $acknowledged = $byId['acknowledged_block'];
    $this->assertSame('info', $acknowledged['severity']);
    $this->assertSame('BLOCK_NO_CACHE', $acknowledged['code']);
    $this->assertTrue($acknowledged['details']['acknowledged']);
    $this->assertSame('allowed to have no cache in the Blocks audit settings', $acknowledged['details']['acknowledged_reason']);
    $this->assertStringEndsWith('(acknowledged: allowed to have no cache in the Blocks audit settings)', (string) $acknowledged['message']);

    $flagged = $byId['flagged_block'];
    $this->assertSame('warning', $flagged['severity']);
    $this->assertArrayNotHasKey('acknowledged', $flagged['details']);
  }

  /**
   * Tests that a missing config object is tolerated and then created.
   *
   * @covers ::getIgnoredBlockIds
   */
  public function testMissingConfigObjectIsTolerated(): void {
    $this->assertTrue($this->config('audit_blocks.settings')->isNew());

    $result = $this->runAnalyzer();
    $this->assertSame(2, $result['_files']['cache_issues']['summary']['warnings']);
    $this->assertSame(25, $result['score']['factors']['cache_issues']['score']);

    $this->setIgnored('acknowledged_block');
    $this->assertFalse($this->config('audit_blocks.settings')->isNew());

    $result = $this->runAnalyzer();
    $this->assertSame(1, $result['_files']['cache_issues']['summary']['warnings']);
    $this->assertSame(63, $result['score']['factors']['cache_issues']['score']);
  }

}
