<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_health_check\Unit;

use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\audit_health_check\HealthChecker;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the failures of the health checks that need a broken service.
 *
 * @group audit
 */
#[Group('audit')]
class HealthCheckerTest extends UnitTestCase {

  /**
   * The current time.
   */
  private const NOW = 1800000000;

  /**
   * Tests that an unreachable database fails.
   */
  public function testDatabaseFailure(): void {
    $database = $this->createStub(Connection::class);
    $database->method('query')->willThrowException(new \RuntimeException('Gone away'));

    $results = $this->createChecker(['check_database' => TRUE], database: $database)->run();
    $this->assertSame(['database' => ['ok' => FALSE, 'detail' => 'not reachable']], $results);
  }

  /**
   * Tests that a cache backend that loses data fails.
   */
  public function testCacheFailure(): void {
    $cache = $this->createStub(CacheBackendInterface::class);
    $cache->method('get')->willReturn(FALSE);

    $results = $this->createChecker(['check_cache' => TRUE], cache: $cache)->run();
    $this->assertSame(['cache' => ['ok' => FALSE, 'detail' => 'cannot write and read back']], $results);
  }

  /**
   * Tests the cron check.
   */
  public function testCron(): void {
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnOnConsecutiveCalls(0, self::NOW - 2 * 3600, self::NOW - 25 * 3600);
    $checker = $this->createChecker(['cron_max_age' => 24], state: $state);

    $this->assertSame(['cron' => ['ok' => FALSE, 'detail' => 'never run']], $checker->run());
    $this->assertSame(['cron' => ['ok' => TRUE, 'detail' => 'last run 2 h ago, maximum 24 h']], $checker->run());
    $this->assertSame(['cron' => ['ok' => FALSE, 'detail' => 'last run 25 h ago, maximum 24 h']], $checker->run());
  }

  /**
   * Creates a checker with the given settings.
   *
   * @param array<string, mixed> $settings
   *   The settings; checks not given are disabled.
   * @param \Drupal\Core\Database\Connection|null $database
   *   The database connection.
   * @param \Drupal\Core\State\StateInterface|null $state
   *   The state service.
   * @param \Drupal\Core\Cache\CacheBackendInterface|null $cache
   *   The cache backend.
   *
   * @return \Drupal\audit_health_check\HealthChecker
   *   The checker.
   */
  private function createChecker(array $settings, ?Connection $database = NULL, ?StateInterface $state = NULL, ?CacheBackendInterface $cache = NULL): HealthChecker {
    $config_factory = $this->getConfigFactoryStub([
      'audit_health_check.settings' => $settings + [
        'min_scores' => [],
        'check_database' => FALSE,
        'cron_max_age' => 0,
        'check_files' => FALSE,
        'check_cache' => FALSE,
      ],
    ]);
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(self::NOW);

    return new HealthChecker(
      $config_factory,
      new ConfigChecksRunner($config_factory, $this->createStub(ModuleHandlerInterface::class), $this->createStub(TranslationInterface::class)),
      $database ?? $this->createStub(Connection::class),
      $state ?? $this->createStub(StateInterface::class),
      $time,
      $this->createStub(StreamWrapperManagerInterface::class),
      $cache ?? $this->createStub(CacheBackendInterface::class),
    );
  }

}
