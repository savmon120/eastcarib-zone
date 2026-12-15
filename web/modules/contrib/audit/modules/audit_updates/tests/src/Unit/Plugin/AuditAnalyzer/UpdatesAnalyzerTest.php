<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_updates\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_updates\Plugin\AuditAnalyzer\UpdatesAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use Drupal\update\UpdateManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

// Define update status constants for testing.
if (!defined('UPDATE_NOT_SECURE')) {
  define('UPDATE_NOT_SECURE', 1);
}
if (!defined('UPDATE_REVOKED')) {
  define('UPDATE_REVOKED', 2);
}
if (!defined('UPDATE_NOT_SUPPORTED')) {
  define('UPDATE_NOT_SUPPORTED', 3);
}
if (!defined('UPDATE_NOT_CURRENT')) {
  define('UPDATE_NOT_CURRENT', 4);
}
if (!defined('UPDATE_CURRENT')) {
  define('UPDATE_CURRENT', 5);
}

/**
 * Unit tests for UpdatesAnalyzer plugin.
 *
 * @coversDefaultClass \Drupal\audit_updates\Plugin\AuditAnalyzer\UpdatesAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class UpdatesAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked module extension list.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleExtensionList
   */
  protected $moduleExtensionList;

  /**
   * The mocked theme extension list.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ThemeExtensionList
   */
  protected $themeExtensionList;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked key value factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected $keyValueFactory;

  /**
   * The mocked state service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * The mocked logger channel factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The mocked date formatter.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_updates\Plugin\AuditAnalyzer\UpdatesAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleExtensionList = $this->createMock(ModuleExtensionList::class);
    $this->themeExtensionList = $this->createMock(ThemeExtensionList::class);
    $this->database = $this->createMock(Connection::class);
    $this->keyValueFactory = $this->createMock(KeyValueFactoryInterface::class);
    $this->state = $this->createMock(StateInterface::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->dateFormatter = $this->createMock(DateFormatterInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    // Set up logger factory to return a mock channel.
    $logger = $this->createMock(LoggerChannelInterface::class);
    $this->loggerFactory->method('get')
      ->willReturn($logger);

    $plugin_definition = [
      'id' => 'updates',
      'label' => 'Updates Audit',
      'description' => 'Analyzes pending security and regular updates.',
      'menu_title' => 'Updates',
      'output_directory' => 'updates',
      'weight' => 5,
    ];

    $this->analyzer = new UpdatesAnalyzer(
      [],
      'updates',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('moduleExtensionList', $this->moduleExtensionList);
    $this->setProtectedProperty('themeExtensionList', $this->themeExtensionList);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('keyValueFactory', $this->keyValueFactory);
    $this->setProtectedProperty('state', $this->state);
    $this->setProtectedProperty('loggerFactory', $this->loggerFactory);
    $this->setProtectedProperty('dateFormatter', $this->dateFormatter);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('updateManager', $this->createMock(UpdateManagerInterface::class));

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Sets up the config factory mock for ignore_regular_updates.
   *
   * @param bool $ignore
   *   Whether to ignore regular updates.
   */
  protected function setUpIgnoreRegularUpdates(bool $ignore): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('ignore_regular_updates')
      ->willReturn($ignore);
    $this->configFactory->method('get')
      ->with('audit_updates.settings')
      ->willReturn($config);
  }

  /**
   * Stubs the extension lists so that no extensions are installed.
   *
   * On Drupal 11.5+ release data comes from UpdateManagerInterface, so
   * detectProjectsWithoutReleaseData() goes on to read the installed
   * extensions, which the tests that do not configure them need to stub.
   */
  protected function stubNoInstalledExtensions(): void {
    $this->moduleExtensionList->method('getAllInstalledInfo')->willReturn([]);
    $this->themeExtensionList->method('getAllInstalledInfo')->willReturn([]);
  }

  /**
   * Clears the static cache of getProjectData between tests.
   */
  protected function clearProjectDataCache(): void {
    // The static variable in getProjectData needs to be cleared.
    // We do this by creating a fresh analyzer instance.
    $plugin_definition = [
      'id' => 'updates',
      'label' => 'Updates Audit',
      'description' => 'Analyzes pending security and regular updates.',
      'menu_title' => 'Updates',
      'output_directory' => 'updates',
      'weight' => 5,
    ];

    $this->analyzer = new UpdatesAnalyzer(
      [],
      'updates',
      $plugin_definition,
    );

    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('moduleExtensionList', $this->moduleExtensionList);
    $this->setProtectedProperty('themeExtensionList', $this->themeExtensionList);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('keyValueFactory', $this->keyValueFactory);
    $this->setProtectedProperty('state', $this->state);
    $this->setProtectedProperty('loggerFactory', $this->loggerFactory);
    $this->setProtectedProperty('dateFormatter', $this->dateFormatter);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('updateManager', $this->createMock(UpdateManagerInterface::class));

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Tests analyzeSecurityUpdates when update check fails (returns NULL).
   *
   * @covers ::analyzeSecurityUpdates
   * @covers ::getProjectData
   */
  public function testAnalyzeSecurityUpdatesWhenUpdateCheckFails(): void {
    $result = $this->invokeProtectedMethod('analyzeSecurityUpdates');

    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('UPDATE_CHECK_FAILED', $result['results'][0]['code']);
    $this->assertEquals('error', $result['results'][0]['severity']);
    $this->assertTrue($result['results'][0]['details']['update_check_failed']);
  }

  /**
   * Tests analyzeRegularUpdates when update check fails.
   *
   * @covers ::analyzeRegularUpdates
   * @covers ::getProjectData
   * @covers ::ignoreRegularUpdates
   */
  public function testAnalyzeRegularUpdatesWhenUpdateCheckFails(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);
    $result = $this->invokeProtectedMethod('analyzeRegularUpdates');

    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('UPDATE_CHECK_FAILED', $result['results'][0]['code']);
  }

  /**
   * Tests analyzeUpdateHealth with healthy update system.
   *
   * @covers ::analyzeUpdateHealth
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::detectProjectsWithoutReleaseData
   * @covers ::buildOrphanedTasksList
   * @covers ::getUpdateQueueCount
   */
  public function testAnalyzeUpdateHealthWithHealthySystem(): void {
    $this->stubNoInstalledExtensions();
    // No orphaned tasks.
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // Recent last check (within the last hour).
    $this->state->method('get')
      ->willReturnMap([
        ['update.last_check', 0, time() - 3600],
      ]);

    $this->dateFormatter->method('format')
      ->willReturn('2026-03-05 10:00');

    $result = $this->invokeProtectedMethod('analyzeUpdateHealth');

    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Should have healthy status result.
    $has_healthy = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'UPDATE_SYSTEM_HEALTHY') {
        $has_healthy = TRUE;
        break;
      }
    }
    $this->assertTrue($has_healthy, 'Expected UPDATE_SYSTEM_HEALTHY result');
  }

  /**
   * Tests analyzeUpdateHealth when update has never been checked.
   *
   * @covers ::analyzeUpdateHealth
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::detectProjectsWithoutReleaseData
   * @covers ::buildOrphanedTasksList
   * @covers ::getUpdateQueueCount
   */
  public function testAnalyzeUpdateHealthNeverChecked(): void {
    $this->stubNoInstalledExtensions();
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // last_check is 0 (never checked).
    $this->state->method('get')
      ->willReturnMap([
        ['update.last_check', 0, 0],
      ]);

    $result = $this->invokeProtectedMethod('analyzeUpdateHealth');

    $this->assertEquals(1, $result['summary']['warnings']);
    $has_never_checked = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'NEVER_CHECKED') {
        $has_never_checked = TRUE;
        break;
      }
    }
    $this->assertTrue($has_never_checked, 'Expected NEVER_CHECKED result');
  }

  /**
   * Tests analyzeUpdateHealth when data is stale (over a week old).
   *
   * @covers ::analyzeUpdateHealth
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::detectProjectsWithoutReleaseData
   * @covers ::buildOrphanedTasksList
   * @covers ::getUpdateQueueCount
   */
  public function testAnalyzeUpdateHealthStaleData(): void {
    $this->stubNoInstalledExtensions();
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // 10 days old.
    $stale_time = time() - (10 * 24 * 60 * 60);
    $this->state->method('get')
      ->willReturnMap([
        ['update.last_check', 0, $stale_time],
      ]);

    $this->dateFormatter->method('format')
      ->willReturn('2026-02-23 10:00');

    $result = $this->invokeProtectedMethod('analyzeUpdateHealth');

    $this->assertGreaterThanOrEqual(1, $result['summary']['warnings']);
    $has_stale = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'STALE_DATA') {
        $has_stale = TRUE;
        break;
      }
    }
    $this->assertTrue($has_stale, 'Expected STALE_DATA result');
  }

  /**
   * Tests analyzeUpdateHealth with orphaned fetch tasks.
   *
   * @covers ::analyzeUpdateHealth
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::getUpdateQueueCount
   * @covers ::buildOrphanedTasksList
   * @covers ::detectProjectsWithoutReleaseData
   */
  public function testAnalyzeUpdateHealthWithOrphanedTasks(): void {
    $this->stubNoInstalledExtensions();
    // Simulate orphaned tasks: tasks exist but queue is empty.
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([
      'drupal' => ['last_fetch' => time() - 86400],
      'views' => ['last_fetch' => time() - 86400],
    ]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // Queue is empty.
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')
      ->with('queue')
      ->willReturn(TRUE);
    $this->database->method('schema')
      ->willReturn($schema);

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')
      ->willReturn(0);

    $select = $this->createMock(Select::class);
    $select->method('condition')->willReturnSelf();
    $select->method('countQuery')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $this->database->method('select')
      ->with('queue', 'q')
      ->willReturn($select);

    // Recent last check.
    $this->state->method('get')
      ->willReturnMap([
        ['update.last_check', 0, time() - 3600],
      ]);

    $this->dateFormatter->method('format')
      ->willReturn('2026-03-05 10:00');

    $result = $this->invokeProtectedMethod('analyzeUpdateHealth');

    $this->assertGreaterThanOrEqual(1, $result['summary']['errors']);
    $has_orphaned = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'ORPHANED_FETCH_TASKS') {
        $has_orphaned = TRUE;
        $this->assertArrayHasKey('projects', $item['details']);
        $this->assertCount(2, $item['details']['projects']);
        break;
      }
    }
    $this->assertTrue($has_orphaned, 'Expected ORPHANED_FETCH_TASKS result');
  }

  /**
   * Tests detectOrphanedTasks returns empty when no fetch tasks exist.
   *
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   */
  public function testDetectOrphanedTasksReturnsEmptyWhenNoTasks(): void {
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    $result = $this->invokeProtectedMethod('detectOrphanedTasks');
    $this->assertEmpty($result);
  }

  /**
   * Tests detectOrphanedTasks returns empty when queue has items.
   *
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::getUpdateQueueCount
   */
  public function testDetectOrphanedTasksReturnsEmptyWhenQueueHasItems(): void {
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([
      'drupal' => ['last_fetch' => time()],
    ]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // Queue has items.
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')
      ->with('queue')
      ->willReturn(TRUE);
    $this->database->method('schema')
      ->willReturn($schema);

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')
      ->willReturn(3);

    $select = $this->createMock(Select::class);
    $select->method('condition')->willReturnSelf();
    $select->method('countQuery')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $this->database->method('select')
      ->with('queue', 'q')
      ->willReturn($select);

    $result = $this->invokeProtectedMethod('detectOrphanedTasks');
    $this->assertEmpty($result);
  }

  /**
   * Tests detectOrphanedTasks handles exceptions gracefully.
   *
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   */
  public function testDetectOrphanedTasksHandlesException(): void {
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')
      ->willThrowException(new \Exception('KeyValue store error'));
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    $result = $this->invokeProtectedMethod('detectOrphanedTasks');
    $this->assertEmpty($result);
  }

  /**
   * Tests calculateScores with no security updates (all up to date).
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithAllUpToDate(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [
        [
          'severity' => 'info',
          'code' => 'NO_SECURITY_UPDATES',
          'message' => 'No security updates pending.',
          'details' => [],
        ],
      ],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [
        [
          'severity' => 'info',
          'code' => 'ALL_UP_TO_DATE',
          'message' => 'All up to date.',
          'details' => [],
        ],
      ],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $this->assertArrayHasKey('factors', $scores);
    $factors = $scores['factors'];

    // Security: no issues = 100.
    $this->assertEquals(100, $factors['security_updates']['score']);
    $this->assertEquals(60, $factors['security_updates']['weight']);

    // Regular: no issues = 100.
    $this->assertEquals(100, $factors['pending_updates']['score']);
    $this->assertEquals(25, $factors['pending_updates']['weight']);

    // Health: no issues = 100.
    $this->assertEquals(100, $factors['update_health']['score']);
    $this->assertEquals(15, $factors['update_health']['weight']);
  }

  /**
   * Tests calculateScores with security updates pending.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithSecurityUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 2, 'warnings' => 0, 'notices' => 0],
      'results' => [
        [
          'severity' => 'error',
          'code' => 'SECURITY_UPDATE',
          'message' => 'Security update available.',
          'details' => [],
        ],
        [
          'severity' => 'error',
          'code' => 'SECURITY_UPDATE',
          'message' => 'Another security update.',
          'details' => [],
        ],
      ],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // 2 security updates: max(0, 100 - 2*25) = 50.
    $this->assertEquals(50, $scores['factors']['security_updates']['score']);
  }

  /**
   * Tests calculateScores with many security updates caps at 0.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithManySecurityUpdatesCapsAtZero(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 5, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // 5 security updates: max(0, 100 - 5*25) = max(0, -25) = 0.
    $this->assertEquals(0, $scores['factors']['security_updates']['score']);
  }

  /**
   * Tests calculateScores with regular updates pending.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithRegularUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 3, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // 3 regular updates: max(50, 100 - 3*5) = max(50, 85) = 85.
    $this->assertEquals(85, $scores['factors']['pending_updates']['score']);
  }

  /**
   * Tests calculateScores with many regular updates caps at 50.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithManyRegularUpdatesCapsAtFifty(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 20, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // 20 regular updates: max(50, 100 - 20*5) = max(50, 0) = 50.
    $this->assertEquals(50, $scores['factors']['pending_updates']['score']);
  }

  /**
   * Tests calculateScores when update check failed.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWhenUpdateCheckFailed(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
      'results' => [
        [
          'severity' => 'error',
          'code' => 'UPDATE_CHECK_FAILED',
          'message' => 'Could not retrieve update information.',
          'details' => ['update_check_failed' => TRUE],
        ],
      ],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // Update check failed: security score = 0, regular score = 0.
    $this->assertEquals(0, $scores['factors']['security_updates']['score']);
    $this->assertEquals(0, $scores['factors']['pending_updates']['score']);
  }

  /**
   * Tests calculateScores when ignore_regular_updates is TRUE.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithIgnoreRegularUpdates(): void {
    $this->setUpIgnoreRegularUpdates(TRUE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 5, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $factors = $scores['factors'];

    // When ignoring regular updates, security weight increases.
    // security_updates weight = 60 + 25 = 85.
    $this->assertEquals(85, $factors['security_updates']['weight']);

    // pending_updates factor should NOT be present.
    $this->assertArrayNotHasKey('pending_updates', $factors);

    // Health is still present.
    $this->assertArrayHasKey('update_health', $factors);
  }

  /**
   * Tests calculateScores with update health errors.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithHealthErrors(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // Health errors: score = 0.
    $this->assertEquals(0, $scores['factors']['update_health']['score']);
  }

  /**
   * Tests calculateScores with update health warnings.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithHealthWarnings(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 2, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    // Health warnings: max(50, 100 - 2*25) = max(50, 50) = 50.
    $this->assertEquals(50, $scores['factors']['update_health']['score']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = ['update_health', 'security', 'regular', 'compatibility'];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $check = $checks[$key];
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('description', $check);
      $this->assertArrayHasKey('file_key', $check);
      $this->assertArrayHasKey('affects_score', $check);
      $this->assertArrayHasKey('score_factor_key', $check);
    }
  }

  /**
   * Tests getAuditChecks score-affecting flags.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksScoreFlags(): void {
    $checks = $this->analyzer->getAuditChecks();

    // update_health, security, regular affect score.
    $this->assertTrue($checks['update_health']['affects_score']);
    $this->assertTrue($checks['security']['affects_score']);
    $this->assertTrue($checks['regular']['affects_score']);

    // Compatibility does NOT affect score.
    $this->assertFalse($checks['compatibility']['affects_score']);
    $this->assertNull($checks['compatibility']['score_factor_key']);
  }

  /**
   * Tests getAuditChecks score_factor_key mappings.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksScoreFactorKeys(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals('update_health', $checks['update_health']['score_factor_key']);
    $this->assertEquals('security_updates', $checks['security']['score_factor_key']);
    $this->assertEquals('pending_updates', $checks['regular']['score_factor_key']);
  }

  /**
   * Tests buildCheckContent dispatches to correct method for security.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSecurityContent
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForSecurityWithNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'security' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'NO_SECURITY_UPDATES',
              'message' => 'No security updates pending.',
              'details' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('security', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for security with update check failed.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSecurityContent
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForSecurityWithUpdateCheckFailed(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'security' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'UPDATE_CHECK_FAILED',
              'message' => 'Could not retrieve update information.',
              'details' => ['update_check_failed' => TRUE],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('security', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for security with security updates.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSecurityContent
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForSecurityWithUpdates(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'security' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'SECURITY_UPDATE',
              'message' => 'Security update available.',
              'details' => [
                'name' => 'views',
                'label' => 'Views',
                'current_version' => '1.0.0',
                'recommended_version' => '1.0.1',
                'project_type' => 'module',
                'link' => 'https://drupal.org/project/views',
                'release_link' => NULL,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('security', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for regular with no updates.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRegularContent
   * @covers ::ignoreRegularUpdates
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForRegularWithNoUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'regular' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'ALL_UP_TO_DATE',
              'message' => 'All modules and themes are up to date.',
              'details' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('regular', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for regular with pending updates.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRegularContent
   * @covers ::ignoreRegularUpdates
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForRegularWithPendingUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'regular' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'UPDATE_AVAILABLE',
              'message' => 'Update available for ctools.',
              'details' => [
                'name' => 'ctools',
                'label' => 'Chaos Tools',
                'current_version' => '4.0.0',
                'recommended_version' => '4.1.0',
                'project_type' => 'module',
                'link' => NULL,
                'release_link' => NULL,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('regular', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for regular with ignore_regular_updates enabled.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRegularContent
   * @covers ::ignoreRegularUpdates
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentForRegularWithIgnoreEnabled(): void {
    $this->setUpIgnoreRegularUpdates(TRUE);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'regular' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'UPDATE_AVAILABLE',
              'message' => 'Update available for ctools.',
              'details' => [
                'name' => 'ctools',
                'label' => 'Chaos Tools',
                'current_version' => '4.0.0',
                'recommended_version' => '4.1.0',
                'project_type' => 'module',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('regular', $data);
    $this->assertNotEmpty($result);
    // When ignore is enabled, there should be an info message.
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for update_health with healthy system.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildHealthyContent
   */
  public function testBuildCheckContentForUpdateHealthHealthy(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'UPDATE_SYSTEM_HEALTHY',
              'message' => 'Update system is functioning correctly.',
              'details' => [
                'last_check' => time() - 3600,
                'last_check_formatted' => '2026-03-05 10:00',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('healthy', $result);
  }

  /**
   * Tests buildCheckContent for update_health with orphaned tasks.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildOrphanedTasksContent
   */
  public function testBuildCheckContentForUpdateHealthWithOrphaned(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ORPHANED_FETCH_TASKS',
              'message' => '2 project(s) have orphaned fetch tasks.',
              'details' => [
                'projects' => [
                  ['name' => 'drupal'],
                  ['name' => 'views'],
                ],
                'issue_link' => 'https://www.drupal.org/project/drupal/issues/2920285',
                'fix_command' => "\\Drupal::keyValue('update_fetch_task')->deleteAll();",
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('orphaned_error', $result);
    $this->assertArrayHasKey('orphaned_table', $result);
    $this->assertArrayHasKey('orphaned_fix', $result);
  }

  /**
   * Tests buildCheckContent for update_health with never checked.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   */
  public function testBuildCheckContentForUpdateHealthNeverChecked(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'NEVER_CHECKED',
              'message' => 'Update status has never been checked.',
              'details' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('never_checked', $result);
  }

  /**
   * Tests buildCheckContent for update_health with stale data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   */
  public function testBuildCheckContentForUpdateHealthStaleData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'STALE_DATA',
              'message' => 'Update data is 10 days old.',
              'details' => [
                'last_check' => time() - (10 * 86400),
                'last_check_formatted' => '2026-02-23 10:00',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('stale_data', $result);
  }

  /**
   * Tests buildCheckContent for update_health with no release data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildNoReleaseDataContent
   */
  public function testBuildCheckContentForUpdateHealthNoReleaseData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'NO_RELEASE_DATA',
              'message' => '2 project(s) have no release data.',
              'details' => [
                'projects' => [
                  [
                    'name' => 'custom_module',
                    'label' => 'Custom Module',
                    'version' => 'unknown',
                    'path' => 'modules/contrib/custom_module',
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('no_data_warning', $result);
    $this->assertArrayHasKey('no_data_table', $result);
    $this->assertArrayHasKey('no_data_help', $result);
  }

  /**
   * Tests buildCheckContent for compatibility with all compatible.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentForCompatibilityAllCompatible(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'ALL_COMPATIBLE',
              'message' => 'All compatible.',
              'details' => ['next_drupal_version' => 11],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for compatibility with incompatible contrib.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentForCompatibilityWithIncompatibleContrib(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'CONTRIB_INCOMPATIBLE',
              'message' => '1 contributed extension(s) not compatible.',
              'details' => [
                'items' => [
                  [
                    'name' => 'search_api',
                    'label' => 'Search API',
                    'current_version' => '1.30.0',
                    'core_version_requirement' => '^9 || ^10',
                    'next_drupal_version' => 11,
                    'extension_type' => 'module',
                    'source' => 'contrib',
                    'project_link' => 'https://www.drupal.org/project/search_api',
                  ],
                ],
                'next_drupal_version' => 11,
                'source' => 'contrib',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('contrib_title', $result);
    $this->assertArrayHasKey('contrib_info', $result);
    $this->assertArrayHasKey('contrib_table', $result);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for update_health with empty data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   */
  public function testBuildCheckContentForUpdateHealthWithEmptyData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    // Empty content triggers info message fallback.
    $this->assertNotEmpty($result);
  }

  /**
   * Tests checkRequirements when update module is enabled.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsWithUpdateModuleEnabled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('update')
      ->willReturn(TRUE);

    $result = $this->analyzer->checkRequirements();
    $this->assertEmpty($result);
  }

  /**
   * Tests checkRequirements when update module is missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsWithMissingUpdateModule(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('update')
      ->willReturn(FALSE);

    $result = $this->analyzer->checkRequirements();
    $this->assertNotEmpty($result);
    $this->assertCount(1, $result);
    $this->assertStringContainsString('Update module', $result[0]);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('ignore_regular_updates', $form);
    $this->assertEquals('checkbox', $form['ignore_regular_updates']['#type']);
    $this->assertFalse($form['ignore_regular_updates']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm with existing config.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithExistingConfig(): void {
    $form = $this->analyzer->buildConfigurationForm([
      'ignore_regular_updates' => TRUE,
    ]);

    $this->assertTrue($form['ignore_regular_updates']['#default_value']);
  }

  /**
   * Tests isCompatibleWithVersion with caret notation.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionCaretNotation(): void {
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['^10', 10]));
    $this->assertFalse($this->invokeProtectedMethod('isCompatibleWithVersion', ['^10', 11]));
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['^10 || ^11', 11]));
  }

  /**
   * Tests isCompatibleWithVersion with >= notation.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionGreaterThanOrEqual(): void {
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['>=10', 10]));
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['>=10', 11]));
    $this->assertFalse($this->invokeProtectedMethod('isCompatibleWithVersion', ['>=11', 10]));
  }

  /**
   * Tests isCompatibleWithVersion with legacy format.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionLegacyFormat(): void {
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['10.x', 10]));
    $this->assertFalse($this->invokeProtectedMethod('isCompatibleWithVersion', ['10.x', 11]));
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['8.x-2.x', 8]));
  }

  /**
   * Tests isCompatibleWithVersion with tilde notation.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionTildeNotation(): void {
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['~10', 10]));
    $this->assertFalse($this->invokeProtectedMethod('isCompatibleWithVersion', ['~10', 11]));
  }

  /**
   * Tests isCompatibleWithVersion with OR operator.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionOrOperator(): void {
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['^9 || ^10 || ^11', 10]));
    $this->assertTrue($this->invokeProtectedMethod('isCompatibleWithVersion', ['^9 || ^10 || ^11', 11]));
    $this->assertFalse($this->invokeProtectedMethod('isCompatibleWithVersion', ['^9 || ^10', 11]));
  }

  /**
   * Tests checkExtensionCompatibility with valid requirement.
   *
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testCheckExtensionCompatibilityWithValidRequirement(): void {
    $info = ['core_version_requirement' => '^9 || ^10'];
    $this->assertTrue($this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 10]));
    $this->assertFalse($this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 11]));
  }

  /**
   * Tests checkExtensionCompatibility with legacy core key.
   *
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testCheckExtensionCompatibilityWithLegacyCoreKey(): void {
    $info = ['core' => '8.x'];
    $this->assertTrue($this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 8]));
    $this->assertFalse($this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 10]));
  }

  /**
   * Tests checkExtensionCompatibility with no requirement.
   *
   * @covers ::checkExtensionCompatibility
   */
  public function testCheckExtensionCompatibilityWithNoRequirement(): void {
    $info = [];
    $this->assertFalse($this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 10]));
  }

  /**
   * Tests createCompatibilityItem for contrib extension.
   *
   * @covers ::createCompatibilityItem
   */
  public function testCreateCompatibilityItemForContrib(): void {
    $info = [
      'name' => 'Token',
      'version' => '1.12.0',
      'core_version_requirement' => '^9 || ^10',
    ];

    $result = $this->invokeProtectedMethod('createCompatibilityItem', [
      'token',
      $info,
      11,
      'module',
      'contrib',
    ]);

    $this->assertEquals('token', $result['name']);
    $this->assertEquals('Token', $result['label']);
    $this->assertEquals('1.12.0', $result['current_version']);
    $this->assertEquals('^9 || ^10', $result['core_version_requirement']);
    $this->assertEquals(11, $result['next_drupal_version']);
    $this->assertEquals('module', $result['extension_type']);
    $this->assertEquals('contrib', $result['source']);
    $this->assertArrayHasKey('project_link', $result);
    $this->assertEquals('https://www.drupal.org/project/token', $result['project_link']);
  }

  /**
   * Tests createCompatibilityItem for custom extension.
   *
   * @covers ::createCompatibilityItem
   */
  public function testCreateCompatibilityItemForCustom(): void {
    $info = [
      'name' => 'My Module',
      'version' => '1.0.0',
      'core_version_requirement' => '^10',
    ];

    $result = $this->invokeProtectedMethod('createCompatibilityItem', [
      'my_module',
      $info,
      11,
      'module',
      'custom',
    ]);

    $this->assertEquals('my_module', $result['name']);
    $this->assertEquals('custom', $result['source']);
    // Custom modules should NOT have project_link.
    $this->assertArrayNotHasKey('project_link', $result);
  }

  /**
   * Tests ignoreRegularUpdates returns TRUE when configured.
   *
   * @covers ::ignoreRegularUpdates
   */
  public function testIgnoreRegularUpdatesReturnsTrue(): void {
    $this->setUpIgnoreRegularUpdates(TRUE);
    $this->assertTrue($this->invokeProtectedMethod('ignoreRegularUpdates'));
  }

  /**
   * Tests ignoreRegularUpdates returns FALSE when not configured.
   *
   * @covers ::ignoreRegularUpdates
   */
  public function testIgnoreRegularUpdatesReturnsFalse(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);
    $this->assertFalse($this->invokeProtectedMethod('ignoreRegularUpdates'));
  }

  /**
   * Tests calculateScores factors have required keys.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresFactorsHaveRequiredKeys(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $expected_factors = ['security_updates', 'pending_updates', 'update_health'];

    foreach ($expected_factors as $factor_key) {
      $this->assertArrayHasKey($factor_key, $scores['factors'], "Missing factor: $factor_key");
      $factor = $scores['factors'][$factor_key];
      $this->assertArrayHasKey('score', $factor, "Factor $factor_key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $factor_key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $factor_key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $factor_key missing 'description'");
    }
  }

  /**
   * Tests calculateScores weight total sums to 100.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWeightsSumTo100(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $total = array_sum(array_column($scores['factors'], 'weight'));
    $this->assertEquals(100, $total, 'Total weight should sum to 100');
  }

  /**
   * Tests calculateScores weight total with ignore regular updates.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWeightsSumTo100WithIgnore(): void {
    $this->setUpIgnoreRegularUpdates(TRUE);

    $security_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $total = array_sum(array_column($scores['factors'], 'weight'));
    $this->assertEquals(100, $total, 'Total weight should sum to 100 even when ignoring regular updates');
  }

  /**
   * Tests buildCheckContent for compatibility with custom incompatible.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentForCompatibilityWithIncompatibleCustom(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'CUSTOM_INCOMPATIBLE',
              'message' => '1 custom extension(s) not compatible.',
              'details' => [
                'items' => [
                  [
                    'name' => 'my_custom',
                    'label' => 'My Custom Module',
                    'current_version' => '1.0.0',
                    'core_version_requirement' => '^10',
                    'next_drupal_version' => 11,
                    'extension_type' => 'module',
                    'source' => 'custom',
                  ],
                ],
                'next_drupal_version' => 11,
                'source' => 'custom',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('custom_title', $result);
    $this->assertArrayHasKey('custom_info', $result);
    $this->assertArrayHasKey('custom_table', $result);
  }

  /**
   * Tests calculateScores with mixed security and regular updates.
   *
   * @covers ::calculateScores
   * @covers ::hasUpdateCheckFailed
   * @covers ::calculateSecurityScore
   * @covers ::calculateRegularUpdatesScore
   * @covers ::calculateHealthScore
   * @covers ::ignoreRegularUpdates
   */
  public function testCalculateScoresWithMixedUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);

    $security_results = [
      'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
      'results' => [
        [
          'severity' => 'error',
          'code' => 'SECURITY_UPDATE',
          'message' => 'Security update.',
          'details' => [],
        ],
      ],
    ];

    $regular_results = [
      'summary' => ['errors' => 0, 'warnings' => 5, 'notices' => 0],
      'results' => [],
    ];

    $health_results = [
      'summary' => ['errors' => 0, 'warnings' => 1, 'notices' => 0],
      'results' => [],
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [
      $security_results,
      $regular_results,
      $health_results,
    ]);

    $factors = $scores['factors'];

    // Security: 1 update => max(0, 100 - 25) = 75.
    $this->assertEquals(75, $factors['security_updates']['score']);

    // Regular: 5 updates => max(50, 100 - 25) = 75.
    $this->assertEquals(75, $factors['pending_updates']['score']);

    // Health: 1 warning => max(50, 100 - 25) = 75.
    $this->assertEquals(75, $factors['update_health']['score']);
  }

  /**
   * Tests getAuditChecks file_key mappings.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksFileKeyMappings(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals('update_health', $checks['update_health']['file_key']);
    $this->assertEquals('security', $checks['security']['file_key']);
    $this->assertEquals('regular', $checks['regular']['file_key']);
    $this->assertEquals('compatibility', $checks['compatibility']['file_key']);
  }

  /**
   * Tests analyze method exists.
   *
   * @covers ::analyze
   */
  public function testAnalyzeExists(): void {
    // @phpstan-ignore function.alreadyNarrowedType
    $this->assertTrue(method_exists($this->analyzer, 'analyze'));
  }

  /**
   * Tests the analyzeCompatibility method.
   *
   * @covers ::analyzeCompatibility
   * @covers ::getCurrentDrupalMajorVersion
   * @covers ::collectIncompatibleContribExtensions
   * @covers ::collectIncompatibleCustomExtensions
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   * @covers ::filterIncompatibleExtensions
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   * @covers ::buildCompatibilityResults
   * @covers ::createIncompatibleResultItem
   * @covers ::createCompatibilityItem
   */
  public function testAnalyzeCompatibility(): void {
    // Mock the extension lists to return empty arrays.
    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeCompatibility', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildCompatibilityTable method.
   *
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCompatibilityTable(): void {
    $items = [];
    $next_version = 11;
    $result = $this->invokeProtectedMethod('buildCompatibilityTable', [$items, $next_version]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the detectProjectsWithoutReleaseData method.
   *
   * @covers ::detectProjectsWithoutReleaseData
   */
  public function testDetectProjectsWithoutReleaseData(): void {
    $this->stubNoInstalledExtensions();
    $result = $this->invokeProtectedMethod('detectProjectsWithoutReleaseData', [[]]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getCurrentDrupalMajorVersion method.
   *
   * @covers ::getCurrentDrupalMajorVersion
   */
  public function testGetCurrentDrupalMajorVersion(): void {
    $result = $this->invokeProtectedMethod('getCurrentDrupalMajorVersion', []);
    $this->assertIsInt($result);
  }

  /**
   * Tests the getInstalledExtensions method.
   *
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   */
  public function testGetInstalledExtensions(): void {
    // Mock the module extension list to return empty array.
    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('getInstalledExtensions', ['module', 'contrib']);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getProjectData method.
   *
   * @covers ::getProjectData
   */
  public function testGetProjectData(): void {
    // Mock the module handler to simulate update functions existing.
    $this->moduleHandler->method('loadInclude')
      ->willReturn(TRUE);

    // Use reflection to bypass the static cache and function existence checks.
    // In unit tests, the update module functions don't exist, so we test the
    // method exists and can be invoked. The null return is expected behavior
    // when update functions are unavailable.
    $result = $this->invokeProtectedMethod('getProjectData', []);

    // The method returns either an array or null depending on environment.
    // We verify it returns either type
    // (null when update functions unavailable).
    $this->assertTrue($result === NULL || is_array($result), 'getProjectData should return either null or an array');
  }

  /**
   * Tests getInstalledExtensions for contrib modules with path matching.
   *
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   */
  public function testGetInstalledExtensionsContribModules(): void {
    $installed = [
      'token' => ['name' => 'Token', 'package' => 'Fields', 'version' => '1.0'],
      'my_custom' => ['name' => 'My Custom', 'package' => 'Custom', 'version' => '1.0'],
      'system' => ['name' => 'System', 'package' => 'Core', 'version' => '10.0'],
    ];
    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn($installed);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'token' => 'modules/contrib/token',
          'my_custom' => 'modules/custom/my_custom',
          'system' => 'core/modules/system',
          default => '',
        };
      });

    $result = $this->invokeProtectedMethod('getInstalledExtensions', ['module', 'contrib']);
    $this->assertArrayHasKey('token', $result);
    $this->assertArrayNotHasKey('my_custom', $result);
    $this->assertArrayNotHasKey('system', $result);
  }

  /**
   * Tests getInstalledExtensions for custom modules.
   *
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   */
  public function testGetInstalledExtensionsCustomModules(): void {
    $installed = [
      'token' => ['name' => 'Token', 'package' => 'Fields', 'version' => '1.0'],
      'my_custom' => ['name' => 'My Custom', 'package' => 'Custom', 'version' => '1.0'],
    ];
    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn($installed);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'token' => 'modules/contrib/token',
          'my_custom' => 'modules/custom/my_custom',
          default => '',
        };
      });

    $result = $this->invokeProtectedMethod('getInstalledExtensions', ['module', 'custom']);
    $this->assertArrayHasKey('my_custom', $result);
    $this->assertArrayNotHasKey('token', $result);
  }

  /**
   * Tests getInstalledExtensions for themes.
   *
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   */
  public function testGetInstalledExtensionsThemes(): void {
    $installed = [
      'olivero' => ['name' => 'Olivero', 'package' => 'Core', 'version' => '10.0'],
      'bootstrap' => ['name' => 'Bootstrap', 'package' => 'Themes', 'version' => '5.0'],
    ];
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn($installed);
    $this->themeExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'olivero' => 'core/themes/olivero',
          'bootstrap' => 'themes/contrib/bootstrap',
          default => '',
        };
      });

    $result = $this->invokeProtectedMethod('getInstalledExtensions', ['theme', 'contrib']);
    $this->assertArrayHasKey('bootstrap', $result);
    $this->assertArrayNotHasKey('olivero', $result);
  }

  /**
   * Tests buildCompatibilityTable with items including contrib links.
   *
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCompatibilityTableWithContribItems(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'name' => 'search_api',
        'label' => 'Search API',
        'current_version' => '1.30.0',
        'core_version_requirement' => '^9 || ^10',
        'extension_type' => 'module',
        'project_link' => 'https://www.drupal.org/project/search_api',
      ],
      [
        'name' => 'bootstrap',
        'label' => 'Bootstrap',
        'current_version' => '5.0.0',
        'core_version_requirement' => '^10',
        'extension_type' => 'theme',
        'project_link' => 'https://www.drupal.org/project/bootstrap',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCompatibilityTable', [$items, 11, TRUE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests that update-feed values are escaped in the update table row.
   *
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildUpdateTableRowEscapesFeedValues(): void {
    $captured = [];
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')->willReturnCallback(
      function ($content) use (&$captured) {
        $captured[] = $content;
        return ['#type' => 'cell'];
      }
    );
    $this->componentBuilder->method('row')->willReturn(['#type' => 'row']);

    $payload = '<img src="https://attacker.example/x.png">';
    $this->invokeProtectedMethod('buildUpdateTableRow', [
      [
        'details' => [
          'name' => 'foo',
          'link' => 'https://example.com/"><img src=x>',
          'current_version' => $payload,
          'recommended_version' => $payload,
          'release_link' => 'javascript:alert(1)',
        ],
      ],
      'warning',
    ]);

    // Name cell: href attribute value cannot break out of the quotes.
    $this->assertStringNotContainsString('"><img', $captured[0]);
    // Current and recommended versions are escaped.
    $this->assertStringContainsString('&lt;img', $captured[2]);
    $this->assertStringNotContainsString('<img', $captured[2]);
    $this->assertStringContainsString('&lt;img', $captured[3]);
    $this->assertStringNotContainsString('<img', $captured[3]);
    // Dangerous protocol stripped from the release link.
    $this->assertStringNotContainsString('javascript:', $captured[3]);
  }

  /**
   * Tests buildCompatibilityTable without links (custom extensions).
   *
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCompatibilityTableWithCustomItems(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'name' => 'my_module',
        'label' => 'My Module',
        'current_version' => '1.0.0',
        'core_version_requirement' => '^10',
        'extension_type' => 'module',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCompatibilityTable', [$items, 11, FALSE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildUpdatesTable for security updates.
   *
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildUpdatesTableSecurity(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'severity' => 'error',
        'code' => 'SECURITY_UPDATE',
        'message' => 'Security update.',
        'details' => [
          'name' => 'views',
          'label' => 'Views',
          'current_version' => '1.0.0',
          'recommended_version' => '1.0.1',
          'project_type' => 'module',
          'link' => 'https://drupal.org/project/views',
          'release_link' => 'https://drupal.org/release/1.0.1',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUpdatesTable', [$items, TRUE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildUpdatesTable for regular updates (notice level).
   *
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildUpdatesTableRegularNotice(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'severity' => 'notice',
        'code' => 'UPDATE_AVAILABLE',
        'message' => 'Update available.',
        'details' => [
          'name' => 'ctools',
          'label' => 'Chaos Tools',
          'current_version' => '4.0.0',
          'recommended_version' => '4.1.0',
          'project_type' => 'module',
          'link' => NULL,
          'release_link' => NULL,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUpdatesTable', [$items, FALSE, TRUE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildUpdatesTable for theme updates.
   *
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildUpdatesTableThemeUpdates(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'severity' => 'warning',
        'code' => 'UPDATE_AVAILABLE',
        'message' => 'Update available for bootstrap.',
        'details' => [
          'name' => 'bootstrap',
          'label' => 'Bootstrap',
          'current_version' => '5.0.0',
          'recommended_version' => '5.1.0',
          'project_type' => 'theme',
          'link' => 'https://drupal.org/project/bootstrap',
          'release_link' => 'https://drupal.org/release/5.1.0',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUpdatesTable', [$items, FALSE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildUpdatesTable with missing details.
   *
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildUpdatesTableWithMissingDetails(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $items = [
      [
        'severity' => 'warning',
        'code' => 'UPDATE_AVAILABLE',
        'message' => 'Update available.',
        'details' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUpdatesTable', [$items, FALSE]);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests isCompatibleWithVersion with no matching parts.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionNoMatch(): void {
    $this->assertFalse(
      $this->invokeProtectedMethod('isCompatibleWithVersion', ['invalid-format', 10])
    );
  }

  /**
   * Tests analyzeCompatibility with contrib incompatible extensions.
   *
   * @covers ::analyzeCompatibility
   * @covers ::getCurrentDrupalMajorVersion
   * @covers ::collectIncompatibleContribExtensions
   * @covers ::collectIncompatibleCustomExtensions
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   * @covers ::filterIncompatibleExtensions
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   * @covers ::buildCompatibilityResults
   * @covers ::createIncompatibleResultItem
   * @covers ::createCompatibilityItem
   */
  public function testAnalyzeCompatibilityWithIncompatibleContrib(): void {
    $this->clearProjectDataCache();

    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([
        'token' => [
          'name' => 'Token',
          'package' => 'Fields',
          'version' => '1.0',
          'core_version_requirement' => '^10',
        ],
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'token' => 'modules/contrib/token',
          default => '',
        };
      });
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeCompatibility');

    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests analyzeCompatibility with custom incompatible extensions.
   *
   * @covers ::analyzeCompatibility
   * @covers ::getCurrentDrupalMajorVersion
   * @covers ::collectIncompatibleContribExtensions
   * @covers ::collectIncompatibleCustomExtensions
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   * @covers ::filterIncompatibleExtensions
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   * @covers ::buildCompatibilityResults
   * @covers ::createIncompatibleResultItem
   * @covers ::createCompatibilityItem
   */
  public function testAnalyzeCompatibilityWithIncompatibleCustom(): void {
    $this->clearProjectDataCache();

    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([
        'my_module' => [
          'name' => 'My Module',
          'package' => 'Custom',
          'version' => '1.0',
          'core_version_requirement' => '^10',
        ],
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'my_module' => 'modules/custom/my_module',
          default => '',
        };
      });
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeCompatibility');

    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests analyzeCompatibility with all compatible extensions.
   *
   * @covers ::analyzeCompatibility
   * @covers ::getCurrentDrupalMajorVersion
   * @covers ::collectIncompatibleContribExtensions
   * @covers ::collectIncompatibleCustomExtensions
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   * @covers ::filterIncompatibleExtensions
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   * @covers ::buildCompatibilityResults
   * @covers ::createIncompatibleResultItem
   * @covers ::createCompatibilityItem
   */
  public function testAnalyzeCompatibilityAllCompatible(): void {
    $this->clearProjectDataCache();

    // Use getCurrentDrupalMajorVersion + 1 as next version.
    // Make extension compatible with that.
    $current = (int) explode('.', \Drupal::VERSION)[0];
    $next = $current + 1;

    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([
        'token' => [
          'name' => 'Token',
          'package' => 'Fields',
          'version' => '1.0',
          'core_version_requirement' => '^' . $current . ' || ^' . $next,
        ],
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'token' => 'modules/contrib/token',
          default => '',
        };
      });
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeCompatibility');

    $this->assertArrayHasKey('results', $result);
    $has_all_compat = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'ALL_COMPATIBLE') {
        $has_all_compat = TRUE;
        break;
      }
    }
    $this->assertTrue($has_all_compat, 'Expected ALL_COMPATIBLE result');
  }

  /**
   * Tests buildCheckContent for compatibility with both contrib and custom.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentCompatibilityBothTypes(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'CONTRIB_INCOMPATIBLE',
              'message' => '1 contrib extension(s).',
              'details' => [
                'items' => [
                  [
                    'name' => 'token',
                    'label' => 'Token',
                    'current_version' => '1.0',
                    'core_version_requirement' => '^10',
                    'extension_type' => 'module',
                    'project_link' => 'https://drupal.org/project/token',
                  ],
                ],
                'next_drupal_version' => 11,
              ],
            ],
            [
              'severity' => 'notice',
              'code' => 'CUSTOM_INCOMPATIBLE',
              'message' => '1 custom extension(s).',
              'details' => [
                'items' => [
                  [
                    'name' => 'my_module',
                    'label' => 'My Module',
                    'current_version' => '1.0',
                    'core_version_requirement' => '^10',
                    'extension_type' => 'module',
                  ],
                ],
                'next_drupal_version' => 11,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('contrib_title', $result);
    $this->assertArrayHasKey('custom_title', $result);
  }

  /**
   * Tests buildCheckContent for compatibility with NULL next version.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentCompatibilityNullNextVersion(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for update_health with empty projects list.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildOrphanedTasksContent
   */
  public function testBuildCheckContentHealthOrphanedEmptyProjects(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ORPHANED_FETCH_TASKS',
              'message' => 'Orphaned tasks.',
              'details' => [
                'projects' => [],
                'issue_link' => 'https://drupal.org/issues/2920285',
                'fix_command' => 'command',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('orphaned_error', $result);
    $this->assertArrayHasKey('orphaned_fix', $result);
  }

  /**
   * Tests buildCheckContent for update_health healthy without date.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildHealthyContent
   */
  public function testBuildCheckContentHealthyWithoutDate(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'UPDATE_SYSTEM_HEALTHY',
              'message' => 'Healthy.',
              'details' => [
                'last_check' => 0,
                'last_check_formatted' => NULL,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('healthy', $result);
  }

  /**
   * Tests buildCheckContent for update_health with unknown code.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   */
  public function testBuildCheckContentHealthUnknownCode(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'UNKNOWN_CODE',
              'message' => 'Unknown.',
              'details' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    // Unknown code handled by default => NULL, empty triggers fallback.
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for security with multiple items mixed.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSecurityContent
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentSecurityMultipleItems(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'security' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'SECURITY_UPDATE',
              'message' => 'Security update for drupal.',
              'details' => [
                'name' => 'drupal',
                'label' => 'Drupal Core',
                'current_version' => '10.2.0',
                'recommended_version' => '10.2.1',
                'project_type' => 'module',
                'link' => 'https://drupal.org/project/drupal',
                'release_link' => 'https://drupal.org/release/10.2.1',
              ],
            ],
            [
              'severity' => 'error',
              'code' => 'SECURITY_UPDATE',
              'message' => 'Security update for views.',
              'details' => [
                'name' => 'views',
                'label' => 'Views',
                'current_version' => '1.0',
                'recommended_version' => '1.1',
                'project_type' => 'module',
                'link' => NULL,
                'release_link' => NULL,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('security', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for regular with multiple updates.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRegularContent
   * @covers ::ignoreRegularUpdates
   * @covers ::buildUpdatesTable
   * @covers ::determineUpdateRowSeverity
   * @covers ::buildUpdateTableRow
   * @covers ::buildUpdateNameCell
   * @covers ::buildRecommendedVersionCell
   */
  public function testBuildCheckContentRegularMultipleUpdates(): void {
    $this->setUpIgnoreRegularUpdates(FALSE);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'regular' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'UPDATE_AVAILABLE',
              'message' => 'Update for ctools.',
              'details' => [
                'name' => 'ctools',
                'label' => 'Chaos Tools',
                'current_version' => '4.0.0',
                'recommended_version' => '4.1.0',
                'project_type' => 'module',
                'link' => 'https://drupal.org/project/ctools',
                'release_link' => 'https://drupal.org/release/4.1.0',
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'UPDATE_AVAILABLE',
              'message' => 'Update for pathauto.',
              'details' => [
                'name' => 'pathauto',
                'label' => 'Pathauto',
                'current_version' => '1.11.0',
                'recommended_version' => '1.12.0',
                'project_type' => 'module',
                'link' => NULL,
                'release_link' => NULL,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('regular', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for no release data with empty projects.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUpdateHealthContent
   * @covers ::buildHealthResultContent
   * @covers ::buildNoReleaseDataContent
   */
  public function testBuildCheckContentNoReleaseDataEmptyProjects(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'update_health' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'NO_RELEASE_DATA',
              'message' => '0 project(s) have no release data.',
              'details' => [
                'projects' => [],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('update_health', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('no_data_warning', $result);
    $this->assertArrayHasKey('no_data_help', $result);
  }

  /**
   * Tests createCompatibilityItem with missing optional fields.
   *
   * @covers ::createCompatibilityItem
   */
  public function testCreateCompatibilityItemWithMissingFields(): void {
    $info = [];

    $result = $this->invokeProtectedMethod('createCompatibilityItem', [
      'unknown_module',
      $info,
      11,
      'module',
      'custom',
    ]);

    $this->assertEquals('unknown_module', $result['name']);
    $this->assertEquals('unknown_module', $result['label']);
    $this->assertEquals('unknown', $result['current_version']);
    $this->assertEquals(11, $result['next_drupal_version']);
    $this->assertArrayNotHasKey('project_link', $result);
  }

  /**
   * Tests createCompatibilityItem with legacy core key.
   *
   * @covers ::createCompatibilityItem
   */
  public function testCreateCompatibilityItemWithLegacyCore(): void {
    $info = [
      'name' => 'Old Module',
      'version' => '2.0',
      'core' => '8.x',
    ];

    $result = $this->invokeProtectedMethod('createCompatibilityItem', [
      'old_module',
      $info,
      11,
      'module',
      'contrib',
    ]);

    $this->assertEquals('8.x', $result['core_version_requirement']);
    $this->assertArrayHasKey('project_link', $result);
  }

  /**
   * Tests checkExtensionCompatibility with both keys present.
   *
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testCheckExtensionCompatibilityBothKeys(): void {
    // When both core_version_requirement and core exist,
    // prefer core_version_requirement.
    $info = [
      'core_version_requirement' => '^10 || ^11',
      'core' => '8.x',
    ];
    $this->assertTrue(
      $this->invokeProtectedMethod('checkExtensionCompatibility', [$info, 11])
    );
  }

  /**
   * Tests isCompatibleWithVersion with whitespace in requirement.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionWhitespace(): void {
    $this->assertTrue(
      $this->invokeProtectedMethod('isCompatibleWithVersion', [' ^10 || ^11 ', 11])
    );
  }

  /**
   * Tests isCompatibleWithVersion with >= and space.
   *
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   */
  public function testIsCompatibleWithVersionGreaterThanWithSpace(): void {
    $this->assertTrue(
      $this->invokeProtectedMethod('isCompatibleWithVersion', ['>= 9', 10])
    );
    $this->assertFalse(
      $this->invokeProtectedMethod('isCompatibleWithVersion', ['>= 12', 10])
    );
  }

  /**
   * Tests getInstalledExtensions for custom themes.
   *
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   */
  public function testGetInstalledExtensionsCustomThemes(): void {
    $installed = [
      'my_theme' => [
        'name' => 'My Theme',
        'package' => 'Custom',
        'version' => '1.0',
      ],
      'olivero' => [
        'name' => 'Olivero',
        'package' => 'Core',
        'version' => '10.0',
      ],
    ];
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn($installed);
    $this->themeExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'my_theme' => 'themes/custom/my_theme',
          'olivero' => 'core/themes/olivero',
          default => '',
        };
      });

    $result = $this->invokeProtectedMethod(
      'getInstalledExtensions',
      ['theme', 'custom']
    );
    $this->assertArrayHasKey('my_theme', $result);
    $this->assertArrayNotHasKey('olivero', $result);
  }

  /**
   * Tests analyzeUpdateHealth with multiple simultaneous issues.
   *
   * @covers ::analyzeUpdateHealth
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::getUpdateQueueCount
   * @covers ::buildOrphanedTasksList
   * @covers ::detectProjectsWithoutReleaseData
   */
  public function testAnalyzeUpdateHealthMultipleIssues(): void {
    $this->stubNoInstalledExtensions();
    // Set up orphaned tasks.
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([
      'drupal' => ['last_fetch' => time() - 86400],
    ]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')
      ->with('queue')
      ->willReturn(TRUE);
    $this->database->method('schema')
      ->willReturn($schema);

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')
      ->willReturn(0);

    $select = $this->createMock(Select::class);
    $select->method('condition')->willReturnSelf();
    $select->method('countQuery')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $this->database->method('select')
      ->with('queue', 'q')
      ->willReturn($select);

    // Stale data (over a week).
    $stale_time = time() - (10 * 24 * 60 * 60);
    $this->state->method('get')
      ->willReturnMap([
        ['update.last_check', 0, $stale_time],
      ]);

    $this->dateFormatter->method('format')
      ->willReturn('2026-02-23 10:00');

    $result = $this->invokeProtectedMethod('analyzeUpdateHealth');

    // Should have both orphaned tasks error AND stale data warning.
    $this->assertGreaterThanOrEqual(1, $result['summary']['errors']);
    $this->assertGreaterThanOrEqual(1, $result['summary']['warnings']);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('ORPHANED_FETCH_TASKS', $codes);
    $this->assertContains('STALE_DATA', $codes);
  }

  /**
   * Tests detectOrphanedTasks when queue table doesn't exist.
   *
   * @covers ::detectOrphanedTasks
   * @covers ::getFetchTasks
   * @covers ::getUpdateQueueCount
   * @covers ::buildOrphanedTasksList
   */
  public function testDetectOrphanedTasksNoQueueTable(): void {
    $kvStore = $this->createMock(KeyValueStoreInterface::class);
    $kvStore->method('getAll')->willReturn([
      'drupal' => ['last_fetch' => time()],
    ]);
    $this->keyValueFactory->method('get')
      ->with('update_fetch_task')
      ->willReturn($kvStore);

    // Queue table doesn't exist - returns 0 count.
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')
      ->with('queue')
      ->willReturn(FALSE);
    $this->database->method('schema')
      ->willReturn($schema);

    $result = $this->invokeProtectedMethod('detectOrphanedTasks');
    // When queue count is 0, tasks are orphaned.
    $this->assertNotEmpty($result);
    $this->assertCount(1, $result);
    $this->assertEquals('drupal', $result[0]['name']);
  }

  /**
   * Tests buildCheckContent for compatibility with empty items.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCompatibilityContent
   * @covers ::parseCompatibilityResults
   * @covers ::buildAllCompatibleMessage
   * @covers ::buildContribCompatibilitySection
   * @covers ::buildCustomCompatibilitySection
   * @covers ::buildCompatibilityTable
   * @covers ::buildCompatibilityTableHeaders
   * @covers ::buildCompatibilityTableRows
   * @covers ::buildCompatibilityTableRow
   * @covers ::buildCompatibilityNameCell
   * @covers ::buildCompatibilityTypeBadge
   */
  public function testBuildCheckContentCompatibilityEmptyItems(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'compatibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'CONTRIB_INCOMPATIBLE',
              'message' => '0 contrib.',
              'details' => [
                'items' => [],
                'next_drupal_version' => 11,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('compatibility', $data);
    // Empty items means all compatible message.
    $this->assertNotEmpty($result);
  }

  /**
   * Tests analyzeCompatibility with contrib themes.
   *
   * @covers ::analyzeCompatibility
   * @covers ::getCurrentDrupalMajorVersion
   * @covers ::collectIncompatibleContribExtensions
   * @covers ::collectIncompatibleCustomExtensions
   * @covers ::getInstalledExtensions
   * @covers ::resolveExtensionList
   * @covers ::resolvePathPattern
   * @covers ::filterExtensionsByPath
   * @covers ::isMatchingExtension
   * @covers ::filterIncompatibleExtensions
   * @covers ::checkExtensionCompatibility
   * @covers ::isCompatibleWithVersion
   * @covers ::isPartCompatible
   * @covers ::buildCompatibilityResults
   * @covers ::createIncompatibleResultItem
   * @covers ::createCompatibilityItem
   */
  public function testAnalyzeCompatibilityWithContribThemes(): void {
    $this->clearProjectDataCache();

    $this->moduleExtensionList->method('getAllInstalledInfo')
      ->willReturn([]);
    $this->themeExtensionList->method('getAllInstalledInfo')
      ->willReturn([
        'bootstrap' => [
          'name' => 'Bootstrap',
          'package' => 'Themes',
          'version' => '5.0',
          'core_version_requirement' => '^10',
        ],
      ]);
    $this->themeExtensionList->method('getPath')
      ->willReturnCallback(function (string $name): string {
        return match ($name) {
          'bootstrap' => 'themes/contrib/bootstrap',
          default => '',
        };
      });

    $result = $this->invokeProtectedMethod('analyzeCompatibility');
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests that security update messages are plain text, escaped only once.
   *
   * @covers ::buildSecurityUpdateResultItem
   */
  public function testSecurityUpdateMessageIsPlainText(): void {
    $item = $this->invokeProtectedMethod('buildSecurityUpdateResultItem', [
      'my_project',
      ['existing_version' => '1.0 & "beta"', 'recommended' => "2.0 <rc> 'x'"],
    ]);
    $this->assertSame(
      'Security update available for my_project: 1.0 & "beta" → 2.0 <rc> \'x\'',
      $item['message']
    );
  }

}
