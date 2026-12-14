<?php

declare(strict_types=1);

namespace Drupal\smtp;

/**
 * Turns the smtp.advanced settings into PHP stream context options.
 */
final class AdvancedOptions {

  /**
   * Builds the stream context options for PHPMailer::$SMTPOptions.
   *
   * Setting names are the context wrapper and the option joined by two
   * underscores, such as "ssl__verify_peer". Names without that separator,
   * such as "enabled", are not options.
   *
   * @param array $values
   *   The values of the smtp.advanced configuration. The caller decides
   *   whether the advanced settings are enabled at all.
   *
   * @return array
   *   The options, keyed by wrapper and then by option name.
   *
   * @see https://www.php.net/manual/en/context.php
   */
  public static function fromValues(array $values): array {
    $options = [];
    foreach ($values as $key => $value) {
      // An empty string means "not set", so PHP's default applies. FALSE is a
      // real value: it is how peer verification and SNI are switched off.
      if ($value === NULL || $value === '' || !is_scalar($value)) {
        continue;
      }
      $parts = explode('__', (string) $key, 2);
      if (count($parts) < 2 || $parts[1] === '') {
        continue;
      }
      [$wrapper, $option] = $parts;
      $options[$wrapper][$option] = $value;
    }
    return $options;
  }

}
