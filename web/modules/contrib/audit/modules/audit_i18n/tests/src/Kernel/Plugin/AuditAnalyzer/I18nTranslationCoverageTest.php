<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_i18n\Kernel\Plugin\AuditAnalyzer;

use Drupal\KernelTests\KernelTestBase;
use Drupal\audit\AuditAnalyzerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which languages the interface translation coverage is measured for.
 *
 * Reproduces a site whose default language is Spanish with English as a
 * secondary language and locale.settings:translate_english disabled.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class I18nTranslationCoverageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'language',
    'locale',
    'audit',
    'audit_i18n',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', [
      'locales_source',
      'locales_target',
      'locales_location',
      'locale_file',
    ]);
    $this->installConfig(['system', 'language', 'locale', 'audit', 'audit_i18n']);
    $this->config('locale.settings')
      ->set('translation.import_enabled', FALSE)
      ->save();

    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->config('system.site')->set('default_langcode', 'es')->save();
    \Drupal::languageManager()->reset();

    // Ten English source strings, seven of them translated to Spanish.
    $storage = \Drupal::service('locale.storage');
    for ($i = 1; $i <= 10; $i++) {
      $source = $storage->createString(['source' => "Source string $i"])->save();
      if ($i <= 7) {
        $storage->createTranslation([
          'lid' => $source->getId(),
          'language' => 'es',
          'translation' => "Translated string $i",
        ])->save();
      }
    }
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
   * Tests a non-English default language is measured and English is not.
   */
  public function testDefaultSpanishMeasuredAndEnglishSkipped(): void {
    $this->assertFalse((bool) $this->config('locale.settings')->get('translate_english'));
    $this->assertSame('es', \Drupal::languageManager()->getDefaultLanguage()->getId());

    $result = $this->runAnalyzer();
    $stats = $result['stats']['translation_stats'];

    $this->assertSame(['es'], array_keys($stats));
    $this->assertSame(70.0, $stats['es']['percentage']);

    $coverage_langcodes = [];
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'TRANSLATION_COVERAGE') {
        $coverage_langcodes[] = $item['details']['langcode'];
      }
    }
    $this->assertSame(['es'], $coverage_langcodes);
    $this->assertSame(70, $result['score']['factors']['translation_coverage']['score']);
  }

  /**
   * Tests English is measured when English interface translation is enabled.
   */
  public function testEnglishMeasuredWhenTranslateEnglishEnabled(): void {
    $this->config('locale.settings')->set('translate_english', TRUE)->save();

    $stats = $this->runAnalyzer()['stats']['translation_stats'];

    $this->assertEqualsCanonicalizing(['en', 'es'], array_keys($stats));
    $this->assertSame(0.0, $stats['en']['percentage']);
  }

}
