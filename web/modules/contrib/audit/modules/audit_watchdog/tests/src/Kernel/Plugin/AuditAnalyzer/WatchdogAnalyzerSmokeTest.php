<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_watchdog\Kernel\Plugin\AuditAnalyzer;

use Drupal\Tests\audit\Kernel\AnalyzerKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Container wiring and analyze() smoke test for the watchdog analyzer.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class WatchdogAnalyzerSmokeTest extends AnalyzerKernelTestBase {

  protected const PLUGIN_ID = 'watchdog';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
    'audit',
    'audit_watchdog',
  ];

  /**
   * Tests that ignore patterns leave matching entries out of counts and lists.
   */
  public function testIgnorePatternsExcludeMatchingEntries(): void {
    $this->installSchema('dblog', ['watchdog']);
    $now = \Drupal::time()->getCurrentTime();
    $entries = [
      ['cron', 'Attempting to re-run cron while it is already running.', [], 4],
      [
        'php',
        '%type: @message in %function (line %line of %file).',
        [
          '%type' => 'Error',
          '@message' => 'Call to undefined function foo()',
          '%function' => 'eval()',
          '%line' => 1,
          '%file' => "/app/vendor/drush/drush/src/Commands/core/PhpCommands.php(33) : eval()'d code",
        ],
        3,
      ],
      ['mymodule', 'Import failed.', [], 3],
    ];
    foreach ($entries as [$type, $message, $variables, $severity]) {
      \Drupal::database()->insert('watchdog')->fields([
        'uid' => 0,
        'type' => $type,
        'message' => $message,
        'variables' => serialize($variables),
        'severity' => $severity,
        'location' => '',
        'hostname' => '127.0.0.1',
        'timestamp' => $now,
      ])->execute();
    }

    $result = $this->analyzer->analyze();
    $this->assertSame(3, $result['bucket_stats']['bucket_24h']['total']);
    $this->assertCount(3, $result['_files']['bucket_24h']['results']);

    \Drupal::configFactory()->getEditable('audit_watchdog.settings')
      ->set('ignore_patterns', "Attempting to re-run cron\neval()'d code")
      ->save();

    $result = $this->analyzer->analyze();
    $stats = $result['bucket_stats']['bucket_24h'];
    $this->assertSame(1, $stats['total']);
    $this->assertSame(0, $stats['php_errors']['errors']);
    $this->assertSame(['errors' => 1, 'warnings' => 0], $stats['log_errors']);
    $items = $result['_files']['bucket_24h']['results'];
    $this->assertCount(1, $items);
    $this->assertSame('[mymodule/Error] Import failed.', $items[0]['message']);
  }

  /**
   * Tests that only the newest entries within the dblog row limit are read.
   */
  public function testRowLimitBoundsTheAnalyzedEntries(): void {
    $this->installSchema('dblog', ['watchdog']);
    $now = \Drupal::time()->getCurrentTime();
    for ($i = 1; $i <= 5; $i++) {
      \Drupal::database()->insert('watchdog')->fields([
        'uid' => 0,
        'type' => 'mymodule',
        'message' => 'Import @number failed.',
        'variables' => serialize(['@number' => $i]),
        'severity' => 3,
        'location' => '',
        'hostname' => '127.0.0.1',
        'timestamp' => $now,
      ])->execute();
    }

    $this->assertSame(5, $this->analyzer->analyze()['bucket_stats']['bucket_24h']['total']);

    \Drupal::configFactory()->getEditable('dblog.settings')
      ->set('row_limit', 3)
      ->save();

    $result = $this->analyzer->analyze();
    $this->assertSame(3, $result['bucket_stats']['bucket_24h']['total']);
    $messages = array_column($result['_files']['bucket_24h']['results'], 'message');
    sort($messages);
    $this->assertSame([
      '[mymodule/Error] Import 3 failed.',
      '[mymodule/Error] Import 4 failed.',
      '[mymodule/Error] Import 5 failed.',
    ], $messages);
  }

  /**
   * Tests that every bucket and category fills its detail table.
   *
   * Guards the per-bucket UNION ALL detail query, which must be accepted by
   * every database driver (SQLite rejects parenthesized compound members).
   */
  public function testDetailTablesAreFilledForEveryBucket(): void {
    $this->installSchema('dblog', ['watchdog']);
    $now = \Drupal::time()->getCurrentTime();
    $timestamps = [
      'bucket_24h' => $now - 60,
      'bucket_7d' => $now - 3 * 86400,
      'bucket_older' => $now - 30 * 86400,
    ];
    $entries = [
      ['php', 'PHP failure.', 3],
      ['mymodule', 'Import failed.', 4],
      ['page not found', '/missing', 5],
      ['security', 'Suspicious request.', 5],
    ];
    foreach ($timestamps as $timestamp) {
      foreach ($entries as [$type, $message, $severity]) {
        \Drupal::database()->insert('watchdog')->fields([
          'uid' => 0,
          'type' => $type,
          'message' => $message,
          'variables' => serialize([]),
          'severity' => $severity,
          'location' => '',
          'hostname' => '127.0.0.1',
          'timestamp' => $timestamp,
        ])->execute();
      }
    }

    $result = $this->analyzer->analyze();
    foreach (array_keys($timestamps) as $bucket_id) {
      $this->assertSame('PHP failure.', $result['details']['php_errors'][$bucket_id][0]['message'] ?? NULL, $bucket_id);
      $this->assertSame('Import failed.', $result['details']['log_errors'][$bucket_id]['mymodule'][0]['message'] ?? NULL, $bucket_id);
      $this->assertSame('/missing', $result['details']['not_found'][$bucket_id][0]['url'] ?? NULL, $bucket_id);
      $this->assertSame('Suspicious request.', $result['details']['security'][$bucket_id][0]['message'] ?? NULL, $bucket_id);
      $this->assertCount(4, $result['_files'][$bucket_id]['results'], $bucket_id);
    }
  }

  /**
   * Characterization pin: failed-login and query-error counts per bucket.
   */
  public function testFailedLoginAndQueryErrorCountsPerBucket(): void {
    $this->installSchema('dblog', ['watchdog']);
    $now = \Drupal::time()->getCurrentTime();
    $entries = [
      ['user', 'Login attempt failed for admin.', $now - 10],
      ['security', 'Login attempt failed for x.', $now - 2 * 86400],
      ['user', 'Login attempt failed for y.', $now - 30 * 86400],
      ['user', 'Session opened.', $now - 10],
      ['php', 'Error in SELECT foo FROM bar (SQL).', $now - 10],
      ['database', 'SQL SELECT broke.', $now - 3 * 86400],
      ['php', 'SQL only.', $now - 10],
      ['cron', 'SQL SELECT outside the channels.', $now - 10],
      ['database', 'SQL SELECT old one.', $now - 20 * 86400],
      ['database', 'SQL SELECT old two.', $now - 21 * 86400],
    ];
    foreach ($entries as [$type, $message, $timestamp]) {
      \Drupal::database()->insert('watchdog')->fields([
        'uid' => 0,
        'type' => $type,
        'message' => $message,
        'variables' => serialize([]),
        'severity' => 4,
        'location' => '',
        'hostname' => '127.0.0.1',
        'timestamp' => $timestamp,
      ])->execute();
    }
    $ts_24h = $now - 86400;
    $ts_7d = $now - 7 * 86400;
    $count = function (string $method) use ($ts_24h, $ts_7d): array {
      $reflection = new \ReflectionMethod($this->analyzer, $method);
      return $reflection->invoke($this->analyzer, $ts_24h, $ts_7d);
    };

    $this->assertSame(
      ['bucket_24h' => 1, 'bucket_7d' => 1, 'bucket_older' => 1],
      $count('fetchFailedLoginsPerBucket'),
    );
    $this->assertSame(
      ['bucket_24h' => 1, 'bucket_7d' => 1, 'bucket_older' => 2],
      $count('fetchQueryErrorsPerBucket'),
    );

    \Drupal::configFactory()->getEditable('audit_watchdog.settings')
      ->set('ignore_patterns', 'for admin')
      ->save();
    $this->analyzer->analyze();
    $this->assertSame(
      ['bucket_24h' => 0, 'bucket_7d' => 1, 'bucket_older' => 1],
      $count('fetchFailedLoginsPerBucket'),
    );
  }

}
