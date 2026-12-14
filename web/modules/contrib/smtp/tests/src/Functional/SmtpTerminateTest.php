<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the email sending on kernel terminate.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class SmtpTerminateTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp_terminate_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the email sending on kernel terminate.
   */
  public function testSendOnTerminate(): void {
    // Make requests wait for the terminate event. This is what core's
    // WaitTerminateTestTrait does, which does not exist before Drupal 10.2.
    $this->setContainerParameter('drupal.test_wait_terminate', TRUE);
    $this->rebuildContainer();

    $front = Url::fromRoute('<front>');
    $this->drupalGet($front);
    $this->assertSession()->statusCodeEquals(200);
    $last_error = $this->getLastError();
    $this->assertEmpty($last_error, "Sending mail to a terminate event should not cause errors for the anonymous user. Last error: $last_error");

    $user = $this->drupalCreateUser();
    $this->drupalLogin($user);
    $this->drupalGet($front);
    $this->assertSession()->statusCodeEquals(200);
    $last_error = $this->getLastError();
    $this->assertEmpty($last_error, "Sending mail to a terminate event should not cause errors for the authenticated user. Last error: $last_error");
  }

  /**
   * Returns the last error message and clears the error storage.
   */
  protected function getLastError(): ?string {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test');
    /** @var \Drupal\entity_test\Entity\EntityTest[] $errors */
    $errors = $storage->loadMultiple();
    $last_error = end($errors);
    $storage->delete($errors);
    return $last_error ? $last_error->getName() : NULL;
  }

}
