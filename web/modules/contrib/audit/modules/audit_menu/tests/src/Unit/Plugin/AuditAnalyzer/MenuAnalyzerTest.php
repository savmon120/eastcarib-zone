<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_menu\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\Url;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_menu\Plugin\AuditAnalyzer\MenuAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\MenuLinkTreeElement;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\Menu\MenuLinkInterface;
use Drupal\Core\Menu\MenuTreeParameters;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;

/**
 * Unit tests for MenuAnalyzer plugin.
 *
 * Tests the analysis of menu structure including depth calculation,
 * disabled items detection, empty menus, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_menu\Plugin\AuditAnalyzer\MenuAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class MenuAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked menu link tree service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Menu\MenuLinkTreeInterface
   */
  protected $menuLinkTree;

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
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_menu\Plugin\AuditAnalyzer\MenuAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->menuLinkTree = $this->createMock(MenuLinkTreeInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'menu',
      'label' => 'Menu Architecture',
      'description' => 'Analyzes menu structure, depth, and identifies issues.',
      'menu_title' => 'Menu',
      'output_directory' => 'menu',
      'weight' => 3,
    ];

    $this->analyzer = new MenuAnalyzer(
      [],
      'menu',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('menuLinkTree', $this->menuLinkTree);
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translation */
    $translation = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Creates a mock menu entity.
   *
   * @param string $id
   *   The menu ID.
   * @param string $label
   *   The menu label.
   *
   * @return object
   *   The mock menu entity.
   */
  protected function createMockMenu(string $id, string $label): object {
    return new class ($id, $label) {

      public function __construct(
        private string $id,
        private string $label,
      ) {
      }

      /**
       * Gets the ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Gets the label.
       */
      public function label(): string {
        return $this->label;
      }

    };
  }

  /**
   * Creates a mock menu link.
   *
   * @param string $title
   *   The link title.
   * @param bool $enabled
   *   Whether the link is enabled.
   * @param string $url
   *   The URL string.
   * @param bool $isRouted
   *   Whether the URL is routed.
   * @param string $provider
   *   The module providing the link; menu_link_content for custom links.
   * @param bool $resettable
   *   Whether a module link has overrides made by the site.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Menu\MenuLinkInterface
   *   The mock menu link.
   */
  protected function createMockMenuLink(string $title, bool $enabled, string $url, bool $isRouted = TRUE, string $provider = 'menu_link_content', bool $resettable = FALSE): object {
    $urlObject = $this->createMock(Url::class);
    $urlObject->method('isRouted')
      ->willReturn($isRouted);
    $urlObject->method('toString')
      ->willReturn($url);
    $urlObject->method('getUri')
      ->willReturn($url);

    $link = $this->createMock(MenuLinkInterface::class);
    $link->method('isEnabled')
      ->willReturn($enabled);
    $link->method('getTitle')
      ->willReturn($title);
    $link->method('getUrlObject')
      ->willReturn($urlObject);
    $link->method('getProvider')
      ->willReturn($provider);
    $link->method('isResettable')
      ->willReturn($resettable);

    return $link;
  }

  /**
   * Creates a menu tree element.
   *
   * @param \Drupal\Core\Menu\MenuLinkInterface $link
   *   The menu link.
   * @param array<int, \Drupal\Core\Menu\MenuLinkTreeElement> $subtree
   *   The subtree elements.
   *
   * @return \Drupal\Core\Menu\MenuLinkTreeElement
   *   The tree element.
   */
  protected function createMenuTreeElement(MenuLinkInterface $link, array $subtree = []): MenuLinkTreeElement {
    $element = new MenuLinkTreeElement($link, TRUE, 0, FALSE, []);
    $element->subtree = $subtree;
    return $element;
  }

  /**
   * Sets up the config factory with menu settings.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpMenuConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->with('audit_menu.settings')
      ->willReturn($config);
  }

  /**
   * Sets up the menu storage with mock menus.
   *
   * @param array<string, object> $menus
   *   Array of mock menu entities.
   */
  protected function setUpMenuStorage(array $menus): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturn($menus);

    $this->entityTypeManager->method('getStorage')
      ->with('menu')
      ->willReturn($storage);
  }

  /**
   * Tests analyze with no menus.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoMenus(): void {
    $this->setUpMenuConfig();
    $this->setUpMenuStorage([]);

    $this->menuLinkTree->expects($this->never())
      ->method('load');

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('menu_analysis', $result['_files']);
    $this->assertEmpty($result['_files']['menu_analysis']['menu_data'] ?? []);
  }

  /**
   * Tests analyze with a simple menu structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithSimpleMenu(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);

    $menu = $this->createMockMenu('main', 'Main Navigation');
    $this->setUpMenuStorage(['main' => $menu]);

    $link1 = $this->createMockMenuLink('Home', TRUE, '/home');
    $link2 = $this->createMockMenuLink('About', TRUE, '/about');

    $tree = [
      $this->createMenuTreeElement($link1),
      $this->createMenuTreeElement($link2),
    ];

    $this->menuLinkTree->method('load')
      ->with('main', $this->isInstanceOf(MenuTreeParameters::class))
      ->willReturn($tree);

    $this->menuLinkTree->method('transform')
      ->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('menu_analysis', $result['_files']);
    $menuData = $result['_files']['menu_analysis']['menu_data'];
    $this->assertArrayHasKey('main', $menuData);
    $this->assertEquals('Main Navigation', $menuData['main']['label']);
    $this->assertEquals(2, $menuData['main']['total_items']);
    $this->assertEquals(2, $menuData['main']['enabled_items']);
    $this->assertEquals(0, $menuData['main']['disabled_items']);
  }

  /**
   * Tests analyze detects excessive menu depth.
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsExcessiveDepth(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 2]);

    $menu = $this->createMockMenu('main', 'Main Navigation');
    $this->setUpMenuStorage(['main' => $menu]);

    // Create a deep nested structure: level 0 -> level 1 -> level 2 -> level 3.
    $deepLink = $this->createMockMenuLink('Deep Item', TRUE, '/deep');
    $level3Element = $this->createMenuTreeElement($deepLink);

    $midLink = $this->createMockMenuLink('Mid Item', TRUE, '/mid');
    $level2Element = $this->createMenuTreeElement($midLink, [$level3Element]);

    $parentLink = $this->createMockMenuLink('Parent', TRUE, '/parent');
    $level1Element = $this->createMenuTreeElement($parentLink, [$level2Element]);

    $rootLink = $this->createMockMenuLink('Root', TRUE, '/root');
    $tree = [
      $this->createMenuTreeElement($rootLink, [$level1Element]),
    ];

    $this->menuLinkTree->method('load')
      ->willReturn($tree);
    $this->menuLinkTree->method('transform')
      ->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $menuData = $result['_files']['menu_analysis']['menu_data']['main'];
    // Should detect depth of 3 (exceeds max of 2)
    $this->assertGreaterThanOrEqual(3, $menuData['max_depth']);
    $this->assertNotEmpty($menuData['issues']);
  }

  /**
   * Tests that the summary row severity follows the configured maximum depth.
   *
   * @covers ::buildMenuAnalysisContent
   * @covers ::buildMenuSummaryRow
   */
  public function testSummaryRowSeverityUsesConfiguredMaxDepth(): void {
    $rows = [];
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) use (&$rows) {
        $rows[] = $severity;
        return ['#type' => 'row'];
      });
    $menu = $this->createMockMenu('main', 'Main Navigation');
    $this->setUpMenuStorage(['main' => $menu]);
    // Three levels: Root -> Parent -> Child.
    $child = $this->createMenuTreeElement($this->createMockMenuLink('Child', TRUE, '/child'));
    $parent = $this->createMenuTreeElement($this->createMockMenuLink('Parent', TRUE, '/parent'), [$child]);
    $tree = [$this->createMenuTreeElement($this->createMockMenuLink('Root', TRUE, '/root'), [$parent])];
    $this->menuLinkTree->method('load')->willReturn($tree);
    $this->menuLinkTree->method('transform')->willReturnArgument(0);

    // Depth 3 exceeds a configured maximum of 2: the issue, the score and
    // the summary row must all agree.
    $this->setUpMenuConfig(['max_menu_depth' => 2]);
    $result = $this->analyzer->analyze();
    $this->assertSame(1, $result['_files']['menu_analysis']['summary']['warnings'] ?? NULL);
    $this->analyzer->buildCheckContent('menu_analysis', $result);
    $this->assertSame('warning', $rows[0] ?? NULL);
  }

  /**
   * Tests analyze detects disabled menu items.
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsDisabledItems(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);

    $menu = $this->createMockMenu('main', 'Main Navigation');
    $this->setUpMenuStorage(['main' => $menu]);

    $enabledLink = $this->createMockMenuLink('Enabled', TRUE, '/enabled');
    $disabledLink = $this->createMockMenuLink('Disabled', FALSE, '/disabled');

    $tree = [
      $this->createMenuTreeElement($enabledLink),
      $this->createMenuTreeElement($disabledLink),
    ];

    $this->menuLinkTree->method('load')
      ->willReturn($tree);
    $this->menuLinkTree->method('transform')
      ->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $menuData = $result['_files']['menu_analysis']['menu_data']['main'];
    $this->assertEquals(2, $menuData['total_items']);
    $this->assertEquals(1, $menuData['enabled_items']);
    $this->assertEquals(1, $menuData['disabled_items']);
  }

  /**
   * Tests that only links disabled by the site count as disabled.
   *
   * @covers ::analyze
   */
  public function testLinksShippedDisabledAreNotCounted(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);
    $this->setUpMenuStorage(['tools' => $this->createMockMenu('tools', 'Tools')]);
    $tree = [
      $this->createMenuTreeElement($this->createMockMenuLink('Compose tips', FALSE, '/filter/tips', TRUE, 'filter')),
      $this->createMenuTreeElement($this->createMockMenuLink('Overridden', FALSE, '/a', TRUE, 'node', TRUE)),
      $this->createMenuTreeElement($this->createMockMenuLink('Custom', FALSE, '/b')),
      $this->createMenuTreeElement($this->createMockMenuLink('Enabled', TRUE, '/c')),
    ];
    $this->menuLinkTree->method('load')->willReturn($tree);
    $this->menuLinkTree->method('transform')->willReturnArgument(0);

    $menuData = $this->analyzer->analyze()['_files']['menu_analysis']['menu_data']['tools'];

    $this->assertEquals(4, $menuData['total_items']);
    $this->assertEquals(2, $menuData['disabled_items']);
  }

  /**
   * Tests that excluded menus are skipped and depth is 1-based.
   *
   * @covers ::analyze
   */
  public function testExcludedMenusAndDepth(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 2, 'excluded_menus' => "admin\n"]);
    $this->setUpMenuStorage([
      'admin' => $this->createMockMenu('admin', 'Administration'),
      'main' => $this->createMockMenu('main', 'Main'),
    ]);
    $level3 = $this->createMenuTreeElement($this->createMockMenuLink('Level 3', TRUE, '/a/b/c'));
    $level2 = $this->createMenuTreeElement($this->createMockMenuLink('Level 2', TRUE, '/a/b'), [$level3]);
    $tree = [$this->createMenuTreeElement($this->createMockMenuLink('Level 1', TRUE, '/a'), [$level2])];
    $this->menuLinkTree->method('load')->willReturn($tree);
    $this->menuLinkTree->method('transform')->willReturnArgument(0);

    $file = $this->analyzer->analyze()['_files']['menu_analysis'];

    $this->assertSame(['main'], array_keys($file['menu_data']));
    $this->assertSame([1, 2, 3], array_column($file['menu_data']['main']['items'], 'depth'));
    // Only the third level exceeds a maximum depth of 2.
    $this->assertSame(['Level 3'], array_column(array_column($file['results'], 'details'), 'title'));
  }

  /**
   * Tests analyze detects empty menu (all items disabled).
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsEmptyMenu(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);

    $menu = $this->createMockMenu('footer', 'Footer Menu');
    $this->setUpMenuStorage(['footer' => $menu]);

    $disabledLink1 = $this->createMockMenuLink('Link 1', FALSE, '/link1');
    $disabledLink2 = $this->createMockMenuLink('Link 2', FALSE, '/link2');

    $tree = [
      $this->createMenuTreeElement($disabledLink1),
      $this->createMenuTreeElement($disabledLink2),
    ];

    $this->menuLinkTree->method('load')
      ->willReturn($tree);
    $this->menuLinkTree->method('transform')
      ->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $menuData = $result['_files']['menu_analysis']['menu_data']['footer'];
    $this->assertEquals(0, $menuData['enabled_items']);
    $this->assertEquals(2, $menuData['disabled_items']);

    // Should have an error issue for empty menu.
    $hasEmptyError = FALSE;
    foreach ($menuData['issues'] as $issue) {
      if ($issue['code'] === 'MENU_EMPTY') {
        $hasEmptyError = TRUE;
        break;
      }
    }
    $this->assertTrue($hasEmptyError, 'Should detect empty menu error');
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey('menu_analysis', $checks);
    $this->assertArrayHasKey('label', $checks['menu_analysis']);
    $this->assertArrayHasKey('description', $checks['menu_analysis']);
    $this->assertArrayHasKey('affects_score', $checks['menu_analysis']);
    $this->assertTrue($checks['menu_analysis']['affects_score']);
    $this->assertArrayHasKey('file_key', $checks['menu_analysis']);
    $this->assertEquals('menu_analysis', $checks['menu_analysis']['file_key']);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for menu_analysis with data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildMenuAnalysisContent
   */
  public function testBuildCheckContentMenuAnalysis(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name');
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [
        'menu_analysis' => [
          'menu_data' => [
            'main' => [
              'label' => 'Main Navigation',
              'total_items' => 5,
              'enabled_items' => 5,
              'disabled_items' => 0,
              'max_depth' => 2,
              'items' => [
                ['title' => 'Home', 'url' => '/home', 'enabled' => TRUE, 'depth' => 0],
                ['title' => 'About', 'url' => '/about', 'enabled' => TRUE, 'depth' => 0],
              ],
              'issues' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('menu_analysis', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for menu_analysis with empty data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildMenuAnalysisContent
   */
  public function testBuildCheckContentMenuAnalysisEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'menu_analysis' => [
          'menu_data' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('menu_analysis', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests calculateDepthScore with no deep menus.
   *
   * @covers ::calculateDepthScore
   */
  public function testCalculateDepthScoreNoDeepMenus(): void {
    $menuData = [
      'main' => ['max_depth' => 2, 'label' => 'Main'],
      'footer' => ['max_depth' => 1, 'label' => 'Footer'],
    ];

    $result = $this->invokeProtectedMethod('calculateDepthScore', [$menuData, 4]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(40, $result['weight']);
    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests calculateDepthScore with deep menus.
   *
   * @covers ::calculateDepthScore
   */
  public function testCalculateDepthScoreWithDeepMenus(): void {
    $menuData = [
      'main' => ['max_depth' => 6, 'label' => 'Main'],
      'footer' => ['max_depth' => 2, 'label' => 'Footer'],
    ];

    $result = $this->invokeProtectedMethod('calculateDepthScore', [$menuData, 4]);

    // 1 out of 2 menus exceeds max depth = 50% penalty
    $this->assertEquals(50, $result['score']);
    $this->assertStringContainsString('1', $result['description']);
  }

  /**
   * Tests calculateDisabledScore with no disabled items.
   *
   * @covers ::calculateDisabledScore
   */
  public function testCalculateDisabledScoreNoDisabled(): void {
    $menuData = [
      'main' => ['disabled_items' => 0, 'total_items' => 10],
      'footer' => ['disabled_items' => 0, 'total_items' => 5],
    ];

    $result = $this->invokeProtectedMethod('calculateDisabledScore', [$menuData]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(30, $result['weight']);
    $this->assertEquals(0, $result['description']['@count'] ?? 0);
  }

  /**
   * Tests calculateDisabledScore with disabled items.
   *
   * @covers ::calculateDisabledScore
   */
  public function testCalculateDisabledScoreWithDisabled(): void {
    $menuData = [
      'main' => ['disabled_items' => 5, 'total_items' => 10],
      'footer' => ['disabled_items' => 0, 'total_items' => 5],
    ];

    $result = $this->invokeProtectedMethod('calculateDisabledScore', [$menuData]);

    // 5 out of 15 items disabled = 33.3% penalty => 67 score
    $this->assertEquals(67, $result['score']);
    $this->assertStringContainsString('5', $result['description']);
  }

  /**
   * Tests calculateEmptyMenuScore with no empty menus.
   *
   * @covers ::calculateEmptyMenuScore
   */
  public function testCalculateEmptyMenuScoreNoEmpty(): void {
    $menuData = [
      'main' => ['enabled_items' => 10],
      'footer' => ['enabled_items' => 5],
    ];

    $result = $this->invokeProtectedMethod('calculateEmptyMenuScore', [$menuData]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(30, $result['weight']);
  }

  /**
   * Tests calculateEmptyMenuScore with empty menus.
   *
   * @covers ::calculateEmptyMenuScore
   */
  public function testCalculateEmptyMenuScoreWithEmpty(): void {
    $menuData = [
      'main' => ['enabled_items' => 10],
      'footer' => ['enabled_items' => 0],
      'tools' => ['enabled_items' => 0],
    ];

    $result = $this->invokeProtectedMethod('calculateEmptyMenuScore', [$menuData]);

    // 2 out of 3 menus empty = 67% penalty => 33 score
    $this->assertEquals(33, $result['score']);
    $this->assertStringContainsString('2', $result['description']);
  }

  /**
   * Tests resolveMenuLinkUrl with routed URL.
   *
   * @covers ::resolveMenuLinkUrl
   */
  public function testResolveMenuLinkUrlRouted(): void {
    $urlObject = $this->createMock(Url::class);
    $urlObject->method('isRouted')
      ->willReturn(TRUE);
    $urlObject->method('toString')
      ->willReturn('/node/1');

    $link = $this->createMock(MenuLinkInterface::class);
    $link->method('getUrlObject')
      ->willReturn($urlObject);

    $result = $this->invokeProtectedMethod('resolveMenuLinkUrl', [$link]);

    $this->assertEquals('/node/1', $result);
  }

  /**
   * Tests resolveMenuLinkUrl with external URL.
   *
   * @covers ::resolveMenuLinkUrl
   */
  public function testResolveMenuLinkUrlExternal(): void {
    $urlObject = $this->createMock(Url::class);
    $urlObject->method('isRouted')
      ->willReturn(FALSE);
    $urlObject->method('getUri')
      ->willReturn('https://example.com');

    $link = $this->createMock(MenuLinkInterface::class);
    $link->method('getUrlObject')
      ->willReturn($urlObject);

    $result = $this->invokeProtectedMethod('resolveMenuLinkUrl', [$link]);

    $this->assertEquals('https://example.com', $result);
  }

  /**
   * Tests resolveMenuLinkUrl with broken link.
   *
   * @covers ::resolveMenuLinkUrl
   */
  public function testResolveMenuLinkUrlBroken(): void {
    $link = $this->createMock(MenuLinkInterface::class);
    $link->method('getUrlObject')
      ->willThrowException(new \Exception('Broken link'));

    $result = $this->invokeProtectedMethod('resolveMenuLinkUrl', [$link]);

    $this->assertEquals('[broken]', $result);
  }

  /**
   * Tests buildExcessiveDepthIssue structure.
   *
   * @covers ::buildExcessiveDepthIssue
   */
  public function testBuildExcessiveDepthIssue(): void {
    $result = $this->invokeProtectedMethod('buildExcessiveDepthIssue', [
      'My Item',
      'main',
      'Main Menu',
      5,
      3,
      '/my-item',
    ]);

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('MENU_EXCESSIVE_DEPTH', $result['code']);
    $this->assertStringContainsString('My Item', $result['message']);
    $this->assertStringContainsString('Main Menu', $result['message']);
    $this->assertEquals('main', $result['details']['menu']);
    $this->assertEquals(5, $result['details']['depth']);
    $this->assertEquals('/my-item', $result['details']['url']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('max_menu_depth', $form);
    $this->assertEquals('number', $form['max_menu_depth']['#type']);
    $this->assertEquals(4, $form['max_menu_depth']['#default_value']);
    $this->assertEquals(2, $form['max_menu_depth']['#min']);
    $this->assertEquals(10, $form['max_menu_depth']['#max']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $config = ['max_menu_depth' => 6];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(6, $form['max_menu_depth']['#default_value']);
  }

  /**
   * Tests determineMenuSeverity with empty menu.
   *
   * @covers ::determineMenuSeverity
   */
  public function testDetermineMenuSeverityEmptyMenu(): void {
    $result = $this->invokeProtectedMethod('determineMenuSeverity', [0, 5, 2, 4]);
    $this->assertEquals('error', $result);
  }

  /**
   * Tests determineMenuSeverity with excessive depth.
   *
   * @covers ::determineMenuSeverity
   */
  public function testDetermineMenuSeverityExcessiveDepth(): void {
    $result = $this->invokeProtectedMethod('determineMenuSeverity', [5, 5, 6, 4]);
    $this->assertEquals('warning', $result);
  }

  /**
   * Tests determineMenuSeverity with normal menu.
   *
   * @covers ::determineMenuSeverity
   */
  public function testDetermineMenuSeverityNormal(): void {
    $result = $this->invokeProtectedMethod('determineMenuSeverity', [5, 5, 3, 4]);
    $this->assertNull($result);
  }

  /**
   * Tests analyze result structure completeness.
   *
   * @covers ::analyze
   */
  public function testAnalyzeResultStructure(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);
    $this->setUpMenuStorage([]);

    $result = $this->analyzer->analyze();

    // Top-level keys.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);

    // Score structure.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('menu_depth', $factors);
    $this->assertArrayHasKey('disabled_items', $factors);
    $this->assertArrayHasKey('empty_menus', $factors);

    // Each factor should have required keys.
    $this->assertIsArray($factors);
    foreach ($factors as $key => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor $key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $key missing 'description'");
    }

    // Menu analysis file structure.
    $menuAnalysis = $result['_files']['menu_analysis'];
    $this->assertArrayHasKey('metadata', $menuAnalysis);
    $this->assertArrayHasKey('summary', $menuAnalysis);
    $this->assertArrayHasKey('results', $menuAnalysis);
    $this->assertArrayHasKey('menu_data', $menuAnalysis);
  }

  /**
   * Tests analyze with multiple menus.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithMultipleMenus(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);

    $mainMenu = $this->createMockMenu('main', 'Main Navigation');
    $footerMenu = $this->createMockMenu('footer', 'Footer Menu');
    $this->setUpMenuStorage(['main' => $mainMenu, 'footer' => $footerMenu]);

    $mainLink = $this->createMockMenuLink('Home', TRUE, '/home');
    $footerLink = $this->createMockMenuLink('Contact', TRUE, '/contact');

    $this->menuLinkTree->method('load')
      ->willReturnCallback(function ($menuName) use ($mainLink, $footerLink) {
        return match ($menuName) {
          'main' => [$this->createMenuTreeElement($mainLink)],
          'footer' => [$this->createMenuTreeElement($footerLink)],
          default => [],
        };
      });
    $this->menuLinkTree->method('transform')
      ->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $menuData = $result['_files']['menu_analysis']['menu_data'];
    $this->assertArrayHasKey('main', $menuData);
    $this->assertArrayHasKey('footer', $menuData);
    $this->assertEquals('Main Navigation', $menuData['main']['label']);
    $this->assertEquals('Footer Menu', $menuData['footer']['label']);
  }

  /**
   * Tests score calculation with all factors.
   *
   * @covers ::analyze
   */
  public function testScoreCalculationCompleteness(): void {
    $this->setUpMenuConfig(['max_menu_depth' => 4]);

    $menu = $this->createMockMenu('main', 'Main Navigation');
    $this->setUpMenuStorage(['main' => $menu]);

    $link = $this->createMockMenuLink('Home', TRUE, '/home');
    $tree = [$this->createMenuTreeElement($link)];

    $this->menuLinkTree->method('load')->willReturn($tree);
    $this->menuLinkTree->method('transform')->willReturnArgument(0);

    $result = $this->analyzer->analyze();

    $factors = $result['score']['factors'];

    // Verify weights sum to 100.
    $totalWeight = array_sum(array_column($factors, 'weight'));
    $this->assertEquals(100, $totalWeight);

    // Verify all scores are in valid range.
    foreach ($factors as $key => $factor) {
      $this->assertGreaterThanOrEqual(0, $factor['score'], "Factor $key score below 0");
      $this->assertLessThanOrEqual(100, $factor['score'], "Factor $key score above 100");
    }
  }

  /**
   * Tests the analyzeMenuTree method.
   *
   * @covers ::analyzeMenuTree
   */
  public function testAnalyzeMenuTree(): void {
    $result = $this->invokeProtectedMethod('analyzeMenuTree', [[], 'main', 'Main navigation', 10]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getModuleConfig method.
   *
   * @covers ::getModuleConfig
   */
  public function testGetModuleConfig(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['max_menu_depth', NULL, 4],
    ]);
    $this->configFactory->method('get')->with('audit_menu.settings')->willReturn($config);

    $result = $this->invokeProtectedMethod('getModuleConfig', []);
    $this->assertInstanceOf(ImmutableConfig::class, $result);
  }

  /**
   * Tests the loadMenuTree method.
   *
   * @covers ::loadMenuTree
   */
  public function testLoadMenuTree(): void {
    $this->menuLinkTree->method('load')->willReturn([]);
    $this->menuLinkTree->method('transform')->willReturn([]);

    $result = $this->invokeProtectedMethod('loadMenuTree', ['main']);
    $this->assertIsArray($result);
  }

  /**
   * Tests the processMenuTreeRecursive method.
   *
   * @covers ::processMenuTreeRecursive
   */
  public function testProcessMenuTreeRecursive(): void {
    $items = [];
    $issues = [];
    $disabledCount = 0;
    $enabledCount = 0;
    $maxFoundDepth = 0;

    $this->invokeProtectedMethod('processMenuTreeRecursive', [
      [],
      &$items,
      &$issues,
      0,
      10,
      'main',
      'Main navigation',
      &$disabledCount,
      &$enabledCount,
      &$maxFoundDepth,
    ]);
    // Method returns void, verify it runs without errors.
    $this->assertEmpty($items);
  }

  /**
   * Tests the create factory method.
   *
   * @covers ::create
   */
  public function testCreateFactoryMethod(): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->method('get')
      ->willReturnCallback(function ($serviceId) {
        return match ($serviceId) {
          'menu.link_tree' => $this->menuLinkTree,
          'entity_type.manager' => $this->entityTypeManager,
          'config.factory' => $this->configFactory,
          'audit.component_builder' => $this->componentBuilder,
          default => NULL,
        };
      });

    $plugin_definition = [
      'id' => 'menu',
      'label' => 'Menu Architecture',
      'description' => 'Analyzes menu structure, depth, and identifies issues.',
      'menu_title' => 'Menu',
      'output_directory' => 'menu',
      'weight' => 3,
    ];

    $analyzer = MenuAnalyzer::create($container, [], 'menu', $plugin_definition);

    $this->assertInstanceOf(MenuAnalyzer::class, $analyzer);
  }

  /**
   * Tests buildMenuSummaryTable method.
   *
   * @covers ::buildMenuSummaryTable
   */
  public function testBuildMenuSummaryTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $menuData = [
      'main' => [
        'label' => 'Main Navigation',
        'total_items' => 10,
        'enabled_items' => 8,
        'disabled_items' => 2,
        'max_depth' => 3,
      ],
      'footer' => [
        'label' => 'Footer Menu',
        'total_items' => 5,
        'enabled_items' => 5,
        'disabled_items' => 0,
        'max_depth' => 1,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildMenuSummaryTable', [$menuData]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildMenuSummaryRow with error severity.
   *
   * @covers ::buildMenuSummaryRow
   */
  public function testBuildMenuSummaryRowWithErrorSeverity(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name_rendered');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return ['#type' => 'row', 'cells' => $cells, 'severity' => $severity];
      });

    // Menu with 0 enabled items and 5 total items (empty menu - error).
    $data = [
      'label' => 'Empty Menu',
      'total_items' => 5,
      'enabled_items' => 0,
      'disabled_items' => 5,
      'max_depth' => 2,
    ];

    $result = $this->invokeProtectedMethod('buildMenuSummaryRow', ['empty_menu', $data]);

    $this->assertIsArray($result);
    $this->assertEquals('error', $result['severity']);
  }

  /**
   * Tests buildMenuSummaryRow with warning severity.
   *
   * @covers ::buildMenuSummaryRow
   */
  public function testBuildMenuSummaryRowWithWarningSeverity(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('item_name_rendered');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return ['#type' => 'row', 'cells' => $cells, 'severity' => $severity];
      });

    // Menu with depth > 4 (warning).
    $data = [
      'label' => 'Deep Menu',
      'total_items' => 10,
      'enabled_items' => 10,
      'disabled_items' => 0,
      'max_depth' => 6,
    ];

    $result = $this->invokeProtectedMethod('buildMenuSummaryRow', ['deep_menu', $data]);

    $this->assertIsArray($result);
    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests buildMenuTreeSection with items.
   *
   * @covers ::buildMenuTreeSection
   * @covers ::buildMenuTreeRow
   */
  public function testBuildMenuTreeSectionWithItems(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      'label' => 'Main Menu',
      'items' => [
        ['title' => 'Home', 'url' => '/home', 'enabled' => TRUE, 'depth' => 0],
        ['title' => 'About', 'url' => '/about', 'enabled' => TRUE, 'depth' => 1],
        ['title' => 'Disabled Link', 'url' => '/disabled', 'enabled' => FALSE, 'depth' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildMenuTreeSection', ['main', $data]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildMenuTreeSection returns empty when no items.
   *
   * @covers ::buildMenuTreeSection
   */
  public function testBuildMenuTreeSectionEmptyItems(): void {
    $data = [
      'label' => 'Empty Menu',
      'items' => [],
    ];

    $result = $this->invokeProtectedMethod('buildMenuTreeSection', ['empty', $data]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests that menu link titles and URLs are HTML-escaped in tree cells.
   *
   * @covers ::buildMenuTreeRow
   */
  public function testBuildMenuTreeRowEscapesTitleAndUrl(): void {
    $captured = [];
    $this->componentBuilder->method('cell')->willReturnCallback(
      function ($content) use (&$captured) {
        $captured[] = $content;
        return ['#type' => 'cell'];
      }
    );
    $this->componentBuilder->method('row')->willReturn(['#type' => 'row']);

    $payload = '<img src="https://attacker.example/x.png">';
    $this->invokeProtectedMethod('buildMenuTreeRow', [
      ['title' => $payload, 'url' => $payload, 'enabled' => TRUE, 'depth' => 2],
    ]);

    // Title cell keeps the trusted indent and escapes the title.
    $this->assertStringContainsString('&lt;img', $captured[0]);
    $this->assertStringNotContainsString('<img', $captured[0]);
    $this->assertStringStartsWith('— ', $captured[0]);
    $this->assertStringContainsString('&lt;img', $captured[3]);
    $this->assertStringNotContainsString('<img', $captured[3]);
  }

  /**
   * Tests that a menu item title is stored as plain text in the message.
   *
   * The message is escaped when rendered and printed as is by Drush, so
   * the characters must not be stored as HTML entities.
   *
   * @covers ::buildExcessiveDepthIssue
   * @covers ::calculateDisabledScore
   */
  public function testMessageAndFactorArePlainText(): void {
    $title = 'Tom & "Jerry" <b>\'s';
    $result = $this->invokeProtectedMethod('buildExcessiveDepthIssue', [
      $title,
      'main',
      'R&D <menu>',
      5,
      3,
      '/my-item',
    ]);

    $this->assertSame('Menu item "Tom & "Jerry" <b>\'s" in R&D <menu> is at depth 5 (max recommended: 3)', $result['message']);

    $factor = $this->invokeProtectedMethod('calculateDisabledScore', [
      ['main' => ['total_items' => 4, 'disabled_items' => 1]],
    ]);
    $this->assertIsString($factor['description']);
    $this->assertSame('1 of 4 items are disabled', $factor['description']);
  }

}
