<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_i18n\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\Database\StatementInterface;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_i18n\Plugin\AuditAnalyzer\I18nAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for I18nAnalyzer plugin.
 *
 * Tests the analysis of internationalization configuration including
 * language setup, translation coverage, multilingual modules, and hreflang SEO.
 *
 * @coversDefaultClass \Drupal\audit_i18n\Plugin\AuditAnalyzer\I18nAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class I18nAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked language manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_i18n\Plugin\AuditAnalyzer\I18nAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->database = $this->createMock(Connection::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);
    // No language.content_settings config: no translatable bundles.
    $this->configFactory->method('listAll')->willReturn([]);
    $this->configFactory->method('loadMultiple')->willReturn([]);

    $plugin_definition = [
      'id' => 'i18n',
      'label' => 'Internationalization Audit',
      'description' => 'Analyzes language configuration and translation status.',
      'menu_title' => 'Internationalization',
      'output_directory' => 'i18n',
      'weight' => 2,
    ];

    $this->analyzer = new I18nAnalyzer(
      [],
      'i18n',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('languageManager', $this->languageManager);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    // @phpstan-ignore argument.type
    $this->analyzer->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpI18nConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);
    // Core's default locale.settings: English is not translated.
    $locale_config = $this->createMock(ImmutableConfig::class);
    $locale_config->method('get')
      ->willReturnCallback(fn(string $key) => $key === 'translate_english' ? FALSE : NULL);

    $this->configFactory->method('get')
      ->willReturnCallback(fn(string $name) => $name === 'locale.settings' ? $locale_config : $config);
  }

  /**
   * Sets up database mocks for translation queries.
   */
  protected function setUpTranslationQueries(): void {
    // Create a mock Select that returns count results.
    $mockSelect = $this->createMock(Select::class);
    $mockSelect->method('condition')->willReturnSelf();
    $mockSelect->method('countQuery')->willReturnSelf();
    $mockSelect->method('execute')->willReturnSelf();
    $mockSelect->method('fetchField')->willReturn('500');

    $this->database->method('select')->willReturn($mockSelect);
  }

  /**
   * Creates a mock language object.
   *
   * @param string $langcode
   *   The language code.
   * @param string $name
   *   The language name.
   * @param bool $isDefault
   *   Whether this is the default language.
   * @param string $direction
   *   The text direction.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Language\LanguageInterface
   *   The mocked language object.
   */
  protected function createMockLanguage(string $langcode, string $name, bool $isDefault = FALSE, string $direction = 'ltr') {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);
    $language->method('getName')->willReturn($name);
    $language->method('isDefault')->willReturn($isDefault);
    $language->method('getDirection')->willReturn($direction);
    return $language;
  }

  /**
   * Tests analyze with monolingual site (single language).
   *
   * @covers ::analyze
   */
  public function testAnalyzeMonolingualSite(): void {
    $english = $this->createMockLanguage('en', 'English', TRUE);
    $this->languageManager->method('getLanguages')->willReturn(['en' => $english]);

    $this->setUpI18nConfig();

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_filename', $result);
    $this->assertEquals('translations', $result['_filename']);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['is_multilingual']);
    $this->assertEquals(1, $result['stats']['languages']);
    $this->assertArrayHasKey('factors', $result['score']);
  }

  /**
   * Tests analyze with multilingual site and all required modules installed.
   *
   * @covers ::analyze
   * @covers ::checkModuleStatus
   */
  public function testAnalyzeMultilingualWithAllModules(): void {
    $english = $this->createMockLanguage('en', 'English', TRUE);
    $spanish = $this->createMockLanguage('es', 'Spanish', FALSE);
    $this->languageManager->method('getLanguages')->willReturn(['en' => $english, 'es' => $spanish]);

    // All required modules installed, but NOT locale to avoid database queries.
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['language', 'content_translation', 'config_translation', 'hreflang'], TRUE);
      });

    $this->setUpI18nConfig();

    $result = $this->analyzer->analyze();

    $this->assertTrue($result['stats']['is_multilingual']);
    $this->assertEquals(2, $result['stats']['languages']);
    $this->assertEquals(3, $result['stats']['modules']['required_installed']);
    $this->assertArrayHasKey('languages', $result);
  }

  /**
   * Tests analyze detects missing required modules.
   *
   * @covers ::analyze
   * @covers ::checkModuleStatus
   */
  public function testAnalyzeMissingRequiredModules(): void {
    $english = $this->createMockLanguage('en', 'English', TRUE);
    $spanish = $this->createMockLanguage('es', 'Spanish', FALSE);
    $this->languageManager->method('getLanguages')->willReturn(['en' => $english, 'es' => $spanish]);

    // No modules installed.
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $this->setUpI18nConfig();

    $result = $this->analyzer->analyze();

    $this->assertEquals(0, $result['stats']['modules']['required_installed']);
    $this->assertEquals(0, $result['stats']['modules']['recommended_installed']);
    // Check that we have warnings in the summary.
    $this->assertArrayHasKey('summary', $result);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests checkHreflangStatus with hreflang module installed.
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusWithHreflangModule(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'hreflang';
      });

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertTrue($status['hreflang_installed']);
    $this->assertEquals('hreflang', $status['implementation']);
    $this->assertTrue($status['has_hreflang_support']);
    $this->assertEquals(0, $errors);
  }

  /**
   * Tests checkHreflangStatus with no implementation (critical SEO issue).
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusMissingImplementation(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertFalse($status['has_hreflang_support']);
    $this->assertEquals('none', $status['implementation']);
    $this->assertGreaterThan(0, $errors);
  }

  /**
   * Tests checkHreflangStatus with metatag but no hreflang submodule.
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusMetatagOnly(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 'metatag';
      });

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertEquals('metatag_only', $status['implementation']);
    $this->assertGreaterThan(0, $warnings);
  }

  /**
   * Sets up config with one translatable node bundle and hreflang settings.
   *
   * @param bool $defer_to_content_translation
   *   The hreflang.settings:defer_to_content_translation value.
   * @param array<string, mixed> $i18n_settings
   *   Values of audit_i18n.settings.
   */
  protected function setUpCoreHreflangConfig(bool $defer_to_content_translation = FALSE, array $i18n_settings = []): void {
    $bundle_config = $this->createMock(ImmutableConfig::class);
    $bundle_config->method('get')->willReturnMap([
      ['third_party_settings.content_translation.enabled', TRUE],
      ['target_entity_type_id', 'node'],
      ['target_bundle', 'article'],
    ]);
    $hreflang_config = $this->createMock(ImmutableConfig::class);
    $hreflang_config->method('get')->willReturnMap([
      ['defer_to_content_translation', $defer_to_content_translation],
    ]);

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('listAll')->willReturn(['language.content_settings.node.article']);
    $config_factory->method('loadMultiple')
      ->willReturn(['language.content_settings.node.article' => $bundle_config]);
    $i18n_config = $this->createMock(ImmutableConfig::class);
    $i18n_config->method('get')->willReturnCallback(fn(string $key) => $i18n_settings[$key] ?? NULL);
    $config_factory->method('get')->willReturnCallback(
      fn(string $name) => match ($name) {
        'hreflang.settings' => $hreflang_config,
        'audit_i18n.settings' => $i18n_config,
        default => $this->createMock(ImmutableConfig::class),
      }
    );
    $this->setProtectedProperty('configFactory', $config_factory);

    $entity_type = $this->createMock(EntityTypeInterface::class);
    $entity_type->method('hasLinkTemplate')->with('canonical')->willReturn(TRUE);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getDefinition')->willReturn($entity_type);
    $this->setProtectedProperty('entityTypeManager', $entity_type_manager);
  }

  /**
   * Tests core hreflang is a valid implementation even with Metatag enabled.
   *
   * Reproduces the reported site: Metatag without metatag_hreflang, and core
   * Content Translation already printing hreflang tags.
   *
   * @covers ::checkHreflangStatus
   * @covers ::getCoreHreflangBundles
   */
  public function testCheckHreflangStatusCoreContentTranslation(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, ['metatag', 'content_translation'], TRUE));
    $this->setUpCoreHreflangConfig();

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame('content_translation', $status['implementation']);
    $this->assertSame(['node.article'], $status['translatable_bundles']);
    $this->assertSame(0, $errors);
    $this->assertSame(0, $warnings);
    $this->assertSame(1, $notices);
    $this->assertFalse($status['core_hreflang_accepted']);
    $this->assertSame(['HREFLANG_CORE'], array_column($results, 'code'));
    // @phpstan-ignore offsetAccess.notFound
    $item = $results[0];
    $this->assertSame('notice', $item['severity']);
    $this->assertArrayNotHasKey('acknowledged', $item['details']);
    foreach (['x-default', 'Views pages', 'translatable bundles: 1', 'Internationalization audit settings'] as $text) {
      $this->assertStringContainsString($text, (string) $item['message']);
    }

    $factor = $this->invokeProtectedMethod('calculateHreflangFactor', [$status]);
    $this->assertSame(90, $factor['score']);
    $this->assertSame('Core Content Translation adds hreflang tags to translatable content (no x-default)', $factor['description']);
  }

  /**
   * Tests accepted core hreflang is acknowledged and scores 100.
   *
   * @covers ::checkHreflangStatus
   * @covers ::calculateHreflangFactor
   * @covers ::isCoreHreflangAccepted
   */
  public function testCheckHreflangStatusCoreAccepted(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, ['metatag', 'content_translation'], TRUE));
    $this->setUpCoreHreflangConfig(FALSE, ['accept_core_hreflang' => TRUE]);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame('content_translation', $status['implementation']);
    $this->assertTrue($status['core_hreflang_accepted']);
    $this->assertSame(0, $errors);
    $this->assertSame(0, $warnings);
    $this->assertSame(0, $notices);
    $this->assertSame(['HREFLANG_CORE'], array_column($results, 'code'));
    // @phpstan-ignore offsetAccess.notFound
    $item = $results[0];
    $this->assertSame('info', $item['severity']);
    $this->assertTrue($item['details']['acknowledged']);
    $this->assertSame('core hreflang accepted in the Internationalization audit settings', $item['details']['acknowledged_reason']);
    $this->assertStringEndsWith('(acknowledged: core hreflang accepted in the Internationalization audit settings)', (string) $item['message']);
    $this->assertSame(['node.article'], $item['details']['translatable_bundles']);

    $factor = $this->invokeProtectedMethod('calculateHreflangFactor', [$status]);
    $this->assertSame(100, $factor['score']);
    $this->assertSame('Core Content Translation hreflang tags accepted in the audit settings', $factor['description']);
  }

  /**
   * Tests accepting core hreflang changes nothing for other implementations.
   *
   * @param array<int, string> $modules
   *   Installed modules.
   * @param string $implementation
   *   Expected implementation.
   * @param string $code
   *   Expected result code.
   * @param string $severity
   *   Expected severity.
   * @param int $score
   *   Expected Hreflang SEO factor score.
   *
   * @covers ::checkHreflangStatus
   * @covers ::calculateHreflangFactor
   * @dataProvider acceptedCoreHreflangUnaffectedProvider
   */
  #[DataProvider('acceptedCoreHreflangUnaffectedProvider')]
  public function testAcceptedCoreHreflangOnlyAffectsCore(array $modules, string $implementation, string $code, string $severity, int $score): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, $modules, TRUE));
    $this->setUpI18nConfig(['accept_core_hreflang' => TRUE]);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame($implementation, $status['implementation']);
    $this->assertFalse($status['core_hreflang_accepted']);
    $this->assertSame([$code], array_column($results, 'code'));
    // @phpstan-ignore offsetAccess.notFound
    $item = $results[0];
    $this->assertSame($severity, $item['severity']);
    $this->assertArrayNotHasKey('acknowledged', $item['details']);

    $factor = $this->invokeProtectedMethod('calculateHreflangFactor', [$status]);
    $this->assertSame($score, $factor['score']);
  }

  /**
   * Data provider for testAcceptedCoreHreflangOnlyAffectsCore().
   *
   * @return array<string, array{array<int, string>, string, string, string, int}>
   *   Scenarios: modules, implementation, code, severity, factor score.
   */
  public static function acceptedCoreHreflangUnaffectedProvider(): array {
    return [
      'metatag only' => [['metatag'], 'metatag_only', 'HREFLANG_METATAG_MISSING', 'warning', 50],
      'none' => [[], 'none', 'HREFLANG_MISSING', 'error', 0],
      'core without translatable bundles' => [['content_translation'], 'none', 'HREFLANG_MISSING', 'error', 0],
      'hreflang module' => [['hreflang'], 'hreflang', 'HREFLANG_OK', 'info', 100],
      'metatag hreflang' => [['metatag', 'metatag_hreflang'], 'metatag_hreflang', 'HREFLANG_METATAG', 'notice', 100],
    ];
  }

  /**
   * Tests the core hreflang status message points to the setting.
   *
   * @covers ::getHreflangStatusMessage
   */
  public function testCoreHreflangStatusMessageNamesTheSetting(): void {
    [$type, $text] = $this->invokeProtectedMethod('getHreflangStatusMessage', ['content_translation']);

    $this->assertSame('success', $type);
    $this->assertStringContainsString('x-default', $text);
    $this->assertStringContainsString('Views pages', $text);
    $this->assertStringContainsString((string) $this->analyzer->buildConfigurationForm([])['accept_core_hreflang']['#title'], $text);
  }

  /**
   * Tests the hreflang module next to core hreflang is flagged as duplicate.
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusDuplicateWithCore(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, ['hreflang', 'content_translation'], TRUE));
    $this->setUpCoreHreflangConfig(FALSE);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame('hreflang', $status['implementation']);
    $this->assertSame(['content_translation', 'hreflang'], $status['duplicate_implementations']);
    $this->assertContains('HREFLANG_DUPLICATE', array_column($results, 'code'));
    $this->assertSame(1, $warnings);
  }

  /**
   * Tests the hreflang module deferring to core is not a duplicate.
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusDeferToCoreIsNotDuplicate(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, ['hreflang', 'content_translation'], TRUE));
    $this->setUpCoreHreflangConfig(TRUE);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame([], $status['duplicate_implementations']);
    $this->assertSame(0, $warnings);
  }

  /**
   * Tests metatag_hreflang next to core is not a duplicate.
   *
   * Metatag: Hreflang removes core's hreflang links for the languages it
   * defines (metatag_hreflang_page_attachments_alter()).
   *
   * @covers ::checkHreflangStatus
   */
  public function testCheckHreflangStatusMetatagHreflangWithCoreIsNotDuplicate(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn(string $module): bool => in_array($module, [
        'metatag',
        'metatag_hreflang',
        'content_translation',
      ], TRUE));
    $this->setUpCoreHreflangConfig();

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $status = $this->invokeProtectedMethod('checkHreflangStatus', [&$results, &$errors, &$warnings, &$notices]);

    $this->assertSame('metatag_hreflang', $status['implementation']);
    $this->assertSame([], $status['duplicate_implementations']);
    $this->assertSame(0, $warnings);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksStructure(): void {
    $this->setUpI18nConfig();

    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey('languages', $checks);
    $this->assertArrayHasKey('modules', $checks);
    $this->assertArrayHasKey('translations', $checks);
    $this->assertArrayHasKey('hreflang', $checks);

    foreach ($checks as $check_id => $check) {
      $this->assertArrayHasKey('label', $check, "Missing 'label' in check: $check_id");
      $this->assertArrayHasKey('description', $check, "Missing 'description' in check: $check_id");
      $this->assertArrayHasKey('file_key', $check, "Missing 'file_key' in check: $check_id");
      $this->assertArrayHasKey('affects_score', $check, "Missing 'affects_score' in check: $check_id");
    }
  }

  /**
   * Tests getAuditChecks without SEO check enabled.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWithoutSeo(): void {
    $this->setUpI18nConfig(['check_multilingual_seo' => FALSE]);

    $checks = $this->analyzer->getAuditChecks();

    // Hreflang check should not be present when SEO check is disabled.
    $this->assertArrayNotHasKey('hreflang', $checks);
  }

  /**
   * Tests buildCheckContent returns empty for monolingual site.
   *
   * @covers ::buildCheckContent
   * @covers ::buildLanguagesContent
   */
  public function testBuildCheckContentMonolingual(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => ['is_multilingual' => FALSE],
    ];

    $result = $this->analyzer->buildCheckContent('languages', $data);
    $this->assertArrayHasKey('monolingual', $result);
  }

  /**
   * Tests buildCheckContent for languages with data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildLanguagesContent
   */
  public function testBuildCheckContentLanguages(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('icon')
      ->willReturn('check');

    $data = [
      'stats' => ['is_multilingual' => TRUE],
      'languages' => [
        'en' => ['name' => 'English', 'default' => TRUE, 'direction' => 'ltr'],
        'es' => ['name' => 'Spanish', 'default' => FALSE, 'direction' => 'ltr'],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('languages', $data);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for modules.
   *
   * @covers ::buildCheckContent
   * @covers ::buildModulesContent
   */
  public function testBuildCheckContentModules(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('Item Name');
    $this->componentBuilder->method('icon')
      ->willReturn('check');
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">Required</span>');

    $data = [
      'stats' => [
        'is_multilingual' => TRUE,
        'modules' => [
          'modules' => [
            'language' => [
              'label' => 'Language',
              'description' => 'Language management',
              'installed' => TRUE,
              'required' => TRUE,
            ],
          ],
          'installed_count' => 1,
          'total_count' => 5,
          'required_installed' => 1,
          'required_total' => 4,
          'recommended_installed' => 0,
          'recommended_total' => 1,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('modules', $data);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for translations.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTranslationsContent
   */
  public function testBuildCheckContentTranslations(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 80]);

    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => [
        'is_multilingual' => TRUE,
        'translation_stats' => [
          'es' => [
            'total' => 1000,
            'translated' => 900,
            'pending' => 100,
            'percentage' => 90.0,
          ],
        ],
      ],
      'languages' => [
        'es' => ['name' => 'Spanish'],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('translations', $data);
    $this->assertArrayHasKey('table', $result);
    $this->assertArrayHasKey('note', $result);
  }

  /**
   * Tests buildCheckContent for hreflang.
   *
   * @covers ::buildCheckContent
   * @covers ::buildHreflangContent
   */
  public function testBuildCheckContentHreflang(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('Item Name');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('icon')
      ->willReturn('check');

    $data = [
      'stats' => [
        'is_multilingual' => TRUE,
        'hreflang' => [
          'implementation' => 'hreflang',
          'hreflang_installed' => TRUE,
          'metatag_installed' => FALSE,
          'metatag_hreflang_installed' => FALSE,
          'has_hreflang_support' => TRUE,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('hreflang', $data);
    $this->assertArrayHasKey('status', $result);
    $this->assertArrayHasKey('table', $result);
    $this->assertArrayHasKey('note', $result);
  }

  /**
   * Tests calculateScores with perfect configuration.
   *
   * @covers ::calculateScores
   * @covers ::getModulesDescription
   */
  public function testCalculateScoresPerfectConfiguration(): void {
    $this->setUpI18nConfig();

    $stats = [
      'required_total' => 4,
      'required_installed' => 4,
      'modules' => ['modules' => []],
    ];

    $translation_stats = [
      'es' => ['percentage' => 100.0],
      'fr' => ['percentage' => 100.0],
    ];

    $hreflang_status = [
      'implementation' => 'hreflang',
      'has_hreflang_support' => TRUE,
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [$stats, $translation_stats, $hreflang_status]);

    $this->assertArrayHasKey('factors', $scores);
    $factors = $scores['factors'];

    // All modules installed = 100 score.
    $this->assertEquals(100, $factors['modules_installed']['score']);

    // 100% translation coverage = 100 score.
    $this->assertEquals(100, $factors['translation_coverage']['score']);

    // Hreflang installed = 100 score.
    $this->assertEquals(100, $factors['hreflang_seo']['score']);
  }

  /**
   * Tests calculateScores with missing modules penalty.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresMissingModules(): void {
    $this->setUpI18nConfig();

    $stats = [
      'required_total' => 4,
      'required_installed' => 2,
      'modules' => ['modules' => []],
    ];

    $translation_stats = [];
    $hreflang_status = [];

    $scores = $this->invokeProtectedMethod('calculateScores', [$stats, $translation_stats, $hreflang_status]);

    $factors = $scores['factors'];

    // 2 missing required modules = 2 * 25 = 50 penalty.
    $this->assertEquals(50, $factors['modules_installed']['score']);
  }

  /**
   * Tests modules declared not needed are acknowledged and not counted.
   *
   * @covers ::checkModuleStatus
   * @covers ::calculateScores
   */
  public function testCheckModuleStatusNotNeeded(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn (string $module): bool => in_array($module, ['language', 'locale', 'content_translation'], TRUE));
    $this->setUpI18nConfig(['not_needed_modules' => "config_translation\ndrush_language"]);

    $results = [];
    $warnings = 0;
    $notices = 0;
    $status = $this->invokeProtectedMethod('checkModuleStatus', [&$results, &$warnings, &$notices]);

    $this->assertSame(3, $status['required_total']);
    $this->assertSame(3, $status['required_installed']);
    $this->assertSame(0, $status['recommended_total']);
    $this->assertSame(3, $status['total_count']);
    $this->assertSame(0, $warnings);
    $this->assertSame(0, $notices);
    $this->assertCount(2, $results);
    foreach ($results as $item) {
      $this->assertSame('info', $item['severity']);
      $this->assertTrue($item['details']['acknowledged']);
    }
    $this->assertEqualsCanonicalizing(['config_translation', 'drush_language'], array_column(array_column($results, 'details'), 'module'));

    $scores = $this->invokeProtectedMethod('calculateScores', [$status, [], []]);
    $this->assertSame(100, $scores['factors']['modules_installed']['score']);
  }

  /**
   * Tests the same missing modules without the list keep warning and score.
   *
   * @covers ::checkModuleStatus
   * @covers ::calculateScores
   */
  public function testCheckModuleStatusNotListed(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn (string $module): bool => in_array($module, ['language', 'locale', 'content_translation'], TRUE));
    $this->setUpI18nConfig(['not_needed_modules' => 'something_else']);

    $results = [];
    $warnings = 0;
    $notices = 0;
    $status = $this->invokeProtectedMethod('checkModuleStatus', [&$results, &$warnings, &$notices]);

    $this->assertSame(4, $status['required_total']);
    $this->assertSame(3, $status['required_installed']);
    $this->assertSame(1, $warnings);
    $this->assertSame(1, $notices);
    $severities = array_column($results, 'severity');
    $this->assertEqualsCanonicalizing(['warning', 'notice'], $severities);

    $scores = $this->invokeProtectedMethod('calculateScores', [$status, [], []]);
    $this->assertSame(75, $scores['factors']['modules_installed']['score']);
  }

  /**
   * Tests calculateScores with low translation coverage.
   *
   * @covers ::calculateScores
   * @covers ::calculateTranslationCoverageFactor
   */
  public function testCalculateScoresLowTranslationCoverage(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 80]);

    $stats = [
      'required_total' => 4,
      'required_installed' => 4,
      'modules' => ['modules' => []],
    ];

    $translation_stats = [
      'es' => ['percentage' => 50.0],
      'fr' => ['percentage' => 60.0],
    ];

    $hreflang_status = [];

    $scores = $this->invokeProtectedMethod('calculateScores', [$stats, $translation_stats, $hreflang_status]);

    $factors = $scores['factors'];

    // Average of 50% and 60% = 55% effective score.
    $this->assertEquals(55, $factors['translation_coverage']['score']);
  }

  /**
   * Tests calculateScores with missing hreflang implementation.
   *
   * @covers ::calculateScores
   * @covers ::calculateHreflangFactor
   * @covers ::getHreflangScoreAndDescription
   */
  public function testCalculateScoresMissingHreflang(): void {
    $this->setUpI18nConfig();

    $stats = [
      'required_total' => 4,
      'required_installed' => 4,
      'modules' => ['modules' => []],
    ];

    $translation_stats = [];

    $hreflang_status = [
      'implementation' => 'none',
      'has_hreflang_support' => FALSE,
    ];

    $scores = $this->invokeProtectedMethod('calculateScores', [$stats, $translation_stats, $hreflang_status]);

    $factors = $scores['factors'];

    // No hreflang = 0 score.
    $this->assertEquals(0, $factors['hreflang_seo']['score']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertSame(['min_translation_percentage', 'check_multilingual_seo', 'accept_core_hreflang'], array_keys($form));
    $this->assertSame('checkbox', $form['accept_core_hreflang']['#type']);
    $this->assertFalse($form['accept_core_hreflang']['#default_value']);

    $this->assertArrayHasKey('min_translation_percentage', $form);
    $this->assertEquals('number', $form['min_translation_percentage']['#type']);
    $this->assertEquals(80, $form['min_translation_percentage']['#default_value']);

    $this->assertArrayHasKey('check_multilingual_seo', $form);
    $this->assertEquals('checkbox', $form['check_multilingual_seo']['#type']);
    $this->assertTrue($form['check_multilingual_seo']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithValues(): void {
    $config = [
      'min_translation_percentage' => 90,
      'check_multilingual_seo' => FALSE,
      'accept_core_hreflang' => TRUE,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(90, $form['min_translation_percentage']['#default_value']);
    $this->assertFalse($form['check_multilingual_seo']['#default_value']);
    $this->assertTrue($form['accept_core_hreflang']['#default_value']);
  }

  /**
   * Tests calculateMonolingualScores returns expected factors.
   *
   * @covers ::calculateMonolingualScores
   */
  public function testCalculateMonolingualScores(): void {
    $this->setUpI18nConfig();

    $scores = $this->invokeProtectedMethod('calculateMonolingualScores', []);

    $this->assertArrayHasKey('factors', $scores);
    $factors = $scores['factors'];

    $this->assertArrayHasKey('modules_installed', $factors);
    $this->assertEquals(100, $factors['modules_installed']['score']);
    $this->assertArrayHasKey('translation_coverage', $factors);
    $this->assertEquals(100, $factors['translation_coverage']['score']);
    $this->assertArrayHasKey('hreflang_seo', $factors);
    $this->assertEquals(100, $factors['hreflang_seo']['score']);
  }

  /**
   * Tests buildLanguageData builds correct language array.
   *
   * @covers ::buildLanguageData
   */
  public function testBuildLanguageData(): void {
    $languages = [
      'en' => $this->createMockLanguage('en', 'English', TRUE, 'ltr'),
      'es' => $this->createMockLanguage('es', 'Spanish', FALSE, 'ltr'),
      'ar' => $this->createMockLanguage('ar', 'Arabic', FALSE, 'rtl'),
    ];

    $result = $this->invokeProtectedMethod('buildLanguageData', [$languages]);

    $this->assertArrayHasKey('en', $result);
    $this->assertEquals('English', $result['en']['name']);
    $this->assertTrue($result['en']['default']);
    $this->assertEquals('ltr', $result['en']['direction']);

    $this->assertArrayHasKey('es', $result);
    $this->assertEquals('Spanish', $result['es']['name']);
    $this->assertFalse($result['es']['default']);

    $this->assertArrayHasKey('ar', $result);
    $this->assertEquals('Arabic', $result['ar']['name']);
    $this->assertEquals('rtl', $result['ar']['direction']);
  }

  /**
   * Tests getHreflangScoreAndDescription with various implementations.
   *
   * @covers ::getHreflangScoreAndDescription
   * @dataProvider hreflangImplementationProvider
   */
  #[DataProvider('hreflangImplementationProvider')]
  public function testGetHreflangScoreAndDescription(string $implementation, int $expectedScore, string $expectedDescription): void {
    [$score, $description] = $this->invokeProtectedMethod('getHreflangScoreAndDescription', [$implementation]);

    $this->assertEquals($expectedScore, $score);
    $this->assertStringContainsString($expectedDescription, $description);
  }

  /**
   * Data provider for hreflang implementation tests.
   *
   * @return array<string, array{string, int, string}>
   *   Hreflang test scenarios.
   */
  public static function hreflangImplementationProvider(): array {
    return [
      'hreflang module' => ['hreflang', 100, 'SEO properly configured'],
      'metatag_hreflang' => ['metatag_hreflang', 100, 'SEO properly configured'],
      'core content translation' => ['content_translation', 90, 'no x-default'],
      'metatag only' => ['metatag_only', 50, 'hreflang submodule missing'],
      'none' => ['none', 0, 'critical SEO issue'],
    ];
  }

  /**
   * Tests getMinTranslationPercentage returns configured value.
   *
   * @covers ::getMinTranslationPercentage
   * @covers ::getConfig
   */
  public function testGetMinTranslationPercentage(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 75]);

    $result = $this->invokeProtectedMethod('getMinTranslationPercentage', []);

    $this->assertEquals(75, $result);
  }

  /**
   * Tests getMinTranslationPercentage returns default when not configured.
   *
   * @covers ::getMinTranslationPercentage
   */
  public function testGetMinTranslationPercentageDefault(): void {
    $this->setUpI18nConfig([]);

    $result = $this->invokeProtectedMethod('getMinTranslationPercentage', []);

    $this->assertEquals(80, $result);
  }

  /**
   * Tests isMultilingualSeoCheckEnabled returns configured value.
   *
   * @covers ::isMultilingualSeoCheckEnabled
   */
  public function testIsMultilingualSeoCheckEnabled(): void {
    $this->setUpI18nConfig(['check_multilingual_seo' => FALSE]);

    $result = $this->invokeProtectedMethod('isMultilingualSeoCheckEnabled', []);

    $this->assertFalse($result);
  }

  /**
   * Tests isMultilingualSeoCheckEnabled returns default when not configured.
   *
   * @covers ::isMultilingualSeoCheckEnabled
   */
  public function testIsMultilingualSeoCheckEnabledDefault(): void {
    $this->setUpI18nConfig([]);

    $result = $this->invokeProtectedMethod('isMultilingualSeoCheckEnabled', []);

    $this->assertTrue($result);
  }

  /**
   * Tests analyze result structure completeness.
   *
   * @covers ::analyze
   */
  public function testAnalyzeResultStructure(): void {
    $english = $this->createMockLanguage('en', 'English', TRUE);
    $spanish = $this->createMockLanguage('es', 'Spanish', FALSE);
    $this->languageManager->method('getLanguages')->willReturn(['en' => $english, 'es' => $spanish]);

    // Install modules except locale to avoid database queries.
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['language', 'content_translation', 'config_translation', 'hreflang'], TRUE);
      });

    $this->setUpI18nConfig();

    $result = $this->analyzer->analyze();

    // Top-level keys - using summary for errors/warnings (from createResult).
    $this->assertArrayHasKey('_filename', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('languages', $result);

    // Score structure.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];

    foreach ($factors as $factor_id => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor $factor_id missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $factor_id missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $factor_id missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $factor_id missing 'description'");
      $this->assertGreaterThanOrEqual(0, $factor['score'], "Factor $factor_id score below 0");
      $this->assertLessThanOrEqual(100, $factor['score'], "Factor $factor_id score above 100");
    }
  }

  /**
   * Tests the addTranslationResult method.
   *
   * @covers ::addTranslationResult
   */
  public function testAddTranslationResult(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 80]);

    $language = $this->createMockLanguage('es', 'Spanish');
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $this->invokeProtectedMethod('addTranslationResult', [
      $language,
      85.5,
      855,
      145,
      1000,
      &$results,
      &$warnings,
      &$notices,
      &$errors,
    ]);

    $this->assertCount(1, $results);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('TRANSLATION_COVERAGE', $results[0]['code']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('notice', $results[0]['severity']);
  }

  /**
   * Tests that the translation result message is plain text.
   *
   * @covers ::addTranslationResult
   */
  public function testAddTranslationResultMessageIsPlainText(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 80]);

    $language = $this->createMockLanguage('xx', 'Tom & "Jerry" <b>\'s');
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $this->invokeProtectedMethod('addTranslationResult', [
      $language,
      85.5,
      855,
      145,
      1000,
      &$results,
      &$warnings,
      &$notices,
      &$errors,
    ]);

    // @phpstan-ignore offsetAccess.notFound
    $this->assertSame('Tom & "Jerry" <b>\'s: 85.5% translated (855/1,000 strings, 145 pending)', $results[0]['message']);
  }

  /**
   * Tests the getTotalTranslatableStrings method.
   *
   * @covers ::getTotalTranslatableStrings
   */
  public function testGetTotalTranslatableStrings(): void {
    // Create fresh database mock with proper query chain.
    $mockDatabase = $this->createMock(Connection::class);
    $mockSelect = $this->createMock(Select::class);
    $mockStatement = $this->createMock(StatementInterface::class);

    $mockStatement->method('fetchField')->willReturn('1000');
    $mockSelect->method('countQuery')->willReturnSelf();
    $mockSelect->method('execute')->willReturn($mockStatement);
    $mockDatabase->method('select')->willReturn($mockSelect);

    $this->setProtectedProperty('database', $mockDatabase);

    $result = $this->invokeProtectedMethod('getTotalTranslatableStrings', []);
    $this->assertIsInt($result);
    $this->assertEquals(1000, $result);
  }

  /**
   * Tests the getTranslatedStringsCount method.
   *
   * @covers ::getTranslatedStringsCount
   */
  public function testGetTranslatedStringsCount(): void {
    // Create fresh database mock with proper query chain including condition().
    $mockDatabase = $this->createMock(Connection::class);
    $mockSelect = $this->createMock(Select::class);
    $mockStatement = $this->createMock(StatementInterface::class);

    $mockStatement->method('fetchField')->willReturn('750');
    $mockSelect->method('condition')->willReturnSelf();
    $mockSelect->method('countQuery')->willReturnSelf();
    $mockSelect->method('execute')->willReturn($mockStatement);
    $mockDatabase->method('select')->willReturn($mockSelect);

    $this->setProtectedProperty('database', $mockDatabase);

    $result = $this->invokeProtectedMethod('getTranslatedStringsCount', ['es']);
    $this->assertIsInt($result);
    $this->assertEquals(750, $result);
  }

  /**
   * Tests the getTranslationStats method.
   *
   * @covers ::getTranslationStats
   * @covers ::getTotalTranslatableStrings
   * @covers ::getTranslatedStringsCount
   */
  public function testGetTranslationStats(): void {
    $this->setUpI18nConfig(['min_translation_percentage' => 80]);

    // Create fresh database mock with proper query chain.
    $mockDatabase = $this->createMock(Connection::class);
    $mockSelect = $this->createMock(Select::class);
    $mockStatement = $this->createMock(StatementInterface::class);

    $mockStatement->method('fetchField')->willReturnOnConsecutiveCalls('1000', '850');
    $mockSelect->method('condition')->willReturnSelf();
    $mockSelect->method('countQuery')->willReturnSelf();
    $mockSelect->method('execute')->willReturn($mockStatement);
    $mockDatabase->method('select')->willReturn($mockSelect);

    $this->setProtectedProperty('database', $mockDatabase);

    // Create mock languages - English (default) and Spanish (non-default).
    $english = $this->createMockLanguage('en', 'English', TRUE);
    $spanish = $this->createMockLanguage('es', 'Spanish', FALSE);
    $languages = ['en' => $english, 'es' => $spanish];

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $result = $this->invokeProtectedMethod('getTranslationStats', [
      $languages,
      &$results,
      &$errors,
      &$warnings,
      &$notices,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('es', $result);
    $this->assertEquals(1000, $result['es']['total']);
    $this->assertEquals(850, $result['es']['translated']);
    $this->assertEquals(150, $result['es']['pending']);
    $this->assertEquals(85.0, $result['es']['percentage']);
  }

}
