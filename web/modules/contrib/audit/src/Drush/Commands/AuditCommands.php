<?php

declare(strict_types=1);

namespace Drupal\audit\Drush\Commands;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Console\AuditCommandHandler;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Style\DrushStyle;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for the Audit module.
 *
 * Provides CLI access to audit analyzers with JSON output optimized
 * for AI consumption and automation pipelines. The logic lives in
 * AuditCommandHandler, shared with the commands for Drupal core's dr CLI.
 */
final class AuditCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a new AuditCommands object.
   *
   * @param \Drupal\audit\Service\AuditRunner $runner
   *   The audit runner service.
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The audit analyzer plugin manager.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The audit score storage service.
   */
  public function __construct(
    #[Autowire(service: 'audit.runner')]
    protected AuditRunner $runner,
    #[Autowire(service: 'plugin.manager.audit_analyzer')]
    protected AuditAnalyzerPluginManager $pluginManager,
    #[Autowire(service: 'audit.score_storage')]
    protected AuditScoreStorage $scoreStorage,
  ) {
    parent::__construct();
  }

  /**
   * Lists all available audit analyzers.
   *
   * Displays a table of all registered audit analyzer plugins with
   * their ID, name, description, and last run status.
   *
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  #[CLI\Command(name: 'audit:list', aliases: ['audit'])]
  #[CLI\Help(description: 'Lists all available audit analyzers.')]
  #[CLI\Option(name: 'format', description: 'Output format: table or json.')]
  #[CLI\Usage(name: 'drush audit', description: 'List all available audit analyzers.')]
  #[CLI\Usage(name: 'drush audit --format=json', description: 'List all available audit analyzers in JSON format.')]
  public function listAnalyzers(array $options = ['format' => 'table']): int {
    return $this->handler()->listAnalyzers($options);
  }

  /**
   * Runs one or more audit analyzers.
   *
   * Executes the specified audit analyzers and outputs results. Use
   * --format=json for AI-optimized structured output. Use --filter to
   * narrow down findings, and --fail-on to gate CI pipelines on the
   * severity of what was found.
   *
   * @param string $analyzerId
   *   The analyzer plugin ID, a comma-separated list of IDs, or "all".
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  #[CLI\Command(name: 'audit:run', aliases: ['audit-run'])]
  #[CLI\Argument(name: 'analyzerId', description: 'The analyzer plugin ID, a comma-separated list of IDs, or "all" to run every enabled analyzer.')]
  #[CLI\Option(name: 'format', description: 'Output format: table or json. Defaults to json.')]
  #[CLI\Option(name: 'filter', description: 'Filter findings by field:value pairs. Multiple filters separated by comma. Fields: severity, category, code, module, check, file (substring match). Example: --filter="severity:warning,category:security".')]
  #[CLI\Option(name: 'fail-on', description: 'Exit with a non-zero code when findings reach this severity: error, warning, any, or never (default). Useful for CI gates and AI agents.')]
  #[CLI\Help(description: 'Runs one or more audit analyzers and displays results.')]
  #[CLI\Usage(name: 'drush audit:run status', description: 'Run the status audit analyzer.')]
  #[CLI\Usage(name: 'drush audit:run all', description: 'Run every enabled analyzer and output combined JSON.')]
  #[CLI\Usage(name: 'drush audit:run status,security', description: 'Run several analyzers in one call.')]
  #[CLI\Usage(name: 'drush audit:run security --filter="severity:warning"', description: 'Run security audit showing only warnings.')]
  #[CLI\Usage(name: 'drush audit:run phpstan --filter="module:audit"', description: 'Run PHPStan audit showing only issues in the audit module.')]
  #[CLI\Usage(name: 'drush audit:run twig --filter="file:themes/custom"', description: 'Show only findings whose file path contains "themes/custom".')]
  #[CLI\Usage(name: 'drush audit:run security --fail-on=error', description: 'Exit 1 if the security audit finds any error.')]
  public function runAnalyzer(
    string $analyzerId,
    array $options = [
      'format' => 'json',
      'filter' => self::REQ,
      'fail-on' => 'never',
    ],
  ): int {
    return $this->handler()->runAnalyzer($analyzerId, $options);
  }

  /**
   * Shows available filters for a specific audit analyzer.
   *
   * Runs the analyzer and inspects the findings to display all available
   * filter dimensions with their possible values and occurrence counts.
   *
   * @param string $analyzerId
   *   The audit analyzer plugin ID.
   * @param array<string, mixed> $options
   *   Command options.
   *
   * @return int
   *   The command exit code.
   */
  #[CLI\Command(name: 'audit:filters', aliases: ['audit-filters'])]
  #[CLI\Argument(name: 'analyzerId', description: 'The audit analyzer plugin ID.')]
  #[CLI\Option(name: 'format', description: 'Output format: table or json. Defaults to table.')]
  #[CLI\Help(description: 'Shows available filters for an audit analyzer.')]
  #[CLI\Usage(name: 'drush audit:filters security', description: 'Show available filters for the security analyzer.')]
  #[CLI\Usage(name: 'drush audit:filters security --format=json', description: 'Show available filters in JSON format.')]
  #[CLI\Usage(name: 'drush audit:filters views', description: 'Show available filters for the views analyzer.')]
  public function showFilters(string $analyzerId, array $options = ['format' => 'table']): int {
    return $this->handler()->showFilters($analyzerId, $options);
  }

  /**
   * Builds the shared handler for this invocation.
   *
   * Drush 14 deprecates DrushCommands::io() and asks commands to build their
   * own DrushStyle. Drush 12 only autoloads DrushStyle inside the Drush
   * runtime, so SymfonyStyle, its parent class, is used where it is missing.
   */
  private function handler(): AuditCommandHandler {
    $style = class_exists(DrushStyle::class)
      ? new DrushStyle($this->input(), $this->output())
      : new SymfonyStyle($this->input(), $this->output());
    return new AuditCommandHandler($this->runner, $this->pluginManager, $this->scoreStorage, $this->output(), $style, $this->logger ?? new NullLogger());
  }

}
