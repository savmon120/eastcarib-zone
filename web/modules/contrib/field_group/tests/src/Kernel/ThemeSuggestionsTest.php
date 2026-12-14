<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the theme suggestions for field group elements.
 *
 * @group field_group
 */
class ThemeSuggestionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'field', 'field_group'];

  /**
   * Tests the theme suggestions of a group with all properties.
   */
  public function testSuggestions(): void {
    $suggestions = [];
    $variables = [
      'element' => [
        '#group_name' => 'group_main',
        '#entity_type' => 'node',
        '#bundle' => 'article',
        '#wrapper_element' => 'section',
      ],
    ];
    field_group_theme_suggestions_alter($suggestions, $variables, 'field_group_html_element');

    $this->assertSame([
      'field_group_html_element__section',
      'field_group_html_element__node',
      'field_group_html_element__article',
      'field_group_html_element__group_main',
      'field_group_html_element__node__section',
      'field_group_html_element__node__article',
      'field_group_html_element__node__group_main',
      'field_group_html_element__node__article__section',
      'field_group_html_element__node__article__group_main',
    ], $suggestions);
  }

  /**
   * Tests the theme suggestions of a group without wrapper element.
   */
  public function testSuggestionsWithoutWrapper(): void {
    $suggestions = ['existing'];
    $variables = [
      'element' => [
        '#group_name' => 'group_tabs',
        '#entity_type' => 'user',
        '#bundle' => 'user',
      ],
    ];
    field_group_theme_suggestions_alter($suggestions, $variables, 'horizontal_tabs');

    $this->assertSame([
      'existing',
      'horizontal_tabs__user',
      'horizontal_tabs__user',
      'horizontal_tabs__group_tabs',
      'horizontal_tabs__user__user',
      'horizontal_tabs__user__group_tabs',
      'horizontal_tabs__user__user__group_tabs',
    ], $suggestions);
  }

  /**
   * Tests that elements without group information get no suggestions.
   */
  public function testNoSuggestions(): void {
    $suggestions = [];
    $variables = ['element' => []];
    foreach (['horizontal_tabs', 'field_group_accordion', 'field_group_accordion_item', 'field_group_html_element'] as $hook) {
      field_group_theme_suggestions_alter($suggestions, $variables, $hook);
    }
    $this->assertSame([], $suggestions);

    // Other theme hooks are not changed.
    $variables = ['element' => ['#group_name' => 'group_main', '#entity_type' => 'node']];
    field_group_theme_suggestions_alter($suggestions, $variables, 'details');
    $this->assertSame([], $suggestions);
  }

}
