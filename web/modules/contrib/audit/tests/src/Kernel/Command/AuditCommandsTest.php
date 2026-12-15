<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Command;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Kernel tests for the audit commands of Drupal core's dr CLI.
 *
 * Kernel because the risk is container autowiring and console discovery.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditCommandsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_status',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(Option::class)) {
      $this->markTestSkipped('symfony/console < 7.3 has no attributes for invokable commands.');
    }
    parent::setUp();
    if (!$this->container->has('console.command_loader')) {
      $this->markTestSkipped('Drupal core < 11.4 has no console command discovery (dr).');
    }
    $this->installConfig(['system', 'audit']);
    // The user module's runtime requirements query the user tables.
    $this->installEntitySchema('user');
  }

  /**
   * Runs a command through the console command loader.
   *
   * @param string $name
   *   The command name or alias.
   * @param array<string, mixed> $input
   *   The command input.
   *
   * @return \Symfony\Component\Console\Tester\CommandTester
   *   The tester, executed.
   */
  protected function runCommand(string $name, array $input): CommandTester {
    $tester = new CommandTester($this->container->get('console.command_loader')->get($name));
    $tester->execute($input, ['capture_stderr_separately' => TRUE]);
    return $tester;
  }

  /**
   * Tests that all three commands and their aliases are discovered.
   */
  public function testCommandsAreDiscovered(): void {
    $loader = $this->container->get('console.command_loader');
    foreach (['audit:list', 'audit', 'audit:run', 'audit-run', 'audit:filters', 'audit-filters'] as $name) {
      $this->assertTrue($loader->has($name), "The command $name is discovered.");
    }
  }

  /**
   * Tests audit:list with JSON output.
   */
  public function testListJson(): void {
    $tester = $this->runCommand('audit:list', ['--format' => 'json']);

    $this->assertSame(0, $tester->getStatusCode());
    $decoded = json_decode($tester->getDisplay(), TRUE);
    $this->assertContains('status', array_column($decoded['analyzers'], 'id'));
  }

  /**
   * Tests that audit:run defaults to JSON and applies --filter.
   */
  public function testRunDefaultsToJsonAndAppliesFilter(): void {
    $tester = $this->runCommand('audit:run', ['analyzerId' => 'status', '--filter' => 'severity:error']);

    $this->assertSame(0, $tester->getStatusCode());
    $decoded = json_decode($tester->getDisplay(), TRUE);
    $this->assertSame('status', $decoded['audit_id']);
    $this->assertSame(['severity' => ['error']], $decoded['filters_applied']);
  }

  /**
   * Tests that an unknown analyzer ID fails.
   */
  public function testRunUnknownAnalyzerFails(): void {
    $tester = $this->runCommand('audit:run', ['analyzerId' => 'nonexistent']);

    $this->assertSame(1, $tester->getStatusCode());
    $this->assertStringContainsString('Available analyzers:', $tester->getDisplay());
  }

  /**
   * Tests that an invalid --fail-on value fails.
   */
  public function testRunInvalidFailOnFails(): void {
    $tester = $this->runCommand('audit:run', ['analyzerId' => 'status', '--fail-on' => 'bogus']);

    $this->assertSame(1, $tester->getStatusCode());
  }

  /**
   * Tests that audit:filters defaults to a table and supports JSON.
   */
  public function testFiltersDefaultsToTableAndSupportsJson(): void {
    $table = $this->runCommand('audit:filters', ['analyzerId' => 'status']);
    $this->assertStringContainsString('Available Filters for "status"', $table->getDisplay());

    $json = $this->runCommand('audit:filters', ['analyzerId' => 'status', '--format' => 'json']);
    $decoded = json_decode($json->getDisplay(), TRUE);
    $this->assertSame('status', $decoded['analyzer_id']);
  }

}
