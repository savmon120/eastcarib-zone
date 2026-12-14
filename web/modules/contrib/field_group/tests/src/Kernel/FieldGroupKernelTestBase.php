<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityFormMode;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\field_group\Functional\FieldGroupTestTrait;

/**
 * Base class for Field Group kernel tests.
 */
abstract class FieldGroupKernelTestBase extends KernelTestBase {

  use FieldGroupTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'entity_test',
    'field_group',
  ];

  /**
   * The names of the test fields.
   *
   * @var string[]
   */
  protected array $fieldNames = ['field_test_1', 'field_test_2', 'field_test_3'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'field']);

    // Additional modes to test groups on non-default displays.
    EntityViewMode::create([
      'id' => 'entity_test.full',
      'label' => 'Full',
      'targetEntityType' => 'entity_test',
    ])->save();
    EntityFormMode::create([
      'id' => 'entity_test.compact',
      'label' => 'Compact',
      'targetEntityType' => 'entity_test',
    ])->save();

    $view_display = EntityViewDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $form_display = EntityFormDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ]);

    foreach ($this->fieldNames as $weight => $field_name) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'entity_test',
        'type' => 'string',
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'entity_test',
        'bundle' => 'entity_test',
        'label' => $field_name,
      ])->save();

      $view_display->setComponent($field_name, [
        'type' => 'string',
        'label' => 'hidden',
        'weight' => $weight,
      ]);
      $form_display->setComponent($field_name, [
        'type' => 'string_textfield',
        'weight' => $weight,
      ]);
    }

    $view_display->save();
    $form_display->save();
  }

  /**
   * Creates a test entity with values for the given fields.
   *
   * @param array $values
   *   Field values keyed by field name. Fields not given get a default value.
   *
   * @return \Drupal\entity_test\Entity\EntityTest
   *   The saved entity.
   */
  protected function createTestEntity(array $values = []): EntityTest {
    foreach ($this->fieldNames as $field_name) {
      $values += [$field_name => $field_name . ' value'];
    }
    $entity = EntityTest::create($values + ['name' => 'Test entity']);
    $entity->save();
    return $entity;
  }

  /**
   * Renders the default view of an entity and sets it as raw content.
   *
   * @param \Drupal\entity_test\Entity\EntityTest $entity
   *   The entity to render.
   *
   * @return string
   *   The rendered markup.
   */
  protected function renderEntity(EntityTest $entity): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('entity_test')
      ->view($entity, 'default');
    // Render without the HTML page, so that the attached libraries are not
    // resolved.
    $output = (string) $this->container->get('renderer')->renderRoot($build);
    $this->setRawContent($output);
    return $output;
  }

}
