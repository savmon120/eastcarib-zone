<?php

declare(strict_types=1);

namespace Drupal\Tests\easy_breadcrumb\Kernel;

use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Routing\NullRouteMatch;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that 404 pages do not throw a NotFoundHttpException.
 *
 * A NotFoundHttpException thrown while building the breadcrumb on a 404 page
 * is handled by rendering the 404 page again, which builds the breadcrumb
 * again, recursing until memory is exhausted. Core's PathBasedBreadcrumbBuilder
 * was affected by this for paths whose access check throws
 * NotFoundHttpException, such as a comment reply URL with an invalid field
 * name.
 *
 * @group easy_breadcrumb
 */
#[Group('easy_breadcrumb')]
#[RunTestsInSeparateProcesses]
class EasyBreadcrumbNotFoundExceptionTest extends KernelTestBase {

  use CommentTestTrait;
  use ContentTypeCreationTrait;
  use NodeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'comment',
    'easy_breadcrumb',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The comment reply path that throws NotFoundHttpException when matched.
   */
  protected string $invalidReplyPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('comment');
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('comment', ['comment_entity_statistics']);
    $this->installConfig(['comment', 'filter', 'node']);

    $this->createContentType(['type' => 'article']);
    $this->addDefaultCommentField('node', 'article');
    $node = $this->createNode(['type' => 'article']);

    $this->invalidReplyPath = Url::fromRoute('comment.reply', [
      'entity_type' => 'node',
      'entity' => $node->id(),
      'field_name' => 'ANY_WORDS',
      'pid' => 1,
    ])->toString();
  }

  /**
   * Tests building the breadcrumb for the 404 page of an invalid reply path.
   */
  public function testNotFoundPage(): void {
    // Set up the request and routing as DefaultExceptionHtmlSubscriber does
    // for the 404 subrequest: the original path routed to system.404.
    $this->pushRequest($this->invalidReplyPath);
    $route_match = new RouteMatch('system.404', $this->container->get('router.route_provider')->getRouteByName('system.404'));

    $breadcrumb = $this->container->get('easy_breadcrumb.breadcrumb')->build($route_match);
    $this->assertInstanceOf(Breadcrumb::class, $breadcrumb);
  }

  /**
   * Tests building the breadcrumb directly from an invalid reply path.
   *
   * Without a route object the request context is not replaced, so the
   * breadcrumb builder matches the invalid path and its parents itself.
   */
  public function testInvalidPathWithoutRoute(): void {
    $this->pushRequest($this->invalidReplyPath);

    $breadcrumb = $this->container->get('easy_breadcrumb.breadcrumb')->build(new NullRouteMatch());
    $this->assertInstanceOf(Breadcrumb::class, $breadcrumb);
  }

  /**
   * Pushes a request for a path and updates the request context to match.
   *
   * @param string $path
   *   The request path.
   */
  protected function pushRequest(string $path): void {
    $request_stack = $this->container->get('request_stack');
    $request = Request::create($path);
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
    $this->container->get('router.request_context')->fromRequest($request);
  }

}
