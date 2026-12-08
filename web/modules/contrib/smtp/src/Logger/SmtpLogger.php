<?php

declare(strict_types=1);

namespace Drupal\smtp\Logger;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannel;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\RfcLogLevel;

/**
 * A logger channel that drops records below the configured SMTP log level.
 */
final class SmtpLogger extends LoggerChannel {

  /**
   * The log level.
   *
   * @var int
   */
  protected $logLevel;

  /**
   * Constructs a SmtpLogger object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   */
  public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelInterface $logger) {
    parent::__construct('smtp');
    $this->logLevel = $config_factory->get('smtp.settings')->get('log_level') ?? RfcLogLevel::ERROR;
    $this->addLogger($logger);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, $message, array $context = []): void {
    // $message is left untyped so the signature is also valid on Drupal 9.5,
    // where the parent method does not declare a type.
    // Levels follow RFC 5424: the lower the number, the more severe.
    $severity = is_string($level) ? $this->levelTranslation[$level] : $level;
    if ($severity > $this->logLevel) {
      return;
    }
    parent::log($level, $message, $context);
  }

}
