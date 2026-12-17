<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\Core\Link;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\filter\Render\FilteredMarkup;
use Drupal\radix_starterkit_test\Form\ElementsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Renders the starterkit templates with the data core passes to them.
 *
 * The starterkit templates hand the variables of core's theme hooks to the
 * Radix components, so the component schemas have to accept them.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class StarterkitTemplateRenderTest extends RadixKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter', 'radix_starterkit_test'];

  /**
   * Tests the item list and table templates.
   */
  public function testDatasetTemplates(): void {
    $output = $this->renderBuild([
      '#theme' => 'item_list',
      '#title' => 'Item list',
      '#items' => ['One', 'Two'],
    ]);
    $this->assertStringContainsString('Item list', $output);
    $this->assertStringContainsString('<li>Two</li>', $output);

    $output = $this->renderBuild([
      '#theme' => 'item_list',
      '#items' => [],
      '#empty' => 'Empty list',
    ]);
    $this->assertStringContainsString('Empty list', $output);

    $output = $this->renderBuild([
      '#type' => 'table',
      '#caption' => 'Caption',
      '#header' => ['Name', ['data' => 'Value', 'class' => ['value']]],
      '#rows' => [
        ['One', '1'],
        ['data' => ['Two', '2'], 'class' => ['two']],
      ],
      '#footer' => [['Total', '3']],
      '#sticky' => TRUE,
    ]);
    $this->assertStringContainsString('data-component-id="radix:table"', $output);
    $this->assertStringContainsString('Caption', $output);
    $this->assertStringContainsString('Total', $output);

    $output = $this->renderBuild([
      '#type' => 'table',
      '#header' => ['Name'],
      '#rows' => [],
      '#empty' => 'Empty table',
    ]);
    $this->assertStringContainsString('Empty table', $output);
    // A sortable header with keys, like the one of the views table style.
    $output = $this->renderBuild([
      '#type' => 'table',
      '#header' => [
        'name' => ['data' => 'Name', 'field' => 'name', 'sort' => 'asc'],
        'value' => ['data' => 'Value', 'field' => 'value'],
      ],
      '#rows' => [['KeyedOne', '1']],
    ]);
    $this->assertStringContainsString('KeyedOne', $output);
  }

  /**
   * Tests the form templates.
   */
  public function testFormTemplates(): void {
    $form = $this->container->get('form_builder')->getForm(ElementsForm::class);
    $output = $this->renderBuild($form);
    $this->assertStringContainsString('form-control', $output);
    $this->assertStringContainsString('form-select', $output);
    $this->assertStringContainsString('form-check-input', $output);
    $this->assertStringContainsString('<fieldset', $output);
    $this->assertStringContainsString('<details', $output);
    $this->assertStringContainsString('value="Save"', $output);
  }

  /**
   * Tests the navigation and menu templates.
   */
  public function testNavigationTemplates(): void {
    $url = Url::fromRoute('<front>');

    $output = $this->renderBuild([
      '#theme' => 'breadcrumb',
      '#links' => [Link::fromTextAndUrl('Home', $url), Link::createFromRoute('Current', '<none>')],
    ]);
    $this->assertStringContainsString('breadcrumb', $output);
    $this->assertStringContainsString('Current', $output);

    $output = $this->renderBuild([
      '#theme' => 'links',
      '#heading' => ['text' => 'Links', 'level' => 'h2'],
      '#links' => [
        'one' => ['title' => 'One', 'url' => $url],
        'two' => ['title' => 'Two'],
      ],
    ]);
    $this->assertStringContainsString('One', $output);

    $output = $this->renderBuild([
      '#type' => 'dropbutton',
      '#links' => [
        'edit' => ['title' => 'Edit', 'url' => $url],
        'delete' => ['title' => 'Delete', 'url' => $url],
      ],
    ]);
    $this->assertStringContainsString('Delete', $output);

    $this->container->get('pager.manager')->createPager(100, 10);
    $output = $this->renderBuild(['#type' => 'pager']);
    $this->assertStringContainsString('pagination', $output);

    $items = [];
    foreach (['One', 'Two'] as $title) {
      $items[strtolower($title)] = [
        'title' => $title,
        'url' => $url,
        'attributes' => new Attribute(),
        // Expanded items with children, keyed like the menu tree builds them.
        'below' => [
          'child' => [
            'title' => 'Child' . $title,
            'url' => $url,
            'attributes' => new Attribute(),
            'below' => [],
            'in_active_trail' => FALSE,
            'is_expanded' => FALSE,
            'is_collapsed' => FALSE,
          ],
        ],
        'in_active_trail' => FALSE,
        'is_expanded' => TRUE,
        'is_collapsed' => FALSE,
      ];
    }
    foreach (['menu', 'menu__main', 'menu__account'] as $hook) {
      $output = $this->renderBuild([
        '#theme' => $hook,
        '#menu_name' => 'main',
        '#items' => $items,
      ]);
      $this->assertStringContainsString('ChildTwo', $output, $hook);
    }

    $output = $this->renderBuild([
      '#theme' => 'menu_local_tasks',
      '#primary' => [
        [
          '#theme' => 'menu_local_task',
          '#link' => ['title' => 'View', 'url' => $url],
          '#active' => TRUE,
        ],
        [
          '#theme' => 'menu_local_task',
          '#link' => ['title' => 'Edit', 'url' => $url],
        ],
      ],
      '#secondary' => [],
    ]);
    $this->assertStringContainsString('Edit', $output);

    $output = $this->renderBuild([
      '#theme' => 'menu_local_action',
      '#link' => ['title' => 'Add', 'url' => $url],
    ]);
    $this->assertStringContainsString('Add', $output);
  }

  /**
   * Tests the remaining templates that don't need entities.
   */
  public function testMiscTemplates(): void {
    $this->container->get('messenger')->addStatus('Status message');
    $this->container->get('messenger')->addError('Error message');
    $output = $this->renderBuild(['#type' => 'status_messages']);
    $this->assertStringContainsString('alert', $output);
    $this->assertStringContainsString('Error message', $output);

    $output = $this->renderBuild([
      '#theme' => 'progress_bar',
      '#label' => 'Progress',
      '#percent' => 50,
      '#message' => 'Half done',
    ]);
    $this->assertStringContainsString('progress', $output);

    $output = $this->renderBuild([
      '#type' => 'page_title',
      '#title' => 'Page title',
    ]);
    $this->assertStringContainsString('Page title', $output);

    $output = $this->renderBuild([
      '#theme' => 'image',
      '#uri' => 'core/misc/druplicon.png',
      '#alt' => 'Druplicon',
    ]);
    $this->assertStringContainsString('<img', $output);

    $output = $this->renderBuild([
      '#theme' => 'time',
      '#attributes' => ['datetime' => '2026-01-01'],
      '#text' => 'New year',
    ]);
    $this->assertStringContainsString('New year', $output);

    $output = $this->renderBuild([
      '#theme' => 'filter_caption',
      '#node' => FilteredMarkup::create('<img src="test.png" alt="">'),
      '#tag' => 'img',
      '#caption' => 'Caption',
    ]);
    $this->assertStringContainsString('Caption', $output);

    $output = $this->renderBuild([
      '#type' => 'container',
      'content' => ['#markup' => 'Container content'],
    ]);
    $this->assertStringContainsString('Container content', $output);

    $output = $this->renderBuild([
      '#theme_wrappers' => ['region'],
      '#region' => 'content',
      'content' => ['#markup' => 'Region content'],
    ]);
    $this->assertStringContainsString('Region content', $output);
  }

}
