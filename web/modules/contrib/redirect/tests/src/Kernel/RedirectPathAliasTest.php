<?php

declare(strict_types=1);

namespace Drupal\Tests\redirect\Kernel;

use Drupal\Core\Language\LanguageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\redirect\Entity\Redirect;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the redirects that are deleted when a path alias is saved.
 *
 * @group redirect
 */
#[Group('redirect')]
#[RunTestsInSeparateProcesses]
class RedirectPathAliasTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'redirect',
    'link',
    'field',
    'system',
    'user',
    'language',
    'views',
    'path_alias',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('redirect');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['redirect']);

    ConfigurableLanguage::createFromLangcode('de')->save();
  }

  /**
   * Tests that a new alias deletes the redirects from the same path.
   */
  public function testRedirectsDeletedOnAliasInsert(): void {
    $redirects = $this->createRedirects();

    // The redirects in the language of the alias and the ones that are not
    // language specific would both be found for a request to the alias, so
    // both are deleted. Redirects in another language or from another path
    // are kept.
    PathAlias::create(['path' => '/node/1', 'alias' => '/test-page', 'langcode' => 'en'])->save();
    $this->assertRedirects([$redirects['de'], $redirects['other'], $redirects['other_und']]);

    // An alias in the other language only deletes the redirect in that
    // language.
    PathAlias::create(['path' => '/node/1', 'alias' => '/test-page', 'langcode' => 'de'])->save();
    $this->assertRedirects([$redirects['other'], $redirects['other_und']]);
  }

  /**
   * Tests that a changed alias deletes the redirects from its new path.
   */
  public function testRedirectsDeletedOnAliasUpdate(): void {
    $path_alias = PathAlias::create(['path' => '/node/1', 'alias' => '/old-alias', 'langcode' => 'en']);
    $path_alias->save();
    $redirects = $this->createRedirects();

    $path_alias->setAlias('/test-page');
    $path_alias->save();

    // A redirect from the old alias has been created.
    $created = $this->container->get('redirect.repository')->findMatchingRedirect('old-alias', [], 'en');
    $this->assertInstanceOf(Redirect::class, $created);
    $this->assertSame('internal:/node/1', $created->getRedirect()['uri']);
    $this->assertSame('en', $created->language()->getId());

    $this->assertRedirects([$redirects['de'], $redirects['other'], $redirects['other_und'], $created->id()]);
  }

  /**
   * Creates redirects from the path of an alias and from an unrelated path.
   *
   * @return array
   *   The redirect IDs, keyed by a name for the redirect.
   */
  protected function createRedirects(): array {
    $values = [
      'und' => ['test-page', LanguageInterface::LANGCODE_NOT_SPECIFIED],
      'en' => ['test-page', 'en'],
      'de' => ['test-page', 'de'],
      'other' => ['another-test-page', 'en'],
      'other_und' => ['another-test-page', LanguageInterface::LANGCODE_NOT_SPECIFIED],
    ];
    $ids = [];
    foreach ($values as $name => [$source, $langcode]) {
      $redirect = Redirect::create();
      $redirect->setSource($source);
      $redirect->setRedirect('<front>');
      $redirect->setLanguage($langcode);
      $redirect->setStatusCode(301);
      $redirect->save();
      $ids[$name] = $redirect->id();
    }
    return $ids;
  }

  /**
   * Asserts the redirects that exist.
   *
   * @param array $expected_ids
   *   The IDs of the redirects that are expected to exist.
   */
  protected function assertRedirects(array $expected_ids): void {
    $remaining = [];
    foreach (Redirect::loadMultiple() as $redirect) {
      $remaining[] = $redirect->getSourceUrl() . ' (' . $redirect->language()->getId() . ')';
    }
    $expected = [];
    foreach (Redirect::loadMultiple($expected_ids) as $redirect) {
      $expected[] = $redirect->getSourceUrl() . ' (' . $redirect->language()->getId() . ')';
    }
    $this->assertCount(count($expected_ids), $expected);
    $this->assertSame($expected, $remaining);
  }

}
