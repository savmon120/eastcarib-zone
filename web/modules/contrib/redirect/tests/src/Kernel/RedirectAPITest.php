<?php

declare(strict_types=1);

namespace Drupal\Tests\redirect\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\redirect\Entity\Redirect;
use Drupal\Core\Language\Language;
use Drupal\Core\Url;
use Drupal\redirect\Exception\RedirectLoopException;
use Drupal\KernelTests\KernelTestBase;

/**
 * Redirect entity and redirect API test coverage.
 *
 * @group redirect
 */
#[Group('redirect')]
#[RunTestsInSeparateProcesses]
class RedirectAPITest extends KernelTestBase {

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = ['redirect', 'link', 'field', 'system', 'user', 'language', 'views', 'path_alias'];

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('redirect');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['redirect']);

    $language = ConfigurableLanguage::createFromLangcode('de');
    $language->save();

  }

  /**
   * Tests the redirect entity's add-form link template.
   */
  public function testAddFormLinkTemplate(): void {
    $redirect = Redirect::create();
    $redirect->setSource('some-url');
    $redirect->setRedirect('node');
    $redirect->save();
    $url = $redirect->toUrl('add-form');
    $this->assertSame('entity.redirect.add_form', $url->getRouteName());
    $this->assertSame('admin/config/search/redirect/add', $url->getInternalPath());
  }

  /**
   * Tests that the deprecated redirect.add route still works.
   */
  #[IgnoreDeprecations]
  public function testDeprecatedAddRoute(): void {
    if (version_compare(\Drupal::VERSION, '11.2', '>=')) {
      $this->expectUserDeprecationMessage('The "redirect.add" route is deprecated in redirect:8.x-1.14 and will be removed from redirect:2.0.0. Use the "entity.redirect.add_form" route instead. See https://www.drupal.org/node/3632541');
    }
    $this->assertSame(Url::fromRoute('entity.redirect.add_form')->toString(), Url::fromRoute('redirect.add')->toString());
  }

  /**
   * Test redirect entity logic.
   */
  public function testRedirectEntity() {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    // Create a redirect and test if hash has been generated correctly.
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $storage->create();
    // Test getters prior to any data being set.
    $this->assertSame(0, $redirect->getStatusCode());
    $this->assertIsInt($redirect->getCreated());
    $this->assertSame([], $redirect->getSource());
    $this->assertSame('', $redirect->getSourceUrl());
    $this->assertSame('/', $redirect->getSourcePathWithQuery());
    $this->assertSame([], $redirect->getRedirect());
    $this->assertNull($redirect->getRedirectUrl());
    $this->assertSame([], $redirect->getRedirectOptions());
    $this->assertNull($redirect->getRedirectOption('foo'));
    $this->assertNull($redirect->getHash());

    $redirect->setSource('some-url', ['key' => 'val']);
    $redirect->setRedirect('node');

    $redirect->save();
    $this->assertEquals(Redirect::generateHash('some-url', ['key' => 'val'], Language::LANGCODE_NOT_SPECIFIED), $redirect->getHash());
    // Update the redirect source query and check if hash has been updated as
    // expected.
    $redirect->setSource('some-url', ['key1' => 'val1']);
    $redirect->save();
    $this->assertEquals(Redirect::generateHash('some-url', ['key1' => 'val1'], Language::LANGCODE_NOT_SPECIFIED), $redirect->getHash());
    // Update the redirect source path and check if hash has been updated as
    // expected.
    $redirect->setSource('another-url', ['key1' => 'val1']);
    $redirect->save();
    $this->assertEquals(Redirect::generateHash('another-url', ['key1' => 'val1'], Language::LANGCODE_NOT_SPECIFIED), $redirect->getHash());
    // Update the redirect language and check if hash has been updated as
    // expected.
    $redirect->setLanguage('de');
    $redirect->save();
    $this->assertEquals(Redirect::generateHash('another-url', ['key1' => 'val1'], 'de'), $redirect->getHash());
    // Create a few more redirects to test the select.
    for ($i = 0; $i < 5; $i++) {
      /** @var \Drupal\redirect\Entity\Redirect $redirect */
      $redirect = $storage->create();
      $redirect->setSource($this->randomMachineName());
      $redirect->save();
    }
    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');
    $redirect = $repository->findMatchingRedirect('another-url', ['key1' => 'val1'], 'de');
    if (!empty($redirect)) {
      $this->assertEquals($redirect->getSourceUrl(), '/another-url?key1=val1');
    }
    else {
      $this->fail('Failed to find matching redirect.');
    }

    // Load the redirect based on url.
    $redirects = $repository->findBySourcePath('another-url');
    $redirect = array_shift($redirects);
    if (!empty($redirect)) {
      $this->assertEquals($redirect->getSourceUrl(), '/another-url?key1=val1');
    }
    else {
      $this->fail('Failed to find redirect by source path.');
    }

    // Test passthrough_querystring.
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $storage->create();
    $redirect->setSource('a-different-url');
    $redirect->setRedirect('node');
    $redirect->save();
    $redirect = $repository->findMatchingRedirect('a-different-url', ['key1' => 'val1'], 'de');
    if (!empty($redirect)) {
      $this->assertEquals($redirect->getSourceUrl(), '/a-different-url');
    }
    else {
      $this->fail('Failed to find redirect by source path with query string.');
    }

    // Add another redirect to the same path, with a query. This should always
    // be found before the source without a query set.
    /** @var \Drupal\redirect\Entity\Redirect $new_redirect */
    $new_redirect = $storage->create();
    $new_redirect->setSource('a-different-url', ['foo' => 'bar']);
    $new_redirect->setRedirect('node');
    $new_redirect->save();
    $found = $repository->findMatchingRedirect('a-different-url', ['foo' => 'bar'], 'de');
    if (!empty($found)) {
      $this->assertEquals($found->getSourceUrl(), '/a-different-url?foo=bar');
    }
    else {
      $this->fail('Failed to find a redirect by source path with query string.');
    }

    // Add a redirect to an external URL.
    /** @var \Drupal\redirect\Entity\Redirect $external_redirect */
    $external_redirect = $storage->create();
    $external_redirect->setSource('google');
    $external_redirect->setRedirect('https://google.com');
    $external_redirect->save();
    $found = $repository->findMatchingRedirect('google');
    if (!empty($found)) {
      $this->assertEquals($found->getRedirectUrl()->toString(), 'https://google.com');
    }
    else {
      $this->fail('Failed to find a redirect for google.');
    }

    // Hashes should be case-insensitive since the source paths are.
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $storage->create();
    $redirect->setSource('Case-Sensitive-Path');
    $redirect->setRedirect('node');
    $redirect->save();
    $found = $repository->findBySourcePath('case-sensitive-path');
    if (!empty($found)) {
      $found = reset($found);
      $this->assertEquals($found->getSourceUrl(), '/Case-Sensitive-Path');
    }
    else {
      $this->fail('findBySourcePath is case sensitive');
    }
    $found = $repository->findMatchingRedirect('case-sensitive-path');
    if (!empty($found)) {
      $this->assertEquals($found->getSourceUrl(), '/Case-Sensitive-Path');
    }
    else {
      $this->fail('findMatchingRedirect is case sensitive.');
    }
  }

  /**
   * Test disabled redirect entity logic.
   */
  public function testDisabledRedirectEntity(): void {
    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');

    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $this->container->get('entity_type.manager')->getStorage('redirect')->create();
    $redirect->setSource('test-disabled-source');
    $redirect->setRedirect('http://test-disabled-destination.com');
    $redirect->setUnpublished();
    $redirect->save();

    // Test RedirectRepository::findMatchingRedirect().
    $found_matching = $repository->findMatchingRedirect('test-disabled-source');
    $this->assertEmpty($found_matching);

    // Test RedirectRepository::findBySourcePath().
    $found_source = $repository->findBySourcePath('test-disabled-source');
    $this->assertEmpty($found_source);

    // Test RedirectRepository::findByDestinationUri().
    $found_destination = $repository->findByDestinationUri(['http://test-disabled-destination.com']);
    $this->assertEmpty($found_destination);

    // Enable the redirect and check that it can be found by all API methods.
    $redirect->setPublished();
    $redirect->save();

    $found_matching = $repository->findMatchingRedirect('test-disabled-source');
    $this->assertEquals('/test-disabled-source', $found_matching->getSourceUrl());

    $found_source = array_values($repository->findBySourcePath('test-disabled-source'));
    $this->assertEquals('/test-disabled-source', $found_source[0]->getSourceUrl());

    $found_destination = array_values($repository->findByDestinationUri(['http://test-disabled-destination.com']));
    $this->assertEquals('http://test-disabled-destination.com', $found_destination[0]->getRedirectUrl()->toString());
  }

  /**
   * Tests the limit of RedirectRepository::findByDestinationUri().
   */
  public function testFindByDestinationUriLimit(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $ids = [];
    foreach (['first-source', 'second-source', 'third-source'] as $source) {
      /** @var \Drupal\redirect\Entity\Redirect $redirect */
      $redirect = $storage->create();
      $redirect->setSource($source);
      $redirect->setRedirect('test-destination');
      $redirect->save();
      $ids[] = $redirect->id();
    }

    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');
    $found = $repository->findByDestinationUri(['internal:/test-destination']);
    $this->assertEquals($ids, array_keys($found));

    // With a limit, the redirects with the lowest IDs are returned.
    $found = $repository->findByDestinationUri(['internal:/test-destination'], 2);
    $this->assertEquals([$ids[0], $ids[1]], array_keys($found));
  }

  /**
   * Test slash is removed from source path in findMatchingRedirect.
   */
  public function testDuplicateRedirectEntry() {
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $this->container->get('entity_type.manager')->getStorage('redirect')->create();
    // The trailing slash should be removed on pre-save.
    $redirect->setSource('/foo/foo/', []);
    $redirect->setRedirect('foo');
    $redirect->save();

    $redirect_repository = \Drupal::service('redirect.repository');
    $matched_redirect = $redirect_repository->findMatchingRedirect('/foo/foo', [], 'en-AU');
    $this->assertNotNull($matched_redirect);

    $null_redirect = $redirect_repository->findMatchingRedirect('/foo/foo-bar', [], 'en-AU');
    $this->assertNull($null_redirect);
  }

  /**
   * Test redirect_sort_recursive().
   */
  public function testSortRecursive() {
    $test_cases = [
      [
        'input' => ['b' => 'aa', 'c' => ['c2' => 'aa', 'c1' => 'aa'], 'a' => 'aa'],
        'expected' => ['a' => 'aa', 'b' => 'aa', 'c' => ['c1' => 'aa', 'c2' => 'aa']],
        'callback' => 'ksort',
      ],
    ];
    foreach ($test_cases as $test_case) {
      $output = $test_case['input'];
      Redirect::sortRecursive($output, $test_case['callback']);
      $this->assertSame($test_case['expected'], $output);
    }
  }

  /**
   * Test loop detection.
   */
  public function testLoopDetection() {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    // Add a chained redirect that isn't a loop.
    /** @var \Drupal\redirect\Entity\Redirect $one */
    $one = $storage->create();
    $one->setSource('my-path');
    $one->setRedirect('node');
    $one->save();
    /** @var \Drupal\redirect\Entity\Redirect $two */
    $two = $storage->create();
    $two->setSource('second-path');
    $two->setRedirect('my-path');
    $two->save();
    /** @var \Drupal\redirect\Entity\Redirect $three */
    $three = $storage->create();
    $three->setSource('third-path');
    $three->setRedirect('second-path');
    $three->save();

    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');
    $found = $repository->findMatchingRedirect('third-path');
    if (!empty($found)) {
      $this->assertEquals($found->getRedirectUrl()->toString(), '/node', 'Chained redirects properly resolved in findMatchingRedirect.');
    }
    else {
      $this->fail('Failed to resolve a chained redirect.');
    }

    // Create a loop.
    $one->setRedirect('third-path');
    $one->save();
    try {
      $repository->findMatchingRedirect('third-path');
      $this->fail('Failed to detect a redirect loop.');
    }
    catch (RedirectLoopException) {
    }
  }

  /**
   * Test loop detection reset.
   */
  public function testLoopDetectionReset() {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    // Add a chained redirect that isn't a loop.
    /** @var \Drupal\redirect\Entity\Redirect $source */
    $source = $storage->create();
    $source->setSource('source-redirect');
    $source->setRedirect('target');
    $source->save();

    /** @var \Drupal\redirect\Entity\Redirect $target */
    $target = $storage->create();
    $target->setSource('target');
    $target->setRedirect('second-target');
    $target->save();

    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');
    $found = $repository->findMatchingRedirect('target');
    $this->assertEquals($target->id(), $found->id());

    $found = $repository->findMatchingRedirect('source-redirect');
    $this->assertEquals($target->id(), $found->id());
  }

  /**
   * Test loop detection reset when recursion exits early.
   */
  public function testLoopDetectionResetOnEarlyReturn(): void {
    $source = 'absolute-source';
    $target = \Drupal::request()->getSchemeAndHttpHost() . '/absolute-target';

    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = \Drupal::entityTypeManager()->getStorage('redirect')->create();
    $redirect->setSource($source);
    $redirect->setRedirect($target);
    $redirect->save();

    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');

    $first = $repository->findMatchingRedirect($source);
    $this->assertNotNull($first);
    $this->assertSame($target, $first->getRedirectUrl()->toString());

    $second = $repository->findMatchingRedirect($source);
    $this->assertNotNull($second);
    $this->assertSame($target, $second->getRedirectUrl()->toString());
  }

  /**
   * Test multilingual redirects.
   */
  public function testMultilingualCases() {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    // Add a redirect for english.
    /** @var \Drupal\redirect\Entity\Redirect $en_redirect */
    $en_redirect = $storage->create();
    $en_redirect->setSource('lang-path');
    $en_redirect->setRedirect('/about');
    $en_redirect->setLanguage('en');
    $en_redirect->save();

    // Add a redirect for germany.
    /** @var \Drupal\redirect\Entity\Redirect $en_redirect */
    $en_redirect = $storage->create();
    $en_redirect->setSource('lang-path');
    $en_redirect->setRedirect('node');
    $en_redirect->setLanguage('de');
    $en_redirect->save();

    // Check redirect for english.
    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');

    $found = $repository->findBySourcePath('lang-path');
    if (!empty($found)) {
      $this->assertEquals($found[1]->getRedirectUrl()->toString(), '/about', 'Multilingual redirect resolved properly.');
      $this->assertEquals($found[1]->get('language')->value, 'en', 'Multilingual redirect resolved properly.');
    }
    else {
      $this->fail('Failed to resolve the multilingual redirect.');
    }

    // Check redirect for germany.
    \Drupal::configFactory()->getEditable('system.site')->set('default_langcode', 'de')->save();
    /** @var \Drupal\redirect\RedirectRepository $repository */
    $repository = \Drupal::service('redirect.repository');
    $found = $repository->findBySourcePath('lang-path');
    if (!empty($found)) {
      $this->assertEquals($found[2]->getRedirectUrl()->toString(), '/node', 'Multilingual redirect resolved properly.');
      $this->assertEquals($found[2]->get('language')->value, 'de', 'Multilingual redirect resolved properly.');
    }
    else {
      $this->fail('Failed to resolve the multilingual redirect.');
    }
  }

  /**
   * Tests \Drupal\redirect\Plugin\Validation\Constraint\UniqueHashValidator.
   */
  public function testDuplicateRedirectHashValidation() {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $redirect = $storage->create();
    $redirect->setSource('lang-path');
    $redirect->setRedirect('/about');
    $this->assertCount(0, $redirect->validate());
    $redirect->save();

    /** @var \Drupal\redirect\Entity\Redirect $redirect2 */
    $redirect2 = $storage->create();
    $redirect2->setSource('lang-path');
    $redirect2->setRedirect('/about');
    $violations = $redirect2->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('The source path <em class="placeholder">lang-path</em> is already being redirected. Do you want to <a href="/admin/config/search/redirect/edit/1">edit the existing redirect</a>?', (string) $violations[0]->getMessage());

    $redirect2->setSource('lang-path?foo=bar');
    $this->assertCount(0, $redirect2->validate());
    $redirect2->save();

    /** @var \Drupal\redirect\Entity\Redirect $redirect3 */
    $redirect3 = $storage->create();
    $redirect3->setSource('lang-path?foo=bar');
    $redirect3->setRedirect('/about');
    $violations = $redirect3->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('The source path <em class="placeholder">lang-path?foo=bar</em> is already being redirected. Do you want to <a href="/admin/config/search/redirect/edit/2">edit the existing redirect</a>?', (string) $violations[0]->getMessage());

    $redirect3->setLanguage('en');
    $this->assertCount(0, $redirect3->validate());
    $redirect3->save();

    /** @var \Drupal\redirect\Entity\Redirect $redirect4 */
    $redirect4 = $storage->create();
    $redirect4->setSource('lang-path?foo=bar');
    $redirect4->setRedirect('/about');
    $redirect4->setLanguage('en');
    $violations = $redirect4->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('The source path <em class="placeholder">lang-path?foo=bar</em> is already being redirected. Do you want to <a href="/admin/config/search/redirect/edit/3">edit the existing redirect</a>?', (string) $violations[0]->getMessage());
  }

  /**
   * Tests that the source formatter escapes HTML in the source path.
   */
  public function testSourceFormatterEscapesHtml() {
    $redirect = Redirect::create();
    $redirect->setSource('newsletter"><img src=/beacon>');
    $redirect->setRedirect('/user');
    $redirect->save();

    $build = $redirect->get('redirect_source')->view(['type' => 'redirect_source', 'label' => 'hidden']);
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringNotContainsString('<img', $output);
    $this->assertStringContainsString('/newsletter&quot;&gt;&lt;img src=/beacon&gt;', $output);
  }

}
