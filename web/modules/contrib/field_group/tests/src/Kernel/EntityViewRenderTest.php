<?php

namespace Drupal\Tests\field_group\Kernel;

/**
 * Tests rendering field groups on entity displays.
 *
 * @group field_group
 */
class EntityViewRenderTest extends FieldGroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field_group_kernel_test',
  ];

  /**
   * Tests the fieldset formatter.
   */
  public function testFieldset(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_fieldset',
      'label' => 'Fieldset label',
      'children' => ['field_test_1'],
      'format_type' => 'fieldset',
      'format_settings' => [
        'id' => 'fieldset-id',
        'classes' => 'class-one class-two',
        'description' => 'Fieldset description',
      ],
    ]);
    $this->renderEntity($this->createTestEntity());

    $fieldset = $this->cssSelect('fieldset#fieldset-id.class-one.class-two');
    $this->assertCount(1, $fieldset);
    $this->assertStringContainsString('Fieldset label', (string) $fieldset[0]->legend->asXML());
    $this->assertStringContainsString('Fieldset description', $fieldset[0]->asXML());
    $this->assertStringContainsString('field_test_1 value', $fieldset[0]->asXML());
    // Fields that aren't children of the group are rendered outside of it.
    $this->assertStringNotContainsString('field_test_2 value', $fieldset[0]->asXML());
    $this->assertText('field_test_2 value');
  }

  /**
   * Tests the details formatter.
   */
  public function testDetails(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_open',
      'label' => 'Open details',
      'children' => ['field_test_1'],
      'format_type' => 'details',
      'format_settings' => [
        'id' => 'details-open',
        'classes' => 'details-class',
        'open' => TRUE,
        'description' => 'Details description',
      ],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_closed',
      'label' => 'Closed details',
      'children' => ['field_test_2'],
      'format_type' => 'details',
      'format_settings' => [
        'id' => 'details-closed',
        'open' => FALSE,
      ],
    ]);
    $this->renderEntity($this->createTestEntity());

    $open = $this->cssSelect('details#details-open.details-class');
    $this->assertCount(1, $open);
    $this->assertSame('open', (string) $open[0]['open']);
    $this->assertStringContainsString('Open details', (string) $open[0]->summary->asXML());
    $this->assertStringContainsString('Details description', $open[0]->asXML());
    $this->assertStringContainsString('field_test_1 value', $open[0]->asXML());

    $closed = $this->cssSelect('details#details-closed');
    $this->assertCount(1, $closed);
    $this->assertNull($closed[0]['open']);
    $this->assertStringContainsString('field_test_2 value', $closed[0]->asXML());
  }

  /**
   * Tests the HTML element formatter.
   */
  public function testHtmlElement(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_html',
      'label' => 'HTML element label',
      'children' => ['field_test_1', 'field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => [
        'element' => 'section',
        'show_label' => TRUE,
        'label_element' => 'h4',
        'label_element_classes' => 'label-class',
        'attributes' => 'data-test="value" class="attribute-class"',
        'classes' => 'extra-class',
        'id' => 'html-element-id',
        'effect' => 'collapsible',
        'speed' => 'slow',
      ],
    ]);
    $this->renderEntity($this->createTestEntity());

    $section = $this->cssSelect('section#html-element-id');
    $this->assertCount(1, $section);
    $this->assertSame('value', (string) $section[0]['data-test']);
    $classes = explode(' ', (string) $section[0]['class']);
    $expected_classes = [
      'extra-class',
      'attribute-class',
      'field-group-html-element',
      'fieldgroup-collapsible',
      'effect-collapsible',
      'speed-slow',
    ];
    foreach ($expected_classes as $class) {
      $this->assertContains($class, $classes);
    }

    // The label is rendered with its own element and the toggler class.
    $label = $this->cssSelect('section#html-element-id > h4.label-class.field-group-toggler');
    $this->assertCount(1, $label);
    $this->assertSame('HTML element label', trim((string) $label[0]));

    // The children are wrapped for the collapsible effect.
    $wrapper = $this->cssSelect('section#html-element-id > div.field-group-wrapper');
    $this->assertCount(1, $wrapper);
    $this->assertStringContainsString('field_test_1 value', $wrapper[0]->asXML());
    $this->assertStringContainsString('field_test_2 value', $wrapper[0]->asXML());
  }

  /**
   * Tests the HTML element formatter with its default settings.
   */
  public function testHtmlElementDefaults(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_html',
      'label' => 'Hidden label',
      'children' => ['field_test_1'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'default-element'],
    ]);
    $this->renderEntity($this->createTestEntity());

    $div = $this->cssSelect('div.default-element');
    $this->assertCount(1, $div);
    $this->assertStringContainsString('field_test_1 value', $div[0]->asXML());
    $this->assertCount(0, $this->cssSelect('div.default-element > h3'));
    $this->assertCount(0, $this->cssSelect('div.default-element > div.field-group-wrapper'));
    $this->assertNoText('Hidden label');
  }

  /**
   * Tests that invalid tag names of the HTML element are not used.
   */
  public function testHtmlElementInvalidTagNames(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_invalid',
      'label' => 'Invalid tag names',
      'children' => ['field_test_1'],
      'format_type' => 'html_element',
      'format_settings' => [
        'element' => 'section data-invalid="1"',
        'show_label' => TRUE,
        'label_element' => 'h2 class',
        'classes' => 'invalid-tags',
      ],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_empty_tags',
      'label' => 'Empty tag names',
      'children' => ['field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => [
        'element' => '',
        'show_label' => TRUE,
        'label_element' => '',
        'classes' => 'empty-tags',
      ],
    ]);
    $output = $this->renderEntity($this->createTestEntity());

    $this->assertStringNotContainsString('data-invalid', $output);
    $this->assertCount(1, $this->cssSelect('div.invalid-tags > h3'));
    $this->assertSame('Invalid tag names', trim((string) $this->cssSelect('div.invalid-tags > h3')[0]));
    $this->assertCount(1, $this->cssSelect('div.empty-tags > h3'));
    $this->assertStringContainsString('field_test_2 value', $this->cssSelect('div.empty-tags')[0]->asXML());
  }

  /**
   * Tests that the classes of the tabs wrapper are escaped.
   */
  public function testTabsWrapperClasses(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_tab',
      'label' => 'Tab',
      'parent' => 'group_tabs',
      'children' => ['field_test_1'],
      'format_type' => 'tab',
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_tabs',
      'label' => 'Tabs',
      'children' => ['group_tab'],
      'format_type' => 'tabs',
      'format_settings' => ['classes' => 'tabs-class" data-invalid="1'],
    ]);
    $output = $this->renderEntity($this->createTestEntity());

    $wrapper = $this->cssSelect('div.field-group-tabs-wrapper');
    $this->assertCount(1, $wrapper);
    $this->assertNull($wrapper[0]['data-invalid']);
    $this->assertStringContainsString('tabs-class&quot;', $output);
    $this->assertStringContainsString('field_test_1 value', $wrapper[0]->asXML());
  }

  /**
   * Tests the tabs and tab formatters.
   */
  public function testTabs(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_tab_1',
      'label' => 'First tab',
      'parent' => 'group_tabs',
      'weight' => 1,
      'children' => ['field_test_1'],
      'format_type' => 'tab',
      'format_settings' => [
        'classes' => 'tab-one',
        'formatter' => 'open',
      ],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_tab_2',
      'label' => 'Second tab',
      'parent' => 'group_tabs',
      'weight' => 2,
      'children' => ['field_test_2'],
      'format_type' => 'tab',
      'format_settings' => [
        'classes' => 'tab-two',
        'id' => 'second-tab',
        'description' => 'Second tab description',
      ],
    ]);
    $tabs = $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_tabs',
      'label' => 'Tabs',
      'children' => ['group_tab_1', 'group_tab_2'],
      'format_type' => 'tabs',
      'format_settings' => [
        'direction' => 'vertical',
        'classes' => 'tabs-wrapper',
      ],
    ]);
    $entity = $this->createTestEntity();
    $this->renderEntity($entity);

    $this->assertCount(1, $this->cssSelect('div.tabs-wrapper.field-group-tabs-wrapper [data-vertical-tabs-panes]'));
    $this->assertCount(1, $this->cssSelect('div.tabs-wrapper details#edit-group-tab-1.tab-one'));
    $second = $this->cssSelect('div.tabs-wrapper details#second-tab.tab-two');
    $this->assertCount(1, $second);
    $this->assertStringContainsString('Second tab description', $second[0]->asXML());
    $this->assertStringContainsString('field_test_2 value', $second[0]->asXML());
    $first = $this->cssSelect('details#edit-group-tab-1');
    $this->assertStringContainsString('field_test_1 value', $first[0]->asXML());
    $this->assertSame('open', (string) $first[0]['open']);

    // Switch to horizontal tabs.
    $tabs->format_settings['direction'] = 'horizontal';
    field_group_group_save($tabs);
    $this->renderEntity($entity);

    $this->assertCount(0, $this->cssSelect('[data-vertical-tabs-panes]'));
    $this->assertCount(1, $this->cssSelect('div.tabs-wrapper [data-horizontal-tabs-panes]'));
    // IDs are unique per request, so the second rendering adds a suffix.
    $this->assertCount(1, $this->cssSelect('[data-horizontal-tabs-panes] details[id^="edit-group-tab-1"].tab-one'));
    $this->assertCount(1, $this->cssSelect('[data-horizontal-tabs-panes] details[id^="second-tab"].tab-two'));
  }

  /**
   * Tests nested groups.
   */
  public function testNestedGroups(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_outer',
      'label' => 'Outer',
      'children' => ['group_inner', 'field_test_1'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'outer'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_inner',
      'label' => 'Inner',
      'parent' => 'group_outer',
      'children' => ['field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'inner'],
    ]);
    $this->renderEntity($this->createTestEntity());

    $inner = $this->cssSelect('div.outer > div.inner');
    $this->assertCount(1, $inner);
    $this->assertStringContainsString('field_test_2 value', $inner[0]->asXML());
    $this->assertStringNotContainsString('field_test_1 value', $inner[0]->asXML());
    $outer = $this->cssSelect('div.outer');
    $this->assertStringContainsString('field_test_1 value', $outer[0]->asXML());
    $this->assertStringNotContainsString('field_test_3 value', $outer[0]->asXML());
    $this->assertText('field_test_3 value');
  }

  /**
   * Tests that empty groups are removed unless configured otherwise.
   */
  public function testEmptyGroups(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_empty',
      'label' => 'Empty',
      'children' => ['field_test_1'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'empty-group'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_show_empty',
      'label' => 'Show empty',
      'children' => ['field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => [
        'classes' => 'show-empty-group',
        'show_empty_fields' => TRUE,
      ],
    ]);
    // A group without any children.
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_no_children',
      'label' => 'No children',
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'no-children-group'],
    ]);
    // A group that only contains an empty group.
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_parent_of_empty',
      'label' => 'Parent of empty',
      'children' => ['group_nested_empty'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'parent-of-empty-group'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_nested_empty',
      'label' => 'Nested empty',
      'parent' => 'group_parent_of_empty',
      'children' => ['field_test_3'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'nested-empty-group'],
    ]);

    $this->renderEntity($this->createTestEntity([
      'field_test_1' => NULL,
      'field_test_2' => NULL,
      'field_test_3' => NULL,
    ]));

    $this->assertCount(0, $this->cssSelect('.empty-group'));
    $this->assertCount(1, $this->cssSelect('.show-empty-group'));
    $this->assertCount(0, $this->cssSelect('.no-children-group'));
    $this->assertCount(0, $this->cssSelect('.parent-of-empty-group'));
    $this->assertCount(0, $this->cssSelect('.nested-empty-group'));
  }

  /**
   * Tests that disabled groups are not rendered, but their fields are.
   */
  public function testDisabledGroup(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_disabled',
      'label' => 'Disabled',
      'children' => ['field_test_1'],
      'region' => 'hidden',
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'disabled-group'],
    ]);
    $this->renderEntity($this->createTestEntity());

    $this->assertCount(0, $this->cssSelect('.disabled-group'));
    $this->assertText('field_test_2 value');
  }

  /**
   * Tests that labels are escaped unless HTML is allowed.
   */
  public function testLabelEscaping(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_plain',
      'label' => '<em>Plain</em> label',
      'children' => ['field_test_1'],
      'format_type' => 'details',
      'format_settings' => ['id' => 'plain', 'label_as_html' => FALSE],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_html',
      'label' => '<em>HTML</em> label<script>alert("label")</script>',
      'children' => ['field_test_2'],
      'format_type' => 'details',
      'format_settings' => ['id' => 'html', 'label_as_html' => TRUE],
    ]);
    $output = $this->renderEntity($this->createTestEntity());

    $this->assertStringContainsString('&lt;em&gt;Plain&lt;/em&gt; label', $output);
    $this->assertCount(1, $this->cssSelect('details#html > summary em'));
    $this->assertStringNotContainsString('<script>', $output);
  }

  /**
   * Tests that pre render alter hooks and third-party formatters are used.
   */
  public function testPreRenderAlterAndCustomFormatter(): void {
    $this->container->get('state')->set('field_group_kernel_test.alter_pre_render', TRUE);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_custom',
      'label' => 'Custom',
      'children' => ['field_test_1'],
      'format_type' => 'field_group_view_only_test',
    ]);
    $this->renderEntity($this->createTestEntity());

    $group = $this->cssSelect('div.view-only-test-formatter');
    $this->assertCount(1, $group);
    $this->assertSame('group_custom', (string) $group[0]['data-field-group-altered']);
    $this->assertStringContainsString('field_test_1 value', $group[0]->asXML());
  }

}
