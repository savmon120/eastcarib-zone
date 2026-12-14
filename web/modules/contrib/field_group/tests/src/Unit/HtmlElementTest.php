<?php

namespace Drupal\Tests\field_group\Unit;

use Drupal\Core\Form\FormState;
use Drupal\Core\Template\Attribute;
use Drupal\field_group\Element\HtmlElement;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the field_group_html_element render element.
 *
 * @coversDefaultClass \Drupal\field_group\Element\HtmlElement
 * @group field_group
 */
class HtmlElementTest extends UnitTestCase {

  /**
   * Tests that elements without effect are not changed.
   *
   * @covers ::processHtmlElement
   */
  public function testWithoutEffect(): void {
    foreach ([[], ['#effect' => 'none']] as $element) {
      $element['#attributes'] = ['class' => ['existing']];
      $processed = HtmlElement::processHtmlElement($element, new FormState());
      $this->assertSame(['class' => ['existing']], $processed['#attributes']);
      $this->assertArrayNotHasKey('#attached', $processed);
    }
  }

  /**
   * Tests the collapsible effect with attribute objects and arrays.
   *
   * @covers ::processHtmlElement
   */
  public function testCollapsibleEffect(): void {
    $expected = [
      'field-group-html-element',
      'fieldgroup-collapsible',
      'effect-collapsible',
      'speed-fast',
    ];

    $element = [
      '#effect' => 'collapsible',
      '#speed' => 'fast',
      '#attributes' => new Attribute(['class' => ['existing']]),
    ];
    $processed = HtmlElement::processHtmlElement($element, new FormState());
    $this->assertSame(array_merge(['existing'], $expected), $processed['#attributes']['class']->value());
    $this->assertContains('field_group/formatter.html_element', $processed['#attached']['library']);
    $this->assertContains('field_group/core', $processed['#attached']['library']);

    $element = [
      '#effect' => 'collapsible',
      '#speed' => 'fast',
      '#attributes' => ['class' => ['existing']],
    ];
    $processed = HtmlElement::processHtmlElement($element, new FormState());
    $this->assertSame(array_merge(['existing'], $expected), $processed['#attributes']['class']);

    // Elements without attributes get the classes as well.
    $element = ['#effect' => 'collapsible'];
    $processed = HtmlElement::processHtmlElement($element, new FormState());
    $this->assertSame(array_slice($expected, 0, 3), $processed['#attributes']['class']);
  }

}
