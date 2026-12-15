<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_modules\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_modules\Plugin\AuditAnalyzer\ModulesAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for ModulesAnalyzer plugin.
 *
 * @coversDefaultClass \Drupal\audit_modules\Plugin\AuditAnalyzer\ModulesAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class ModulesAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The module handler mock.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $moduleHandler;

  /**
   * The module extension list mock.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $moduleExtensionList;

  /**
   * The theme extension list mock.
   *
   * @var \Drupal\Core\Extension\ThemeExtensionList&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $themeExtensionList;

  /**
   * The theme handler mock.
   *
   * @var \Drupal\Core\Extension\ThemeHandlerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $themeHandler;

  /**
   * The config factory mock.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $configFactory;

  /**
   * The component builder mock.
   *
   * @var \Drupal\audit\Service\AuditComponentBuilder&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_modules\Plugin\AuditAnalyzer\ModulesAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->moduleExtensionList = $this->createMock(ModuleExtensionList::class);
    $this->themeExtensionList = $this->createMock(ThemeExtensionList::class);
    $this->themeHandler = $this->createMock(ThemeHandlerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'modules',
      'label' => 'Modules & Themes Audit',
      'description' => 'Analyzes installed extensions.',
      'menu_title' => 'Modules & Themes',
      'output_directory' => 'modules',
      'weight' => 3,
    ];

    $this->analyzer = new ModulesAnalyzer([], 'modules', $plugin_definition);

    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('moduleExtensionList', $this->moduleExtensionList);
    $this->setProtectedProperty('themeExtensionList', $this->themeExtensionList);
    $this->setProtectedProperty('themeHandler', $this->themeHandler);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('sitePath', 'sites/default');
    new Settings([]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Creates a mock extension object.
   *
   * @param string $name
   *   The extension machine name.
   * @param string $label
   *   The human-readable label.
   * @param string $package
   *   The package name.
   * @param string $path
   *   The extension path.
   * @param string $type
   *   The extension type (contrib or core).
   * @param array<string, string> $extra_info
   *   Extra info values to merge.
   */
  protected function createMockExtension(
    string $name,
    string $label,
    string $package,
    string $path,
    string $type = 'contrib',
    array $extra_info = [],
  ): object {
    $info = array_merge([
      'name' => $label,
      'package' => $package,
      'version' => '1.0.0',
      'description' => 'Test description for ' . $name,
    ], $extra_info);
    if ($type === 'core') {
      $path = 'core/modules/' . $name;
    }
    return new class($name, $info, $path) {

      /**
       * The extension machine name.
       */
      public string $name;

      /**
       * The extension info array.
       *
       * @var array<string, string>
       */
      public array $info;

      /**
       * The extension path.
       */
      private string $extensionPath;

      /**
       * Constructs the mock extension.
       *
       * @param string $n
       *   The machine name.
       * @param array<string, string> $i
       *   The info array.
       * @param string $p
       *   The path.
       */
      public function __construct(string $n, array $i, string $p) {
        $this->name = $n;
        $this->info = $i;
        $this->extensionPath = $p;
      }

      /**
       * Gets the extension path.
       */
      public function getPath(): string {
        return $this->extensionPath;
      }

    };
  }

  /**
   * Creates a mock theme object.
   */
  protected function createMockTheme(
    string $name,
    string $label,
    string $package,
    string $path,
    string $type = 'core',
    ?string $base_theme = NULL,
  ): object {
    $info = [
      'name' => $label,
      'package' => $package,
      'version' => '1.0.0',
      'description' => 'Test theme ' . $name,
    ];
    if ($base_theme) {
      $info['base theme'] = $base_theme;
    }
    if ($type === 'core') {
      $path = 'core/themes/' . $name;
    }
    return new class($name, $info, $path) {

      /**
       * The theme machine name.
       */
      public string $name;

      /**
       * The theme info array.
       *
       * @var array<string, string>
       */
      public array $info;

      /**
       * The theme path.
       */
      private string $themePath;

      /**
       * Constructs the mock theme.
       *
       * @param string $n
       *   The machine name.
       * @param array<string, string> $i
       *   The info array.
       * @param string $p
       *   The path.
       */
      public function __construct(string $n, array $i, string $p) {
        $this->name = $n;
        $this->info = $i;
        $this->themePath = $p;
      }

      /**
       * Gets the theme path.
       */
      public function getPath(): string {
        return $this->themePath;
      }

    };
  }

  /**
   * Sets up module configuration mocks.
   *
   * @param array<string, mixed> $values
   *   Module config values keyed by config key.
   * @param array<string, mixed> $theme_values
   *   Theme config values keyed by config key.
   */
  protected function setUpModulesConfig(array $values = [], array $theme_values = []): void {
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')->willReturnCallback(fn($k) => match ($k) {
      'user_type' => $values['user_type'] ?? 'mixed',
      'allowed_modules' => $values['allowed_modules'] ?? '',
      'not_needed_modules' => $values['not_needed_modules'] ?? '',
      default => NULL,
    });
    $modules_config = $this->createMock(ImmutableConfig::class);
    $modules_config->method('get')->willReturnCallback(fn($k) => $values[$k] ?? NULL);
    $system_theme = $this->createMock(ImmutableConfig::class);
    $system_theme->method('get')->willReturnCallback(fn($k) => $theme_values[$k] ?? NULL);
    $this->configFactory->method('get')->willReturnCallback(fn($n) => match($n) {
      'audit.settings' => $audit_config, 'audit_modules.settings' => $modules_config,
      'system.theme' => $system_theme, default => $this->createMock(ImmutableConfig::class),
    });
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::isSubmoduleOfActiveModule
   * @covers ::parseDependencyName
   * @covers ::buildRemovableModuleResult
   * @covers ::buildThemeContext
   * @covers ::buildActiveThemeResult
   * @covers ::isThemeInUse
   * @covers ::buildRedundantThemeResult
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithAllRecommendedModules(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $recommended = [
      'dynamic_page_cache', 'big_pipe', 'responsive_image',
      'metatag', 'pathauto', 'page_cache', 'fast_404',
      'seckit', 'redirect', 'audit_cache',
      'audit_performance', 'audit_security', 'audit_seo',
    ];
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(
        fn($m) => in_array($m, array_merge(
          ['node', 'user', 'system', 'field'],
          $recommended,
        ), TRUE)
      );
    $active = [];
    foreach ($recommended as $m) {
      $active[$m] = $this->createMockExtension($m, ucfirst($m), 'Other', 'modules/contrib/' . $m);
    }
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getList')->willReturn($active);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Other',
        'version' => '1.0.0',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(fn($n) => 'modules/contrib/' . $n);
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertGreaterThanOrEqual(
      80,
      $result['score']['factors']['recommended_modules']['score'],
    );
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithMissingRecommendedModules(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn($m) => in_array($m, [
        'node', 'user', 'system', 'field',
        'page_cache', 'dynamic_page_cache', 'big_pipe',
        'audit_cache', 'audit_performance',
        'audit_security', 'audit_seo',
      ], TRUE));
    $this->moduleHandler->method('getModuleList')->willReturn([]);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $rec = $result['_files']['recommendations'];
    $this->assertGreaterThan(0, $rec['summary']['errors'] + $rec['summary']['notices']);
    $this->assertLessThan(100, $result['score']['factors']['recommended_modules']['score']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::isSubmoduleOfActiveModule
   * @covers ::parseDependencyName
   * @covers ::buildRemovableModuleResult
   * @covers ::buildThemeContext
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithRemovableModules(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $active = ['node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core')];
    $all = array_merge($active, [
      'admin_toolbar' => $this->createMockExtension(
        'admin_toolbar', 'Admin Toolbar',
        'Administration', 'modules/contrib/admin_toolbar',
      ),
      'unused_module' => $this->createMockExtension(
        'unused_module', 'Unused Module',
        'Other', 'modules/contrib/unused_module',
      ),
    ]);
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => isset($active[$m]));
    $this->moduleExtensionList->method('getList')->willReturn($all);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Other',
        'version' => '1.0.0',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(
        // @phpstan-ignore method.notFound
        fn($n) => $all[$n]->getPath() ?? 'modules/contrib/' . $n
      );
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $this->assertGreaterThan(0, $result['_files']['removable']['summary']['warnings']);
    $this->assertLessThan(100, $result['score']['factors']['removable_modules']['score']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::buildActiveThemeResult
   * @covers ::isThemeInUse
   * @covers ::buildRedundantThemeResult
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithRemovableThemes(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $this->moduleHandler->method('getModuleList')->willReturn([]);
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $active = ['olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero')];
    $all = array_merge($active, [
      'claro' => $this->createMockTheme(
        'claro', 'Claro', 'Core', 'core/themes/claro',
      ),
      'custom_theme' => $this->createMockTheme(
        'custom_theme', 'Custom Theme', 'Other',
        'themes/custom/custom_theme', 'custom',
      ),
    ]);
    $this->themeHandler->method('listInfo')->willReturn($active);
    $this->themeExtensionList->method('getList')->willReturn($all);
    $result = $this->analyzer->analyze();
    $this->assertGreaterThan(0, $result['_files']['removable_themes']['summary']['notices']);
    $this->assertLessThan(100, $result['score']['factors']['removable_themes']['score']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::buildActiveThemeResult
   * @covers ::isThemeInUse
   * @covers ::buildRedundantThemeResult
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithRedundantThemes(): void {
    $this->setUpModulesConfig(
      ['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE],
      ['default' => 'olivero', 'admin' => 'claro'],
    );
    $this->moduleHandler->method('getModuleList')->willReturn([]);
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $active = [
      'olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero'),
      'claro' => $this->createMockTheme('claro', 'Claro', 'Core', 'core/themes/claro'),
      'bartik' => $this->createMockTheme('bartik', 'Bartik', 'Core', 'core/themes/bartik'),
      'seven' => $this->createMockTheme('seven', 'Seven', 'Core', 'core/themes/seven'),
    ];
    $this->themeHandler->method('listInfo')->willReturn($active);
    $result = $this->analyzer->analyze();
    $this->assertGreaterThan(0, $result['_files']['redundant_themes']['summary']['warnings']);
    $this->assertLessThan(100, $result['score']['factors']['redundant_themes']['score']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithNotRecommendedModules(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $not_rec = ['devel', 'kint', 'devel_generate'];
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => in_array($m, $not_rec, TRUE));
    $active = [];
    foreach ($not_rec as $m) {
      $active[$m] = $this->createMockExtension($m, ucfirst($m), 'Development', 'modules/contrib/' . $m);
    }
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Development',
        'version' => '1.0.0',
      ]);
    $this->moduleExtensionList->method('getPath')->willReturnCallback(fn($n) => 'modules/contrib/' . $n);
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $nr = $result['_files']['not_recommended'];
    $this->assertGreaterThan(0, $nr['summary']['errors'] + $nr['summary']['warnings']);
    $this->assertLessThan(100, $result['score']['factors']['not_recommended']['score']);
  }

  /**
   * Tests that modules listed in allowed_modules are acknowledged.
   *
   * @covers ::analyzeNotRecommendedModules
   */
  public function testAllowedNotRecommendedModules(): void {
    $this->setUpModulesConfig(['allowed_modules' => "devel\nkint"]);
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => in_array($m, ['devel', 'kint', 'php'], TRUE));

    $result = $this->invokeProtectedMethod('analyzeNotRecommendedModules', []);

    $by_module = array_column(array_map(fn($item) => $item['details'] + ['severity_now' => $item['severity']], $result['results']), NULL, 'module');
    $this->assertSame('info', $by_module['devel']['severity_now']);
    $this->assertTrue($by_module['devel']['acknowledged']);
    $this->assertSame('info', $by_module['kint']['severity_now']);
    // A module that is not listed keeps counting.
    $this->assertNotSame('info', $by_module['php']['severity_now']);
    $this->assertSame(1, $result['summary']['errors'] + $result['summary']['warnings']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithUiModulesOnHeadless(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE]);
    $ui = ['views_ui', 'field_ui', 'context_ui'];
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => in_array($m, $ui, TRUE));
    $active = [];
    foreach ($ui as $m) {
      $active[$m] = $this->createMockExtension(
        $m, ucfirst(str_replace('_', ' ', $m)),
        'Administration', 'modules/contrib/' . $m,
      );
    }
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst(str_replace('_', ' ', $n)),
        'package' => 'Administration',
        'description' => 'UI module',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(fn($n) => 'modules/contrib/' . $n);
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $this->assertGreaterThan(0, $result['_files']['ui_modules']['summary']['warnings']);
    $this->assertLessThan(100, $result['score']['factors']['ui_modules']['score']);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithUiModulesIgnored(): void {
    $this->setUpModulesConfig(['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => TRUE]);
    $ui = ['views_ui', 'field_ui'];
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => in_array($m, $ui, TRUE));
    $active = [];
    foreach ($ui as $m) {
      $active[$m] = $this->createMockExtension(
        $m, ucfirst(str_replace('_', ' ', $m)),
        'Administration', 'modules/contrib/' . $m,
      );
    }
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getList')->willReturn([]);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst(str_replace('_', ' ', $n)),
        'package' => 'Administration',
        'description' => 'UI module',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(fn($n) => 'modules/contrib/' . $n);
    $this->themeHandler->method('listInfo')->willReturn([]);
    $this->themeExtensionList->method('getList')->willReturn([]);
    $result = $this->analyzer->analyze();
    $ui_results = $result['_files']['ui_modules'];
    $this->assertEquals(0, $ui_results['summary']['warnings']);
    $this->assertGreaterThan(0, $ui_results['summary']['notices']);
    $this->assertEquals(100, $result['score']['factors']['ui_modules']['score']);
  }

  /**
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $checks = $this->analyzer->getAuditChecks();
    $expected = [
      'not_recommended', 'duplicate_modules', 'ui_modules',
      'recommendations_issues', 'removable_modules',
      'removable_themes', 'redundant_themes',
      'recommendations_analysis', 'active_modules',
      'active_themes', 'composer_patches',
    ];
    foreach ($expected as $k) {
      $this->assertArrayHasKey($k, $checks);
    }
    $this->assertTrue($checks['not_recommended']['affects_score']);
    $this->assertTrue($checks['duplicate_modules']['affects_score']);
    $this->assertFalse($checks['recommendations_analysis']['affects_score']);
    $this->assertEquals(25, $checks['not_recommended']['weight']);
    $this->assertEquals(30, $checks['recommendations_issues']['weight']);
  }

  /**
   * @covers ::buildCheckContent
   * @covers ::buildRecommendationsIssues
   */
  public function testBuildCheckContentForRecommendations(): void {
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $data = ['_files' => ['recommendations_issues' => ['results' => []]], 'config' => []];
    $result = $this->analyzer->buildCheckContent('recommendations_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * @covers ::buildCheckContent
   * @covers ::buildRemovableModulesIssues
   */
  public function testBuildCheckContentForRemovable(): void {
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $data = ['_files' => ['removable' => ['results' => []]], 'config' => []];
    $result = $this->analyzer->buildCheckContent('removable_modules', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * @covers ::analyze
   * @covers ::analyzeActiveModules
   * @covers ::analyzeRemovableModules
   * @covers ::analyzeActiveThemes
   * @covers ::analyzeRemovableThemes
   * @covers ::analyzeRedundantThemes
   * @covers ::analyzeRecommendations
   * @covers ::buildMissingRecommendationsFile
   * @covers ::analyzeNotRecommendedModules
   * @covers ::analyzeUiModules
   * @covers ::analyzeDuplicateModules
   * @covers ::analyzeComposerPatches
   * @covers ::calculateScores
   * @covers ::getModuleCounts
   * @covers ::getThemeCounts
   * @covers ::getExtensionType
   * @covers ::countByType
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildThemeContext
   * @covers ::buildActiveThemeResult
   * @covers ::isThemeInUse
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testAnalyzeWithCleanSite(): void {
    $this->setUpModulesConfig(
      ['user_type' => 'mixed', 'shared_hosting' => FALSE, 'ignore_ui_modules' => FALSE],
      ['default' => 'olivero', 'admin' => 'claro'],
    );
    $core = [
      'node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core'),
      'user' => $this->createMockExtension('user', 'User', 'Core', 'core/modules/user', 'core'),
      'system' => $this->createMockExtension(
        'system', 'System', 'Core', 'core/modules/system', 'core',
      ),
    ];
    $this->moduleHandler->method('getModuleList')->willReturn($core);
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => isset($core[$m]));
    $this->moduleExtensionList->method('getList')->willReturn($core);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Core',
        'version' => '1.0.0',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(fn($n) => 'core/modules/' . $n);
    $active_themes = [
      'olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero'),
      'claro' => $this->createMockTheme('claro', 'Claro', 'Core', 'core/themes/claro'),
    ];
    $this->themeHandler->method('listInfo')->willReturn($active_themes);
    $this->themeExtensionList->method('getList')->willReturn($active_themes);
    $result = $this->analyzer->analyze();
    $this->assertEquals(0, $result['_files']['removable']['summary']['warnings']);
    $this->assertEquals(0, $result['_files']['removable_themes']['summary']['notices']);
    $this->assertEquals(0, $result['_files']['redundant_themes']['summary']['warnings']);
    $this->assertEquals(0, $result['_files']['not_recommended']['summary']['errors']);
    $this->assertEquals(0, $result['_files']['not_recommended']['summary']['warnings']);
    $this->assertGreaterThan(0, $result['module_counts']['total']);
    $this->assertGreaterThan(0, $result['theme_counts']['total']);
  }

  /**
   * @covers ::calculateScores
   * @covers ::calculateRemovableModulesFactor
   * @covers ::calculateRemovableThemesFactor
   * @covers ::calculateRedundantThemesFactor
   * @covers ::calculateRecommendedModulesFactor
   * @covers ::calculateNotRecommendedFactor
   * @covers ::calculateUiModulesFactor
   * @covers ::getUiModulesDescription
   * @covers ::calculateDuplicateModulesFactor
   */
  public function testCalculateScores(): void {
    $empty = ['results' => [], 'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0]];
    $scores = $this->invokeProtectedMethod(
      'calculateScores',
      [$empty, $empty, $empty, $empty, $empty, $empty, FALSE, $empty],
    );
    $this->assertArrayHasKey('factors', $scores);
    foreach ($scores['factors'] as $f) {
      $this->assertEquals(100, $f['score']);
    }
    $issues = ['results' => [['code' => 'TEST']], 'summary' => ['errors' => 0, 'warnings' => 1, 'notices' => 0]];
    $not_rec = [
      'results' => [],
      'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
    ];
    $scores_issues = $this->invokeProtectedMethod('calculateScores', [
      $issues, $issues, $issues, $not_rec,
      $issues, $issues, FALSE, $issues,
    ]);
    $this->assertLessThan(100, $scores_issues['factors']['removable_modules']['score']);
    $this->assertLessThan(100, $scores_issues['factors']['not_recommended']['score']);
  }

  /**
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsExpectedFields(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(
        fn($m) => in_array($m, ['audit_cache', 'audit_seo'], TRUE)
      );
    $form = $this->analyzer->buildConfigurationForm([]);
    $this->assertArrayHasKey('shared_hosting', $form);
    $this->assertArrayHasKey('ignore_ui_modules', $form);
    $this->assertEquals('checkbox', $form['shared_hosting']['#type']);
    $this->assertFalse($form['shared_hosting']['#default_value']);
  }

  /**
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $form = $this->analyzer->buildConfigurationForm(['shared_hosting' => TRUE, 'ignore_ui_modules' => TRUE]);
    $this->assertTrue($form['shared_hosting']['#default_value']);
    $this->assertTrue($form['ignore_ui_modules']['#default_value']);
  }

  /**
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValue(): void {
    $this->assertNull($this->analyzer->processConfigurationValue('category_info', 'value'));
    $this->assertEquals('value', $this->analyzer->processConfigurationValue('other_key', 'value'));
    $this->assertTrue($this->analyzer->processConfigurationValue('shared_hosting', TRUE));
    $this->assertFalse($this->analyzer->processConfigurationValue('ignore_ui_modules', FALSE));
  }

  /**
   * @covers ::analyzeActiveModules
   * @covers ::getExtensionType
   */
  public function testAnalyzeActiveModules(): void {
    $active = [
      'node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core'),
      'admin_toolbar' => $this->createMockExtension(
        'admin_toolbar', 'Admin Toolbar',
        'Administration', 'modules/contrib/admin_toolbar',
      ),
    ];
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Core',
        'version' => '1.0.0',
      ]);
    $this->moduleExtensionList->method('getPath')
      ->willReturnCallback(
        // @phpstan-ignore method.notFound
        fn($n) => $active[$n]->getPath() ?? 'modules/contrib/' . $n
      );
    $result = $this->invokeProtectedMethod('analyzeActiveModules');
    $this->assertArrayHasKey('results', $result);
    $this->assertCount(2, $result['results']);
    $this->assertEquals(2, $result['summary']['notices']);
  }

  /**
   * @covers ::analyzeActiveThemes
   * @covers ::buildThemeContext
   * @covers ::buildActiveThemeResult
   * @covers ::getExtensionType
   */
  public function testAnalyzeActiveThemes(): void {
    $system_theme = $this->createMock(ImmutableConfig::class);
    $system_theme->method('get')
      ->willReturnCallback(fn($k) => match($k) {
        'default' => 'olivero',
        'admin' => 'claro',
        default => NULL,
      });
    $this->configFactory->method('get')->with('system.theme')->willReturn($system_theme);
    $active = [
      'olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero'),
      'claro' => $this->createMockTheme('claro', 'Claro', 'Core', 'core/themes/claro'),
    ];
    $this->themeHandler->method('listInfo')->willReturn($active);
    $result = $this->invokeProtectedMethod('analyzeActiveThemes');
    $this->assertArrayHasKey('results', $result);
    $this->assertCount(2, $result['results']);
  }

  /**
   * @covers ::analyzeRemovableModules
   * @covers ::buildModulePathMap
   * @covers ::collectRemovableCandidates
   * @covers ::shouldSkipRemovableModule
   * @covers ::filterSubmodules
   * @covers ::buildRemovableModuleResult
   * @covers ::getExtensionType
   * @covers ::isSubmoduleOfActiveModule
   * @covers ::parseDependencyName
   */
  public function testAnalyzeRemovableModules(): void {
    $active = ['node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core')];
    $all = array_merge($active, [
      'unused_module' => $this->createMockExtension(
        'unused_module', 'Unused', 'Other',
        'modules/contrib/unused_module',
      ),
    ]);
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getList')->willReturn($all);
    $result = $this->invokeProtectedMethod('analyzeRemovableModules');
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * @covers ::analyzeRemovableThemes
   * @covers ::getExtensionType
   */
  public function testAnalyzeRemovableThemes(): void {
    $active = ['olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero')];
    $all = array_merge($active, [
      'unused_theme' => $this->createMockTheme(
        'unused_theme', 'Unused Theme', 'Other',
        'themes/custom/unused_theme', 'custom',
      ),
    ]);
    $this->themeHandler->method('listInfo')->willReturn($active);
    $this->themeExtensionList->method('getList')->willReturn($all);
    $result = $this->invokeProtectedMethod('analyzeRemovableThemes');
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * @covers ::analyzeRedundantThemes
   * @covers ::buildThemeContext
   * @covers ::isThemeInUse
   * @covers ::buildRedundantThemeResult
   * @covers ::getExtensionType
   */
  public function testAnalyzeRedundantThemes(): void {
    $system_theme = $this->createMock(ImmutableConfig::class);
    $system_theme->method('get')
      ->willReturnCallback(fn($k) => match($k) {
        'default' => 'olivero',
        'admin' => 'claro',
        default => NULL,
      });
    $this->configFactory->method('get')->with('system.theme')->willReturn($system_theme);
    $active = [
      'olivero' => $this->createMockTheme('olivero', 'Olivero', 'Core', 'core/themes/olivero'),
      'claro' => $this->createMockTheme('claro', 'Claro', 'Core', 'core/themes/claro'),
      'bartik' => $this->createMockTheme('bartik', 'Bartik', 'Core', 'core/themes/bartik'),
    ];
    $this->themeHandler->method('listInfo')->willReturn($active);
    $result = $this->invokeProtectedMethod('analyzeRedundantThemes');
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * @covers ::analyzeRecommendations
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   */
  public function testAnalyzeRecommendations(): void {
    $this->setUpModulesConfig();
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(
        fn($m) => in_array($m, ['node', 'user', 'system'], TRUE)
      );
    $result = $this->invokeProtectedMethod('analyzeRecommendations', ['mixed', FALSE, []]);
    $this->assertArrayHasKey('results', $result);
    $this->assertGreaterThan(0, $result['summary']['errors'] + $result['summary']['notices']);
  }

  /**
   * @covers ::analyzeRecommendations
   * @covers ::shouldSkipRecommendation
   * @covers ::processGroupedRequirement
   * @covers ::processModuleRecommendation
   * @covers ::findInstalledModule
   * @covers ::buildGroupDetails
   * @covers ::buildModuleDetails
   */
  public function testAnalyzeRecommendationsSkipsIgnoredCategories(): void {
    $this->setUpModulesConfig();
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $result = $this->invokeProtectedMethod('analyzeRecommendations', [
      'mixed', FALSE,
      ['cache' => TRUE, 'performance' => FALSE, 'security' => FALSE, 'seo' => FALSE],
    ]);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests that recommendations follow the SEO and Modules audit settings.
   *
   * @covers ::analyzeRecommendations
   * @covers ::processModuleRecommendation
   * @covers ::getRecommendationIgnoreReason
   * @covers ::buildMissingRecommendationsFile
   */
  public function testIgnoredRecommendations(): void {
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit.settings' => ['not_needed_modules' => "responsive_image\nredirect"],
      'audit_seo.settings' => ['ignore_metatag' => TRUE, 'ignore_pathauto' => FALSE],
    ]));
    $this->moduleHandler->method('moduleExists')->willReturnCallback(
      fn (string $module): bool => in_array($module, ['page_cache', 'dynamic_page_cache', 'big_pipe'], TRUE)
    );

    $result = $this->invokeProtectedMethod('analyzeRecommendations', ['mixed', TRUE, []]);
    $issues = $this->invokeProtectedMethod('buildMissingRecommendationsFile', [$result]);

    $by_module = [];
    foreach ($result['results'] as $item) {
      $by_module[$item['details']['module'] ?? ''] = $item['severity'];
    }
    $this->assertSame('info', $by_module['responsive_image']);
    $this->assertSame('info', $by_module['redirect']);
    $this->assertSame('info', $by_module['metatag']);
    $this->assertSame('info', $by_module['schema_metatag']);
    $this->assertSame('error', $by_module['pathauto']);
    // Only Pathauto is still a missing required module.
    $this->assertSame(1, $result['summary']['errors']);
    $this->assertSame(1, $issues['summary']['errors']);
    $this->assertNotContains('responsive_image', array_column(array_column($issues['results'], 'details'), 'module'));
  }

  /**
   * Tests that a grouped requirement is acknowledged only when all are listed.
   *
   * @covers ::analyzeRecommendations
   * @covers ::processGroupedRequirement
   */
  public function testGroupedRequirementNotNeeded(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $group_severity = function (string $not_needed): array {
      $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
        'audit.settings' => ['not_needed_modules' => $not_needed],
        'audit_seo.settings' => [],
        'audit_images.settings' => [],
      ]));
      $result = $this->invokeProtectedMethod('analyzeRecommendations', ['mixed', FALSE, []]);
      $severities = [];
      foreach ($result['results'] as $item) {
        if ($item['code'] === 'GROUPED_REQUIREMENT_MISSING') {
          $severities[] = $item['severity'];
          if ($item['severity'] === 'info') {
            $this->assertTrue($item['details']['acknowledged']);
          }
        }
      }
      return [$severities, $result['summary']['errors']];
    };

    [$both_severities, $both_errors] = $group_severity("memcache\nredis");
    [$one_severities, $one_errors] = $group_severity('redis');
    [$none_severities, $none_errors] = $group_severity('');

    $this->assertContains('info', $both_severities);
    $this->assertContains('error', $one_severities);
    $this->assertSame($none_severities, $one_severities);
    $this->assertSame($none_errors, $one_errors);
    $this->assertSame($one_errors - 1, $both_errors);
  }

  /**
   * Tests that modules inside 'tests' directories are not duplicates.
   *
   * Reproduces contact_test_views shipped by both contact and contact_storage:
   * test modules are skipped like core's extension discovery does, unless
   * the extension_discovery_scan_tests setting is enabled.
   *
   * @covers ::scanForModules
   */
  public function testScanForModulesSkipsTestModules(): void {
    $root = sys_get_temp_dir() . '/audit_modules_' . uniqid();
    $dirs = [
      'contrib/contact_storage',
      'contrib/contact_storage/tests/modules/contact_test_views',
      'contrib/contact/tests/modules/contact_test_views',
      'custom/mymodule',
    ];
    foreach ($dirs as $dir) {
      if (!is_dir($root . '/' . $dir)) {
        mkdir($root . '/' . $dir, 0777, TRUE);
      }
      file_put_contents($root . '/' . $dir . '/' . basename($dir) . '.info.yml', 'type: module');
    }
    $scan = new \ReflectionMethod($this->analyzer, 'scanForModules');

    new Settings([]);
    $locations = [];
    $scan->invokeArgs($this->analyzer, [$root, &$locations]);
    $this->assertSame([
      'contact_storage' => [$root . '/contrib/contact_storage'],
      'mymodule' => [$root . '/custom/mymodule'],
    ], $locations);

    new Settings(['extension_discovery_scan_tests' => TRUE]);
    /** @var array<string, array<int, string>> $locations */
    $locations = [];
    $scan->invokeArgs($this->analyzer, [$root, &$locations]);
    $this->assertCount(2, $locations['contact_test_views']);

    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
      $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
  }

  /**
   * Tests that development dependencies are not reported as removable.
   *
   * @covers ::getDevProjects
   */
  public function testDevProjectsFromComposerLock(): void {
    $root = sys_get_temp_dir() . '/audit_modules_' . uniqid();
    mkdir($root . '/web', 0777, TRUE);
    file_put_contents($root . '/composer.lock', json_encode([
      'packages' => [['name' => 'drupal/token']],
      'packages-dev' => [['name' => 'drupal/eca'], ['name' => 'phpunit/phpunit']],
    ]));
    $this->setProtectedProperty('appRoot', $root . '/web');

    $this->assertSame(['eca'], $this->invokeProtectedMethod('getDevProjects'));

    unlink($root . '/composer.lock');
    rmdir($root . '/web');
    rmdir($root);
  }

  /**
   * Tests that deprecated or obsolete copies are not duplicates.
   *
   * @param array<int, string> $infos
   *   The info file contents, one per location.
   * @param array<int, int> $expected_kept
   *   The indexes of the locations that must remain.
   *
   * @covers ::withoutDeprecatedCopies
   * @dataProvider deprecatedCopiesProvider
   */
  #[DataProvider('deprecatedCopiesProvider')]
  public function testWithoutDeprecatedCopies(array $infos, array $expected_kept): void {
    $root = sys_get_temp_dir() . '/audit_modules_' . uniqid();
    $locations = [];
    foreach ($infos as $i => $content) {
      $locations[$i] = $root . '/copy' . $i . '/mymodule';
      mkdir($locations[$i], 0777, TRUE);
      file_put_contents($locations[$i] . '/mymodule.info.yml', $content);
    }

    $expected = array_map(static fn(int $i): string => $locations[$i], $expected_kept);
    $this->assertSame($expected, $this->invokeProtectedMethod('withoutDeprecatedCopies', ['mymodule', $locations]));

    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
      $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
  }

  /**
   * Data provider for testWithoutDeprecatedCopies().
   *
   * @return array<string, array{array<int, string>, array<int, int>}>
   *   The info file contents and the indexes of the locations kept.
   */
  public static function deprecatedCopiesProvider(): array {
    $s = "name: My module\ntype: module\n";
    return [
      'deprecated copy dropped' => [[$s, $s . "lifecycle: deprecated\n"], [0]],
      'obsolete copy dropped' => [[$s . "lifecycle: obsolete\n", $s], [1]],
      'two maintained copies kept' => [[$s, $s], [0, 1]],
      'experimental and stable are not dropped' => [
        [$s . "lifecycle: experimental\n", $s . "lifecycle: stable\n"],
        [0, 1],
      ],
      'no maintained copy left keeps all' => [
        [$s . "lifecycle: deprecated\n", $s . "lifecycle: obsolete\n"],
        [0, 1],
      ],
      'two maintained plus one deprecated' => [[$s, $s, $s . "lifecycle: deprecated\n"], [0, 1]],
    ];
  }

  /**
   * Tests that a module in a single location is not parsed.
   *
   * @covers ::withoutDeprecatedCopies
   */
  public function testWithoutDeprecatedCopiesSingleLocation(): void {
    $this->assertSame(
      ['/nonexistent/mymodule'],
      $this->invokeProtectedMethod('withoutDeprecatedCopies', ['mymodule', ['/nonexistent/mymodule']]),
    );
  }

  /**
   * Tests that projects required by an installed package are not removable.
   *
   * @covers ::shouldSkipRemovableModule
   * @covers ::getRequiredProjects
   * @covers ::getComposerLockPackages
   */
  public function testRequiredProjectsAreNotRemovable(): void {
    $root = sys_get_temp_dir() . '/audit_modules_' . uniqid();
    mkdir($root . '/web', 0777, TRUE);
    file_put_contents($root . '/composer.lock', json_encode([
      'packages' => [
        [
          'name' => 'drupal/pathauto',
          'require' => ['drupal/ctools' => '*', 'drupal/token' => '^1.0', 'php' => '>=8.1'],
          'require-dev' => ['drupal/devreq' => '*'],
        ],
        ['name' => 'drupal/ctools'],
        ['name' => 'drupal/rootonly'],
        ['name' => 'drupal/devreq'],
        ['name' => 'drupal/devdep'],
        'not-a-package',
      ],
      'packages-dev' => [
        ['name' => 'phpunit/phpunit', 'require' => ['drupal/devdep' => '*']],
      ],
    ]));
    $this->setProtectedProperty('appRoot', $root . '/web');

    $node = $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core');
    $this->moduleHandler->method('getModuleList')->willReturn(['node' => $node]);
    $all = ['node' => $node];
    foreach ([
      'ctools' => 'modules/contrib/ctools',
      'devdep' => 'modules/contrib/devdep',
      'rootonly' => 'modules/contrib/rootonly',
      'devreq' => 'modules/contrib/devreq',
      'token' => 'modules/custom/token',
    ] as $name => $path) {
      $all[$name] = $this->createMockExtension($name, ucfirst($name), 'Other', $path);
    }
    $this->moduleExtensionList->method('getList')->willReturn($all);

    $result = $this->invokeProtectedMethod('analyzeRemovableModules');
    $names = array_map(static fn(array $item): string => $item['details']['name'], $result['results']);
    sort($names);
    $this->assertSame(['devreq', 'rootonly', 'token'], $names);
    $this->assertSame(3, $result['summary']['warnings']);

    unlink($root . '/composer.lock');
    rmdir($root . '/web');
    rmdir($root);
  }

  /**
   * Tests that a missing or malformed composer.lock yields no projects.
   *
   * @param string|null $lock_content
   *   The composer.lock content, or NULL for no file.
   *
   * @covers ::getRequiredProjects
   * @covers ::getComposerLockPackages
   * @dataProvider unusableLockProvider
   */
  #[DataProvider('unusableLockProvider')]
  public function testRequiredProjectsWithUnusableLock(?string $lock_content): void {
    $root = sys_get_temp_dir() . '/audit_modules_' . uniqid();
    mkdir($root . '/web', 0777, TRUE);
    if ($lock_content !== NULL) {
      file_put_contents($root . '/composer.lock', $lock_content);
    }
    $this->setProtectedProperty('appRoot', $root . '/web');

    $this->assertSame([], $this->invokeProtectedMethod('getRequiredProjects'));

    if ($lock_content !== NULL) {
      unlink($root . '/composer.lock');
    }
    rmdir($root . '/web');
    rmdir($root);
  }

  /**
   * Data provider for testRequiredProjectsWithUnusableLock().
   *
   * @return array<string, array{string|null}>
   *   The composer.lock content.
   */
  public static function unusableLockProvider(): array {
    return [
      'missing file' => [NULL],
      'not json' => ['not json'],
      'json scalar' => ['"text"'],
      'packages is a string' => ['{"packages":"x"}'],
      'require is a string' => ['{"packages":["x",{"name":"drupal/a","require":"y"}]}'],
    ];
  }

  /**
   * @covers ::analyzeNotRecommendedModules
   */
  public function testAnalyzeNotRecommendedModules(): void {
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => in_array($m, ['devel', 'kint'], TRUE));
    $result = $this->invokeProtectedMethod('analyzeNotRecommendedModules');
    $this->assertArrayHasKey('results', $result);
    $this->assertGreaterThan(0, $result['summary']['errors'] + $result['summary']['warnings']);
  }

  /**
   * @covers ::analyzeUiModules
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   */
  public function testAnalyzeUiModules(): void {
    $active = [
      'views_ui' => $this->createMockExtension(
        'views_ui', 'Views UI', 'Administration', 'modules/contrib/views_ui',
      ),
      'field_ui' => $this->createMockExtension(
        'field_ui', 'Field UI', 'Administration', 'modules/contrib/field_ui',
      ),
      'node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core'),
    ];
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturnCallback(fn($n) => [
        'name' => ucfirst($n),
        'package' => 'Administration',
      ]);
    $result = $this->invokeProtectedMethod('analyzeUiModules', [FALSE]);
    $this->assertArrayHasKey('results', $result);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * @covers ::analyzeUiModules
   * @covers ::isUiModule
   * @covers ::buildUiModuleResult
   * @covers ::buildUiModuleMessage
   */
  public function testAnalyzeUiModulesIgnored(): void {
    $active = [
      'views_ui' => $this->createMockExtension(
        'views_ui', 'Views UI',
        'Administration', 'modules/contrib/views_ui',
      ),
    ];
    $this->moduleHandler->method('getModuleList')->willReturn($active);
    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturn(['name' => 'Views UI', 'package' => 'Administration']);
    $result = $this->invokeProtectedMethod('analyzeUiModules', [TRUE]);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertGreaterThan(0, $result['summary']['notices']);
  }

  /**
   * @covers ::analyzeDuplicateModules
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   */
  public function testAnalyzeDuplicateModules(): void {
    $result = $this->invokeProtectedMethod('analyzeDuplicateModules');
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * @covers ::analyzeComposerPatches
   * @covers ::loadComposerJson
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   * @covers ::loadPatchesFromFile
   * @covers ::buildPatchResults
   */
  public function testAnalyzeComposerPatches(): void {
    $result = $this->invokeProtectedMethod('analyzeComposerPatches');
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * @covers ::buildActiveModulesContent
   * @covers ::groupModuleResultsByType
   * @covers ::buildActiveModulesSections
   * @covers ::buildActiveModuleTypeSection
   * @covers ::buildActiveModuleRows
   * @covers ::buildActiveModuleRow
   */
  public function testBuildActiveModulesContent(): void {
    $this->componentBuilder->method('section')->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $files = [
      'active' => [
        'results' => [[
          'code' => 'MODULE_ACTIVE',
          'details' => [
            'name' => 'node',
            'label' => 'Node',
            'type' => 'core',
            'version' => '1.0.0',
            'package' => 'Core',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod(
      'buildActiveModulesContent',
      [$files, ['_files' => $files, 'config' => []]],
    );
    $this->assertIsArray($result);
  }

  /**
   * @covers ::buildActiveThemesContent
   * @covers ::buildActiveThemeRows
   * @covers ::buildActiveThemeRow
   * @covers ::buildThemeStatusBadges
   * @covers ::formatThemeStatus
   */
  public function testBuildActiveThemesContent(): void {
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('itemName')->willReturn('Olivero <small>olivero</small>');
    $this->componentBuilder->method('row')->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('badge')->willReturn('<span>badge</span>');
    $files = [
      'active_themes' => [
        'results' => [[
          'code' => 'THEME_ACTIVE',
          'details' => [
            'name' => 'olivero',
            'label' => 'Olivero',
            'type' => 'core',
            'version' => '1.0.0',
            'is_default' => TRUE,
            'is_admin_theme' => FALSE,
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod(
      'buildActiveThemesContent',
      [$files, ['_files' => $files, 'config' => []]],
    );
    $this->assertIsArray($result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * @covers ::buildRecommendationsAnalysis
   * @covers ::groupResultsByCategory
   * @covers ::buildRecommendationCategorySection
   * @covers ::buildRecommendationRow
   */
  public function testBuildRecommendationsAnalysis(): void {
    $this->componentBuilder->method('section')->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $files = [
      'recommendations' => [
        'results' => [[
          'code' => 'RECOMMENDATION_MET',
          'severity' => 'info',
          'details' => [
            'module' => 'dynamic_page_cache',
            'label' => 'Dynamic Page Cache',
            'category' => 'cache',
            'priority' => 'required',
            'installed' => TRUE,
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildRecommendationsAnalysis', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * @covers ::buildRecommendationsIssues
   * @covers ::buildRecommendationIssueItem
   * @covers ::resolveRecommendationDefaults
   * @covers ::buildRecommendationValues
   */
  public function testBuildRecommendationsIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $files = [
      'recommendations_issues' => [
        'results' => [[
          'code' => 'RECOMMENDATION_MISSING',
          'severity' => 'error',
          'message' => 'Required module missing',
          'details' => [
            'module' => 'memcache',
            'label' => 'Memcache',
            'category' => 'cache',
            'priority' => 'required',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildRecommendationsIssues', [$files]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * @covers ::buildRecommendationsIssues
   */
  public function testBuildRecommendationsIssuesEmpty(): void {
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $files = ['recommendations_issues' => ['results' => []]];
    $result = $this->invokeProtectedMethod('buildRecommendationsIssues', [$files]);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * @covers ::buildNotRecommendedIssues
   * @covers ::buildNotRecommendedIssueItems
   * @covers ::buildNotRecommendedIssueItem
   * @covers ::resolveNotRecommendedDefaults
   */
  public function testBuildNotRecommendedIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $files = [
      'not_recommended' => [
        'results' => [[
          'code' => 'NOT_RECOMMENDED_MODULE',
          'severity' => 'error',
          'details' => [
            'module' => 'devel',
            'label' => 'Devel',
            'category' => 'development',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildNotRecommendedIssues', [$files]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests patch extraction from the composer-patches 1.x and 2.x formats.
   *
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   */
  public function testExtractPatchesFromArraySupportsBothFormats(): void {
    $packages_patches = [
      // 1.x: description => path.
      'drupal/core' => ['Fix the cache' => 'https://www.drupal.org/files/issues/fix.patch'],
      // 2.x: a list of patch definitions.
      'drupal/token' => [
        ['description' => 'Fix tokens', 'url' => 'patches/token.patch', 'sha256' => 'abc'],
        ['url' => 'https://example.com/no-description.patch'],
        // Malformed entries are skipped instead of breaking the report.
        ['description' => 'No URL'],
        42,
      ],
      'drupal/broken' => 'not a list',
    ];

    $patches = $this->invokeProtectedMethod('extractPatchesFromArray', [$packages_patches]);

    $this->assertSame([
      [
        'package' => 'drupal/core',
        'description' => 'Fix the cache',
        'path' => 'https://www.drupal.org/files/issues/fix.patch',
        'source' => 'external',
      ],
      [
        'package' => 'drupal/token',
        'description' => 'Fix tokens',
        'path' => 'patches/token.patch',
        'source' => 'local',
      ],
      [
        'package' => 'drupal/token',
        'description' => 'https://example.com/no-description.patch',
        'path' => 'https://example.com/no-description.patch',
        'source' => 'external',
      ],
    ], $patches);
  }

  /**
   * @covers ::buildDuplicateModulesIssues
   * @covers ::buildDuplicateModuleIssueItems
   * @covers ::buildDuplicateModuleIssueItem
   * @covers ::buildDuplicateModuleDescription
   * @covers ::buildDuplicateModuleLocationLine
   */
  public function testBuildDuplicateModulesIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    // The description is HTML, so it must reach the template as markup
    // rather than as a string that Twig escapes.
    $this->componentBuilder->expects($this->once())
      ->method('issue')
      ->with($this->callback(fn (array $options): bool => isset($options['description']['#markup'])
        && str_contains($options['description']['#markup'], '<li><code>modules/contrib/admin_toolbar</code>')))
      ->willReturn(['#type' => 'issue']);
    $files = [
      'duplicate_modules' => [
        'results' => [[
          'code' => 'DUPLICATE_MODULE',
          'severity' => 'error',
          'details' => [
            'module' => 'admin_toolbar',
            'locations' => [
              ['path' => 'modules/contrib/admin_toolbar', 'version' => '3.0.0'],
              ['path' => 'modules/custom/admin_toolbar', 'version' => '3.0.0'],
            ],
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildDuplicateModulesIssues', [$files]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * @covers ::buildUiModulesIssues
   * @covers ::buildUiModulesIssueItems
   * @covers ::buildUiModuleIssueItem
   * @covers ::resolveUiModuleDefaults
   * @covers ::resolveUiModuleSeverity
   */
  public function testBuildUiModulesIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $files = [
      'ui_modules' => [
        'results' => [[
          'code' => 'UI_MODULE_ACTIVE',
          'severity' => 'warning',
          'details' => [
            'module' => 'views_ui',
            'label' => 'Views UI',
            'package' => 'Administration',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod(
      'buildUiModulesIssues',
      [$files, ['ignore_ui_modules' => FALSE]],
    );
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * @covers ::buildRedundantThemesIssues
   * @covers ::buildRedundantThemeIssueItem
   */
  public function testBuildRedundantThemesIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $files = [
      'redundant_themes' => [
        'results' => [[
          'code' => 'THEME_REDUNDANT',
          'severity' => 'warning',
          'details' => [
            'name' => 'bartik',
            'label' => 'Bartik',
            'type' => 'core',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildRedundantThemesIssues', [$files]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * @covers ::buildRemovableThemesIssues
   * @covers ::buildRemovableThemeIssueItem
   */
  public function testBuildRemovableThemesIssues(): void {
    $this->componentBuilder->method('issueList')->willReturn(['#type' => 'issue_list']);
    $files = [
      'removable_themes' => [
        'results' => [[
          'code' => 'THEME_REMOVABLE',
          'severity' => 'notice',
          'details' => [
            'name' => 'unused_theme',
            'label' => 'Unused Theme',
            'type' => 'custom',
          ],
        ],
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildRemovableThemesIssues', [$files]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * @covers ::buildComposerPatchesContent
   * @covers ::hasNoPatchResults
   * @covers ::buildPatchStatsSummary
   * @covers ::buildPatchTable
   * @covers ::buildPatchTableRow
   * @covers ::formatExternalPatchPath
   */
  public function testBuildComposerPatchesContent(): void {
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')->willReturn(['#type' => 'cell']);
    $files = [
      'composer_patches' => [
        'results' => [[
          'code' => 'COMPOSER_PATCH',
          'details' => [
            'package' => 'drupal/core',
            'description' => 'Test patch',
            'path' => 'patches/test.patch',
            'source' => 'local',
          ],
        ],
        ],
        'stats' => [
          'total_patches' => 1,
          'external_patches' => 0,
          'local_patches' => 1,
          'packages_patched' => 1,
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildComposerPatchesContent', [$files]);
    $this->assertIsArray($result);
  }

  /**
   * @covers ::buildComposerPatchesContent
   * @covers ::hasNoPatchResults
   */
  public function testBuildComposerPatchesContentEmpty(): void {
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);
    $files = ['composer_patches' => ['results' => [['code' => 'NO_PATCHES', 'message' => 'No patches detected']]]];
    $result = $this->invokeProtectedMethod('buildComposerPatchesContent', [$files]);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * @covers ::loadComposerJson
   */
  public function testLoadComposerJsonReturnsArray(): void {
    $result = $this->invokeProtectedMethod('loadComposerJson');
    // In the test environment, composer.json may or may not exist.
    // If it exists, it returns an array with 'json' and 'path' keys.
    // If not found, it returns NULL.
    if ($result !== NULL) {
      $this->assertIsArray($result);
      $this->assertArrayHasKey('json', $result);
      $this->assertArrayHasKey('path', $result);
    }
    else {
      // @phpstan-ignore method.alreadyNarrowedType
      $this->assertNull($result);
    }
  }

  /**
   * @covers ::extractPatchesFromComposer
   * @covers ::extractPatchesFromArray
   */
  public function testExtractPatchesFromComposerEmpty(): void {
    $result = $this->invokeProtectedMethod('extractPatchesFromComposer', [
      ['name' => 'drupal/recommended-project', 'extra' => []],
      '/tmp/composer.json',
    ]);
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * @covers ::extractPatchesFromArray
   * @covers ::determinePatchSource
   */
  public function testExtractPatchesFromArray(): void {
    $packages = [
      'drupal/core' => [
        'Test patch' => 'patches/test.patch',
        'Another patch' => 'https://example.com/patch.patch',
      ],
    ];
    $result = $this->invokeProtectedMethod('extractPatchesFromArray', [$packages]);
    $this->assertIsArray($result);
    $this->assertCount(2, $result);
    $this->assertEquals('drupal/core', $result[0]['package']);
    $this->assertEquals('local', $result[0]['source']);
    $this->assertEquals('external', $result[1]['source']);
  }

  /**
   * @covers ::determinePatchSource
   */
  public function testDeterminePatchSourceExternal(): void {
    $this->assertEquals(
      'external',
      $this->invokeProtectedMethod('determinePatchSource', ['http://example.com/patch.patch']),
    );
    $this->assertEquals(
      'external',
      $this->invokeProtectedMethod('determinePatchSource', ['https://example.com/patch.patch']),
    );
  }

  /**
   * @covers ::determinePatchSource
   */
  public function testDeterminePatchSourceLocal(): void {
    $this->assertEquals('local', $this->invokeProtectedMethod('determinePatchSource', ['patches/test.patch']));
    $this->assertEquals('local', $this->invokeProtectedMethod('determinePatchSource', ['/absolute/path/patch.patch']));
  }

  /**
   * @covers ::loadPatchesFromFile
   */
  public function testLoadPatchesFromFileNotFound(): void {
    $result = $this->invokeProtectedMethod('loadPatchesFromFile', ['/nonexistent/patches.json']);
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * @covers ::buildPatchResults
   */
  public function testBuildPatchResults(): void {
    $patches = [
      [
        'package' => 'drupal/core',
        'description' => 'Test patch',
        'path' => 'patches/test.patch',
        'source' => 'local',
      ],
      [
        'package' => 'drupal/admin_toolbar',
        'description' => 'External patch',
        'path' => 'https://example.com/patch.patch',
        'source' => 'external',
      ],
    ];
    $result = $this->invokeProtectedMethod('buildPatchResults', [$patches]);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertEquals(2, $result['stats']['total_patches']);
    $this->assertEquals(1, $result['stats']['external_patches']);
  }

  /**
   * @covers ::buildPatchStatsSummary
   */
  public function testBuildPatchStatsSummary(): void {
    $stats = ['total_patches' => 5, 'external_patches' => 2, 'local_patches' => 3, 'packages_patched' => 3];
    $result = $this->invokeProtectedMethod('buildPatchStatsSummary', [$stats]);
    $this->assertArrayHasKey('#type', $result);
    $this->assertArrayHasKey('text', $result);
  }

  /**
   * @covers ::buildPatchTable
   * @covers ::buildPatchTableRow
   * @covers ::formatExternalPatchPath
   */
  public function testBuildPatchTable(): void {
    $this->componentBuilder->method('header')->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $results = [
      [
        'code' => 'COMPOSER_PATCH',
        'details' => [
          'package' => 'drupal/core',
          'description' => 'Test patch',
          'path' => 'patches/test.patch',
          'source' => 'local',
        ],
      ],
      [
        'code' => 'COMPOSER_PATCH',
        'details' => [
          'package' => 'drupal/admin_toolbar',
          'description' => 'External patch',
          'path' => 'https://www.drupal.org/files/issues/2024-01-01/test.patch',
          'source' => 'external',
        ],
      ],
    ];
    $result = $this->invokeProtectedMethod('buildPatchTable', [$results]);
    $this->assertIsArray($result);
  }

  /**
   * @covers ::countByType
   */
  public function testCountByType(): void {
    $items = [
      ['details' => ['type' => 'core']],
      ['details' => ['type' => 'core']],
      ['details' => ['type' => 'contrib']],
      ['details' => ['type' => 'custom']],
      ['details' => ['type' => 'custom']],
      ['details' => ['type' => 'custom']],
    ];
    $result = $this->invokeProtectedMethod('countByType', [$items]);
    $this->assertEquals(2, $result['core']);
    $this->assertEquals(1, $result['contrib']);
    $this->assertEquals(3, $result['custom']);
    $this->assertEquals(6, $result['total']);
  }

  /**
   * @covers ::getExtensionType
   */
  public function testGetExtensionTypeCore(): void {
    $this->assertEquals('core', $this->invokeProtectedMethod('getExtensionType', ['core/modules/node', []]));
    $this->assertEquals('core', $this->invokeProtectedMethod('getExtensionType', ['core/themes/olivero', []]));
  }

  /**
   * @covers ::getExtensionType
   */
  public function testGetExtensionTypeContrib(): void {
    $this->assertEquals(
      'contrib',
      $this->invokeProtectedMethod('getExtensionType', ['modules/contrib/admin_toolbar', []]),
    );
    $this->assertEquals('contrib', $this->invokeProtectedMethod('getExtensionType', ['themes/contrib/bootstrap', []]));
    $this->assertEquals(
      'contrib',
      $this->invokeProtectedMethod(
        'getExtensionType',
        ['some/path', ['project' => 'admin_toolbar']],
      ),
    );
  }

  /**
   * @covers ::getExtensionType
   */
  public function testGetExtensionTypeCustom(): void {
    $this->assertEquals('custom', $this->invokeProtectedMethod('getExtensionType', ['modules/custom/my_module', []]));
    $this->assertEquals('custom', $this->invokeProtectedMethod('getExtensionType', ['themes/custom/my_theme', []]));
    $this->assertEquals('custom', $this->invokeProtectedMethod('getExtensionType', ['some/other/path', []]));
  }

  /**
   * @covers ::getModuleCounts
   * @covers ::countByType
   */
  public function testGetModuleCounts(): void {
    $active = [
      'results' => [
      ['details' => ['type' => 'core', 'name' => 'node']],
      ['details' => ['type' => 'core', 'name' => 'user']],
      ['details' => ['type' => 'contrib', 'name' => 'admin_toolbar']],
      ],
    ];
    $result = $this->invokeProtectedMethod('getModuleCounts', [$active]);
    $this->assertEquals(2, $result['core']);
    $this->assertEquals(1, $result['contrib']);
    $this->assertEquals(3, $result['total']);
  }

  /**
   * @covers ::getThemeCounts
   * @covers ::countByType
   */
  public function testGetThemeCounts(): void {
    $active = [
      'results' => [
      ['code' => 'THEME_ACTIVE', 'details' => ['type' => 'core', 'name' => 'olivero']],
      ['code' => 'THEME_ACTIVE', 'details' => ['type' => 'core', 'name' => 'claro']],
      ['code' => 'OTHER_CODE', 'details' => ['type' => 'contrib', 'name' => 'bootstrap']],
      ],
    ];
    $result = $this->invokeProtectedMethod('getThemeCounts', [$active]);
    $this->assertEquals(2, $result['core']);
    $this->assertEquals(0, $result['contrib']);
    $this->assertEquals(2, $result['total']);
  }

  /**
   * @covers ::filterActionableResults
   * @covers ::isActionableResult
   * @covers ::isActionableNotice
   */
  public function testFilterActionableResults(): void {
    $results = [
      ['severity' => 'error', 'code' => 'TEST_ERROR'],
      ['severity' => 'warning', 'code' => 'TEST_WARNING'],
      ['severity' => 'notice', 'code' => 'TEST_NOTICE'],
      [
        'severity' => 'notice',
        'code' => 'RECOMMENDATION_MISSING',
        'details' => ['installed' => FALSE],
      ],
      ['severity' => 'info', 'code' => 'TEST_INFO'],
    ];
    $filtered = $this->invokeProtectedMethod('filterActionableResults', [$results]);
    $this->assertCount(3, $filtered);
  }

  /**
   * @covers ::filterSubmodules
   */
  public function testFilterSubmodules(): void {
    $all_paths = [
      'metatag' => 'modules/contrib/metatag',
      'metatag_views' => 'modules/contrib/metatag/metatag_views',
      'admin_toolbar' => 'modules/contrib/admin_toolbar',
    ];
    $candidates = [
      'metatag' => [
        'path' => 'modules/contrib/metatag',
        'info' => [],
        'type' => 'contrib',
      ],
      'metatag_views' => [
        'path' => 'modules/contrib/metatag/metatag_views',
        'info' => [],
        'type' => 'contrib',
      ],
      'admin_toolbar' => [
        'path' => 'modules/contrib/admin_toolbar',
        'info' => [],
        'type' => 'contrib',
      ],
    ];
    $result = $this->invokeProtectedMethod('filterSubmodules', [$candidates, $all_paths]);
    $this->assertArrayHasKey('metatag', $result);
    $this->assertArrayNotHasKey('metatag_views', $result);
    $this->assertArrayHasKey('admin_toolbar', $result);
  }

  /**
   * @covers ::isSubmoduleOfActiveModule
   * @covers ::parseDependencyName
   * @covers ::getExtensionType
   */
  public function testIsSubmoduleOfActiveModule(): void {
    $enabled = ['metatag', 'node'];
    $all = [
      'metatag' => $this->createMockExtension(
        'metatag', 'Metatag', 'SEO', 'modules/contrib/metatag',
      ),
      'node' => $this->createMockExtension('node', 'Node', 'Core', 'core/modules/node', 'core'),
    ];
    $this->assertTrue($this->invokeProtectedMethod('isSubmoduleOfActiveModule', [['metatag'], $enabled, $all]));
    $this->assertFalse($this->invokeProtectedMethod('isSubmoduleOfActiveModule', [['node'], $enabled, $all]));
    $this->assertFalse($this->invokeProtectedMethod(
      'isSubmoduleOfActiveModule',
      [['inactive_module'], $enabled, $all],
    ));
    $this->assertFalse($this->invokeProtectedMethod('isSubmoduleOfActiveModule', [['drupal:node'], $enabled, $all]));
  }

  /**
   * @covers ::parseDependencyName
   */
  public function testParseDependencyName(): void {
    $this->assertEquals('metatag', $this->invokeProtectedMethod('parseDependencyName', ['metatag']));
    $this->assertEquals('metatag', $this->invokeProtectedMethod('parseDependencyName', ['drupal:metatag']));
    $this->assertEquals('metatag', $this->invokeProtectedMethod('parseDependencyName', ['metatag (>= 1.0)']));
    $this->assertEquals('metatag', $this->invokeProtectedMethod('parseDependencyName', ['drupal:metatag (>= 1.0)']));
  }

  /**
   * @covers ::findInstalledModule
   */
  public function testFindInstalledModule(): void {
    $this->moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => $m === 'redis');
    $this->assertEquals('redis', $this->invokeProtectedMethod('findInstalledModule', [['memcache', 'redis']]));
    $this->assertNull($this->invokeProtectedMethod('findInstalledModule', [['memcache', 'varnish']]));
  }

  /**
   * @covers ::buildGroupDetails
   */
  public function testBuildGroupDetails(): void {
    $group = [
      'label' => 'Memcache or Redis',
      'description' => 'High-performance caching backend',
      'modules' => ['memcache', 'redis'],
      'priority' => 'required',
      'category' => 'cache',
      'requires_dedicated_server' => TRUE,
    ];
    $result = $this->invokeProtectedMethod(
      'buildGroupDetails',
      ['cache_backend', $group, 'redis', TRUE],
    );
    $this->assertEquals('cache_backend', $result['group_id']);
    $this->assertEquals('Memcache or Redis', $result['label']);
    $this->assertEquals('redis', $result['installed_module']);
    $this->assertTrue($result['installed']);
  }

  /**
   * @covers ::buildModuleDetails
   */
  public function testBuildModuleDetails(): void {
    $rec = [
      'label' => 'Dynamic Page Cache',
      'description' => 'Caches pages for all users',
      'priority' => 'required',
      'category' => 'cache',
      'requires_dedicated_server' => FALSE,
    ];
    $result = $this->invokeProtectedMethod('buildModuleDetails', ['dynamic_page_cache', $rec, TRUE]);
    $this->assertEquals('dynamic_page_cache', $result['module']);
    $this->assertEquals('Dynamic Page Cache', $result['label']);
    $this->assertTrue($result['installed']);
    $this->assertEquals('required', $result['priority']);
  }

  /**
   * @covers ::shouldSkipRecommendation
   */
  public function testShouldSkipRecommendation(): void {
    $rec = ['category' => 'cache', 'user_types' => ['anonymous', 'mixed'], 'requires_dedicated_server' => TRUE];
    $this->assertTrue($this->invokeProtectedMethod(
      'shouldSkipRecommendation',
      [$rec, 'mixed', FALSE, ['cache' => TRUE]],
    ));
    $this->assertTrue($this->invokeProtectedMethod('shouldSkipRecommendation', [$rec, 'registered', FALSE, []]));
    $this->assertTrue($this->invokeProtectedMethod('shouldSkipRecommendation', [$rec, 'mixed', TRUE, []]));
    $this->assertFalse($this->invokeProtectedMethod('shouldSkipRecommendation', [$rec, 'mixed', FALSE, []]));
  }

  /**
   * @covers ::formatExternalPatchPath
   */
  public function testFormatExternalPatchPath(): void {
    $long = 'https://www.drupal.org/files/issues/2024-01-01/very-long-issue-description-that-needs-truncation.patch';
    $result = $this->invokeProtectedMethod('formatExternalPatchPath', [$long]);
    $this->assertStringContainsString('<a href=', $result);
    $this->assertStringContainsString('target="_blank"', $result);
    $this->assertStringContainsString('...', $result);
  }

  /**
   * @covers ::formatExternalPatchPath
   */
  public function testFormatExternalPatchPathShort(): void {
    $short = 'https://example.com/patch.patch';
    $result = $this->invokeProtectedMethod('formatExternalPatchPath', [$short]);
    $this->assertStringContainsString('<a href=', $result);
    $this->assertStringContainsString($short, $result);
    $this->assertStringNotContainsString('...', $result);
  }

  /**
   * @covers ::hasNoPatchResults
   */
  public function testHasNoPatchResults(): void {
    $this->assertTrue($this->invokeProtectedMethod(
      'hasNoPatchResults',
      [[['code' => 'NO_PATCHES', 'message' => 'No patches']]],
    ));
    $this->assertTrue($this->invokeProtectedMethod(
      'hasNoPatchResults',
      [[['code' => 'COMPOSER_NOT_FOUND', 'message' => 'Not found']]],
    ));
    $this->assertFalse($this->invokeProtectedMethod('hasNoPatchResults', [[
      ['code' => 'COMPOSER_PATCH', 'details' => []],
      ['code' => 'COMPOSER_PATCH', 'details' => []],
    ],
    ]));
    $this->assertFalse($this->invokeProtectedMethod('hasNoPatchResults', [[]]));
  }

  /**
   * @covers ::buildPatchStatsSummary
   */
  public function testBuildPatchStatsSummaryWithData(): void {
    $stats = ['total_patches' => 10, 'external_patches' => 4, 'local_patches' => 6, 'packages_patched' => 5];
    $result = $this->invokeProtectedMethod('buildPatchStatsSummary', [$stats]);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('text', $result);
  }

  /**
   * @covers ::buildMissingRecommendationsFile
   * @covers ::filterMissingRecommendations
   * @covers ::buildMissingRecommendationItem
   */
  public function testBuildMissingRecommendationsFile(): void {
    $recs = [
      'results' => [
        ['severity' => 'info', 'details' => ['installed' => TRUE]],
        [
          'severity' => 'error',
          'details' => ['installed' => FALSE, 'priority' => 'required'],
        ],
        [
          'severity' => 'notice',
          'details' => ['installed' => FALSE, 'priority' => 'recommended'],
        ],
      ],
      'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 2],
    ];
    $result = $this->invokeProtectedMethod('buildMissingRecommendationsFile', [$recs]);
    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['notices']);
  }

  /**
   * Tests buildRemovableModulesIssues with results.
   *
   * @covers ::buildRemovableModulesIssues
   * @covers ::buildRemovableModuleIssueItem
   */
  public function testBuildRemovableModulesIssuesWithResults(): void {
    $files = [
      'removable' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'REMOVABLE_MODULE',
            'message' => 'Module can be removed',
            'details' => [
              'name' => 'test_module',
              'label' => 'Test Module',
              'package' => 'Other',
              'path' => 'modules/contrib/test_module',
              'type' => 'contrib',
            ],
          ],
        ],
      ],
    ];

    $this->componentBuilder->method('issueList')
      ->willReturn(['#markup' => '<div>issue list</div>']);

    $result = $this->invokeProtectedMethod('buildRemovableModulesIssues', [$files]);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildRemovableModulesIssues with empty results.
   *
   * @covers ::buildRemovableModulesIssues
   */
  public function testBuildRemovableModulesIssuesEmpty(): void {
    $files = [
      'removable' => [
        'results' => [],
      ],
    ];

    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => '<div>No removable modules</div>']);

    $result = $this->invokeProtectedMethod('buildRemovableModulesIssues', [$files]);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests scanForModules finds modules with .info.yml files.
   *
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   * @covers ::processModuleDirectory
   */
  public function testScanForModulesFindsModules(): void {
    $tmpDir = sys_get_temp_dir() . '/audit_scan_test_' . uniqid();
    mkdir($tmpDir . '/mymodule', 0755, TRUE);
    file_put_contents($tmpDir . '/mymodule/mymodule.info.yml', 'name: My Module');
    mkdir($tmpDir . '/othermodule', 0755, TRUE);
    file_put_contents($tmpDir . '/othermodule/othermodule.info.yml', 'name: Other');

    $locations = [];
    $this->invokeProtectedMethod('scanForModules', [$tmpDir, &$locations]);

    $this->assertNotEmpty($locations);
    $this->assertArrayHasKey('mymodule', $locations);
    $this->assertArrayHasKey('othermodule', $locations);

    // Cleanup.
    unlink($tmpDir . '/mymodule/mymodule.info.yml');
    rmdir($tmpDir . '/mymodule');
    unlink($tmpDir . '/othermodule/othermodule.info.yml');
    rmdir($tmpDir . '/othermodule');
    rmdir($tmpDir);
  }

  /**
   * Tests scanForModules with an empty directory.
   *
   * @covers ::scanForModules
   * @covers ::getDirectoryItems
   */
  public function testScanForModulesEmptyDirectory(): void {
    $tmpDir = sys_get_temp_dir() . '/audit_scan_empty_' . uniqid();
    mkdir($tmpDir, 0755, TRUE);

    $locations = [];
    $this->invokeProtectedMethod('scanForModules', [$tmpDir, &$locations]);

    $this->assertEmpty($locations);
    rmdir($tmpDir);
  }

  /**
   * Tests buildPatchTableRow with local patch.
   *
   * @covers ::buildPatchTableRow
   * @covers ::formatExternalPatchPath
   */
  public function testBuildPatchTableRowLocalPatch(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'html_tag', '#tag' => 'tr']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);

    $details = [
      'package' => 'drupal/core',
      'description' => 'Fix for issue #12345',
      'source' => 'local',
      'path' => 'patches/core-fix.patch',
    ];

    $result = $this->invokeProtectedMethod('buildPatchTableRow', [$details]);
    $this->assertIsArray($result);
  }

  /**
   * Tests buildPatchTableRow with external patch.
   *
   * @covers ::buildPatchTableRow
   * @covers ::formatExternalPatchPath
   */
  public function testBuildPatchTableRowExternalPatch(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'html_tag', '#tag' => 'tr']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);

    $details = [
      'package' => 'drupal/views',
      'description' => 'Fix from Drupal.org',
      'source' => 'external',
      'path' => 'https://www.drupal.org/files/issues/fix.patch',
    ];

    $result = $this->invokeProtectedMethod('buildPatchTableRow', [$details]);
    $this->assertIsArray($result);
  }

  /**
   * Tests module labels are stored as plain text in messages.
   *
   * @covers ::buildUiModuleMessage
   * @covers ::buildUiModuleResult
   * @covers ::resolveNotRecommendedDefaults
   */
  public function testMessagesArePlainText(): void {
    $label = 'Tom & "Jerry" <b>\'s';

    $this->assertSame(
      'Tom & "Jerry" <b>\'s is an administration UI module - not needed in production.',
      $this->invokeProtectedMethod('buildUiModuleMessage', [FALSE, $label]),
    );

    $this->moduleExtensionList->method('getExtensionInfo')
      ->willReturn(['name' => $label, 'description' => '', 'package' => 'Core']);
    $result = $this->invokeProtectedMethod('buildUiModuleResult', ['views_ui', TRUE]);
    $this->assertSame('Tom & "Jerry" <b>\'s is an administration UI module.', $result['message']);

    // A string issue description is markup (filtered, not escaped), so the
    // plain text message used as a fallback is escaped once.
    $resolved = $this->invokeProtectedMethod('resolveNotRecommendedDefaults', [['message' => $result['message']]]);
    $this->assertSame('Tom &amp; &quot;Jerry&quot; &lt;b&gt;&#039;s is an administration UI module.', $resolved['description']);
  }

}
