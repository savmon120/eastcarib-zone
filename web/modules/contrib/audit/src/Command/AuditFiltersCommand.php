<?php

declare(strict_types=1);

namespace Drupal\audit\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows available filters for an audit analyzer (dr audit:filters).
 */
#[AsCommand(name: 'audit:filters', description: 'Shows available filters for an audit analyzer.', aliases: ['audit-filters'])]
final class AuditFiltersCommand extends AuditCommandBase {

  /**
   * Runs the command.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The command output.
   * @param string $analyzerId
   *   The audit analyzer plugin ID.
   * @param string $format
   *   Output format: table or json.
   *
   * @return int
   *   The command exit code.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument(description: 'The audit analyzer plugin ID.', name: 'analyzerId')]
    string $analyzerId,
    #[Option(description: 'Output format: table or json. Defaults to table.', name: 'format')]
    string $format = 'table',
  ): int {
    return $this->handler($input, $output)->showFilters($analyzerId, ['format' => $format]);
  }

}
