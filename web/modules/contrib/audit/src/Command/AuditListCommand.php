<?php

declare(strict_types=1);

namespace Drupal\audit\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists all available audit analyzers (dr audit:list).
 */
#[AsCommand(name: 'audit:list', description: 'Lists all available audit analyzers.', aliases: ['audit'])]
final class AuditListCommand extends AuditCommandBase {

  /**
   * Runs the command.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The command output.
   * @param string $format
   *   Output format: table or json.
   *
   * @return int
   *   The command exit code.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Option(description: 'Output format: table or json.', name: 'format')]
    string $format = 'table',
  ): int {
    return $this->handler($input, $output)->listAnalyzers(['format' => $format]);
  }

}
