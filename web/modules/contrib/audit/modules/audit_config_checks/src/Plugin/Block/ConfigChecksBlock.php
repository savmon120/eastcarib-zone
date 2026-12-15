<?php

declare(strict_types=1);

namespace Drupal\audit_config_checks\Plugin\Block;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Compact indicator with the score and issue counters of the config checks.
 *
 * Renders the report's own score circle and error/warning counter pills —
 * nothing else — and links to the analyzer's detail page for users who may
 * see audit results. Inside the core Navigation sidebar the pills hide
 * while the bar is collapsed, leaving just the circle. It is safe to place
 * on front-end pages because the underlying run only reads configuration
 * and bubbles the cache tags of everything it inspected.
 */
#[Block(
  id: 'audit_config_checks_summary',
  admin_label: new TranslatableMarkup('Audit: configuration checks'),
  category: new TranslatableMarkup('Audit'),
)]
class ConfigChecksBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a ConfigChecksBlock.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\audit_config_checks\Service\ConfigChecksRunner $runner
   *   The configuration checks runner.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The audit UI component builder.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ConfigChecksRunner $runner,
    protected AuditComponentBuilder $ui,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    // @phpstan-ignore new.static
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('audit_config_checks.runner'),
      $container->get('audit.component_builder'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The block render array.
   */
  public function build(): array {
    $summary = $this->runner->run();
    $cacheability = CacheableMetadata::createFromObject($summary->cacheability);

    // A deliberately minimal indicator: the report's score circle and counter
    // pills, nothing else — no title, no section border or background. The
    // state already speaks through the circle's color and the pills.
    $pills = $this->ui->counterBadges([
      'errors' => count($summary->failures()),
      'warnings' => count($summary->missing()),
      'total' => $summary->total(),
    ]);
    $header = [
      '#type' => 'container',
      '#attributes' => ['class' => ['audit-config-checks-indicator']],
      'score' => $this->ui->score($summary->score(), '', 'mini'),
      'counters' => [
        '#markup' => '<span class="audit-config-checks-indicator__counters">' . $pills . '</span>',
      ],
    ];

    // The exact recipe core's Navigation menu links (Content, Files, …) use
    // for their own labels: the name as a plain-text tooltip beside the
    // trigger, black background, and — via the admin-toolbar__tooltip class
    // — visible only while the sidebar is collapsed to the icon rail. When
    // expanded, the pills already tell the story. Outside the toolbar the
    // attribute is inert.
    $tooltip_attributes = [
      'data-drupal-tooltip' => $this->t('Config Checks Audit'),
      'data-drupal-tooltip-class' => 'admin-toolbar__tooltip',
    ];

    // The whole indicator links to the analyzer's detail page. The report is
    // only reachable by users who may see audit results, so everyone else
    // gets the indicator without a link instead of a 403.
    $url = Url::fromRoute('audit.reports.detail', ['analyzer_id' => 'config_checks']);
    $access = $url->access(NULL, TRUE);
    $cacheability->addCacheableDependency($access);

    $build = [
      'summary' => $access->isAllowed()
        ? [
          '#type' => 'link',
          '#title' => $header,
          '#url' => $url,
          // The indicator must read as plain text, not as a link; only the
          // cursor gives the click away. See css/audit-config-checks.css.
          // The tooltip goes on the link so keyboard focus triggers it too.
          '#attributes' => ['class' => ['audit-config-checks-link']] + $tooltip_attributes,
        ]
        : array_merge($header, ['#attributes' => $header['#attributes'] + $tooltip_attributes]),
      '#attached' => ['library' => ['audit_config_checks/block']],
    ];

    $cacheability->applyTo($build);

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'view audit config checks');
  }

}
