<?php

declare(strict_types=1);

namespace Drupal\audit_blocks\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\block\BlockInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Context\ContextRepositoryInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes block types, block instances, and their cache configuration.
 */
#[AuditAnalyzer(
  id: 'blocks',
  label: new TranslatableMarkup('Blocks Analyzer'),
  description: new TranslatableMarkup('Analyzes block types, block placements, and cache configuration.'),
  menu_title: new TranslatableMarkup('Blocks'),
  output_directory: 'blocks',
  weight: 2,
)]
class BlocksAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'cache_issues' => 60,
    'disabled_blocks' => 40,
  ];

  /**
   * The context repository.
   */
  protected ContextRepositoryInterface $contextRepository;

  /**
   * The renderer service.
   */
  protected RendererInterface $renderer;

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->configFactory = $container->get('config.factory');
    $instance->contextRepository = $container->get('context.repository');
    $instance->renderer = $container->get('renderer');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The configuration form array.
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'ignored_blocks' => [
        '#type' => 'textarea',
        '#title' => $this->t('Blocks allowed to have no cache'),
        '#description' => $this->t('Block placements that are uncacheable (max-age: 0) on purpose, for example Search API facet blocks, one block ID (machine name) per line (for example facetsblock). The ID is shown under the block label in the Block Inventory. They are listed as acknowledged information and do not affect the score.'),
        '#default_value' => $config['ignored_blocks'] ?? '',
        '#rows' => 4,
      ],
    ];
  }

  /**
   * Gets the block IDs listed in audit_blocks.settings:ignored_blocks.
   *
   * @return array<int, string>
   *   The block IDs; empty when the setting or the config object is missing.
   */
  protected function getIgnoredBlockIds(): array {
    return $this->splitLines((string) ($this->configFactory->get('audit_blocks.settings')->get('ignored_blocks') ?? ''));
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    // Gather all data once.
    $blockTypes = $this->getBlockTypesData();
    $blockPlacements = $this->getBlockPlacementsData();

    // Build separate files for each section.
    $files = $this->buildSectionFiles($blockTypes, $blockPlacements);

    // Calculate scores.
    $scores = $this->calculateScores($blockPlacements);

    return [
      '_files' => $files,
      'score' => $scores,
    ];
  }

  /**
   * Gets block types data.
   *
   * @return array<string, mixed>
   *   Block types data.
   */
  protected function getBlockTypesData(): array {
    $blockTypes = [];

    if (!$this->moduleHandler->moduleExists('block_content')) {
      return [
        'enabled' => FALSE,
        'types' => [],
      ];
    }

    try {
      $types = $this->entityTypeManager
        ->getStorage('block_content_type')
        ->loadMultiple();

      foreach ($types as $type_id => $type) {
        // @phpstan-ignore method.alreadyNarrowedType
        $block_count = $this->entityTypeManager
          ->getStorage('block_content')
          ->getQuery()
          ->accessCheck(FALSE)
          ->condition('type', $type_id)
          ->count()
          ->execute();

        $blockTypes[] = [
          'id' => $type_id,
          'label' => $type->label(),
          'description' => $type->getDescription(),
          'block_count' => (int) $block_count,
        ];
      }
    }
    catch (\Exception $e) {
      // Log error but continue.
    }

    return [
      'enabled' => TRUE,
      'types' => $blockTypes,
    ];
  }

  /**
   * Gets block placements data.
   *
   * @return array<string, mixed>
   *   Block placements data with stats.
   */
  protected function getBlockPlacementsData(): array {
    $ignoredIds = $this->getIgnoredBlockIds();
    $blocks = [];
    $stats = $this->initPlacementStats();

    try {
      $blockEntities = $this->entityTypeManager
        ->getStorage('block')
        ->loadMultiple();

      foreach ($blockEntities as $block_id => $block) {
        $blockData = $this->extractBlockData((string) $block_id, $block, $ignoredIds);
        $this->updatePlacementStats($stats, $blockData);
        $blocks[] = $blockData;
      }
    }
    catch (\Exception $e) {
      // Log error but continue.
    }

    return [
      'blocks' => $blocks,
      'stats' => $stats,
    ];
  }

  /**
   * Initializes the placement stats array.
   *
   * @return array<string, mixed>
   *   The initial stats structure.
   */
  private function initPlacementStats(): array {
    return [
      'total' => 0,
      'enabled' => 0,
      'disabled' => 0,
      'no_cache' => 0,
      'no_cache_acknowledged' => 0,
      'permanent_cache' => 0,
      'time_based_cache' => 0,
      'by_region' => [],
      'by_theme' => [],
      'by_plugin_type' => [],
    ];
  }

  /**
   * Extracts data from a single block entity.
   *
   * @param string $block_id
   *   The block entity ID.
   * @param \Drupal\block\BlockInterface $block
   *   The block entity.
   * @param array<int, string> $ignored_ids
   *   The block IDs allowed to have no cache.
   *
   * @return array<string, mixed>
   *   The extracted block data.
   */
  private function extractBlockData(string $block_id, BlockInterface $block, array $ignored_ids): array {
    $plugin_id = $block->getPluginId();
    $status = $block->status();
    $cache_info = $this->getBlockCacheInfo($block);
    $has_cache_issue = $status && $cache_info['max_age'] === 0;

    return [
      'id' => $block_id,
      'label' => (string) $block->label(),
      'plugin_id' => $plugin_id,
      'plugin_type' => $this->getPluginType($plugin_id),
      'region' => $block->getRegion(),
      'theme' => $block->getTheme(),
      'status' => $status,
      'weight' => $block->getWeight(),
      'cache_max_age' => $cache_info['max_age'],
      'cache_max_age_formatted' => $cache_info['max_age_formatted'],
      'cache_tags' => $cache_info['tags'],
      'cache_contexts' => $cache_info['contexts'],
      'has_cache_issue' => $has_cache_issue,
      'cache_issue_acknowledged' => $has_cache_issue && in_array($block_id, $ignored_ids, TRUE),
    ];
  }

  /**
   * Updates placement stats with data from a single block.
   *
   * @param array<string, mixed> &$stats
   *   The stats array to update (passed by reference).
   * @param array<string, mixed> $blockData
   *   The block data array.
   */
  private function updatePlacementStats(array &$stats, array $blockData): void {
    $stats['total']++;

    $region = $blockData['region'];
    $theme = $blockData['theme'];
    $pluginType = $blockData['plugin_type'];

    $stats['by_region'][$region] = ($stats['by_region'][$region] ?? 0) + 1;
    $stats['by_theme'][$theme] = ($stats['by_theme'][$theme] ?? 0) + 1;
    $stats['by_plugin_type'][$pluginType] = ($stats['by_plugin_type'][$pluginType] ?? 0) + 1;

    $stats[$blockData['status'] ? 'enabled' : 'disabled']++;
    $stats[$this->getCacheStatKey($blockData['cache_max_age'])]++;
    if ($blockData['cache_issue_acknowledged']) {
      $stats['no_cache_acknowledged']++;
    }
  }

  /**
   * Counts the uncached blocks that affect the score.
   *
   * @param array<string, mixed> $stats
   *   The placement stats.
   *
   * @return int
   *   The uncached blocks minus the ones listed in ignored_blocks.
   */
  private function countScoredNoCache(array $stats): int {
    return max(0, (int) ($stats['no_cache'] ?? 0) - (int) ($stats['no_cache_acknowledged'] ?? 0));
  }

  /**
   * Gets the stats key for a cache max-age value.
   *
   * @param int $maxAge
   *   The cache max-age value.
   *
   * @return string
   *   The stats array key.
   */
  private function getCacheStatKey(int $maxAge): string {
    return match (TRUE) {
      $maxAge === 0 => 'no_cache',
      $maxAge === Cache::PERMANENT => 'permanent_cache',
      default => 'time_based_cache',
    };
  }

  /**
   * Builds separate files for each section.
   *
   * @param array<string, mixed> $blockTypes
   *   Block types data.
   * @param array<string, mixed> $blockPlacements
   *   Block placements data.
   *
   * @return array<string, mixed>
   *   Array of file data keyed by file name.
   */
  protected function buildSectionFiles(array $blockTypes, array $blockPlacements): array {
    $files = [];
    $blocks = $blockPlacements['blocks'] ?? [];
    $stats = $blockPlacements['stats'] ?? [];

    // Cache issues section.
    $files['cache_issues'] = $this->buildCacheIssuesFile($blocks, $stats);

    // Disabled blocks section.
    $files['disabled_blocks'] = $this->buildDisabledBlocksFile($blocks, $stats);

    // Block types section (informational).
    $files['block_types'] = $this->buildBlockTypesFile($blockTypes);

    // Block inventory section (informational).
    $files['block_inventory'] = $this->buildBlockInventoryFile($blocks, $stats);

    return $files;
  }

  /**
   * Builds the cache issues file.
   *
   * @param array<int, array<string, mixed>> $blocks
   *   Array of block data.
   * @param array<string, int> $stats
   *   Statistics array.
   *
   * @return array<string, mixed>
   *   Cache issues file data.
   */
  protected function buildCacheIssuesFile(array $blocks, array $stats): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    foreach ($blocks as $block) {
      if (!$block['has_cache_issue']) {
        continue;
      }

      $item = $this->createResultItem(
        'warning',
        'BLOCK_NO_CACHE',
        $this->t('Block "@label" has no cache configured (max-age: 0).', [
          '@label' => $block['label'],
        ]),
        $this->buildBlockDetails($block, TRUE)
      );
      if ($block['cache_issue_acknowledged'] ?? FALSE) {
        $results[] = $this->acknowledgeResultItem($item, (string) $this->t('allowed to have no cache in the Blocks audit settings'));
        continue;
      }
      $results[] = $item;
      $warnings++;
    }

    $noCache = $this->countScoredNoCache($stats);
    $output = $this->createResult($results, $errors, $warnings, 0);
    $output['stats'] = [
      'total_enabled' => $stats['enabled'] ?? 0,
      'no_cache_count' => $noCache,
      'acknowledged_count' => (int) ($stats['no_cache_acknowledged'] ?? 0),
      'percentage' => $this->percentage($noCache, (int) ($stats['enabled'] ?? 0)),
    ];

    return $output;
  }

  /**
   * Builds the disabled blocks file.
   *
   * @param array<int, array<string, mixed>> $blocks
   *   Array of block data.
   * @param array<string, int> $stats
   *   Statistics array.
   *
   * @return array<string, mixed>
   *   Disabled blocks file data.
   */
  protected function buildDisabledBlocksFile(array $blocks, array $stats): array {
    $results = [];
    $warnings = 0;

    foreach ($blocks as $block) {
      if ($block['status']) {
        continue;
      }

      $results[] = $this->createResultItem(
        'warning',
        'BLOCK_DISABLED',
        $this->t('Block "@label" is disabled.', [
          '@label' => $block['label'],
        ]),
        $this->buildBlockDetails($block)
      );
      $warnings++;
    }

    $output = $this->createResult($results, 0, $warnings, 0);
    $output['stats'] = [
      'total' => $stats['total'] ?? 0,
      'disabled_count' => $stats['disabled'] ?? 0,
      'percentage' => $this->percentage((int) ($stats['disabled'] ?? 0), (int) ($stats['total'] ?? 0)),
    ];

    return $output;
  }

  /**
   * Builds the block types file.
   *
   * @param array<string, mixed> $blockTypesData
   *   Block types data.
   *
   * @return array<string, mixed>
   *   Block types file data.
   */
  protected function buildBlockTypesFile(array $blockTypesData): array {
    $results = [];

    if (!$blockTypesData['enabled']) {
      $results[] = $this->createResultItem(
        'info',
        'NO_BLOCK_CONTENT_MODULE',
        (string) $this->t('Block Content module is not enabled.'),
        []
      );

      $output = $this->createResult($results, 0, 0, 0);
      $output['block_content_enabled'] = FALSE;
      $output['types'] = [];
      return $output;
    }

    $types = $blockTypesData['types'] ?? [];

    foreach ($types as $type) {
      $results[] = $this->createResultItem(
        'info',
        'BLOCK_TYPE',
        $this->t('Block type: @label', ['@label' => $type['label']]),
        $type
      );
    }

    $output = $this->createResult($results, 0, 0, 0);
    $output['block_content_enabled'] = TRUE;
    $output['types'] = $types;
    $output['total_types'] = count($types);

    return $output;
  }

  /**
   * Builds the block inventory file.
   *
   * @param array<int, array<string, mixed>> $blocks
   *   Array of block data.
   * @param array<string, int> $stats
   *   Statistics array.
   *
   * @return array<string, mixed>
   *   Block inventory file data.
   */
  protected function buildBlockInventoryFile(array $blocks, array $stats): array {
    $output = $this->createResult([], 0, 0, 0);
    $output['blocks'] = $blocks;
    $output['stats'] = $stats;
    $output['totals'] = [
      'total' => $stats['total'] ?? 0,
      'enabled' => $stats['enabled'] ?? 0,
      'disabled' => $stats['disabled'] ?? 0,
      'no_cache' => $stats['no_cache'] ?? 0,
      'permanent_cache' => $stats['permanent_cache'] ?? 0,
      'time_based_cache' => $stats['time_based_cache'] ?? 0,
    ];

    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'cache_issues' => [
        'label' => $this->t('Cache Configuration'),
        'description' => $this->t('Enabled blocks with no cache configured (max-age: 0) impact performance.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['cache_issues'],
        'file_key' => 'cache_issues',
        'score_factor_key' => 'cache_issues',
      ],
      'disabled_blocks' => [
        'label' => $this->t('Disabled Blocks'),
        'description' => $this->t('Disabled blocks that may need cleanup or removal.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['disabled_blocks'],
        'file_key' => 'disabled_blocks',
        'score_factor_key' => 'disabled_blocks',
      ],
      'block_types' => [
        'label' => $this->t('Custom Block Types'),
        'description' => $this->t('Inventory of custom block types (Block Content module). Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'block_types',
        'score_factor_key' => NULL,
      ],
      'block_inventory' => [
        'label' => $this->t('Block Inventory'),
        'description' => $this->t('Complete inventory of all block placements by theme. Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'block_inventory',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * Builds the shared detail fields for a block result item.
   *
   * @param array<string, mixed> $block
   *   The block data.
   * @param bool $with_cache
   *   Whether to include the cache metadata keys.
   *
   * @return array<string, mixed>
   *   Details for createResultItem().
   */
  private function buildBlockDetails(array $block, bool $with_cache = FALSE): array {
    $details = [
      'id' => $block['id'],
      'label' => $block['label'],
      'plugin_id' => $block['plugin_id'],
      'plugin_type' => $block['plugin_type'],
      'region' => $block['region'],
      'theme' => $block['theme'],
    ];
    if ($with_cache) {
      $details['cache_contexts'] = $block['cache_contexts'];
      $details['cache_tags'] = $block['cache_tags'];
    }
    return $details;
  }

  /**
   * Calculates a percentage rounded to one decimal.
   *
   * @param int $part
   *   The numerator.
   * @param int $total
   *   The denominator.
   *
   * @return float|int
   *   The percentage, or 0 when the total is zero.
   */
  private function percentage(int $part, int $total): float|int {
    return $total > 0 ? round(($part / $total) * 100, 1) : 0;
  }

  /**
   * {@inheritdoc}
   *
   * @param string $check_id
   *   The check identifier.
   * @param array<string, mixed> $data
   *   The analysis data including '_files' and 'score'.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'cache_issues' => $this->buildCacheIssuesContent($files),
      'disabled_blocks' => $this->buildDisabledBlocksContent($files),
      'block_types' => $this->buildBlockTypesContent($files),
      'block_inventory' => $this->buildBlockInventoryContent($files),
      default => [],
    };
  }

  /**
   * Builds the cache issues section content.
   *
   * @param array<string, mixed> $files
   *   Array of file data keyed by file name.
   *
   * @return array<string, mixed>
   *   Render array for cache issues content.
   */
  protected function buildCacheIssuesContent(array $files): array {
    $cacheData = $files['cache_issues'] ?? [];
    $stats = $cacheData['stats'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $cacheData['results'] ?? [],
      (string) $this->t('All enabled blocks have cache configured. Total enabled: @total.', [
        '@total' => $stats['total_enabled'] ?? 0,
      ]),
      function (array $item, $ui): array {
        return $this->buildCacheIssueItem($item);
      }
    );
  }

  /**
   * Builds a single cache issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   *
   * @return array<string, mixed>
   *   The issue item array.
   */
  private function buildCacheIssueItem(array $item): array {
    $details = $item['details'] ?? [];

    return [
      'severity' => ($item['severity'] ?? 'warning') === 'info' ? NULL : 'warning',
      'code' => $item['code'] ?? 'BLOCK_NO_CACHE',
      'file' => $details['id'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $this->buildCacheIssueDescription($details),
      'tags' => ['performance', 'cache'],
    ];
  }

  /**
   * Builds the explanation for a cache issue.
   *
   * @param array<string, mixed> $details
   *   The block details.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildCacheIssueDescription(array $details): array {
    $contextsStr = !empty($details['cache_contexts'])
      ? implode(', ', $details['cache_contexts'])
      : (string) $this->t('none');

    $tags = $details['cache_tags'] ?? [];
    $tagsStr = !empty($tags)
      ? implode(', ', array_slice($tags, 0, 5))
      : (string) $this->t('none');
    if (count($tags) > 5) {
      $tagsStr .= '... (+' . (count($tags) - 5) . ')';
    }

    return $this->ui->explanation([
      'details' => [
        (string) $this->t('Theme:') => $details['theme'] ?? '',
        (string) $this->t('Region:') => $details['region'] ?? '',
        (string) $this->t('Plugin type:') => $details['plugin_type'] ?? '',
        (string) $this->t('Cache contexts:') => $contextsStr,
        (string) $this->t('Cache tags:') => $tagsStr,
      ],
      'problem' => $this->t('Blocks with max-age: 0 are rebuilt on every request, causing performance issues.'),
      [
        'label' => $this->t('Possible causes and solutions:'),
        'details' => [
          [
            'label' => $this->t('User-specific content:'),
            'value' => $this->t('If the block shows personalized content, consider using cache contexts like <code>user</code> or <code>session</code> instead of disabling cache entirely.'),
          ],
          [
            'label' => $this->t('Dynamic content:'),
            'value' => $this->t('Use appropriate cache tags to invalidate when content changes, rather than disabling cache.'),
          ],
          [
            'label' => $this->t('Views blocks:'),
            'value' => $this->t('Configure Views cache settings in the view display configuration.'),
          ],
          [
            'label' => $this->t('Custom blocks:'),
            'value' => $this->t("Implement proper cache metadata in the block plugin's <code>getCacheMaxAge()</code>, <code>getCacheContexts()</code>, and <code>getCacheTags()</code> methods."),
          ],
        ],
      ],
    ]);
  }

  /**
   * Builds the disabled blocks section content.
   *
   * @param array<string, mixed> $files
   *   Array of file data keyed by file name.
   *
   * @return array<string, mixed>
   *   Render array for disabled blocks content.
   */
  protected function buildDisabledBlocksContent(array $files): array {
    $disabledData = $files['disabled_blocks'] ?? [];
    $stats = $disabledData['stats'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $disabledData['results'] ?? [],
      (string) $this->t('No disabled blocks found. Total blocks: @total.', [
        '@total' => $stats['total'] ?? 0,
      ]),
      function (array $item, $ui): array {
        return $this->buildDisabledBlockIssueItem($item);
      }
    );
  }

  /**
   * Builds a single issue item for a disabled block.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function buildDisabledBlockIssueItem(array $item): array {
    $details = $item['details'] ?? [];

    return [
      'severity' => 'warning',
      'code' => $item['code'] ?? 'BLOCK_DISABLED',
      'file' => $details['id'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $this->buildDisabledBlockDescription($details),
      'tags' => ['cleanup', 'maintenance'],
    ];
  }

  /**
   * Builds the explanation for a disabled block issue.
   *
   * @param array<string, mixed> $details
   *   The block details array.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildDisabledBlockDescription(array $details): array {
    $theme = $details['theme'] ?? '';
    $region = $details['region'] ?? '';
    $pluginType = $details['plugin_type'] ?? '';

    return $this->ui->explanation([
      'details' => [
        (string) $this->t('Theme:') => $theme,
        (string) $this->t('Region:') => $region,
        (string) $this->t('Plugin type:') => $pluginType,
      ],
      'problem' => $this->t('Disabled blocks are still loaded in memory and processed by Drupal, consuming resources unnecessarily.'),
      'recommendation' => $this->t('Review and remove disabled blocks that are no longer needed.'),
      [
        'label' => $this->t('Solutions:'),
        'details' => [
          [
            'label' => $this->t('Delete (recommended):'),
            'value' => $this->t('Remove the block from the block layout if it is no longer needed. This frees memory and reduces processing overhead.'),
          ],
          [
            'label' => $this->t('Enable:'),
            'value' => $this->t('If the block should be visible, enable it and configure its visibility settings properly.'),
          ],
        ],
      ],
      'note' => $this->t('Keeping disabled blocks "just in case" is technical debt. Block configurations can be recreated or exported to configuration if needed later.'),
    ]);
  }

  /**
   * Builds the block types section content (informational table).
   *
   * @param array<string, mixed> $files
   *   Array of file data keyed by file name.
   *
   * @return array<string, mixed>
   *   Render array for block types content.
   */
  protected function buildBlockTypesContent(array $files): array {
    $typesData = $files['block_types'] ?? [];

    if (!($typesData['block_content_enabled'] ?? FALSE)) {
      return $this->buildInfoContainer(
        (string) $this->t('Block Content module is not enabled. Enable it to create custom block types with fields.')
      );
    }

    $types = $typesData['types'] ?? [];

    if (empty($types)) {
      return $this->buildInfoContainer(
        (string) $this->t('No custom block types defined.')
      );
    }

    return $this->buildBlockTypesTable($types);
  }

  /**
   * Builds an informational container with a message.
   *
   * @param string $message
   *   The message to display.
   *
   * @return array<string, mixed>
   *   Render array for the informational container.
   */
  private function buildInfoContainer(string $message): array {
    return [
      '#type' => 'container',
      'info' => $this->buildInventoryInfoNotice(),
      'message' => $this->ui->message($message, 'info'),
    ];
  }

  /**
   * Builds the block types table with data.
   *
   * @param array<int, array<string, mixed>> $types
   *   Array of block type data.
   *
   * @return array<string, mixed>
   *   Render array for the block types table.
   */
  private function buildBlockTypesTable(array $types): array {
    $headers = [
      $this->ui->header((string) $this->t('Label')),
      $this->ui->header((string) $this->t('Machine Name')),
      $this->ui->header((string) $this->t('Description')),
      $this->ui->header((string) $this->t('Blocks'), 'center'),
    ];

    $rows = [];
    foreach ($types as $type) {
      $rows[] = $this->buildBlockTypeRow($type);
    }

    return [
      '#type' => 'container',
      'info' => $this->buildInventoryInfoNotice(),
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('@count custom block type(s) defined.', ['@count' => count($types)]),
      ],
      'table' => $this->ui->table($headers, $rows, [
        'empty' => (string) $this->t('No block types found.'),
      ]),
    ];
  }

  /**
   * Builds a single row for the block types table.
   *
   * @param array<string, mixed> $type
   *   Block type data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildBlockTypeRow(array $type): array {
    return $this->ui->row([
      $this->ui->cell(Html::escape((string) ($type['label'] ?? ''))),
      $this->ui->cell('<code>' . htmlspecialchars($type['id'] ?? '') . '</code>'),
      $this->ui->cell(Html::escape((string) ($type['description'] ?? '-'))),
      $this->ui->cell((string) ($type['block_count'] ?? 0), ['align' => 'center']),
    ]);
  }

  /**
   * Builds the block inventory section content (informational table).
   *
   * @param array<string, mixed> $files
   *   Array of file data keyed by file name.
   *
   * @return array<string, mixed>
   *   Render array for block inventory content.
   */
  protected function buildBlockInventoryContent(array $files): array {
    $inventoryData = $files['block_inventory'] ?? [];
    $blocks = $inventoryData['blocks'] ?? [];
    $totals = $inventoryData['totals'] ?? [];

    if (empty($blocks)) {
      return $this->buildEmptyInventoryContent();
    }

    $summaryText = $this->buildInventorySummaryText($totals);
    $blocksByTheme = $this->groupBlocksByTheme($blocks);

    $content = [
      '#type' => 'container',
      'info' => $this->buildInventoryInfoNotice(),
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $summaryText,
      ],
    ];

    return $this->buildInventoryTables(
      $content,
      $blocksByTheme
    );
  }

  /**
   * Builds the empty state content for block inventory.
   *
   * @return array<string, mixed>
   *   Render array for the empty inventory state.
   */
  private function buildEmptyInventoryContent(): array {
    return [
      '#type' => 'container',
      'info' => $this->buildInventoryInfoNotice(),
      'message' => $this->ui->message(
        (string) $this->t(
          'No blocks configured in block layout.'
        ),
        'info'
      ),
    ];
  }

  /**
   * Builds the informational notice element for inventory.
   *
   * @return array<string, mixed>
   *   Render array for the info notice paragraph.
   */
  private function buildInventoryInfoNotice(): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['audit-info-text']],
      '#value' => '<em>' . $this->t(
        'This section is informational only and does not affect the audit score.'
      ) . '</em>',
    ];
  }

  /**
   * Builds the summary text for the block inventory.
   *
   * @param array<string, int> $totals
   *   The totals array with block count statistics.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The formatted summary text.
   */
  private function buildInventorySummaryText(
    array $totals,
  ): TranslatableMarkup {
    return $this->t(
      'Total: @total blocks (Enabled: @enabled, Disabled: @disabled). Cache: @permanent permanent, @timed time-based, @nocache no cache.',
      [
        '@total' => $totals['total'] ?? 0,
        '@enabled' => $totals['enabled'] ?? 0,
        '@disabled' => $totals['disabled'] ?? 0,
        '@permanent' => $totals['permanent_cache'] ?? 0,
        '@timed' => $totals['time_based_cache'] ?? 0,
        '@nocache' => $totals['no_cache'] ?? 0,
      ]
    );
  }

  /**
   * Groups blocks by their theme.
   *
   * @param array<int, array<string, mixed>> $blocks
   *   Array of block data.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Blocks grouped by theme machine name.
   */
  private function groupBlocksByTheme(array $blocks): array {
    $blocksByTheme = [];
    foreach ($blocks as $block) {
      $theme = $block['theme'] ?? 'unknown';
      $blocksByTheme[$theme][] = $block;
    }
    return $blocksByTheme;
  }

  /**
   * Builds theme tables and appends them to the content.
   *
   * @param array<string, mixed> $content
   *   The existing content render array.
   * @param array<string, array<int, array<string, mixed>>> $blocksByTheme
   *   Blocks grouped by theme machine name.
   *
   * @return array<string, mixed>
   *   The content render array with theme tables added.
   */
  private function buildInventoryTables(
    array $content,
    array $blocksByTheme,
  ): array {
    foreach ($blocksByTheme as $theme => $themeBlocks) {
      $content['theme_' . $theme] = $this->buildThemeBlocksTable(
        $theme,
        $themeBlocks
      );
    }
    return $content;
  }

  /**
   * Builds a table of blocks for a single theme.
   *
   * @param string $theme
   *   The theme machine name.
   * @param array<int, array<string, mixed>> $themeBlocks
   *   Array of block data for this theme.
   *
   * @return array<string, mixed>
   *   Render array for the theme blocks table.
   */
  private function buildThemeBlocksTable(string $theme, array $themeBlocks): array {
    $headers = [
      $this->ui->header((string) $this->t('Block')),
      $this->ui->header((string) $this->t('Region')),
      $this->ui->header((string) $this->t('Type')),
      $this->ui->header((string) $this->t('Status'), 'center'),
      $this->ui->header((string) $this->t('Cache'), 'center'),
    ];

    $rows = [];
    foreach ($themeBlocks as $block) {
      $rows[] = $this->buildBlockInventoryRow($block);
    }

    return $this->ui->table($headers, $rows, [
      'caption' => $this->t('Theme: @theme (@count blocks)', [
        '@theme' => $theme,
        '@count' => count($themeBlocks),
      ]),
      'empty' => (string) $this->t('No blocks found.'),
    ]);
  }

  /**
   * Builds a single row for the block inventory table.
   *
   * @param array<string, mixed> $block
   *   Block data array.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildBlockInventoryRow(array $block): array {
    $status = $block['status'] ?? FALSE;
    $maxAge = $block['cache_max_age'] ?? -1;
    $rowSeverity = $this->getRowSeverity($status, $maxAge);

    return $this->ui->row(
      $this->buildBlockInventoryCells($block, $status, $maxAge),
      $rowSeverity
    );
  }

  /**
   * Builds the cells for a block inventory row.
   *
   * @param array<string, mixed> $block
   *   Block data array.
   * @param bool $status
   *   Whether the block is enabled.
   * @param int $maxAge
   *   The cache max-age value.
   *
   * @return array<int, mixed>
   *   Array of cell render arrays.
   */
  private function buildBlockInventoryCells(array $block, bool $status, int $maxAge): array {
    $statusIcon = $status ? $this->ui->icon('check') : $this->ui->icon('cross');
    $statusClass = $status ? 'success' : 'warning';

    return [
      $this->ui->itemName((string) ($block['label'] ?? ''), (string) ($block['id'] ?? '')),
      $this->ui->cell(Html::escape((string) ($block['region'] ?? ''))),
      $this->ui->cell(Html::escape((string) ($block['plugin_type'] ?? ''))),
      $this->ui->cell($statusIcon, ['align' => 'center', 'status' => $statusClass]),
      $this->ui->cell(
        Html::escape((string) ($block['cache_max_age_formatted'] ?? $this->t('Unknown'))),
        ['align' => 'center', 'status' => $this->getCacheStatusClass($maxAge)]
      ),
    ];
  }

  /**
   * Determines the row severity based on block status and cache.
   *
   * @param bool $status
   *   Whether the block is enabled.
   * @param int $maxAge
   *   The cache max-age value.
   *
   * @return string|null
   *   The severity string or NULL if no issue.
   */
  private function getRowSeverity(bool $status, int $maxAge): ?string {
    if (!$status || $maxAge === 0) {
      return 'warning';
    }
    return NULL;
  }

  /**
   * Gets the CSS status class for a cache max-age value.
   *
   * @param int $maxAge
   *   The cache max-age value.
   *
   * @return string
   *   The status class: 'success', 'warning', or 'notice'.
   */
  private function getCacheStatusClass(int $maxAge): string {
    if ($maxAge === 0) {
      return 'warning';
    }
    if ($maxAge < 0) {
      return 'notice';
    }
    return 'success';
  }

  /**
   * Gets cache information for a block.
   *
   * @param \Drupal\block\BlockInterface $block
   *   The block entity.
   *
   * @return array<string, mixed>
   *   Cache information with max_age, tags, and contexts.
   */
  protected function getBlockCacheInfo(BlockInterface $block): array {
    $cache_info = [
      'max_age' => Cache::PERMANENT,
      'max_age_formatted' => (string) $this->t('Permanent'),
      'tags' => [],
      'contexts' => [],
    ];

    try {
      // Start with the block entity's cache metadata.
      $cache_metadata = CacheableMetadata::createFromObject($block);

      // Get the block plugin.
      $plugin = $block->getPlugin();

      // Add cache metadata from the plugin itself.
      $plugin_cache = new CacheableMetadata();
      $plugin_cache->setCacheContexts($plugin->getCacheContexts());
      $plugin_cache->setCacheTags($plugin->getCacheTags());
      $plugin_cache->setCacheMaxAge($plugin->getCacheMaxAge());
      $cache_metadata = $cache_metadata->merge($plugin_cache);

      // Try to build the block to get full cache metadata including content.
      try {
        $view_builder = $this->entityTypeManager->getViewBuilder('block');
        $build = $view_builder->view($block);

        if (isset($build['#cache'])) {
          $render_cache = new CacheableMetadata();
          if (isset($build['#cache']['contexts'])) {
            $render_cache->setCacheContexts($build['#cache']['contexts']);
          }
          if (isset($build['#cache']['tags'])) {
            $render_cache->setCacheTags($build['#cache']['tags']);
          }
          if (isset($build['#cache']['max-age'])) {
            $render_cache->setCacheMaxAge($build['#cache']['max-age']);
          }
          $cache_metadata = $cache_metadata->merge($render_cache);
        }

        if (isset($build['content']) && is_array($build['content'])) {
          $content_cache = $this->extractCacheMetadataFromRenderArray($build['content']);
          $cache_metadata = $cache_metadata->merge($content_cache);
        }
      }
      catch (\Exception $e) {
        // View builder may fail for some blocks, that's okay.
      }

      $cache_info['contexts'] = $cache_metadata->getCacheContexts();
      $cache_info['tags'] = $cache_metadata->getCacheTags();
      $cache_info['max_age'] = $cache_metadata->getCacheMaxAge();
      $cache_info['max_age_formatted'] = $this->formatMaxAge($cache_metadata->getCacheMaxAge());
    }
    catch (\Exception $e) {
      $cache_info['max_age'] = -1;
      $cache_info['max_age_formatted'] = (string) $this->t('Unknown');
    }

    return $cache_info;
  }

  /**
   * Extracts cache metadata from a render array recursively.
   *
   * @param array<string, mixed> $build
   *   The render array.
   *
   * @return \Drupal\Core\Cache\CacheableMetadata
   *   The extracted cache metadata.
   */
  protected function extractCacheMetadataFromRenderArray(array $build): CacheableMetadata {
    $cache_metadata = new CacheableMetadata();

    if (isset($build['#cache'])) {
      if (isset($build['#cache']['contexts'])) {
        $cache_metadata->addCacheContexts($build['#cache']['contexts']);
      }
      if (isset($build['#cache']['tags'])) {
        $cache_metadata->addCacheTags($build['#cache']['tags']);
      }
      if (isset($build['#cache']['max-age'])) {
        $cache_metadata->mergeCacheMaxAge($build['#cache']['max-age']);
      }
    }

    foreach ($build as $key => $value) {
      if (is_array($value) && !str_starts_with($key, '#')) {
        $child_cache = $this->extractCacheMetadataFromRenderArray($value);
        $cache_metadata = $cache_metadata->merge($child_cache);
      }
    }

    return $cache_metadata;
  }

  /**
   * Formats max-age value for display.
   *
   * @param int $max_age
   *   The max-age value.
   *
   * @return string
   *   Formatted max-age string.
   */
  protected function formatMaxAge(int $max_age): string {
    if ($max_age === Cache::PERMANENT) {
      return (string) $this->t('Permanent');
    }

    if ($max_age === 0) {
      return (string) $this->t('No cache (0)');
    }

    if ($max_age < 0) {
      return (string) $this->t('Unknown');
    }

    if ($max_age < 60) {
      return $this->plainText($this->t('@sec seconds', ['@sec' => $max_age]));
    }

    if ($max_age < 3600) {
      $minutes = floor($max_age / 60);
      return $this->plainText($this->t('@min minutes', ['@min' => $minutes]));
    }

    if ($max_age < 86400) {
      $hours = floor($max_age / 3600);
      return $this->plainText($this->t('@hours hours', ['@hours' => $hours]));
    }

    $days = floor($max_age / 86400);
    return $this->plainText($this->t('@days days', ['@days' => $days]));
  }

  /**
   * Gets the plugin type from plugin ID.
   *
   * @param string $plugin_id
   *   The plugin ID.
   *
   * @return string
   *   The plugin type.
   */
  protected function getPluginType(string $plugin_id): string {
    if (str_starts_with($plugin_id, 'block_content:')) {
      return 'block_content';
    }

    if (str_starts_with($plugin_id, 'views_block:')) {
      return 'views_block';
    }

    if (str_starts_with($plugin_id, 'system_')) {
      return 'system';
    }

    if (str_starts_with($plugin_id, 'field_block:')) {
      return 'field_block';
    }

    if (str_starts_with($plugin_id, 'extra_field_block:')) {
      return 'extra_field_block';
    }

    if (str_starts_with($plugin_id, 'inline_block:')) {
      return 'inline_block';
    }

    return 'plugin';
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $blockPlacements
   *   Block placements data.
   *
   * @return array<string, mixed>
   *   The scores.
   */
  protected function calculateScores(array $blockPlacements): array {
    $stats = $blockPlacements['stats'] ?? [];
    $total = $stats['total'] ?? 0;
    $enabled = $stats['enabled'] ?? 0;
    $disabled = $stats['disabled'] ?? 0;
    $no_cache = $this->countScoredNoCache($stats);

    // Cache issues score.
    $cacheScore = $this->calculateCacheScore($enabled, $no_cache);
    $cacheDescription = $no_cache > 0
      ? $this->plainText($this->t('@count enabled blocks have no cache configured', ['@count' => $no_cache]))
      : (string) $this->t('All enabled blocks have cache configured');

    // Disabled blocks score.
    $disabledScore = $this->calculateDisabledScore($total, $disabled);
    $disabledDescription = $disabled > 0
      ? $this->plainText($this->t('@count blocks are disabled and may need cleanup', ['@count' => $disabled]))
      : (string) $this->t('No disabled blocks found');

    return [
      'factors' => [
        'cache_issues' => [
          'score' => $cacheScore,
          'weight' => self::SCORE_WEIGHTS['cache_issues'],
          'label' => (string) $this->t('Cache Configuration'),
          'description' => $cacheDescription,
        ],
        'disabled_blocks' => [
          'score' => $disabledScore,
          'weight' => self::SCORE_WEIGHTS['disabled_blocks'],
          'label' => (string) $this->t('Block Cleanup'),
          'description' => $disabledDescription,
        ],
      ],
    ];
  }

  /**
   * Calculates cache configuration score.
   */
  protected function calculateCacheScore(int $enabled, int $noCache): int {
    if ($enabled === 0) {
      return 100;
    }

    $percentage = ($noCache / $enabled) * 100;
    return max(0, 100 - (int) ($percentage * 1.5));
  }

  /**
   * Calculates disabled blocks score.
   *
   * Each disabled block reduces the score. Disabled blocks consume memory
   * and should be removed if not needed.
   */
  protected function calculateDisabledScore(int $total, int $disabled): int {
    if ($total === 0 || $disabled === 0) {
      return 100;
    }

    // Each disabled block reduces score by 10 points.
    // Max penalty is 60 points (6+ disabled blocks = 40 score minimum).
    return max(40, 100 - ($disabled * 10));
  }

}
