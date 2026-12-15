<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Drush\Commands;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Command\AuditFiltersCommand;
use Drupal\audit\Command\AuditListCommand;
use Drupal\audit\Command\AuditRunCommand;
use Drupal\audit\Drush\Commands\AuditCommands;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Tests\UnitTestCase;
use Drush\Attributes\Command;
use Drush\Commands\DrushCommands;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Unit tests for the thin AuditCommands Drush front-end.
 *
 * The CLI logic is covered by AuditCommandHandlerTest; these tests prove the
 * Drush front-end builds the handler and passes the options through.
 *
 * @coversDefaultClass \Drupal\audit\Drush\Commands\AuditCommands
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditCommandsTest extends UnitTestCase {

  /**
   * The command under test.
   *
   * @var \Drupal\audit\Drush\Commands\AuditCommands
   */
  protected $commands;

  /**
   * The mocked audit runner.
   *
   * @var \Drupal\audit\Service\AuditRunner&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $runner;

  /**
   * The mocked plugin manager.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $pluginManager;

  /**
   * The mocked score storage.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $scoreStorage;

  /**
   * The buffered output for testing.
   *
   * @var \Symfony\Component\Console\Output\BufferedOutput
   */
  protected $output;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists(DrushCommands::class)) {
      $this->markTestSkipped('The DrushCommands base class is not available: Drush is not installed, or it is Drush 15 or later.');
    }

    $this->runner = $this->createMock(AuditRunner::class);
    $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $this->scoreStorage = $this->createMock(AuditScoreStorage::class);
    $this->output = new BufferedOutput();

    $this->commands = new AuditCommands(
      $this->runner,
      $this->pluginManager,
      $this->scoreStorage,
    );
    $this->commands->setInput(new ArrayInput([]));
    $this->commands->setOutput($this->output);
  }

  /**
   * Tests audit:list delegates to the handler.
   *
   * @covers ::listAnalyzers
   * @covers ::handler
   */
  public function testListAnalyzersDelegates(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => [
        'id' => 'status',
        'label' => 'Status Analyzer',
        'description' => 'Checks system status.',
        'weight' => 0,
      ],
    ]);

    $exitCode = $this->commands->listAnalyzers(['format' => 'json']);

    $this->assertSame(0, $exitCode);
    $this->assertStringContainsString('"id": "status"', $this->output->fetch());
  }

  /**
   * Tests audit:run passes --filter and --fail-on to the handler.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerPassesFilterAndFailOn(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => ['id' => 'status', 'label' => 'Status Analyzer', 'description' => 'Test'],
    ]);
    $this->runner->method('runAnalyzer')->with('status')->willReturn([
      'audit_id' => 'status',
      'audit_name' => 'Status Analyzer',
      'status' => 'completed',
      'summary' => ['errors' => 1, 'warnings' => 1, 'notices' => 0, 'total_issues' => 2],
      'findings' => [
        ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
        ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001', 'message' => 'Warning 1'],
      ],
      'score' => ['total' => 75, 'max' => 100, 'grade' => 'C'],
    ]);

    $exitCode = $this->commands->runAnalyzer('status', [
      'format' => 'json',
      'filter' => 'severity:error',
      'fail-on' => 'error',
    ]);

    $this->assertSame(1, $exitCode);
    $decoded = json_decode($this->output->fetch(), TRUE);
    $this->assertSame(['severity' => ['error']], $decoded['filters_applied']);
    $this->assertCount(1, $decoded['findings']);
  }

  /**
   * Tests audit:run fails for an unknown analyzer ID.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerUnknownIdFails(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => ['id' => 'status', 'label' => 'Status Analyzer'],
    ]);

    $exitCode = $this->commands->runAnalyzer('nonexistent', [
      'format' => 'json',
      'filter' => '',
      'fail-on' => 'never',
    ]);

    $this->assertSame(1, $exitCode);
    $this->assertStringContainsString('Available analyzers:', $this->output->fetch());
  }

  /**
   * Tests audit:filters delegates to the handler.
   *
   * @covers ::showFilters
   */
  public function testShowFiltersJson(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => ['id' => 'status', 'label' => 'Status Analyzer'],
    ]);
    $this->runner->method('runAnalyzer')->with('status')->willReturn([
      'findings' => [
        ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
      ],
    ]);

    $exitCode = $this->commands->showFilters('status', ['format' => 'json']);

    $this->assertSame(0, $exitCode);
    $decoded = json_decode($this->output->fetch(), TRUE);
    $this->assertSame('status', $decoded['analyzer_id']);
  }

  /**
   * Tests that both front-ends declare the same command names and aliases.
   *
   * Reads the attribute arguments by reflection; attributes are never
   * instantiated, so this also runs where the dr classes cannot load.
   */
  public function testCommandNamesMatchCoreCliCommands(): void {
    $expected = [
      'audit:list' => ['audit'],
      'audit:run' => ['audit-run'],
      'audit:filters' => ['audit-filters'],
    ];

    $drush = [];
    foreach (['listAnalyzers', 'runAnalyzer', 'showFilters'] as $method) {
      $attributes = (new \ReflectionMethod(AuditCommands::class, $method))->getAttributes(Command::class);
      $arguments = $attributes[0]->getArguments();
      $drush[$arguments['name']] = $arguments['aliases'];
    }

    $core = [];
    foreach ([AuditListCommand::class, AuditRunCommand::class, AuditFiltersCommand::class] as $class) {
      $attributes = (new \ReflectionClass($class))->getAttributes(AsCommand::class);
      $arguments = $attributes[0]->getArguments();
      $core[$arguments['name']] = $arguments['aliases'];
    }

    $this->assertSame($expected, $drush);
    $this->assertSame($expected, $core);
  }

}
