<?php

declare(strict_types=1);

namespace Drupal\audit\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs one or more audit analyzers (dr audit:run).
 */
#[AsCommand(name: 'audit:run', description: 'Runs one or more audit analyzers and displays results.', aliases: ['audit-run'])]
final class AuditRunCommand extends AuditCommandBase {

  /**
   * Runs the command.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The command output.
   * @param string $analyzerId
   *   The analyzer plugin ID, a comma-separated list of IDs, or "all".
   * @param string $format
   *   Output format: table or json.
   * @param string $filter
   *   Filter findings by field:value pairs.
   * @param string $failOn
   *   Severity at which the command exits with a non-zero code.
   *
   * @return int
   *   The command exit code.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument(description: 'The analyzer plugin ID, a comma-separated list of IDs, or "all" to run every enabled analyzer.', name: 'analyzerId')]
    string $analyzerId,
    #[Option(description: 'Output format: table or json. Defaults to json.', name: 'format')]
    string $format = 'json',
    #[Option(description: 'Filter findings by field:value pairs. Multiple filters separated by comma. Fields: severity, category, code, module, check, file (substring match). Example: --filter="severity:warning,category:security".', name: 'filter')]
    string $filter = '',
    #[Option(description: 'Exit with a non-zero code when findings reach this severity: error, warning, any, or never (default). Useful for CI gates and AI agents.', name: 'fail-on')]
    string $failOn = 'never',
  ): int {
    return $this->handler($input, $output)->runAnalyzer($analyzerId, [
      'format' => $format,
      'filter' => $filter,
      'fail-on' => $failOn,
    ]);
  }

}
