<?php

declare(strict_types=1);

namespace Drupal\audit_config_checks\Hook;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Hook implementations of the Audit Config Checks module.
 */
class AuditConfigChecksHooks {

  use StringTranslationTrait;

  /**
   * Constructs an AuditConfigChecksHooks object.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Uuid\UuidInterface $uuid
   *   The UUID generator.
   */
  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected UuidInterface $uuid,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): ?string {
    if ($route_name === 'help.page.audit_config_checks') {
      return '<p>' . $this->t('Audit Config Checks compares configuration values and the installed module list against the setup this environment declares. The expectations are configured in the audit settings page, under Config Checks Audit, and feed the audit score, the summary block and the Navigation bar indicator.') . '</p>';
    }
    return NULL;
  }

  /**
   * Implements hook_block_alter().
   *
   * Opts the summary block into the Navigation bar. Navigation only offers
   * blocks that are explicitly marked as allowed there.
   */
  #[Hook('block_alter')]
  public function blockAlter(array &$definitions): void {
    if (isset($definitions['audit_config_checks_summary'])) {
      $definitions['audit_config_checks_summary']['allow_in_navigation'] = TRUE;
    }
  }

  /**
   * Implements hook_modules_installed().
   *
   * Places the summary block in the footer of the Navigation bar, above Help,
   * whichever of the two modules is installed last. hook_navigation_defaults()
   * is not used: core only adds those blocks to the content region, and stops
   * collecting them when another module installed at the same time does not
   * implement the hook, which happens when Audit: All installs this module.
   */
  #[Hook('modules_installed')]
  public function modulesInstalled(array $modules, bool $is_syncing): void {
    // Do not modify config during sync. Config should be already consolidated.
    if ($is_syncing || !array_intersect(['audit_config_checks', 'navigation'], $modules) || !$this->moduleHandler->moduleExists('navigation')) {
      return;
    }

    $config = $this->configFactory->getEditable('navigation.block_layout');
    $sections = $config->get('sections');
    if (!is_array($sections) || !isset($sections[0])) {
      return;
    }

    $weight = $this->footerWeight($sections);
    if ($weight === NULL) {
      return;
    }

    $uuid = $this->uuid->generate();
    $sections[0]['components'][$uuid] = [
      'uuid' => $uuid,
      'region' => 'footer',
      'configuration' => [
        'id' => 'audit_config_checks_summary',
        'label' => 'Audit: configuration checks',
        'label_display' => '0',
        'provider' => 'audit_config_checks',
      ],
      'weight' => $weight,
      'additional' => [],
    ];
    $config->set('sections', $sections)->save();
  }

  /**
   * Finds the weight for the summary block in the Navigation footer.
   *
   * Footer components sort by weight: the block goes right above Help, or above
   * every other footer component if Help is not there.
   *
   * @param array<int, array<string, mixed>> $sections
   *   The sections of the navigation.block_layout configuration.
   *
   * @return int|null
   *   The weight, or NULL when the block is already placed.
   */
  public function footerWeight(array $sections): ?int {
    $weights = [];
    $help_weight = NULL;
    foreach ($sections as $section) {
      foreach ($section['components'] ?? [] as $component) {
        if (($component['configuration']['id'] ?? '') === 'audit_config_checks_summary') {
          return NULL;
        }
        if (($component['region'] ?? '') !== 'footer') {
          continue;
        }
        $weights[] = (int) ($component['weight'] ?? 0);
        if (($component['configuration']['uri'] ?? '') === 'internal:/admin/help') {
          $help_weight = (int) ($component['weight'] ?? 0);
        }
      }
    }

    return ($help_weight ?? ($weights === [] ? 1 : min($weights))) - 1;
  }

}
