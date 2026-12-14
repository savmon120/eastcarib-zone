<?php

declare(strict_types=1);

namespace Drupal\Tests\easy_breadcrumb\Functional;

use Drupal\comment\Entity\Comment;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\Core\Url;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that 404 pages do not recurse while building the breadcrumb.
 *
 * Core's PathBasedBreadcrumbBuilder could loop until memory was exhausted on a
 * 404 page whose original path throws NotFoundHttpException during route
 * matching, such as a comment reply URL with an invalid field name.
 *
 * @see \Drupal\Tests\easy_breadcrumb\Kernel\EasyBreadcrumbNotFoundExceptionTest
 *
 * @group easy_breadcrumb
 */
#[Group('easy_breadcrumb')]
#[RunTestsInSeparateProcesses]
class EasyBreadcrumbNotFoundRecursionTest extends EasyBreadcrumbBrowserTestBase {

  use CommentTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'comment',
    'easy_breadcrumb',
    'node',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Lower the memory limit of the test site so that a recursion fails fast
    // with a fatal error instead of exhausting the default limit.
    $settings_filename = $this->siteDirectory . '/settings.php';
    chmod($settings_filename, 0777);
    $settings_php = file_get_contents($settings_filename);
    $settings_php .= "\nini_set('memory_limit', '128M');\n";
    file_put_contents($settings_filename, $settings_php);
  }

  /**
   * Tests a comment reply URL with an invalid field name.
   */
  public function testCommentReplyInvalidFieldName(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->addDefaultCommentField('node', 'article');
    $node = $this->drupalCreateNode(['type' => 'article']);
    $comment = Comment::create([
      'entity_type' => 'node',
      'entity_id' => $node->id(),
      'field_name' => 'comment',
      'comment_body' => $this->randomMachineName(),
    ]);
    $comment->save();

    // The comment reply access check throws NotFoundHttpException for an
    // unknown field name, both for this request and when the breadcrumb
    // builder matches this path or one of its parents.
    $this->drupalGet(Url::fromRoute('comment.reply', [
      'entity_type' => 'node',
      'entity' => $node->id(),
      'field_name' => 'ANY_WORDS',
      'pid' => $comment->id(),
    ]));
    $this->assertSession()->pageTextNotContains('Allowed memory size');
    $this->assertSession()->statusCodeEquals(404);
    $this->assertSession()->pageTextContains('Page not found');
    $this->assertSession()->elementExists('css', '#block-breadcrumb');
  }

}
