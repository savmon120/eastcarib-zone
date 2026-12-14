<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field_group\FormatterHelper;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Tests field groups on entity forms.
 *
 * @group field_group
 */
class EntityFormRenderTest extends FieldGroupKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpCurrentUser([], ['administer entity_test content']);
  }

  /**
   * Builds and renders the default form of a new test entity.
   *
   * @return array
   *   The form array.
   */
  protected function buildAndRenderForm(): array {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('entity_test')
      ->create(['name' => 'Test entity']);
    $form = $this->container->get('entity.form_builder')->getForm($entity);
    $this->render($form);
    return $form;
  }

  /**
   * Tests that fields are placed in the groups of the form.
   */
  public function testFormGroups(): void {
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_fieldset',
      'label' => 'Fieldset group',
      'weight' => 10,
      'children' => ['field_test_1', 'group_details'],
      'format_type' => 'fieldset',
      'format_settings' => ['id' => 'form-fieldset', 'classes' => 'form-fieldset-class'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_details',
      'label' => 'Details group',
      'parent' => 'group_fieldset',
      'weight' => 1,
      'children' => ['field_test_2'],
      'format_type' => 'details',
      'format_settings' => ['id' => 'form-details', 'open' => FALSE],
    ]);
    $form = $this->buildAndRenderForm();

    // The groups and their children reference their parents.
    $this->assertSame('group_fieldset', $form['field_test_1']['#group']);
    $this->assertSame('group_details', $form['field_test_2']['#group']);
    $this->assertSame('group_fieldset', $form['group_details']['#group']);
    $this->assertSame(10, $form['group_fieldset']['#weight']);
    $this->assertArrayHasKey('details', $form['group_details']['#attached']['drupalSettings']['field_group']);

    // The groups are identifiable, e.g. for themes and alter hooks.
    foreach (['group_fieldset', 'group_details'] as $group_name) {
      $this->assertSame($group_name, $form[$group_name]['#group_name']);
      $this->assertSame('entity_test', $form[$group_name]['#entity_type']);
      $this->assertSame('entity_test', $form[$group_name]['#bundle']);
      $this->assertEmpty($form[$group_name]['#show_empty_fields']);
    }

    // The rendered form nests the groups and fields.
    $this->assertCount(1, $this->cssSelect('fieldset#form-fieldset.form-fieldset-class.required-fields'));
    $this->assertCount(1, $this->cssSelect('fieldset#form-fieldset input[name="field_test_1[0][value]"]'));
    $this->assertCount(1, $this->cssSelect('fieldset#form-fieldset details#form-details input[name="field_test_2[0][value]"]'));
    $this->assertCount(0, $this->cssSelect('fieldset#form-fieldset input[name="field_test_3[0][value]"]'));
    $this->assertCount(1, $this->cssSelect('input[name="field_test_3[0][value]"]'));
    $this->assertNull($this->cssSelect('details#form-details')[0]['open']);
  }

  /**
   * Tests that empty groups are hidden on forms.
   */
  public function testEmptyFormGroups(): void {
    // A group with a field that isn't on the form.
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_empty',
      'label' => 'Empty group',
      'children' => ['field_test_1'],
      'format_type' => 'fieldset',
      'format_settings' => ['id' => 'empty-group'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_show_empty',
      'label' => 'Show empty group',
      'children' => ['field_test_1'],
      'format_type' => 'details',
      'format_settings' => ['id' => 'show-empty-group', 'show_empty_fields' => TRUE],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_show_empty_fieldset',
      'label' => 'Show empty fieldset',
      'children' => ['field_test_1'],
      'format_type' => 'fieldset',
      'format_settings' => ['id' => 'show-empty-fieldset', 'show_empty_fields' => TRUE],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_filled',
      'label' => 'Filled group',
      'children' => ['field_test_2'],
      'format_type' => 'fieldset',
      'format_settings' => ['id' => 'filled-group'],
    ]);
    EntityFormDisplay::load('entity_test.entity_test.default')
      ->removeComponent('field_test_1')
      ->save();
    $form = $this->buildAndRenderForm();

    $this->assertFalse($form['group_empty']['#access']);
    $this->assertCount(0, $this->cssSelect('#empty-group'));
    $this->assertCount(1, $this->cssSelect('#show-empty-group'));
    $this->assertCount(1, $this->cssSelect('#show-empty-fieldset'));
    $this->assertCount(1, $this->cssSelect('#filled-group input[name="field_test_2[0][value]"]'));
  }

  /**
   * Tests that groups of other form modes are not added to the form.
   */
  public function testFormModeWithoutGroups(): void {
    $this->createGroup('entity_test', 'entity_test', 'form', 'compact', [
      'group_name' => 'group_other_mode',
      'label' => 'Other mode',
      'children' => ['field_test_1'],
      'format_type' => 'fieldset',
      'format_settings' => ['id' => 'other-mode'],
    ]);
    $form = $this->buildAndRenderForm();

    $this->assertSame([], $form['#fieldgroups']);
    $this->assertArrayNotHasKey('group_other_mode', $form);
    $this->assertCount(0, $this->cssSelect('#other-mode'));
  }

  /**
   * Tests that closed groups are opened when they contain errors.
   */
  public function testGroupsWithErrorsAreOpened(): void {
    $element = [
      '#fieldgroups' => [
        'group_closed_error' => (object) [
          'group_name' => 'group_closed_error',
          'children' => ['field_error'],
        ],
        'group_closed_nested_error' => (object) [
          'group_name' => 'group_closed_nested_error',
          'children' => ['field_nested_error'],
        ],
        'group_closed_valid' => (object) [
          'group_name' => 'group_closed_valid',
          'children' => ['field_valid', 'field_missing'],
        ],
      ],
      'group_closed_error' => ['#open' => FALSE],
      'group_closed_nested_error' => ['#open' => FALSE],
      'group_closed_valid' => ['#open' => FALSE],
      'field_error' => ['#errors' => 'Error'],
      'field_nested_error' => [
        'widget' => [
          0 => ['value' => ['#errors' => 'Error']],
        ],
      ],
      'field_valid' => ['widget' => []],
    ];
    $element = FormatterHelper::formGroupPreRender($element);

    $this->assertTrue($element['group_closed_error']['#open']);
    $this->assertTrue($element['group_closed_nested_error']['#open']);
    $this->assertFalse($element['group_closed_valid']['#open']);
  }

  /**
   * Tests that the groups are only processed once.
   */
  public function testFormProcessRunsOnce(): void {
    $element = [
      '#field_group_form_process' => TRUE,
      '#fieldgroups' => ['group_test' => (object) ['group_name' => 'group_test']],
    ];
    $this->assertSame($element, FormatterHelper::formProcess($element));

    $element = ['#fieldgroups' => []];
    $processed = FormatterHelper::formProcess($element);
    $this->assertTrue($processed['#field_group_form_process']);
  }

}
