<?php

declare(strict_types=1);

namespace Drupal\easy_breadcrumb\Hook;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Help hook implementations for Easy Breadcrumb.
 */
final class EasyBreadcrumbHelpHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'plugin.manager.filter')]
    private readonly ?PluginManagerInterface $filterManager = NULL,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, ?RouteMatchInterface $route_match = NULL): ?string {
    if ($route_name !== 'help.page.easy_breadcrumb') {
      return NULL;
    }

    $text = file_get_contents(dirname(__DIR__, 2) . '/README.md');

    // Uses the Markdown filter to render the README when the Markdown module
    // is installed, and outputs it as plain text otherwise.
    if ($this->filterManager !== NULL && $this->moduleHandler->moduleExists('markdown')) {
      $settings = $this->configFactory->get('markdown.settings')->getRawData();
      $filter = $this->filterManager->createInstance('markdown', ['settings' => $settings]);
      $output = $filter->process($text, 'en');
    }
    else {
      $output = '<pre>' . $text . '</pre>';
    }

    // Adds a link to the Drupal.org documentation pages.
    $output .= $this->t('<p>See the <a href=":documentation">documentation pages</a> on Drupal.org for more information.</p>', [
      ':documentation' => 'https://www.drupal.org/docs/contributed-modules/easy-breadcrumb',
    ]);

    return (string) $output;
  }

}
