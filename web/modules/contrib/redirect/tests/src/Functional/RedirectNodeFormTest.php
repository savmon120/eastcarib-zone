<?php

declare(strict_types=1);

namespace Drupal\Tests\redirect\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\redirect\Entity\Redirect;
use Drupal\Tests\BrowserTestBase;

/**
 * Test the redirect functionality on node forms.
 *
 * @group redirect
 */
#[Group('redirect')]
#[RunTestsInSeparateProcesses]
class RedirectNodeFormTest extends BrowserTestBase {

  /**
   * A normal logged in user.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $webUser;

  /**
   * A user with permission to bypass content access checks, and add redirects.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $adminUser;

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = ['node', 'redirect'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Create Basic page node type.
    if ($this->profile != 'standard') {
      $this->drupalCreateContentType([
        'type' => 'page',
        'name' => 'Basic page',
        'display_submitted' => FALSE,
      ]);
    }

    $this->webUser = $this->drupalCreateUser([
      'access content',
      'create page content',
      'edit own page content',
    ]);

    $this->adminUser = $this->drupalCreateUser([
      'access content',
      'administer redirects',
      'bypass node access',
    ]);
  }

  /**
   * Test redirect functionality on the node edit form.
   */
  public function testNodeForm() {
    // Login as a regular user.
    $this->drupalLogin($this->webUser);

    // Create "Basic page" content with title.
    $settings = [
      'title' => $this->randomMachineName(8),
    ];
    $node = $this->drupalCreateNode($settings);

    // Load the node edit form.
    $this->drupalGet('node/' . $node->id() . '/edit');

    // Make sure the redirect add button is not visible to this regular user.
    $this->assertSession()->responseNotContains('Add URL redirect');

    // Now edit the same node as an admin user.
    $this->drupalLogin($this->adminUser);
    $this->drupalGet('node/' . $node->id() . '/edit');

    // Make sure the redirect add button is visible for the admin user.
    $this->assertSession()->responseContains('Add URL redirect');

    // Make sure the link works as expected.
    $this->clickLink('Add URL redirect');
    $this->assertSession()->addressEquals('admin/config/search/redirect/add');
    $this->assertSession()->fieldValueEquals('edit-redirect-redirect-0-uri', '/node/' . $node->id());
  }

  /**
   * Tests that the node edit form lists a limited number of redirects.
   */
  public function testNodeFormRedirectLimit(): void {
    $node = $this->drupalCreateNode();
    $this->drupalLogin($this->adminUser);

    // Up to 20 redirects to the node are all listed.
    for ($i = 1; $i <= 20; $i++) {
      $this->createRedirect('redirect-source-' . $i, 'node/' . $node->id());
    }
    $this->drupalGet('node/' . $node->id() . '/edit');
    $this->assertSession()->elementsCount('css', '.redirect-table tbody tr', 20);
    $this->assertSession()->pageTextContains('redirect-source-20');
    $this->assertSession()->pageTextNotContains('This list has been truncated');

    // With more redirects, only the first 20 are listed, with a link to the
    // redirect list that shows all of them.
    $this->createRedirect('redirect-source-21', 'node/' . $node->id());
    $this->drupalGet('node/' . $node->id() . '/edit');
    $this->assertSession()->elementsCount('css', '.redirect-table tbody tr', 20);
    $this->assertSession()->pageTextContains('redirect-source-20');
    $this->assertSession()->pageTextNotContains('redirect-source-21');
    $this->assertSession()->pageTextContains('This list has been truncated');

    $this->clickLink('View complete list here.');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals('admin/config/search/redirect');
    $this->assertSession()->fieldValueEquals('redirect_redirect__uri', 'node/' . $node->id());
    $this->assertSession()->pageTextContains('redirect-source-21');
  }

  /**
   * Creates a redirect.
   *
   * @param string $source
   *   The source path.
   * @param string $destination
   *   The destination path.
   */
  protected function createRedirect(string $source, string $destination): void {
    $redirect = Redirect::create();
    $redirect->setSource($source);
    $redirect->setRedirect($destination);
    $redirect->setStatusCode(301);
    $redirect->save();
  }

}
