<?php

namespace Drupal\Tests\field_group\Kernel;

/**
 * Tests the accordion formatters of the field_group_accordion module.
 *
 * The jQuery UI accordion library is only needed in the browser, so its
 * module is not required to test the markup.
 *
 * @group field_group
 */
class AccordionRenderTest extends FieldGroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field_group_accordion',
    'field_group_kernel_test',
  ];

  /**
   * Tests rendering an accordion with accordion items.
   */
  public function testAccordion(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_accordion',
      'label' => 'Accordion',
      'children' => ['group_item_1', 'group_item_2'],
      'format_type' => 'accordion',
      'format_settings' => [
        'id' => 'accordion-id',
        'classes' => 'accordion-class',
        'effect' => 'bounceslide',
      ],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_item_1',
      'label' => 'First item',
      'parent' => 'group_accordion',
      'weight' => 1,
      'children' => ['field_test_1'],
      'format_type' => 'accordion_item',
      'format_settings' => [
        'formatter' => 'open',
        'classes' => 'item-one',
      ],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_item_2',
      'label' => '<em>Second</em> item',
      'parent' => 'group_accordion',
      'weight' => 2,
      'children' => ['field_test_2'],
      'format_type' => 'accordion_item',
      'format_settings' => [
        'formatter' => 'closed',
        'classes' => 'item-two',
        'id' => 'item-two-id',
        'description' => 'Second item description',
        'label_as_html' => TRUE,
      ],
    ]);
    $this->renderEntity($this->createTestEntity());

    $accordion = $this->cssSelect('div#accordion-id.accordion-class.field-group-accordion-wrapper.effect-bounceslide');
    $this->assertCount(1, $accordion);
    $this->assertStringNotContainsString('field_test_3 value', $accordion[0]->asXML());

    // The first item is open.
    $first_label = $this->cssSelect('#accordion-id h3.field-group-format-toggler.accordion-item.field-group-accordion-active');
    $this->assertCount(1, $first_label);
    $this->assertSame('First item', trim((string) $first_label[0]->a));
    $first = $this->cssSelect('#accordion-id div.field-group-format-wrapper.item-one');
    $this->assertCount(1, $first);
    $this->assertStringContainsString('field_test_1 value', $first[0]->asXML());

    // The second item is closed and allows HTML in its label.
    $this->assertCount(2, $this->cssSelect('#accordion-id h3.accordion-item'));
    $this->assertCount(1, $this->cssSelect('#accordion-id h3.accordion-item a em'));
    $second = $this->cssSelect('#accordion-id div.field-group-format-wrapper.item-two');
    $this->assertCount(1, $second);
    $this->assertStringContainsString('field_test_2 value', $second[0]->asXML());
    $description = $this->cssSelect('#item-two-id > div.description');
    $this->assertCount(1, $description);
    $this->assertSame('Second item description', trim((string) $description[0]));
  }

  /**
   * Tests the accordion formatter settings.
   */
  public function testSettings(): void {
    $manager = $this->container->get('plugin.manager.field_group.formatters');
    $this->assertSame('none', $manager->getDefaultSettings('accordion', 'view')['effect']);
    $this->assertSame('closed', $manager->getDefaultSettings('accordion_item', 'view')['formatter']);
    $this->assertArrayHasKey('required_fields', $manager->getDefaultSettings('accordion_item', 'form'));
    $this->assertArrayNotHasKey('required_fields', $manager->getDefaultSettings('accordion_item', 'view'));
  }

}
