<?php

declare(strict_types=1);

namespace Drupal\audit\Command;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Console\AuditCommandHandler;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared constructor and handler builder for the audit dr commands.
 *
 * Carries no #[AsCommand] attribute, so core does not register it.
 */
abstract class AuditCommandBase {

  /**
   * Constructs a new command object.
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
  ) {}

  /**
   * Builds the shared handler for this invocation.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The command output.
   *
   * @return \Drupal\audit\Console\AuditCommandHandler
   *   The handler.
   */
  protected function handler(InputInterface $input, OutputInterface $output): AuditCommandHandler {
    // Log lines go to stderr so they never corrupt JSON on stdout.
    $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    $logger = new ConsoleLogger($errorOutput, [LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL]);
    return new AuditCommandHandler($this->runner, $this->pluginManager, $this->scoreStorage, $output, new SymfonyStyle($input, $output), $logger);
  }

}
