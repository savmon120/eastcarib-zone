<?php

namespace Drupal\ecz_maptool\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The map tool page: airspace sidebar on the left, MapLibre map on the right.
 */
class MaptoolController extends ControllerBase {

  protected ExtensionPathResolver $pathResolver;

  public function __construct(ExtensionPathResolver $path_resolver) {
    $this->pathResolver = $path_resolver;
  }

  public static function create(ContainerInterface $container) {
    return new static($container->get('extension.path.resolver'));
  }

  /**
   * The airport whose dashboard opened the map (?dashboard=TNCC), if any.
   */
  public static function dashboardIcao(Request $request): ?string {
    $icao = $request->query->all()['dashboard'] ?? NULL;
    return is_string($icao) && preg_match('/^[A-Z]{4}$/', $icao) ? $icao : NULL;
  }

  public function page(Request $request): array {
    $icao = self::dashboardIcao($request);

    return [
      '#theme' => 'ecz_maptool',
      '#dashboard_url' => $icao ? Url::fromRoute('ecz_vatsim.weather_page', ['icao' => $icao])->toString() : NULL,
      '#cache' => ['contexts' => ['url.query_args:dashboard']],
      '#attached' => [
        'library' => ['ecz_maptool/maptool'],
        // app.js loads its GeoJSON from here.
        'drupalSettings' => [
          'eczMaptool' => [
            'dataPath' => base_path() . $this->pathResolver->getPath('module', 'ecz_maptool') . '/data/',
          ],
        ],
      ],
    ];
  }

}
