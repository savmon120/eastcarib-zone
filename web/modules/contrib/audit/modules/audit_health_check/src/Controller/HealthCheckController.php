<?php

declare(strict_types=1);

namespace Drupal\audit_health_check\Controller;

use Drupal\audit_health_check\HealthChecker;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Health check endpoint for uptime monitors and load balancers.
 *
 * Answers 200 "OK" while every enabled check passes and 503 "FAIL"
 * otherwise. Optionally followed by the time the answer was generated, which
 * shows whether a CDN or proxy is serving a stale copy, and by a line per
 * check, with "OK" or "FAIL" and a short detail that never says which
 * setting or module is wrong; the audit report does.
 *
 * The endpoint is never public: a request without the secret, or a site
 * without one, gets a 404, as if the route did not exist. Nothing is cached,
 * neither by Drupal (the route is excluded from the page cache and a plain
 * response is not stored by the dynamic page cache) nor by external caches
 * (no-store): a cached answer would hide changes made in settings.php, which
 * invalidate no cache tag, and a monitor must reach Drupal itself.
 */
final class HealthCheckController implements ContainerInjectionInterface {

  /**
   * Constructs a HealthCheckController.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\audit_health_check\HealthChecker $checker
   *   The health checker.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    private ConfigFactoryInterface $configFactory,
    private HealthChecker $checker,
    private TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('audit_health_check.checker'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Reports whether every enabled check passes.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   200 "OK" or 503 "FAIL", then, when enabled, the generation time
   *   (ISO 8601, UTC) and one line per check, in plain text.
   */
  public function check(Request $request): Response {
    $settings = $this->configFactory->get('audit_health_check.settings');
    $secret = (string) $settings->get('secret');
    $given = $request->query->all()['secret'] ?? '';
    if ($secret === '' || !is_string($given) || !hash_equals($secret, $given)) {
      throw new NotFoundHttpException();
    }

    $results = $this->checker->run();
    $healthy = !in_array(FALSE, array_column($results, 'ok'), TRUE);

    $lines = [$healthy ? 'OK' : 'FAIL'];
    if ($settings->get('show_time')) {
      $lines[] = gmdate('c', $this->time->getCurrentTime());
    }
    if ($settings->get('show_details')) {
      foreach ($results as $name => $result) {
        $lines[] = $name . ': ' . ($result['ok'] ? 'OK' : 'FAIL') . ($result['detail'] !== '' ? ' (' . $result['detail'] . ')' : '');
      }
    }

    return new Response(implode("\n", $lines) . "\n", $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE, [
      'Content-Type' => 'text/plain; charset=utf-8',
      'Cache-Control' => 'no-store',
      'X-Robots-Tag' => 'noindex',
    ]);
  }

}
