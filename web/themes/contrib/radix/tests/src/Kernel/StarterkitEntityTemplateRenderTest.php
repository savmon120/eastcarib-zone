<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\block\Entity\Block;
use Drupal\Core\Block\MainContentBlockPluginInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Renders the starterkit templates for entities, blocks, pages and views.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class StarterkitEntityTemplateRenderTest extends RadixKernelTestBase {

  use UserCreationTrait;

  /**
   * The current user.
   */
  private UserInterface $user;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'block',
    'link',
    'menu_link_content',
    'views',
    'radix_starterkit_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'user']);
    $this->user = $this->setUpCurrentUser([], ['access content', 'access user profiles']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'body',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'field_name' => 'body',
      'bundle' => 'article',
      'label' => 'Body',
    ])->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'article')
      ->setComponent('body', ['type' => 'text_default', 'label' => 'above'])
      ->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
  }

  /**
   * Renders an entity in a view mode.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $view_mode
   *   The view mode.
   *
   * @return string
   *   The rendered HTML.
   */
  private function renderEntity(string $entity_type_id, EntityInterface $entity, string $view_mode = 'full'): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder($entity_type_id)
      ->view($entity, $view_mode);
    return $this->renderBuild($build);
  }

  /**
   * Tests the node, field, user and taxonomy term templates.
   */
  public function testEntityTemplates(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Node title',
      'body' => ['value' => 'Node body', 'format' => 'plain_text'],
      'uid' => $this->user->id(),
    ]);
    $node->save();
    foreach (['full', 'teaser'] as $view_mode) {
      $output = $this->renderEntity('node', $node, $view_mode);
      $this->assertStringContainsString('data-component-id="radix:node"', $output, $view_mode);
      $this->assertStringContainsString('Node body', $output, $view_mode);
    }

    $output = $this->renderEntity('user', $this->user);
    $this->assertStringContainsString('data-component-id="radix:user"', $output);

    $term = Term::create(['vid' => 'tags', 'name' => 'Term name']);
    $term->save();
    $output = $this->renderEntity('taxonomy_term', $term);
    $this->assertStringContainsString('data-component-id="radix:taxonomy"', $output);
  }

  /**
   * Tests the block templates.
   */
  public function testBlockTemplates(): void {
    MenuLinkContent::create([
      'title' => 'Menu link',
      'link' => ['uri' => 'internal:/'],
      'menu_name' => 'main',
    ])->save();
    $plugins = [
      'system_branding_block',
      'system_main_block',
      'system_menu_block:main',
      'system_powered_by_block',
    ];
    foreach ($plugins as $plugin_id) {
      $block = Block::create([
        'id' => strtr($plugin_id, [':' => '_']),
        'theme' => 'radix',
        'region' => 'content',
        'plugin' => $plugin_id,
        'settings' => ['label' => 'Block title', 'label_display' => 'visible'],
      ]);
      $block->save();
      $plugin = $block->getPlugin();
      if ($plugin instanceof MainContentBlockPluginInterface) {
        $plugin->setMainContent(['#markup' => 'Main content']);
      }
      $output = $this->renderEntity('block', $block);
      $this->assertStringContainsString('data-component-id="radix:block"', $output, $plugin_id);
    }
  }

  /**
   * Tests the page and html templates.
   */
  public function testPageTemplates(): void {
    $output = $this->renderBuild([
      '#type' => 'html',
      'page' => [
        '#type' => 'page',
        '#title' => 'Page title',
        'content' => [
          '#region' => 'content',
          '#theme_wrappers' => ['region'],
          'main' => ['#markup' => 'Page content'],
        ],
      ],
    ]);
    $this->assertStringContainsString('data-component-id="radix:page"', $output);
    $this->assertStringContainsString('Page content', $output);
  }

  /**
   * Tests the views templates.
   */
  public function testViewsTemplates(): void {
    foreach (['First', 'Second'] as $title) {
      Node::create(['type' => 'article', 'title' => $title, 'status' => 1])->save();
    }
    View::create([
      'id' => 'radix_test_content',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => [
            'title' => 'Content',
            'fields' => [
              'title' => [
                'id' => 'title',
                'table' => 'node_field_data',
                'field' => 'title',
                'entity_type' => 'node',
                'entity_field' => 'title',
                'plugin_id' => 'field',
                'label' => 'Title',
              ],
            ],
          ],
        ],
      ],
    ])->save();
    $styles = [
      'default' => 'class="views-row"',
      'grid' => 'views-view--grid',
      'table' => '<table',
    ];
    foreach ($styles as $style => $marker) {
      $view = Views::getView('radix_test_content');
      $view->setDisplay('default');
      $view->display_handler->setOption('style', ['type' => $style, 'options' => []]);
      $view->display_handler->setOption('row', ['type' => 'fields', 'options' => []]);
      $view->display_handler->setOption('pager', ['type' => 'mini', 'options' => ['items_per_page' => 1]]);
      $preview = $view->preview();
      $output = $this->renderBuild($preview);
      $this->assertStringContainsString('data-component-id="radix:views-view"', $output, $style);
      $this->assertStringContainsString($marker, $output, $style);
      $this->assertStringContainsString('data-component-id="radix:pagination"', $output, $style);
    }
  }

}
