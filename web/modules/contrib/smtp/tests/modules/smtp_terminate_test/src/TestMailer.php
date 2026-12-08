<?php

declare(strict_types=1);

namespace Drupal\smtp_terminate_test;

/**
 * A mailer for testing purposes.
 *
 * @phpcs:disable Drupal.NamingConventions.ValidVariableName.LowerCamelName
 * @phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
 */
final class TestMailer {

  /**
   * The email subject.
   */
  public string $Subject = '';

  /**
   * The email error info.
   */
  public string $ErrorInfo = '';

  /**
   * Sends the email.
   */
  public function Send(): void {
    // Do nothing.
  }

  /**
   * Closes the SMTP connection.
   */
  public function SmtpClose(): void {
    // Do nothing.
  }

}
