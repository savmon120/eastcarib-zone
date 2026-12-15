<?php

declare(strict_types=1);

namespace Drupal\audit\Controller;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for displaying audit results.
 *
 * Regenerates analysis on each detail page request (no caching).
 * Uses component-based UI for consistent rendering.
 */
final class AuditResultsController extends ControllerBase implements TrustedCallbackInterface {

  /**
   * Constructs an AuditResultsController.
   *
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The plugin manager.
   * @param \Drupal\audit\Service\AuditRunner $runner
   *   The audit runner service.
   * @param \Drupal\audit\Service\AuditComponentBuilder $componentBuilder
   *   The component builder service.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The score storage service.
   */
  public function __construct(
    protected readonly AuditAnalyzerPluginManager $pluginManager,
    protected readonly AuditRunner $runner,
    protected readonly AuditComponentBuilder $componentBuilder,
    protected readonly DateFormatterInterface $dateFormatter,
    protected readonly AuditScoreStorage $scoreStorage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('plugin.manager.audit_analyzer'),
      $container->get('audit.runner'),
      $container->get('audit.component_builder'),
      $container->get('date.formatter'),
      $container->get('audit.score_storage'),
    );
  }

  /**
   * Displays a list of all available audit analyzers with their status.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function list(): array {
    $build = [];

    // Show DruScan banner if integration is not enabled.
    $druscan_banner = $this->buildDruscanBanner();
    if ($druscan_banner) {
      $build['druscan_banner'] = $druscan_banner;
    }

    $definitions = $this->pluginManager->getDefinitions();

    if (empty($definitions)) {
      $build['empty'] = [
        '#markup' => '<p>' . $this->t('No audit analyzers are available. Enable audit submodules to add analyzers.') . '</p>',
      ];
      return $build;
    }

    // Get all stored scores for the list view.
    $stored_scores = $this->runner->getAllStoredScores();

    $header = [
      'analyzer' => $this->t('Audit type'),
      'status' => $this->t('Status'),
      'summary' => $this->t('Summary'),
      'last_run' => $this->t('Last run'),
      'operations' => '',
    ];

    $rows = [];

    // Sort definitions alphabetically by display title (menu_title or label).
    uasort($definitions, function (array $a, array $b): int {
      $title_a = (string) ($a['menu_title'] ?? $a['label'] ?? '');
      $title_b = (string) ($b['menu_title'] ?? $b['label'] ?? '');
      return strnatcasecmp($title_a, $title_b);
    });

    foreach ($definitions as $id => $definition) {
      $score_data = $stored_scores[$id] ?? NULL;
      // Use menu_title for display, fallback to label if not set.
      $title = $definition['menu_title'] ?? $definition['label'] ?? $id;

      $rows[$id] = [
        'analyzer' => [
          'data' => $this->buildAnalyzerCell($title, $definition['description'] ?? '', $score_data),
        ],
        'status' => ['data' => $this->buildStatusCell($score_data)],
        'summary' => ['data' => $this->buildSummaryText($score_data)],
        'last_run' => $this->buildLastRunText($score_data),
        'operations' => ['data' => $this->buildOperations($id)],
      ];
    }

    $build['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-list-actions']],
      '#weight' => -10,
    ];

    // Get stored project score.
    $project_score_data = $this->scoreStorage->getProjectScore();
    if ($project_score_data !== NULL && isset($project_score_data['score'])) {
      $build['actions']['project_score'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['audit-project-score']],
        'label' => [
          '#markup' => '<span class="audit-project-score-label">' . $this->t('Project Score:') . '</span>',
        ],
        'score' => $this->componentBuilder->score($project_score_data['score'], '', 'medium'),
      ];
    }

    $build['actions']['run_all'] = [
      '#type' => 'link',
      '#title' => $this->t('Run all audits'),
      '#url' => Url::fromRoute('audit.run_all'),
      '#attributes' => [
        'class' => ['button', 'button--primary'],
      ],
    ];

    $build['analyzers'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No audit analyzers available.'),
      '#attributes' => ['class' => ['audit-analyzers-table']],
    ];

    $build['#attached']['library'][] = 'audit/admin';

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return [
      'runAnalyzerBatch',
      'batchFinished',
    ];
  }

  /**
   * Starts the batch process to run all audits.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   A redirect response.
   */
  public function runAll(): RedirectResponse {
    $definitions = $this->pluginManager->getDefinitions();

    $batch_builder = (new BatchBuilder())
      ->setTitle($this->t('Running all audits'))
      ->setFinishCallback([static::class, 'batchFinished'])
      ->setProgressMessage($this->t('Processing @current of @total audits.'));

    foreach ($definitions as $id => $definition) {
      $label = (string) ($definition['menu_title'] ?? $definition['label'] ?? $id);
      $batch_builder->addOperation([static::class, 'runAnalyzerBatch'], [$id, $label]);
    }

    batch_set($batch_builder->toArray());

    $response = batch_process(Url::fromRoute('audit.reports'));
    assert($response instanceof RedirectResponse);
    return $response;
  }

  /**
   * Batch operation callback to run a single analyzer.
   *
   * This method must be static because the Drupal batch API serializes
   * callbacks and cannot serialize object instances with injected services.
   * The \Drupal::service() call is therefore the correct pattern for batch
   * operation callbacks. See core's DbUpdateController for the same pattern.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param string $label
   *   The analyzer label for display.
   * @param array<string, mixed> $context
   *   The batch context, passed by reference.
   */
  public static function runAnalyzerBatch(string $analyzer_id, string $label, array &$context): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer($analyzer_id, TRUE);

    $context['results'][] = [
      'id' => $analyzer_id,
      'label' => $label,
      'success' => $result !== NULL,
    ];

    $context['message'] = t('Running audit: @label', ['@label' => $label]);
  }

  /**
   * Batch finished callback.
   *
   * This method must be static because the Drupal batch API serializes
   * callbacks and cannot serialize object instances with injected services.
   * The \Drupal::messenger() call is therefore the correct pattern for batch
   * finished callbacks. See core's DbUpdateController::batchFinished().
   *
   * @param bool $success
   *   Whether the batch completed successfully.
   * @param array<int, array<string, mixed>> $results
   *   The results from each operation.
   * @param array<int, mixed> $operations
   *   Any unprocessed operations.
   */
  public static function batchFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::service('messenger');

    if ($success) {
      $successful = array_filter($results, fn(array $r): bool => $r['success']);
      $failed = array_filter($results, fn(array $r): bool => !$r['success']);

      // Recalculate the project score once after all analyzers completed.
      if (!empty($successful)) {
        /** @var \Drupal\audit\Service\AuditScoreStorage $scoreStorage */
        $scoreStorage = \Drupal::service('audit.score_storage');
        $scoreStorage->calculateAndSaveProjectScore();
      }

      $messenger->addStatus(t('Successfully completed @count audits.', [
        '@count' => count($successful),
      ]));

      if (!empty($failed)) {
        $failed_labels = array_map(fn(array $r): string => $r['label'], $failed);
        $messenger->addWarning(t('Failed audits: @labels', [
          '@labels' => implode(', ', $failed_labels),
        ]));
      }
    }
    else {
      $messenger->addError(t('An error occurred while running the audits.'));
    }
  }

  /**
   * Builds the analyzer cell with title, description, and factor scores.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The analyzer title.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   The analyzer description.
   * @param array<string, mixed>|null $score_data
   *   The stored score data, or NULL if never run.
   *
   * @return array<string, mixed>
   *   A render array for the analyzer cell.
   */
  protected function buildAnalyzerCell(string|TranslatableMarkup $title, string|TranslatableMarkup $description, ?array $score_data): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-analyzer-cell']],
    ];

    $build['info'] = [
      '#type' => 'inline_template',
      '#template' => '<strong>{{ label }}</strong>{% if description %}<br><small class="description">{{ description }}</small>{% endif %}',
      '#context' => [
        'label' => $title,
        'description' => $description,
      ],
    ];

    $scores = $this->buildScoresCell($score_data);
    if (!isset($scores['#markup'])) {
      $build['scores'] = $scores;
    }

    return $build;
  }

  /**
   * Builds the DruScan promotional banner when integration is disabled.
   *
   * @return array<string, mixed>|null
   *   A render array for the banner, or NULL if DruScan is enabled.
   */
  protected function buildDruscanBanner(): ?array {
    $druscan_enabled = (bool) $this->config('audit.settings')
      ->get('druscan.enabled');

    if ($druscan_enabled) {
      return NULL;
    }

    return [
      '#theme' => 'audit_druscan_banner',
      '#settings_url' => Url::fromRoute('audit.settings')->toString(),
      '#druscan_url' => 'https://druscan.com',
      '#weight' => -200,
    ];
  }

  /**
   * Builds summary text from stored score data.
   *
   * @param array<string, mixed>|null $score_data
   *   The stored score data, or NULL if never run.
   *
   * @return array<string, mixed>
   *   A render array for the summary text.
   */
  protected function buildSummaryText(?array $score_data): array {
    if ($score_data === NULL) {
      return [
        '#type' => 'inline_template',
        '#template' => '<em class="audit-no-data">{{ message }}</em>',
        '#context' => ['message' => $this->t('No report has been generated for this audit.')],
      ];
    }

    $counts = [
      'errors' => $score_data['errors'] ?? 0,
      'warnings' => $score_data['warnings'] ?? 0,
      'notices' => $score_data['notices'] ?? 0,
    ];

    if ($counts['errors'] === 0 && $counts['warnings'] === 0 && $counts['notices'] === 0) {
      return [
        '#type' => 'inline_template',
        '#template' => '<span class="audit-summary-badge audit-summary-badge--ok">{{ label }}</span>',
        '#context' => ['label' => $this->t('No issues')],
      ];
    }

    return $this->buildSummaryBadges($counts);
  }

  /**
   * Builds stacked summary badges for issue counts.
   *
   * @param array<string, int> $counts
   *   Array with 'errors', 'warnings', 'notices' counts.
   *
   * @return array<string, mixed>
   *   A render array with badge elements.
   */
  private function buildSummaryBadges(array $counts): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-summary-stack']],
    ];

    $badge_config = [
      'errors' => ['variant' => 'error', 'singular' => '1 error', 'plural' => '@count errors'],
      'warnings' => ['variant' => 'warning', 'singular' => '1 warning', 'plural' => '@count warnings'],
      'notices' => ['variant' => 'notice', 'singular' => '1 notice', 'plural' => '@count notices'],
    ];

    foreach ($badge_config as $key => $config) {
      if ($counts[$key] > 0) {
        $build[$key] = [
          '#type' => 'inline_template',
          '#template' => '<span class="audit-summary-badge audit-summary-badge--' . $config['variant'] . '">{{ label }}</span>',
          '#context' => ['label' => $this->formatPlural($counts[$key], $config['singular'], $config['plural'])],
        ];
      }
    }

    return $build;
  }

  /**
   * Builds the last run text.
   *
   * @param array<string, mixed>|null $score_data
   *   The stored score data, or NULL if never run.
   *
   * @return string
   *   The formatted last run date or '-'.
   */
  protected function buildLastRunText(?array $score_data): string {
    if ($score_data === NULL || empty($score_data['timestamp'])) {
      return '-';
    }

    return $this->dateFormatter->format($score_data['timestamp'], 'custom', 'd/m/Y - H:i');
  }

  /**
   * Builds operation links for an analyzer.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   *
   * @return array<string, mixed>
   *   A render array for the operations.
   */
  protected function buildOperations(string $analyzer_id): array {
    return [
      '#type' => 'operations',
      '#links' => [
        'view' => [
          'title' => $this->t('Run & View'),
          'url' => Url::fromRoute('audit.reports.detail', ['analyzer_id' => $analyzer_id]),
        ],
      ],
    ];
  }

  /**
   * Builds the status cell with total score for an analyzer.
   *
   * @param array<string, mixed>|null $score_data
   *   The stored score data, or NULL if never run.
   *
   * @return array<string, mixed>
   *   A render array for the status cell.
   */
  protected function buildStatusCell(?array $score_data): array {
    if ($score_data === NULL) {
      return [
        '#markup' => '<span class="audit-no-scores">-</span>',
      ];
    }

    $total_score = $score_data['total_score'] ?? NULL;
    if ($total_score === NULL) {
      return [
        '#markup' => '<span class="audit-no-scores">-</span>',
      ];
    }

    return $this->componentBuilder->score($total_score, '', 'small');
  }

  /**
   * Builds the scores cell with mini score circles for all factors.
   *
   * @param array<string, mixed>|null $score_data
   *   The stored score data, or NULL if never run.
   *
   * @return array<string, mixed>
   *   A render array for the scores cell.
   */
  protected function buildScoresCell(?array $score_data): array {
    if ($score_data === NULL) {
      return [
        '#markup' => '<span class="audit-no-scores">-</span>',
      ];
    }

    $factors = $score_data['factors'] ?? [];
    if (empty($factors)) {
      return [
        '#markup' => '<span class="audit-no-scores">-</span>',
      ];
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-scores-list']],
    ];

    foreach ($factors as $factor_id => $factor) {
      $score = $factor['score'] ?? 0;
      $label = $factor['label'] ?? $factor_id;

      $build[$factor_id] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['audit-score-item'],
          'title' => $label . ': ' . ($factor['description'] ?? ''),
        ],
        'circle' => $this->componentBuilder->score($score, '', 'mini'),
      ];
    }

    return $build;
  }

  /**
   * Displays detailed results for a specific analyzer.
   *
   * Regenerates the analysis on each request (no caching).
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function detail(string $analyzer_id): array {
    $build = [];

    // Show DruScan banner if integration is not enabled.
    $druscan_banner = $this->buildDruscanBanner();
    if ($druscan_banner) {
      $build['druscan_banner'] = $druscan_banner;
    }

    $definitions = $this->pluginManager->getDefinitions();
    if (!isset($definitions[$analyzer_id])) {
      throw new NotFoundHttpException();
    }

    $definition = $definitions[$analyzer_id];

    // Run the analyzer fresh on each request.
    $results = $this->runner->runAnalyzer($analyzer_id, TRUE);

    // Recalculate the project score after running a single analyzer,
    // so the list page shows an up-to-date overall score.
    if ($results !== NULL) {
      $this->scoreStorage->calculateAndSaveProjectScore();
    }

    // Build the header section.
    $build['header'] = $this->buildDetailHeader($definition, $results);

    if ($results === NULL) {
      $build['error'] = $this->componentBuilder->message(
        (string) $this->t('The audit could not be executed. Check the logs for more information.'),
        'error'
      );
    }
    else {
      // Check for requirements warnings.
      if (!empty($results['metadata']['requirements_warnings'])) {
        $warnings_build = [];
        foreach ($results['metadata']['requirements_warnings'] as $idx => $warning) {
          $warnings_build['warning_' . $idx] = $this->componentBuilder->message((string) $warning, 'warning');
        }
        $build['requirements_warning'] = $warnings_build;
      }

      // Build analyzer-specific detailed results.
      $build['detailed_results'] = $this->buildAnalyzerDetailedResults($analyzer_id, $results);
    }

    $build['#attached']['library'][] = 'audit/admin';

    // Disable caching for this page.
    $build['#cache'] = [
      'max-age' => 0,
    ];

    return $build;
  }

  /**
   * Builds the detail page header with description and timestamp.
   *
   * @param array<string, mixed> $definition
   *   The analyzer plugin definition.
   * @param array<string, mixed>|null $results
   *   The analysis results, or NULL if failed.
   *
   * @return array<string, mixed>
   *   A render array for the header.
   */
  protected function buildDetailHeader(array $definition, ?array $results): array {
    $header = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-detail-header']],
      '#weight' => -10,
    ];

    if ($results !== NULL && !empty($results['metadata']['timestamp'])) {
      $timestamp = strtotime($results['metadata']['timestamp']);
      $formatted_date = $timestamp ? $this->dateFormatter->format($timestamp, 'custom', 'd/m/Y - H:i:s') : $results['metadata']['timestamp'];

      $header['last_run'] = [
        '#markup' => '<p class="audit-last-run"><strong>' . $this->t('Generated:') . '</strong> ' . $formatted_date . '</p>',
      ];
    }

    if (!empty($definition['description'])) {
      $header['description'] = [
        '#markup' => '<p class="audit-description">' . $definition['description'] . '</p>',
      ];
    }

    return $header;
  }

  /**
   * Builds the analyzer-specific detailed results.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   A render array for the detailed results.
   */
  protected function buildAnalyzerDetailedResults(string $analyzer_id, array $data): array {
    try {
      /** @var \Drupal\audit\AuditAnalyzerInterface $plugin */
      $plugin = $this->pluginManager->createInstance($analyzer_id);
      return $plugin->buildDetailedResults($data);
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Returns the title for the detail page.
   *
   * @param string $analyzer_id
   *   The analyzer plugin ID.
   *
   * @return string
   *   The page title.
   */
  public function detailTitle(string $analyzer_id): string {
    $definitions = $this->pluginManager->getDefinitions();
    if (isset($definitions[$analyzer_id])) {
      return (string) ($definitions[$analyzer_id]['label'] ?? $analyzer_id);
    }
    return $analyzer_id;
  }

}
