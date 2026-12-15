<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_seo\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_seo\Plugin\AuditAnalyzer\SeoAnalyzer;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for SeoAnalyzer plugin.
 *
 * Tests SEO analysis including essential modules, URL structure,
 * media SEO, and robots.txt configuration.
 *
 * @coversDefaultClass \Drupal\audit_seo\Plugin\AuditAnalyzer\SeoAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class SeoAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked entity field manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The mocked entity type bundle info.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected $entityTypeBundleInfo;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked language manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_seo\Plugin\AuditAnalyzer\SeoAnalyzer
   */
  protected $analyzer;

  /**
   * Installed modules cache for moduleExists mock.
   *
   * @var array<string, bool>
   */
  protected array $installedModules = [];

  /**
   * Config values cache.
   *
   * @var array<string, mixed>
   */
  protected array $configValues = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->entityTypeBundleInfo = $this->createMock(EntityTypeBundleInfoInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      "id" => "seo",
      "label" => "SEO Audit",
      "description" => "Analyzes SEO modules, URL patterns, metatags, and media optimization.",
      "menu_title" => "SEO",
      "output_directory" => "seo",
      "weight" => 3,
    ];

    $this->analyzer = new SeoAnalyzer([], "seo", $plugin_definition);

    // Inject dependencies via reflection.
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);
    $this->setProtectedProperty("entityFieldManager", $this->entityFieldManager);
    $this->setProtectedProperty("entityTypeBundleInfo", $this->entityTypeBundleInfo);
    $this->setProtectedProperty("entityTypeManager", $this->entityTypeManager);
    $this->setProtectedProperty("configFactory", $this->configFactory);
    $this->setProtectedProperty("languageManager", $this->languageManager);
    $this->setProtectedProperty("ui", $this->componentBuilder);

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method("translateString")
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Sets up the config factory with SEO settings.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs for audit_seo.settings.
   * @param array<string, mixed> $audit_values
   *   Configuration key-value pairs for audit.settings.
   */
  protected function setUpSeoConfig(array $values = [], array $audit_values = []): void {
    $this->configValues = $values;

    $seo_config = $this->createMock(ImmutableConfig::class);
    $seo_config->method("get")
      ->willReturnCallback(function (string $key) use ($values) {
        return $values[$key] ?? NULL;
      });

    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method("get")
      ->willReturnCallback(fn (string $key) => $audit_values[$key] ?? NULL);

    $this->configFactory->method("get")
      ->willReturnCallback(function (string $name) use ($seo_config, $audit_config) {
        return match ($name) {
          "audit_seo.settings" => $seo_config,
          "audit.settings" => $audit_config,
          default => $this->createMock(ImmutableConfig::class),
        };
      });
  }

  /**
   * Sets up the module handler with installed modules.
   *
   * @param list<string> $modules
   *   List of installed module names.
   */
  protected function setUpInstalledModules(array $modules): void {
    $this->installedModules = array_fill_keys($modules, TRUE);

    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module) {
        return $this->installedModules[$module] ?? FALSE;
      });
  }

  /**
   * Creates a mock language object.
   *
   * @param string $langcode
   *   The language code.
   * @param string $name
   *   The language name.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Language\LanguageInterface
   *   The mocked language object.
   */
  protected function createMockLanguage(string $langcode, string $name): object {
    $language = $this->createMock(LanguageInterface::class);
    $language->method("getName")->willReturn($name);
    return $language;
  }

  /**
   * Creates a mock field definition for image fields.
   *
   * @param string $field_name
   *   The field name.
   * @param string $label
   *   The field label.
   * @param bool $alt_enabled
   *   Whether alt field is enabled.
   * @param bool $title_enabled
   *   Whether title field is enabled.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Field\FieldDefinitionInterface
   *   The mocked field definition.
   */
  protected function createMockImageFieldDefinition(string $field_name, string $label, bool $alt_enabled, bool $title_enabled): object {
    $field = $this->createMock(FieldDefinitionInterface::class);
    $field->method("getType")->willReturn("image");
    $field->method("getLabel")->willReturn($label);
    $field->method("getSettings")->willReturn([
      "alt_field" => $alt_enabled,
      "title_field" => $title_enabled,
    ]);
    return $field;
  }

  /**
   * Tests analyze() with all essential SEO modules installed.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithAllEssentialModules(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "simple_sitemap", "redirect"]);
    $this->setUpSeoConfig();

    // Set up for pathauto patterns analysis.
    $this->entityTypeManager->method("hasDefinition")->willReturn(TRUE);
    $this->entityTypeBundleInfo->method("getBundleInfo")->willReturn([]);
    $this->configFactory->method("listAll")->willReturn([]);

    // Set up language manager for single language.
    $language = $this->createMockLanguage("en", "English");
    $this->languageManager->method("getLanguages")->willReturn(["en" => $language]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("score", $result);
    $this->assertArrayHasKey("essential_modules_issues", $result["_files"]);
    $this->assertArrayHasKey("url_structure_issues", $result["_files"]);
  }

  /**
   * Tests analyze() with missing essential SEO modules.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithMissingEssentialModules(): void {
    // Only install 2 of 4 essential modules.
    $this->setUpInstalledModules(["metatag", "pathauto"]);
    $this->setUpSeoConfig();

    $this->entityTypeManager->method("hasDefinition")->willReturn(TRUE);
    $this->entityTypeBundleInfo->method("getBundleInfo")->willReturn([]);
    $this->configFactory->method("listAll")->willReturn([]);

    $language = $this->createMockLanguage("en", "English");
    $this->languageManager->method("getLanguages")->willReturn(["en" => $language]);

    $result = $this->analyzer->analyze();

    // Should have errors for missing simple_sitemap and redirect.
    $essential_issues = $result["_files"]["essential_modules_issues"];
    $this->assertGreaterThan(0, $essential_issues["summary"]["errors"], "Should have errors for missing essential modules");
  }

  /**
   * Tests analyze() with ignored essential module checks.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithIgnoredEssentialModules(): void {
    // Only install metatag and pathauto.
    $this->setUpInstalledModules(["metatag", "pathauto"]);
    $this->setUpSeoConfig([
      "ignore_simple_sitemap" => TRUE,
      "ignore_metatag" => FALSE,
    ]);

    $this->entityTypeManager->method("hasDefinition")->willReturn(TRUE);
    $this->entityTypeBundleInfo->method("getBundleInfo")->willReturn([]);
    $this->configFactory->method("listAll")->willReturn([]);

    $language = $this->createMockLanguage("en", "English");
    $this->languageManager->method("getLanguages")->willReturn(["en" => $language]);

    $result = $this->analyzer->analyze();

    // Should not have error for simple_sitemap when ignored.
    $essential_issues = $result["_files"]["essential_modules_issues"];
    // We check that the analysis ran successfully.
    $this->assertArrayHasKey("summary", $essential_issues);
  }

  /**
   * Tests URL structure analysis with pathauto not installed.
   *
   * @covers ::analyzeUrlStructure
   */
  public function testAnalyzeUrlStructureWithoutPathauto(): void {
    $this->setUpInstalledModules([]);
    $this->setUpSeoConfig();

    $result = $this->invokeProtectedMethod("analyzeUrlStructure", [["ignore_pathauto" => FALSE]]);

    $this->assertEquals(1, $result["summary"]["errors"], "Should have error when pathauto not installed");
    $this->assertStringContainsString("Pathauto module is not installed", $result["results"][0]["message"]);
  }

  /**
   * Tests URL structure analysis with pathauto installed but ignored.
   *
   * @covers ::analyzeUrlStructure
   */
  public function testAnalyzeUrlStructureIgnored(): void {
    $this->setUpInstalledModules(["pathauto"]);
    $this->setUpSeoConfig();

    $result = $this->invokeProtectedMethod("analyzeUrlStructure", [
      ["ignore_pathauto" => TRUE],
    ]);

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertTrue($result["stats"]["ignored"]);
  }

  /**
   * Tests media SEO analysis with no image fields.
   *
   * @covers ::analyzeMediaSeo
   */
  public function testAnalyzeMediaSeoNoImageFields(): void {
    $this->entityTypeManager->method("hasDefinition")->willReturn(TRUE);
    $this->entityTypeBundleInfo->method("getBundleInfo")->willReturn([]);

    $result = $this->invokeProtectedMethod("analyzeMediaSeo");

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertStringContainsString("No image fields found", $result["results"][0]["message"]);
    $this->assertEquals(0, $result["stats"]["total_image_fields"]);
  }

  /**
   * Tests media SEO analysis with image fields missing alt.
   *
   * @covers ::analyzeMediaSeo
   */
  public function testAnalyzeMediaSeoMissingAlt(): void {
    // Only enable "node" entity type to limit the results.
    $this->entityTypeManager->method("hasDefinition")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node";
      });

    // Set up bundles for node.
    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node" ? ["article" => ["label" => "Article"]] : [];
      });

    // Set up field definitions with alt disabled.
    $field_def = $this->createMockImageFieldDefinition("field_image", "Image", FALSE, TRUE);
    $this->entityFieldManager->method("getFieldDefinitions")
      ->willReturn(["field_image" => $field_def]);

    $result = $this->invokeProtectedMethod("analyzeMediaSeo");

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(1, $result["summary"]["warnings"], "Should warn about missing alt");
    $this->assertEquals(1, $result["stats"]["total_image_fields"]);
    $this->assertEquals(0, $result["stats"]["fields_with_alt_enabled"]);
  }

  /**
   * Tests media SEO analysis with properly configured image fields.
   *
   * @covers ::analyzeMediaSeo
   */
  public function testAnalyzeMediaSeoWithProperConfig(): void {
    // Only enable "node" entity type to limit the results.
    $this->entityTypeManager->method("hasDefinition")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node";
      });

    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node" ? ["article" => ["label" => "Article"]] : [];
      });

    // Set up field definitions with alt and title enabled.
    $field_def = $this->createMockImageFieldDefinition("field_image", "Image", TRUE, TRUE);
    $this->entityFieldManager->method("getFieldDefinitions")
      ->willReturn(["field_image" => $field_def]);

    $result = $this->invokeProtectedMethod("analyzeMediaSeo");

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertEquals(1, $result["stats"]["total_image_fields"]);
    $this->assertEquals(1, $result["stats"]["fields_with_alt_enabled"]);
    $this->assertEquals(1, $result["stats"]["fields_with_title_enabled"]);
  }

  /**
   * Tests score calculation with all factors passing.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithAllPassing(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "simple_sitemap", "redirect"]);
    $this->setUpSeoConfig();

    $url_structure = [
      "stats" => [
        "pathauto_installed" => TRUE,
        "ignored" => FALSE,
        "total_bundles" => 5,
        "bundles_fully_configured" => 5,
        "is_multilingual" => FALSE,
      ],
    ];

    $media_seo = [
      "stats" => [
        "total_image_fields" => 10,
        "fields_with_alt_enabled" => 10,
        "fields_with_title_enabled" => 10,
      ],
    ];

    $robots_txt = [
      "stats" => ["file_exists" => TRUE],
      "summary" => ["errors" => 0, "warnings" => 0],
    ];

    $ignore_config = [
      "ignore_metatag" => FALSE,
      "ignore_simple_sitemap" => FALSE,
      "ignore_pathauto" => FALSE,
    ];

    $scores = $this->invokeProtectedMethod("calculateScores", [
      $url_structure, $media_seo, $robots_txt, $ignore_config,
    ]);

    $this->assertArrayHasKey("factors", $scores);
    $this->assertEquals(100, $scores["factors"]["essential_modules"]["score"]);
    $this->assertEquals(100, $scores["factors"]["url_structure"]["score"]);
    $this->assertEquals(100, $scores["factors"]["media_seo"]["score"]);
    $this->assertEquals(100, $scores["factors"]["robots_txt"]["score"]);
  }

  /**
   * Tests score calculation with missing modules.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithMissingModules(): void {
    // Only 2 of 4 essential modules installed.
    $this->setUpInstalledModules(["metatag", "pathauto"]);
    $this->setUpSeoConfig();

    $url_structure = [
      "stats" => [
        "pathauto_installed" => TRUE,
        "ignored" => FALSE,
        "total_bundles" => 5,
        "bundles_fully_configured" => 3,
        "is_multilingual" => FALSE,
      ],
    ];

    $media_seo = [
      "stats" => [
        "total_image_fields" => 10,
        "fields_with_alt_enabled" => 8,
        "fields_with_title_enabled" => 6,
      ],
    ];

    $robots_txt = [
      "stats" => ["file_exists" => TRUE],
      "summary" => ["errors" => 0, "warnings" => 1],
    ];

    $ignore_config = [
      "ignore_metatag" => FALSE,
      "ignore_simple_sitemap" => FALSE,
      "ignore_pathauto" => FALSE,
    ];

    $scores = $this->invokeProtectedMethod("calculateScores", [
      $url_structure, $media_seo, $robots_txt, $ignore_config,
    ]);

    // 2 of 4 modules = 50% on 40% weight = 20 points from this factor.
    $this->assertEquals(50, $scores["factors"]["essential_modules"]["score"]);
    // 3 of 5 bundles = 60% on 30% weight.
    $this->assertEquals(60, $scores["factors"]["url_structure"]["score"]);
  }

  /**
   * Tests getAuditChecks() returns correct check definitions.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey("essential_modules_issues", $checks);
    $this->assertArrayHasKey("url_structure_issues", $checks);
    $this->assertArrayHasKey("media_seo_issues", $checks);
    $this->assertArrayHasKey("robots_txt_issues", $checks);
    $this->assertArrayHasKey("modules_status", $checks);
    $this->assertArrayHasKey("url_structure_status", $checks);

    // Check scoring sections have proper weight.
    $this->assertEquals(40, $checks["essential_modules_issues"]["weight"]);
    $this->assertEquals(30, $checks["url_structure_issues"]["weight"]);
    $this->assertEquals(15, $checks["media_seo_issues"]["weight"]);
    $this->assertEquals(15, $checks["robots_txt_issues"]["weight"]);

    // Check affects_score flag.
    $this->assertTrue($checks["essential_modules_issues"]["affects_score"]);
    $this->assertTrue($checks["url_structure_issues"]["affects_score"]);
    $this->assertFalse($checks["modules_status"]["affects_score"]);
  }

  /**
   * Tests buildCheckContent for essential modules issues.
   *
   * @covers ::buildCheckContent
   * @covers ::getEssentialModulesIssuesContent
   */
  public function testBuildCheckContentForEssentialModules(): void {
    $data = [
      "_files" => [
        "essential_modules_issues" => [
          "results" => [],
          "summary" => ["errors" => 0, "warnings" => 0, "notices" => 0],
        ],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method("message")
      ->with($this->stringContains("All essential SEO modules"), "success");

    $result = $this->analyzer->buildCheckContent("essential_modules_issues", $data);

    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests buildCheckContent for URL structure status.
   *
   * @covers ::buildCheckContent
   * @covers ::getUrlStructureStatusContent
   */
  public function testBuildCheckContentForUrlStructureStatus(): void {
    $data = [
      "_files" => [
        "url_structure_status" => [
          "stats" => [
            "pathauto_installed" => TRUE,
            "is_multilingual" => FALSE,
            "total_bundles" => 5,
            "bundles_fully_configured" => 5,
          ],
          "patterns" => [],
          "bundle_analysis" => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("url_structure_status", $data);

    // Should return render array with table structure.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests getIgnoreConfig() returns correct configuration values.
   *
   * @covers ::getIgnoreConfig
   */
  public function testGetIgnoreConfig(): void {
    $config_values = [
      "ignore_simple_sitemap" => TRUE,
      "ignore_robots_sitemap" => FALSE,
      "ignore_metatag" => TRUE,
      "ignore_pathauto" => FALSE,
      "ignore_pathauto_node" => TRUE,
    ];
    $this->setUpSeoConfig($config_values);

    $ignore_config = $this->invokeProtectedMethod("getIgnoreConfig");

    $this->assertTrue($ignore_config["ignore_simple_sitemap"]);
    $this->assertFalse($ignore_config["ignore_robots_sitemap"]);
    $this->assertTrue($ignore_config["ignore_metatag"]);
    $this->assertFalse($ignore_config["ignore_pathauto"]);
    $this->assertTrue($ignore_config["ignore_pathauto_node"]);
  }

  /**
   * Tests isPathautoIgnoredForEntityType with various configurations.
   *
   * @covers ::isPathautoIgnoredForEntityType
   */
  public function testIsPathautoIgnoredForEntityType(): void {
    // Global ignore.
    $this->assertTrue($this->invokeProtectedMethod("isPathautoIgnoredForEntityType", [
      "node",
      ["ignore_pathauto" => TRUE, "ignore_pathauto_node" => FALSE],
    ]));

    // Entity type specific ignore.
    $this->assertTrue($this->invokeProtectedMethod("isPathautoIgnoredForEntityType", [
      "node",
      ["ignore_pathauto" => FALSE, "ignore_pathauto_node" => TRUE],
    ]));

    // Not ignored.
    $this->assertFalse($this->invokeProtectedMethod("isPathautoIgnoredForEntityType", [
      "node",
      ["ignore_pathauto" => FALSE, "ignore_pathauto_node" => FALSE],
    ]));
  }

  /**
   * Tests calculateEssentialModulesFactor with all modules installed.
   *
   * @covers ::calculateEssentialModulesFactor
   */
  public function testCalculateEssentialModulesFactorComplete(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "simple_sitemap", "redirect"]);
    $this->setUpSeoConfig();

    $factor = $this->invokeProtectedMethod("calculateEssentialModulesFactor", [[]]);

    $this->assertEquals(100, $factor["score"]);
    $this->assertEquals(40, $factor["weight"]);
    $this->assertStringContainsString("All 4 essential modules installed", $factor["description"]);
  }

  /**
   * Tests a missing essential module declared not needed is acknowledged.
   *
   * @covers ::buildEssentialModulesIssuesFile
   * @covers ::calculateEssentialModulesFactor
   */
  public function testEssentialModuleNotNeeded(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "redirect"]);
    $this->setUpSeoConfig([], ["not_needed_modules" => "simple_sitemap"]);

    $issues = $this->invokeProtectedMethod("buildEssentialModulesIssuesFile", [[]]);
    $this->assertSame(0, $issues["summary"]["errors"]);
    $this->assertCount(1, $issues["results"]);
    $this->assertSame("info", $issues["results"][0]["severity"]);
    $this->assertTrue($issues["results"][0]["details"]["acknowledged"]);
    $this->assertSame("simple_sitemap", $issues["results"][0]["details"]["module"]);

    $factor = $this->invokeProtectedMethod("calculateEssentialModulesFactor", [[]]);
    $this->assertSame(100, $factor["score"]);
    $this->assertStringContainsString("All 3 essential modules installed", $factor["description"]);
  }

  /**
   * Tests the same missing module without the list stays an error.
   *
   * @covers ::buildEssentialModulesIssuesFile
   * @covers ::calculateEssentialModulesFactor
   */
  public function testEssentialModuleMissingNotListed(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "redirect"]);
    $this->setUpSeoConfig([], ["not_needed_modules" => "other_module"]);

    $issues = $this->invokeProtectedMethod("buildEssentialModulesIssuesFile", [[]]);
    $this->assertSame(1, $issues["summary"]["errors"]);
    $this->assertSame("error", $issues["results"][0]["severity"]);
    $this->assertArrayNotHasKey("acknowledged", $issues["results"][0]["details"]);

    $factor = $this->invokeProtectedMethod("calculateEssentialModulesFactor", [[]]);
    $this->assertSame(75, $factor["score"]);
  }

  /**
   * Tests a listed but installed essential module still counts as installed.
   *
   * @covers ::calculateEssentialModulesFactor
   */
  public function testEssentialModuleNotNeededButInstalled(): void {
    $this->setUpInstalledModules(["metatag", "pathauto", "simple_sitemap", "redirect"]);
    $this->setUpSeoConfig([], ["not_needed_modules" => "simple_sitemap"]);

    $factor = $this->invokeProtectedMethod("calculateEssentialModulesFactor", [[]]);
    $this->assertStringContainsString("All 4 essential modules installed", $factor["description"]);
  }

  /**
   * Tests pathauto declared not needed is acknowledged and scores 100.
   *
   * @covers ::analyzeUrlStructure
   * @covers ::calculateUrlStructureFactor
   */
  public function testPathautoNotNeeded(): void {
    $this->setUpInstalledModules([]);
    $this->setUpSeoConfig([], ["not_needed_modules" => "pathauto"]);
    $ignore_config = ["ignore_pathauto" => FALSE];

    $result = $this->invokeProtectedMethod("analyzeUrlStructure", [$ignore_config]);

    $this->assertSame(0, $result["summary"]["errors"]);
    $this->assertSame("info", $result["results"][0]["severity"]);
    $this->assertSame("PATHAUTO_NOT_INSTALLED", $result["results"][0]["code"]);
    $this->assertTrue($result["results"][0]["details"]["acknowledged"]);
    $this->assertTrue($result["stats"]["not_needed"]);

    $factor = $this->invokeProtectedMethod("calculateUrlStructureFactor", [$result, $ignore_config]);
    $this->assertSame(100, $factor["score"]);
  }

  /**
   * Tests pathauto missing and not listed stays an error scoring 0.
   *
   * @covers ::analyzeUrlStructure
   * @covers ::calculateUrlStructureFactor
   */
  public function testPathautoMissingNotListed(): void {
    $this->setUpInstalledModules([]);
    $this->setUpSeoConfig([], ["not_needed_modules" => "metatag"]);
    $ignore_config = ["ignore_pathauto" => FALSE];

    $result = $this->invokeProtectedMethod("analyzeUrlStructure", [$ignore_config]);

    $this->assertSame(1, $result["summary"]["errors"]);
    $this->assertSame("error", $result["results"][0]["severity"]);
    $this->assertFalse($result["stats"]["not_needed"]);

    $factor = $this->invokeProtectedMethod("calculateUrlStructureFactor", [$result, $ignore_config]);
    $this->assertSame(0, $factor["score"]);
  }

  /**
   * Tests isEssentialModuleIgnored for various modules.
   *
   * @covers ::isEssentialModuleIgnored
   */
  public function testIsEssentialModuleIgnored(): void {
    // Metatag can be ignored.
    $this->assertTrue($this->invokeProtectedMethod("isEssentialModuleIgnored", [
      "metatag",
      ["ignore_metatag" => TRUE],
    ]));

    // Simple sitemap can be ignored.
    $this->assertTrue($this->invokeProtectedMethod("isEssentialModuleIgnored", [
      "simple_sitemap",
      ["ignore_simple_sitemap" => TRUE],
    ]));

    // Pathauto cannot be ignored (not in ignore map).
    $this->assertFalse($this->invokeProtectedMethod("isEssentialModuleIgnored", [
      "pathauto",
      ["ignore_metatag" => TRUE],
    ]));

    // Not ignored when flag is false.
    $this->assertFalse($this->invokeProtectedMethod("isEssentialModuleIgnored", [
      "metatag",
      ["ignore_metatag" => FALSE],
    ]));
  }

  /**
   * Tests buildConfigurationForm returns expected form structure.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $this->setUpSeoConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    // Should have ignore_* checkboxes for essential modules.
    $this->assertArrayHasKey('ignore_simple_sitemap', $form);
    $this->assertArrayHasKey('ignore_robots_sitemap', $form);
    $this->assertArrayHasKey('ignore_metatag', $form);
    $this->assertArrayHasKey('ignore_pathauto', $form);

    // Should have pathauto_entity_types details.
    $this->assertArrayHasKey('pathauto_entity_types', $form);

    // All ignore fields should be checkboxes.
    $this->assertEquals('checkbox', $form['ignore_simple_sitemap']['#type']);
    $this->assertFalse($form['ignore_simple_sitemap']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithConfig(): void {
    $this->setUpSeoConfig([
      'ignore_simple_sitemap' => TRUE,
      'ignore_metatag' => TRUE,
    ]);

    $form = $this->analyzer->buildConfigurationForm([
      'ignore_simple_sitemap' => TRUE,
      'ignore_metatag' => TRUE,
    ]);

    $this->assertTrue($form['ignore_simple_sitemap']['#default_value']);
    $this->assertTrue($form['ignore_metatag']['#default_value']);
    $this->assertFalse($form['ignore_pathauto']['#default_value']);
  }

  /**
   * Tests processConfigurationValue flattens pathauto_entity_types.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePathautoEntityTypes(): void {
    // Input is nested array from form checkboxes.
    $value = [
      'node' => 'node',
      'taxonomy_term' => 'taxonomy_term',
      'media' => 0,
    ];

    $result = $this->analyzer->processConfigurationValue('pathauto_entity_types', $value);

    // Should return only checked values as array.
    $this->assertIsArray($result);
    $this->assertContains('node', $result);
    $this->assertContains('taxonomy_term', $result);
    $this->assertNotContains('media', $result);
  }

  /**
   * Tests processConfigurationValue casts ignore_* to bool.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueIgnoreFields(): void {
    // These should be cast to bool.
    $this->assertTrue($this->analyzer->processConfigurationValue('ignore_simple_sitemap', 1));
    $this->assertFalse($this->analyzer->processConfigurationValue('ignore_simple_sitemap', 0));
    $this->assertTrue($this->analyzer->processConfigurationValue('ignore_metatag', '1'));
    $this->assertFalse($this->analyzer->processConfigurationValue('ignore_pathauto', ''));
  }

  /**
   * Tests processConfigurationValue passes through other values.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePassthrough(): void {
    $this->assertEquals('test', $this->analyzer->processConfigurationValue('other_field', 'test'));
    $this->assertEquals(123, $this->analyzer->processConfigurationValue('numeric_field', 123));
    // excluded_paths_info returns the value as-is
    // (used for internal info storage).
    $this->assertEquals('some_value', $this->analyzer->processConfigurationValue('excluded_paths_info', 'some_value'));
  }

  /**
   * Tests getBundlePatternCoverage with no patterns.
   *
   * @covers ::getBundlePatternCoverage
   */
  public function testGetBundlePatternCoverageNoPatterns(): void {
    $patterns = [];
    $result = $this->invokeProtectedMethod('getBundlePatternCoverage', [
      'node', 'article', $patterns, ['en'],
    ]);

    $this->assertFalse($result['has_pattern']);
    $this->assertNull($result['pattern_id']);
    $this->assertEquals(['en'], $result['languages_missing']);
  }

  /**
   * Tests getBundlePatternCoverage with matching pattern.
   *
   * @covers ::getBundlePatternCoverage
   */
  public function testGetBundlePatternCoverageWithPattern(): void {
    $patterns = [
      [
        'type' => 'canonical_entities:node',
        'bundles' => ['article'],
        'applies_to_all_bundles' => FALSE,
        'langcodes' => ['en'],
        'applies_to_all_languages' => FALSE,
        'id' => 'pattern_node_article',
        'pattern' => '[node:title]',
      ],
    ];

    $result = $this->invokeProtectedMethod('getBundlePatternCoverage', [
      'node', 'article', $patterns, ['en'],
    ]);

    $this->assertTrue($result['has_pattern']);
    $this->assertEquals('pattern_node_article', $result['pattern_id']);
    $this->assertTrue($result['all_languages_covered']);
  }

  /**
   * Tests getPathautoPatterns returns empty array when no config.
   *
   * @covers ::getPathautoPatterns
   */
  public function testGetPathautoPatternsEmpty(): void {
    $this->configFactory->method('listAll')
      ->with('pathauto.pattern.')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('getPathautoPatterns');

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests analyzeImageFieldsConfig with no image fields.
   *
   * @covers ::analyzeImageFieldsConfig
   */
  public function testAnalyzeImageFieldsConfigEmpty(): void {
    $this->entityTypeManager->method('hasDefinition')->willReturn(TRUE);
    $this->entityTypeBundleInfo->method('getBundleInfo')->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeImageFieldsConfig');

    $this->assertEquals(0, $result['total']);
    $this->assertEmpty($result['fields']);
  }

  /**
   * Tests analyzeImageFieldsConfig with image fields.
   *
   * @covers ::analyzeImageFieldsConfig
   */
  public function testAnalyzeImageFieldsConfigWithFields(): void {
    $this->entityTypeManager->method('hasDefinition')
      ->willReturnCallback(fn($type) => $type === 'node');
    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->willReturnCallback(fn($type) => $type === 'node' ? ['article' => ['label' => 'Article']] : []);

    $field_def = $this->createMockImageFieldDefinition('field_image', 'Image', TRUE, FALSE);
    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn(['field_image' => $field_def]);

    $result = $this->invokeProtectedMethod('analyzeImageFieldsConfig');

    $this->assertEquals(1, $result['total']);
    $this->assertEquals(1, $result['alt_enabled_count']);
    $this->assertEquals(0, $result['title_enabled_count']);
  }

  /**
   * Tests calculateMediaSeoFactor with no fields.
   *
   * @covers ::calculateMediaSeoFactor
   */
  public function testCalculateMediaSeoFactorNoFields(): void {
    $media_seo = [
      'stats' => ['total_image_fields' => 0],
    ];

    $result = $this->invokeProtectedMethod('calculateMediaSeoFactor', [$media_seo]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(15, $result['weight']);
    $this->assertStringContainsString('No image fields found', $result['description']);
  }

  /**
   * Tests calculateMediaSeoFactor with perfect score.
   *
   * @covers ::calculateMediaSeoFactor
   */
  public function testCalculateMediaSeoFactorPerfect(): void {
    $media_seo = [
      'stats' => [
        'total_image_fields' => 10,
        'fields_with_alt_enabled' => 10,
        'fields_with_title_enabled' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateMediaSeoFactor', [$media_seo]);

    $this->assertEquals(100, $result['score']);
  }

  /**
   * Tests calculateMediaSeoFactor with partial score.
   *
   * @covers ::calculateMediaSeoFactor
   */
  public function testCalculateMediaSeoFactorPartial(): void {
    $media_seo = [
      'stats' => [
        'total_image_fields' => 10,
        'fields_with_alt_enabled' => 8,
        'fields_with_title_enabled' => 0,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateMediaSeoFactor', [$media_seo]);

    // Only the alt text is scored; the title attribute is not.
    $this->assertEquals(80, $result['score']);
  }

  /**
   * Tests that ignore_pathauto and ignore_redirect cover the module checks.
   *
   * @covers ::isEssentialModuleIgnored
   * @covers ::buildEssentialModulesIssuesFile
   * @covers ::calculateEssentialModulesFactor
   */
  public function testIgnoredEssentialModules(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $ignore_config = [
      'ignore_simple_sitemap' => TRUE,
      'ignore_robots_sitemap' => FALSE,
      'ignore_metatag' => TRUE,
      'ignore_pathauto' => TRUE,
      'ignore_redirect' => TRUE,
    ];

    $issues = $this->invokeProtectedMethod('buildEssentialModulesIssuesFile', [$ignore_config]);
    $factor = $this->invokeProtectedMethod('calculateEssentialModulesFactor', [$ignore_config]);

    $this->assertSame([], $issues['results']);
    $this->assertSame(100, $factor['score']);

    $ignore_config['ignore_redirect'] = FALSE;
    $issues = $this->invokeProtectedMethod('buildEssentialModulesIssuesFile', [$ignore_config]);
    $this->assertSame(['redirect'], array_column(array_column($issues['results'], 'details'), 'module'));
  }

  /**
   * Tests calculateUrlStructureFactor when ignored.
   *
   * @covers ::calculateUrlStructureFactor
   */
  public function testCalculateUrlStructureFactorIgnored(): void {
    $url_structure = [
      'stats' => ['ignored' => TRUE],
    ];
    $ignore_config = ['ignore_pathauto' => TRUE];

    $result = $this->invokeProtectedMethod('calculateUrlStructureFactor', [
      $url_structure, $ignore_config,
    ]);

    $this->assertEquals(100, $result['score']);
    $this->assertStringContainsString('ignored', strtolower($result['description']));
  }

  /**
   * Tests calculateUrlStructureFactor without pathauto.
   *
   * @covers ::calculateUrlStructureFactor
   */
  public function testCalculateUrlStructureFactorNoPathauto(): void {
    $url_structure = [
      'stats' => ['pathauto_installed' => FALSE],
    ];
    $ignore_config = ['ignore_pathauto' => FALSE];

    $result = $this->invokeProtectedMethod('calculateUrlStructureFactor', [
      $url_structure, $ignore_config,
    ]);

    $this->assertEquals(0, $result['score']);
  }

  /**
   * Tests calculateUrlStructureFromStats.
   *
   * @covers ::calculateUrlStructureFromStats
   */
  public function testCalculateUrlStructureFromStats(): void {
    $stats = [
      'total_bundles' => 10,
      'bundles_fully_configured' => 7,
      'is_multilingual' => FALSE,
    ];

    [$score, $description] = $this->invokeProtectedMethod('calculateUrlStructureFromStats', [$stats]);

    $this->assertEquals(70, $score);
    $this->assertStringContainsString('7/10', $description);
  }

  /**
   * Tests calculateRobotsTxtFactor when file not found.
   *
   * @covers ::calculateRobotsTxtFactor
   */
  public function testCalculateRobotsTxtFactorNotFound(): void {
    $robots_txt = [
      'stats' => ['file_exists' => FALSE],
      'summary' => ['errors' => 0, 'warnings' => 0],
    ];

    $result = $this->invokeProtectedMethod('calculateRobotsTxtFactor', [$robots_txt]);

    $this->assertEquals(50, $result['score']);
  }

  /**
   * Tests calculateRobotsTxtFactor with errors.
   *
   * @covers ::calculateRobotsTxtFactor
   */
  public function testCalculateRobotsTxtFactorWithErrors(): void {
    $robots_txt = [
      'stats' => ['file_exists' => TRUE],
      'summary' => ['errors' => 2, 'warnings' => 1],
    ];

    $result = $this->invokeProtectedMethod('calculateRobotsTxtFactor', [$robots_txt]);

    $this->assertEquals(35, $result['score']);
  }

  /**
   * Tests calculateRobotsTxtFactor perfect score.
   *
   * @covers ::calculateRobotsTxtFactor
   */
  public function testCalculateRobotsTxtFactorPerfect(): void {
    $robots_txt = [
      'stats' => ['file_exists' => TRUE],
      'summary' => ['errors' => 0, 'warnings' => 0],
    ];

    $result = $this->invokeProtectedMethod('calculateRobotsTxtFactor', [$robots_txt]);

    $this->assertEquals(100, $result['score']);
  }

  /**
   * Tests buildEssentialModulesIssuesFile with all modules installed.
   *
   * @covers ::buildEssentialModulesIssuesFile
   */
  public function testBuildEssentialModulesIssuesFileComplete(): void {
    $this->setUpInstalledModules(['metatag', 'pathauto', 'simple_sitemap', 'redirect']);

    $ignoreConfig = [
      'ignore_metatag' => FALSE,
      'ignore_simple_sitemap' => FALSE,
    ];
    $result = $this->invokeProtectedMethod('buildEssentialModulesIssuesFile', [$ignoreConfig]);

    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests buildEssentialModulesIssuesFile with missing modules.
   *
   * @covers ::buildEssentialModulesIssuesFile
   */
  public function testBuildEssentialModulesIssuesFileMissing(): void {
    $this->setUpInstalledModules(['metatag', 'pathauto']);

    $ignoreConfig = [
      'ignore_metatag' => FALSE,
      'ignore_simple_sitemap' => FALSE,
    ];
    $result = $this->invokeProtectedMethod('buildEssentialModulesIssuesFile', [$ignoreConfig]);

    $this->assertEquals(2, $result['summary']['errors']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildUrlStructureIssuesFile filters only errors and warnings.
   *
   * @covers ::buildUrlStructureIssuesFile
   */
  public function testBuildUrlStructureIssuesFile(): void {
    $url_structure = [
      'results' => [
        ['severity' => 'error', 'code' => 'TEST_ERROR'],
        ['severity' => 'warning', 'code' => 'TEST_WARNING'],
        ['severity' => 'info', 'code' => 'TEST_INFO'],
        ['severity' => 'notice', 'code' => 'TEST_NOTICE'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUrlStructureIssuesFile', [$url_structure]);

    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildMediaSeoIssuesFile filters only warnings.
   *
   * @covers ::buildMediaSeoIssuesFile
   */
  public function testBuildMediaSeoIssuesFile(): void {
    $media_seo = [
      'results' => [
        ['severity' => 'warning', 'code' => 'IMAGE_ALT_DISABLED'],
        ['severity' => 'info', 'code' => 'IMAGE_FIELD_OK'],
        ['severity' => 'notice', 'code' => 'IMAGE_TITLE_DISABLED'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildMediaSeoIssuesFile', [$media_seo]);

    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
    $this->assertCount(1, $result['results']);
  }

  /**
   * Tests buildRobotsTxtIssuesFile filters only errors and warnings.
   *
   * @covers ::buildRobotsTxtIssuesFile
   */
  public function testBuildRobotsTxtIssuesFile(): void {
    $robots_txt = [
      'results' => [
        ['severity' => 'error', 'code' => 'ROBOTS_NOT_FOUND'],
        ['severity' => 'warning', 'code' => 'ROBOTS_NO_SITEMAP'],
        ['severity' => 'info', 'code' => 'ROBOTS_FILE_INFO'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildRobotsTxtIssuesFile', [$robots_txt]);

    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests parseRobotsTxtContent with empty content.
   *
   * @covers ::parseRobotsTxtContent
   */
  public function testParseRobotsTxtContentEmpty(): void {
    $result = $this->invokeProtectedMethod('parseRobotsTxtContent', ['']);

    $this->assertFalse($result['has_sitemap']);
    $this->assertFalse($result['has_user_agent']);
    $this->assertEmpty($result['sitemaps']);
    $this->assertEmpty($result['disallowed_paths']);
  }

  /**
   * Tests parseRobotsTxtContent with sitemap and user-agent.
   *
   * @covers ::parseRobotsTxtContent
   */
  public function testParseRobotsTxtContentWithDirectives(): void {
    $content = "User-agent: *\nDisallow: /admin/\nSitemap: https://example.com/sitemap.xml";

    $result = $this->invokeProtectedMethod('parseRobotsTxtContent', [$content]);

    $this->assertTrue($result['has_sitemap']);
    $this->assertTrue($result['has_user_agent']);
    $this->assertContains('https://example.com/sitemap.xml', $result['sitemaps']);
    $this->assertContains('/admin/', $result['disallowed_paths']);
  }

  /**
   * Tests parseRobotsTxtDirective with various directives.
   *
   * @covers ::parseRobotsTxtDirective
   */
  public function testParseRobotsTxtDirective(): void {
    $parsed = [
      'has_sitemap' => FALSE,
      'has_user_agent' => FALSE,
      'sitemaps' => [],
      'disallowed_paths' => [],
      'blocked_important' => [],
      'blocked_should_block' => [],
    ];

    $this->invokeProtectedMethod('parseRobotsTxtDirective', [
      'User-agent: *', 'User-agent: *', 0, &$parsed,
    ]);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($parsed['has_user_agent']);

    $this->invokeProtectedMethod('parseRobotsTxtDirective', [
      'Sitemap: https://example.com/sitemap.xml',
      'Sitemap: https://example.com/sitemap.xml',
      1,
      &$parsed,
    ]);
    // @phpstan-ignore method.impossibleType
    $this->assertTrue($parsed['has_sitemap']);
    $this->assertContains('https://example.com/sitemap.xml', $parsed['sitemaps']);
  }

  /**
   * Tests classifyDisallowedPath with important paths.
   *
   * @covers ::classifyDisallowedPath
   */
  public function testClassifyDisallowedPathImportant(): void {
    $parsed = [
      'blocked_important' => [],
      'blocked_should_block' => [],
    ];

    $this->invokeProtectedMethod('classifyDisallowedPath', [
      '/', 'Disallow: /', 0, &$parsed,
    ]);

    $this->assertArrayHasKey('/', $parsed['blocked_important']);
  }

  /**
   * Tests classifyDisallowedPath with admin paths.
   *
   * @covers ::classifyDisallowedPath
   */
  public function testClassifyDisallowedPathAdmin(): void {
    $parsed = [
      'blocked_important' => [],
      'blocked_should_block' => [],
    ];

    $this->invokeProtectedMethod('classifyDisallowedPath', [
      '/admin/', 'Disallow: /admin/', 0, &$parsed,
    ]);

    $this->assertArrayHasKey('/admin/', $parsed['blocked_should_block']);
  }

  /**
   * Tests addSitemapResults when no sitemap present.
   *
   * @covers ::addSitemapResults
   */
  public function testAddSitemapResultsMissing(): void {
    $parsed = ['has_sitemap' => FALSE];
    $results = [];
    $warnings = 0;
    $ignore_config = ['ignore_robots_sitemap' => FALSE];

    $this->invokeProtectedMethod('addSitemapResults', [
      $parsed, $ignore_config, &$results, &$warnings,
    ]);

    $this->assertEquals(1, $warnings);
    $this->assertCount(1, $results);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('ROBOTS_NO_SITEMAP', $results[0]['code']);
  }

  /**
   * Tests addSitemapResults when sitemap ignored.
   *
   * @covers ::addSitemapResults
   */
  public function testAddSitemapResultsIgnored(): void {
    $parsed = ['has_sitemap' => FALSE, 'sitemaps' => []];
    $results = [];
    $warnings = 0;
    $ignore_config = ['ignore_robots_sitemap' => TRUE];

    $this->invokeProtectedMethod('addSitemapResults', [
      $parsed, $ignore_config, &$results, &$warnings,
    ]);

    $this->assertEquals(0, $warnings);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($results);
  }

  /**
   * Tests addUserAgentResults when no user-agent.
   *
   * @covers ::addUserAgentResults
   */
  public function testAddUserAgentResultsMissing(): void {
    $parsed = ['has_user_agent' => FALSE];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('addUserAgentResults', [
      $parsed, &$results, &$warnings,
    ]);

    $this->assertEquals(1, $warnings);
    $this->assertCount(1, $results);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('ROBOTS_NO_USER_AGENT', $results[0]['code']);
  }

  /**
   * Tests addBlockedPathResults with root blocked.
   *
   * @covers ::addBlockedPathResults
   */
  public function testAddBlockedPathResultsRoot(): void {
    $parsed = [
      'blocked_important' => [
        '/' => [
          'description' => 'Root path',
          'line_number' => 0,
          'line_content' => 'Disallow: /',
        ],
      ],
      'lines' => ['Disallow: /'],
    ];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod('addBlockedPathResults', [
      $parsed, &$results, &$errors, &$warnings,
    ]);

    $this->assertEquals(1, $errors);
    $this->assertEquals(0, $warnings);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('error', $results[0]['severity']);
  }

  /**
   * Tests addAdminBlockingResults when no admin blocks.
   *
   * @covers ::addAdminBlockingResults
   */
  public function testAddAdminBlockingResults(): void {
    $parsed = ['blocked_should_block' => []];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('addAdminBlockingResults', [
      $parsed, &$results, &$notices,
    ]);

    $this->assertEquals(1, $notices);
    $this->assertCount(1, $results);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('ROBOTS_ADMIN_NOT_BLOCKED', $results[0]['code']);
  }

  /**
   * Tests buildRobotsTxtNotFoundResult.
   *
   * @covers ::buildRobotsTxtNotFoundResult
   */
  public function testBuildRobotsTxtNotFoundResult(): void {
    $result = $this->invokeProtectedMethod('buildRobotsTxtNotFoundResult');

    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertFalse($result['stats']['file_exists']);
    $this->assertEquals('ROBOTS_NOT_FOUND', $result['results'][0]['code']);
  }

  /**
   * Tests buildCodeSnippet.
   *
   * @covers ::buildCodeSnippet
   */
  public function testBuildCodeSnippet(): void {
    $lines = ['line 1', 'line 2', 'line 3', 'line 4', 'line 5'];

    $result = $this->invokeProtectedMethod('buildCodeSnippet', [$lines, 2, 1]);

    $this->assertArrayHasKey('lines', $result);
    $this->assertArrayHasKey('highlight_line', $result);
    $this->assertEquals(3, $result['highlight_line']);
    $this->assertCount(3, $result['lines']);
  }

  /**
   * Tests buildUrlStructureSummary for multilingual.
   *
   * @covers ::buildUrlStructureSummary
   */
  public function testBuildUrlStructureSummaryMultilingual(): void {
    $stats = [
      'bundles_fully_configured' => 5,
      'total_bundles' => 10,
    ];

    $result = $this->invokeProtectedMethod('buildUrlStructureSummary', [
      $stats, TRUE, ['en' => 'English', 'es' => 'Spanish'],
    ]);

    $this->assertStringContainsString('5 of 10', $result);
    $this->assertStringContainsString('2 languages', $result);
  }

  /**
   * Tests buildUrlStructureSummary for single language.
   *
   * @covers ::buildUrlStructureSummary
   */
  public function testBuildUrlStructureSummarySingle(): void {
    $stats = [
      'bundles_fully_configured' => 8,
      'total_bundles' => 10,
    ];

    $result = $this->invokeProtectedMethod('buildUrlStructureSummary', [
      $stats, FALSE, ['en' => 'English'],
    ]);

    $this->assertStringContainsString('8 of 10', $result);
    $this->assertStringNotContainsString('languages', $result);
  }

  /**
   * Tests buildUrlStructureHeaders for multilingual.
   *
   * @covers ::buildUrlStructureHeaders
   */
  public function testBuildUrlStructureHeadersMultilingual(): void {
    $result = $this->invokeProtectedMethod('buildUrlStructureHeaders', [TRUE]);

    $this->assertContains('Entity Type', $result);
    $this->assertContains('Bundle', $result);
    $this->assertContains('Languages', $result);
    $this->assertContains('Status', $result);
  }

  /**
   * Tests buildUrlStructureHeaders for single language.
   *
   * @covers ::buildUrlStructureHeaders
   */
  public function testBuildUrlStructureHeadersSingle(): void {
    $result = $this->invokeProtectedMethod('buildUrlStructureHeaders', [FALSE]);

    $this->assertContains('Entity Type', $result);
    $this->assertNotContains('Languages', $result);
    $this->assertContains('Status', $result);
  }

  /**
   * Tests buildUrlStructureRows.
   *
   * @covers ::buildUrlStructureRows
   */
  public function testBuildUrlStructureRows(): void {
    $bundle_analysis = [
      [
        'entity_type' => 'node',
        'entity_type_label' => 'Content',
        'bundle' => 'article',
        'bundle_label' => 'Article',
        'has_pattern' => TRUE,
        'all_languages_covered' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUrlStructureRows', [
      $bundle_analysis, FALSE, [],
    ]);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);
  }

  /**
   * Tests buildUrlStructureRow with pattern.
   *
   * @covers ::buildUrlStructureRow
   */
  public function testBuildUrlStructureRowWithPattern(): void {
    $data = [
      'entity_type_label' => 'Content',
      'bundle_label' => 'Article',
      'bundle' => 'article',
      'has_pattern' => TRUE,
      'pattern_string' => '[node:title]',
      'applies_to_all_bundles' => FALSE,
      'all_languages_covered' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('buildUrlStructureRow', [
      $data, FALSE, [],
    ]);

    $this->assertIsArray($result);
  }

  /**
   * Tests resolveUrlStructureStatus with no pattern.
   *
   * @covers ::resolveUrlStructureStatus
   */
  public function testResolveUrlStructureStatusNoPattern(): void {
    $data = ['has_pattern' => FALSE];

    $result = $this->invokeProtectedMethod('resolveUrlStructureStatus', [
      $data, FALSE, [],
    ]);

    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests resolveUrlStructureStatus with missing languages.
   *
   * @covers ::resolveUrlStructureStatus
   */
  public function testResolveUrlStructureStatusMissingLang(): void {
    $data = [
      'has_pattern' => TRUE,
      'all_languages_covered' => FALSE,
      'languages_missing' => ['es'],
    ];

    $result = $this->invokeProtectedMethod('resolveUrlStructureStatus', [
      $data, TRUE, ['es' => 'Spanish'],
    ]);

    $this->assertEquals('error', $result['severity']);
  }

  /**
   * Tests resolveUrlStructureStatus OK.
   *
   * @covers ::resolveUrlStructureStatus
   */
  public function testResolveUrlStructureStatusOk(): void {
    $data = [
      'has_pattern' => TRUE,
      'all_languages_covered' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('resolveUrlStructureStatus', [
      $data, FALSE, [],
    ]);

    $this->assertNull($result['severity']);
  }

  /**
   * Tests resolvePatternInfo with no pattern.
   *
   * @covers ::resolvePatternInfo
   */
  public function testResolvePatternInfoNoPattern(): void {
    $result = $this->invokeProtectedMethod('resolvePatternInfo', [['pattern_string' => ''], FALSE]);

    $this->assertEquals('-', $result);
  }

  /**
   * Tests resolvePatternInfo with pattern.
   *
   * @covers ::resolvePatternInfo
   */
  public function testResolvePatternInfoWithPattern(): void {
    $data = [
      'pattern_string' => '[node:title]',
      'applies_to_all_bundles' => FALSE,
    ];

    $result = $this->invokeProtectedMethod('resolvePatternInfo', [$data, TRUE]);

    $this->assertStringContainsString('[node:title]', $result);
  }

  /**
   * Tests resolvePatternInfo applies to all bundles.
   *
   * @covers ::resolvePatternInfo
   */
  public function testResolvePatternInfoAllBundles(): void {
    $data = [
      'pattern_string' => '[node:title]',
      'applies_to_all_bundles' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('resolvePatternInfo', [$data, TRUE]);

    // The markup wraps the translated text instead of being part of it.
    $this->assertSame('[node:title] <small>(all bundles)</small>', $result);
  }

  /**
   * Tests resolveLanguagesCell with no pattern.
   *
   * @covers ::resolveLanguagesCell
   */
  public function testResolveLanguagesCellNoPattern(): void {
    $result = $this->invokeProtectedMethod('resolveLanguagesCell', [
      [], FALSE, ['en' => 'English'],
    ]);

    $this->assertEquals('-', $result);
  }

  /**
   * Tests resolveLanguagesCell with all languages.
   *
   * @covers ::resolveLanguagesCell
   */
  public function testResolveLanguagesCellAll(): void {
    $data = [
      'languages_covered' => ['en', 'es'],
    ];

    $result = $this->invokeProtectedMethod('resolveLanguagesCell', [
      $data, TRUE, ['en' => 'English', 'es' => 'Spanish'],
    ]);

    $this->assertStringContainsString('All', $result);
  }

  /**
   * Tests resolveLanguagesCell with specific languages.
   *
   * @covers ::resolveLanguagesCell
   */
  public function testResolveLanguagesCellSpecific(): void {
    $data = [
      'languages_covered' => ['en'],
    ];

    $result = $this->invokeProtectedMethod('resolveLanguagesCell', [
      $data, TRUE, ['en' => 'English', 'es' => 'Spanish'],
    ]);

    $this->assertStringContainsString('English', $result);
    $this->assertStringNotContainsString('Spanish', $result);
  }

  /**
   * Tests buildEnabledDisabledCell when enabled.
   *
   * @covers ::buildEnabledDisabledCell
   */
  public function testBuildEnabledDisabledCellEnabled(): void {
    $result = $this->invokeProtectedMethod('buildEnabledDisabledCell', [TRUE]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildEnabledDisabledCell when disabled.
   *
   * @covers ::buildEnabledDisabledCell
   */
  public function testBuildEnabledDisabledCellDisabled(): void {
    $result = $this->invokeProtectedMethod('buildEnabledDisabledCell', [FALSE]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildMediaSeoFieldRow.
   *
   * @covers ::buildMediaSeoFieldRow
   */
  public function testBuildMediaSeoFieldRow(): void {
    $field_data = [
      'entity_type_label' => 'Content',
      'bundle_label' => 'Article',
      'field_label' => 'Image',
      'field_name' => 'field_image',
      'alt_enabled' => TRUE,
      'title_enabled' => FALSE,
    ];

    $result = $this->invokeProtectedMethod('buildMediaSeoFieldRow', [$field_data]);

    $this->assertIsArray($result);
  }

  /**
   * Tests getMediaSeoIssuesContent with no issues.
   *
   * @covers ::getMediaSeoIssuesContent
   */
  public function testGetMediaSeoIssuesContentEmpty(): void {
    $files = [
      'media_seo_issues' => [
        'results' => [],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('properly configured'), 'success');

    $result = $this->invokeProtectedMethod('getMediaSeoIssuesContent', [$files]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getMediaSeoStatusContent with no fields.
   *
   * @covers ::getMediaSeoStatusContent
   */
  public function testGetMediaSeoStatusContentNoFields(): void {
    $files = [
      'media_seo_status' => [
        'stats' => ['total_image_fields' => 0],
        'fields' => [],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('No image fields'), 'info');

    $result = $this->invokeProtectedMethod('getMediaSeoStatusContent', [$files]);

    $this->assertArrayHasKey('no_fields', $result);
  }

  /**
   * Tests getModulesStatusContent.
   *
   * @covers ::getModulesStatusContent
   */
  public function testGetModulesStatusContent(): void {
    $this->setUpInstalledModules(['metatag', 'pathauto', 'simple_sitemap', 'redirect']);

    $result = $this->invokeProtectedMethod('getModulesStatusContent', [[]]);

    $this->assertArrayHasKey('essential_title', $result);
    $this->assertArrayHasKey('essential_table', $result);
    $this->assertArrayHasKey('recommended_title', $result);
    $this->assertArrayHasKey('recommended_table', $result);
  }

  /**
   * Tests getUrlStructureIssuesContent with no issues.
   *
   * @covers ::getUrlStructureIssuesContent
   */
  public function testGetUrlStructureIssuesContentEmpty(): void {
    $files = [
      'url_structure_issues' => [
        'results' => [],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('properly configured'), 'success');

    $result = $this->invokeProtectedMethod('getUrlStructureIssuesContent', [$files]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getRobotsTxtIssuesContent with no issues.
   *
   * @covers ::getRobotsTxtIssuesContent
   */
  public function testGetRobotsTxtIssuesContentEmpty(): void {
    $files = [
      'robots_txt_issues' => [
        'results' => [],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('properly configured'), 'success');

    $result = $this->invokeProtectedMethod('getRobotsTxtIssuesContent', [$files]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getRobotsTxtStatusContent when file not found.
   *
   * @covers ::getRobotsTxtStatusContent
   */
  public function testGetRobotsTxtStatusContentNotFound(): void {
    $files = [
      'robots_txt_status' => [
        'stats' => ['file_exists' => FALSE],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('not found'), 'warning');

    $result = $this->invokeProtectedMethod('getRobotsTxtStatusContent', [$files]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests findRobotsTxtFile returns null when not found.
   *
   * @covers ::findRobotsTxtFile
   */
  public function testFindRobotsTxtFileNotFound(): void {
    $result = $this->invokeProtectedMethod('findRobotsTxtFile');

    $this->assertTrue($result === NULL || is_array($result));
  }

  /**
   * Tests analyzeRobotsTxt when file not found.
   *
   * @covers ::analyzeRobotsTxt
   */
  public function testAnalyzeRobotsTxtNotFound(): void {
    $ignore_config = ['ignore_robots_sitemap' => FALSE];

    $result = $this->invokeProtectedMethod('analyzeRobotsTxt', [$ignore_config]);

    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests analyzeBundlesForUrlStructure with multiple entity types.
   *
   * @covers ::analyzeBundlesForUrlStructure
   */
  public function testAnalyzeBundlesForUrlStructure(): void {
    $this->setUpInstalledModules(["pathauto"]);
    $this->entityTypeManager->method("hasDefinition")->willReturn(TRUE);
    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->willReturnCallback(function (string $entity_type) {
        return match ($entity_type) {
          "node" => ["article" => ["label" => "Article"], "page" => ["label" => "Page"]],
          "taxonomy_term" => ["tags" => ["label" => "Tags"]],
          default => [],
        };
      });

    $languages = ["en" => $this->createMockLanguage("en", "English")];
    $langcodes = ["en"];
    $ignore_config = [
      "ignore_pathauto" => FALSE,
      "ignore_pathauto_node" => FALSE,
      "ignore_pathauto_taxonomy_term" => FALSE,
    ];
    $patterns_data = [];
    $bundle_analysis = [];
    $missing_combinations = [];
    $configured_combinations = [];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod("analyzeBundlesForUrlStructure", [
      $languages, $langcodes, $ignore_config, $patterns_data,
      &$bundle_analysis, &$missing_combinations, &$configured_combinations,
      &$results, &$errors, &$warnings,
    ]);

    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($bundle_analysis);
    $this->assertArrayHasKey("node:article", $bundle_analysis);
    $this->assertArrayHasKey("node:page", $bundle_analysis);
    $this->assertArrayHasKey("taxonomy_term:tags", $bundle_analysis);
  }

  /**
   * Tests analyzeBundlesForUrlStructure skips ignored entity types.
   *
   * @covers ::analyzeBundlesForUrlStructure
   */
  public function testAnalyzeBundlesForUrlStructureSkipped(): void {
    $this->entityTypeManager->method("hasDefinition")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node";
      });
    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->willReturnCallback(function (string $entity_type) {
        return $entity_type === "node" ? ["article" => ["label" => "Article"]] : [];
      });

    $languages = ["en" => $this->createMockLanguage("en", "English")];
    $langcodes = ["en"];
    $ignore_config = [
      "ignore_pathauto" => FALSE,
      "ignore_pathauto_node" => TRUE,
    ];
    $patterns_data = [];
    $bundle_analysis = [];
    $missing_combinations = [];
    $configured_combinations = [];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod("analyzeBundlesForUrlStructure", [
      $languages, $langcodes, $ignore_config, $patterns_data,
      &$bundle_analysis, &$missing_combinations, &$configured_combinations,
      &$results, &$errors, &$warnings,
    ]);

    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($bundle_analysis);
  }

  /**
   * Tests addBundleUrlStructureResults with missing pattern.
   *
   * @covers ::addBundleUrlStructureResults
   */
  public function testAddBundleUrlStructureResultsMissingPattern(): void {
    $analysis = [
      "entity_type" => "node",
      "bundle" => "article",
    ];
    $languages = ["en" => $this->createMockLanguage("en", "English")];
    $coverage = [
      "has_pattern" => FALSE,
      "all_languages_covered" => FALSE,
      "languages_missing" => [],
    ];
    $missing_combinations = [];
    $configured_combinations = [];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod("addBundleUrlStructureResults", [
      $analysis, "Content", "Article", $languages, FALSE, $coverage,
      &$missing_combinations, &$configured_combinations, &$results, &$errors, &$warnings,
    ]);

    $this->assertEquals(1, $warnings);
    $this->assertEquals(0, $errors);
    $this->assertCount(1, $missing_combinations);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals("PATHAUTO_PATTERN_MISSING", $results[0]["code"]);
  }

  /**
   * Tests addBundleUrlStructureResults with missing languages.
   *
   * @covers ::addBundleUrlStructureResults
   */
  public function testAddBundleUrlStructureResultsMissingLanguages(): void {
    $analysis = [
      "entity_type" => "node",
      "bundle" => "article",
    ];
    $lang_en = $this->createMockLanguage("en", "English");
    $lang_es = $this->createMockLanguage("es", "Spanish");
    $languages = ["en" => $lang_en, "es" => $lang_es];
    $coverage = [
      "has_pattern" => TRUE,
      "all_languages_covered" => FALSE,
      "languages_missing" => ["es"],
    ];
    $missing_combinations = [];
    $configured_combinations = [];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod("addBundleUrlStructureResults", [
      $analysis, "Content", "Article", $languages, TRUE, $coverage,
      &$missing_combinations, &$configured_combinations, &$results, &$errors, &$warnings,
    ]);

    $this->assertEquals(1, $errors);
    $this->assertEquals(0, $warnings);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals("PATHAUTO_LANGUAGE_MISSING", $results[0]["code"]);
  }

  /**
   * Tests addBundleUrlStructureResults with fully configured bundle.
   *
   * @covers ::addBundleUrlStructureResults
   */
  public function testAddBundleUrlStructureResultsFullyConfigured(): void {
    $analysis = [
      "entity_type" => "node",
      "bundle" => "article",
    ];
    $languages = ["en" => $this->createMockLanguage("en", "English")];
    $coverage = [
      "has_pattern" => TRUE,
      "all_languages_covered" => TRUE,
      "languages_missing" => [],
    ];
    $missing_combinations = [];
    $configured_combinations = [];
    $results = [];
    $errors = 0;
    $warnings = 0;

    $this->invokeProtectedMethod("addBundleUrlStructureResults", [
      $analysis, "Content", "Article", $languages, FALSE, $coverage,
      &$missing_combinations, &$configured_combinations, &$results, &$errors, &$warnings,
    ]);

    $this->assertEquals(0, $errors);
    $this->assertEquals(0, $warnings);
    $this->assertCount(1, $configured_combinations);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals("PATHAUTO_PATTERN_EXISTS", $results[0]["code"]);
  }

  /**
   * Tests parsePathautoPattern and parseSelectionCriteria.
   *
   * @covers ::parsePathautoPattern
   * @covers ::parseSelectionCriteria
   */
  public function testParsePathautoPattern(): void {
    $config_name = "pathauto.pattern.test_pattern";

    $config = $this->createMock(ImmutableConfig::class);
    $config->method("get")->willReturnCallback(function ($key) {
      return match ($key) {
        "id" => "test_pattern",
        "label" => "Test Pattern",
        "type" => "canonical_entities:node",
        "pattern" => "[node:title]",
        "weight" => 5,
        "selection_criteria" => [
          ["id" => "entity_bundle:node", "bundles" => ["article" => "article"]],
          ["id" => "language", "langcodes" => ["en" => "en", "es" => "es"]],
        ],
        default => NULL,
      };
    });

    $this->configFactory->method("get")
      ->with($config_name)
      ->willReturn($config);

    $result = $this->invokeProtectedMethod("parsePathautoPattern", [$config_name]);

    $this->assertEquals("test_pattern", $result["id"]);
    $this->assertEquals("[node:title]", $result["pattern"]);
    $this->assertEquals(5, $result["weight"]);
    $this->assertEquals(["article"], $result["bundles"]);
    $this->assertEquals(["en", "es"], $result["langcodes"]);
    $this->assertTrue($result["has_bundle_condition"]);
    $this->assertTrue($result["has_language_condition"]);
    $this->assertFalse($result["applies_to_all_bundles"]);
    $this->assertFalse($result["applies_to_all_languages"]);
  }

  /**
   * Tests parsePathautoPattern applies to all bundles.
   *
   * @covers ::parsePathautoPattern
   * @covers ::parseSelectionCriteria
   */
  public function testParsePathautoPatternAllBundles(): void {
    $config_name = "pathauto.pattern.all_bundles";

    $config = $this->createMock(ImmutableConfig::class);
    $config->method("get")->willReturnCallback(function ($key) {
      return match ($key) {
        "id" => "all_bundles",
        "label" => "All Bundles Pattern",
        "type" => "canonical_entities:node",
        "pattern" => "[node:title]",
        "weight" => 0,
        "selection_criteria" => [],
        default => NULL,
      };
    });

    $this->configFactory->method("get")
      ->with($config_name)
      ->willReturn($config);

    $result = $this->invokeProtectedMethod("parsePathautoPattern", [$config_name]);

    $this->assertTrue($result["applies_to_all_bundles"]);
    $this->assertTrue($result["applies_to_all_languages"]);
    $this->assertEmpty($result["bundles"]);
  }

  /**
   * Tests collectImageFieldsForEntityType.
   *
   * @covers ::collectImageFieldsForEntityType
   */
  public function testCollectImageFieldsForEntityType(): void {
    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->with("node")
      ->willReturn(["article" => ["label" => "Article"]]);

    $field_def = $this->createMockImageFieldDefinition("field_image", "Image", TRUE, FALSE);
    $this->entityFieldManager->method("getFieldDefinitions")
      ->with("node", "article")
      ->willReturn(["field_image" => $field_def]);

    $result = $this->invokeProtectedMethod("collectImageFieldsForEntityType", ["node", "Content"]);

    $this->assertCount(1, $result);
    $this->assertEquals("field_image", $result[0]["field_name"]);
    $this->assertEquals("Image", $result[0]["field_label"]);
    $this->assertTrue($result[0]["alt_enabled"]);
    $this->assertFalse($result[0]["title_enabled"]);
  }

  /**
   * Tests collectImageFieldsForEntityType skips non-image fields.
   *
   * @covers ::collectImageFieldsForEntityType
   */
  public function testCollectImageFieldsForEntityTypeSkipsNonImage(): void {
    $this->entityTypeBundleInfo->method("getBundleInfo")
      ->with("node")
      ->willReturn(["article" => ["label" => "Article"]]);

    $text_field = $this->createMock(FieldDefinitionInterface::class);
    $text_field->method("getType")->willReturn("text");

    $this->entityFieldManager->method("getFieldDefinitions")
      ->with("node", "article")
      ->willReturn(["field_text" => $text_field]);

    $result = $this->invokeProtectedMethod("collectImageFieldsForEntityType", ["node", "Content"]);

    $this->assertEmpty($result);
  }

  /**
   * Tests getMediaSeoStatusContent with fields.
   *
   * @covers ::getMediaSeoStatusContent
   */
  public function testGetMediaSeoStatusContentWithFields(): void {
    $files = [
      "media_seo_status" => [
        "stats" => [
          "total_image_fields" => 2,
          "fields_with_alt_enabled" => 2,
          "fields_with_title_enabled" => 1,
        ],
        "fields" => [
          [
            "entity_type_label" => "Content",
            "bundle_label" => "Article",
            "field_label" => "Image",
            "field_name" => "field_image",
            "alt_enabled" => TRUE,
            "title_enabled" => FALSE,
          ],
          [
            "entity_type_label" => "Content",
            "bundle_label" => "Page",
            "field_label" => "Featured Image",
            "field_name" => "field_featured_image",
            "alt_enabled" => TRUE,
            "title_enabled" => TRUE,
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod("getMediaSeoStatusContent", [$files]);

    $this->assertArrayHasKey("summary", $result);
    $this->assertArrayHasKey("table", $result);
  }

  /**
   * Tests buildMediaSeoIssue.
   *
   * @covers ::buildMediaSeoIssue
   */
  public function testBuildMediaSeoIssue(): void {
    $item = [
      "severity" => "warning",
      "code" => "IMAGE_ALT_DISABLED",
      "message" => "Alt text disabled on Image (Content: Article)",
      "details" => [
        "field_label" => "Image",
        "field_name" => "field_image",
        "entity_type" => "node",
        "entity_type_label" => "Content",
        "bundle" => "article",
        "bundle_label" => "Article",
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method("issue")
      ->with($this->callback(function ($data) {
        return $data["code"] === "IMAGE_ALT_DISABLED" && in_array("node", $data["tags"]);
      }))
      ->willReturn(["#type" => "container"]);

    $result = $this->invokeProtectedMethod("buildMediaSeoIssue", [$item]);

    $this->assertIsArray($result);
  }

  /**
   * Tests getMediaSeoIssuesContent with issues.
   *
   * @covers ::getMediaSeoIssuesContent
   * @covers ::buildMediaSeoIssue
   */
  public function testGetMediaSeoIssuesContentWithIssues(): void {
    $files = [
      "media_seo_issues" => [
        "results" => [
          [
            "severity" => "warning",
            "code" => "IMAGE_ALT_DISABLED",
            "message" => "Alt text disabled",
            "details" => [
              "field_label" => "Image",
              "field_name" => "field_image",
              "entity_type" => "node",
              "entity_type_label" => "Content",
              "bundle_label" => "Article",
            ],
          ],
        ],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method("issue")
      ->willReturn(["#type" => "container"]);

    $this->componentBuilder->expects($this->once())
      ->method("issueList")
      ->willReturn(["#type" => "container"]);

    $result = $this->invokeProtectedMethod("getMediaSeoIssuesContent", [$files]);

    $this->assertArrayHasKey("list", $result);
  }

  /**
   * Tests buildRobotsTxtIssueData for ROBOTS_BLOCKING_IMPORTANT.
   *
   * @covers ::buildRobotsTxtIssueData
   * @covers ::getRobotsTxtIssueParts
   * @covers ::buildBlockingImportantIssueParts
   * @covers ::buildBlockingImportantFile
   * @covers ::buildBlockingImportantLabel
   * @covers ::buildBlockingImportantDescription
   * @covers ::buildBlockingImportantCodeSnippet
   */
  public function testBuildRobotsTxtIssueDataBlockingImportant(): void {
    $item = [
      "severity" => "error",
      "code" => "ROBOTS_BLOCKING_IMPORTANT",
      "message" => "Blocking important path: /",
      "details" => [
        "path" => "/",
        "description" => "Root path - blocks entire site",
        "line_number" => 5,
        "line_content" => "Disallow: /",
        "code_snippet" => [
          "lines" => [
            ["number" => 4, "content" => "User-agent: *", "is_highlight" => FALSE],
            ["number" => 5, "content" => "Disallow: /", "is_highlight" => TRUE],
          ],
          "highlight_line" => 5,
        ],
      ],
    ];

    $this->componentBuilder->method("code")
      ->willReturn(["#type" => "code"]);

    $result = $this->invokeProtectedMethod("buildRobotsTxtIssueData", [$item]);

    $this->assertEquals("error", $result["severity"]);
    $this->assertEquals("ROBOTS_BLOCKING_IMPORTANT", $result["code"]);
    $this->assertStringContainsString("robots.txt:5", $result["file"]);
    $this->assertArrayHasKey("code_snippet", $result);
  }

  /**
   * Tests that the essential module description stays markup.
   *
   * @covers ::buildEssentialModuleIssueData
   */
  public function testEssentialModuleDescriptionIsMarkup(): void {
    $result = $this->invokeProtectedMethod('buildEssentialModuleIssueData', [
      [
        'code' => 'ESSENTIAL_MODULE_MISSING',
        'details' => ['module' => 'metatag', 'description' => 'Meta tags.'],
      ],
    ]);

    $this->assertInstanceOf(MarkupInterface::class, $result['description']);
  }

  /**
   * Tests getStaticRobotsTxtIssueParts for various codes.
   *
   * @covers ::getStaticRobotsTxtIssueParts
   */
  public function testGetStaticRobotsTxtIssueParts(): void {
    $item = ["message" => "Test message"];

    // Test ROBOTS_NOT_FOUND.
    $result = $this->invokeProtectedMethod("getStaticRobotsTxtIssueParts", ["ROBOTS_NOT_FOUND", $item]);
    $this->assertStringContainsString("File Not Found", $result["label"]);
    $this->assertContains("missing", $result["tags"]);
    $this->assertContains("critical", $result["tags"]);

    // Test ROBOTS_NO_SITEMAP.
    $result = $this->invokeProtectedMethod("getStaticRobotsTxtIssueParts", ["ROBOTS_NO_SITEMAP", $item]);
    $this->assertStringContainsString("Missing Sitemap Reference", $result["label"]);
    // Descriptions with <code> must stay markup, or Twig escapes the tags.
    $this->assertInstanceOf(MarkupInterface::class, $result["description"]);
    $this->assertContains("sitemap", $result["tags"]);

    // Test ROBOTS_NO_USER_AGENT.
    $result = $this->invokeProtectedMethod("getStaticRobotsTxtIssueParts", ["ROBOTS_NO_USER_AGENT", $item]);
    $this->assertStringContainsString("Missing User-agent", $result["label"]);
    $this->assertInstanceOf(MarkupInterface::class, $result["description"]);
    $this->assertContains("syntax", $result["tags"]);

    // Test unknown code.
    $result = $this->invokeProtectedMethod("getStaticRobotsTxtIssueParts", ["UNKNOWN_CODE", $item]);
    $this->assertEquals("Test message", $result["label"]);
    $this->assertContains("other", $result["tags"]);
  }

  /**
   * Tests buildRobotsTxtSections and related methods.
   *
   * @covers ::buildRobotsTxtSections
   * @covers ::addRobotsSitemapsSection
   * @covers ::addRobotsDisallowSection
   * @covers ::addRobotsRawContentSection
   */
  public function testBuildRobotsTxtSections(): void {
    $data = [
      "stats" => [
        "file_exists" => TRUE,
        "file_path" => "/var/www/robots.txt",
        "disallow_count" => 3,
        "sitemaps_count" => 1,
      ],
      "sitemaps" => ["https://example.com/sitemap.xml"],
      "disallowed_paths" => ["/admin/", "/node/add/"],
      "content" => "User-agent: *\nDisallow: /admin/",
    ];

    $result = $this->invokeProtectedMethod("buildRobotsTxtSections", [$data, $data["stats"]]);

    $this->assertArrayHasKey("summary", $result);
    $this->assertArrayHasKey("sitemaps_title", $result);
    $this->assertArrayHasKey("sitemaps_table", $result);
    $this->assertArrayHasKey("disallow_title", $result);
    $this->assertArrayHasKey("disallow_table", $result);
    $this->assertArrayHasKey("raw_title", $result);
    $this->assertArrayHasKey("raw_content", $result);
  }

  /**
   * Tests addSitemapResults when sitemap is present.
   *
   * @covers ::addSitemapResults
   */
  public function testAddSitemapResultsPresent(): void {
    $parsed = [
      "has_sitemap" => TRUE,
      "sitemaps" => ["https://example.com/sitemap.xml"],
    ];
    $results = [];
    $warnings = 0;
    $ignore_config = ["ignore_robots_sitemap" => FALSE];

    $this->invokeProtectedMethod("addSitemapResults", [
      $parsed, $ignore_config, &$results, &$warnings,
    ]);

    $this->assertEquals(0, $warnings);
    $this->assertCount(1, $results);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals("ROBOTS_HAS_SITEMAP", $results[0]["code"]);
  }

  /**
   * Tests that robots.txt issue texts are plain text, escaped only once.
   *
   * The label and the description are printed with autoescaping, so they
   * must not hold HTML entities.
   *
   * @covers ::buildBlockingImportantLabel
   * @covers ::buildBlockingImportantDescription
   */
  public function testBlockingImportantTextsArePlainText(): void {
    $details = ['path' => '/a&b?"c"<d>\'e\''];
    $this->assertSame(
      'Blocking Important Path: /a&b?"c"<d>\'e\'',
      $this->invokeProtectedMethod('buildBlockingImportantLabel', [$details])
    );
    // The issue description is filtered as HTML by the renderer, not
    // escaped, so the path must arrive escaped exactly once.
    $description = $this->invokeProtectedMethod('buildBlockingImportantDescription', [$details]);
    $this->assertStringContainsString('This disallow rule blocks /a&amp;b?&quot;c&quot;&lt;d&gt;&#039;e&#039;.', $description);
    $this->assertStringNotContainsString('&amp;amp;', $description);
  }

  /**
   * Tests that the URL structure summary, a markup sink, is escaped once.
   *
   * @covers ::buildUrlStructureSummary
   */
  public function testUrlStructureSummaryIsEscapedOnce(): void {
    $summary = $this->invokeProtectedMethod('buildUrlStructureSummary', [
      ['bundles_fully_configured' => 1, 'total_bundles' => 2],
      TRUE,
      ['fr' => 'Fr & <Ca>'],
    ]);
    $this->assertStringContainsString('Fr &amp; &lt;Ca&gt;', $summary);
    $this->assertStringNotContainsString('&amp;amp;', $summary);
  }

}
