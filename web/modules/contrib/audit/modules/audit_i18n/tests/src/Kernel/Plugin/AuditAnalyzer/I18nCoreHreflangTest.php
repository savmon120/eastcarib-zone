<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_i18n\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use Drupal\audit\AuditAnalyzerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that core Content Translation counts as an hreflang implementation.
 *
 * Core adds rel="alternate" hreflang links on canonical pages of translatable
 * content entities (ContentTranslationHooks::pageAttachments()).
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class I18nCoreHreflangTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'language',
    'content_translation',
    'audit',
    'audit_i18n',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'language', 'audit', 'audit_i18n']);
    ConfigurableLanguage::createFromLangcode('es')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Runs the i18n analyzer through the container.
   *
   * @return array<string, mixed>
   *   The analyzer output.
   */
  protected function runAnalyzer(): array {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('i18n');
    assert($analyzer instanceof AuditAnalyzerInterface);
    return $analyzer->analyze();
  }

  /**
   * Gets the result codes of an analyzer output.
   *
   * @param array<string, mixed> $result
   *   The analyzer output.
   *
   * @return array<int, string>
   *   The result codes.
   */
  protected function getCodes(array $result): array {
    return array_column($result['results'], 'code');
  }

  /**
   * Tests a translatable bundle makes core a valid hreflang implementation.
   */
  public function testTranslatableBundleIsValidImplementation(): void {
    \Drupal::service('content_translation.manager')->setEnabled('node', 'article', TRUE);

    $result = $this->runAnalyzer();
    $hreflang = $result['stats']['hreflang'];

    $this->assertSame('content_translation', $hreflang['implementation']);
    $this->assertTrue($hreflang['has_hreflang_support']);
    $this->assertSame(['node.article'], $hreflang['translatable_bundles']);
    $this->assertSame([], $hreflang['duplicate_implementations']);
    $this->assertContains('HREFLANG_CORE', $this->getCodes($result));
    $this->assertNotContains('HREFLANG_MISSING', $this->getCodes($result));
    $this->assertSame(90, $result['score']['factors']['hreflang_seo']['score']);
  }

  /**
   * Tests core without translatable bundles emits no hreflang links.
   */
  public function testNoTranslatableBundleIsNotAnImplementation(): void {
    $result = $this->runAnalyzer();

    $this->assertSame('none', $result['stats']['hreflang']['implementation']);
    $this->assertContains('HREFLANG_MISSING', $this->getCodes($result));
    $this->assertSame(0, $result['score']['factors']['hreflang_seo']['score']);
  }

  /**
   * Tests accepting core hreflang acknowledges the finding and scores 100.
   */
  public function testAcceptedCoreHreflangIsAcknowledged(): void {
    \Drupal::service('content_translation.manager')->setEnabled('node', 'article', TRUE);

    $before = $this->runAnalyzer();
    $this->config('audit_i18n.settings')->set('accept_core_hreflang', TRUE)->save();
    $after = $this->runAnalyzer();

    $item_before = array_column($before['results'], NULL, 'code')['HREFLANG_CORE'];
    $item_after = array_column($after['results'], NULL, 'code')['HREFLANG_CORE'];

    $this->assertSame('notice', $item_before['severity']);
    $this->assertSame(90, $before['score']['factors']['hreflang_seo']['score']);
    $this->assertSame('info', $item_after['severity']);
    $this->assertTrue($item_after['details']['acknowledged']);
    $this->assertSame(100, $after['score']['factors']['hreflang_seo']['score']);
    $this->assertSame($before['summary']['notices'] - 1, $after['summary']['notices']);
    $this->assertSame($before['summary']['warnings'], $after['summary']['warnings']);
    $this->assertTrue($after['stats']['hreflang']['core_hreflang_accepted']);
  }

  /**
   * Tests accepting core hreflang does not hide a missing implementation.
   */
  public function testAcceptedCoreHreflangDoesNotHideMissingImplementation(): void {
    $this->config('audit_i18n.settings')->set('accept_core_hreflang', TRUE)->save();

    $result = $this->runAnalyzer();
    $item = array_column($result['results'], NULL, 'code')['HREFLANG_MISSING'];

    $this->assertSame('none', $result['stats']['hreflang']['implementation']);
    $this->assertSame('error', $item['severity']);
    $this->assertSame(0, $result['score']['factors']['hreflang_seo']['score']);
    $this->assertFalse($result['stats']['hreflang']['core_hreflang_accepted']);
  }

}
