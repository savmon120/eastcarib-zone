<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media_library\Form\FileUploadForm;
use Drupal\media_library\MediaLibraryState;
use Drupal\Tests\field_group\Functional\FieldGroupTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests field groups on the media library add form.
 *
 * @group field_group
 */
#[Group('field_group')]
#[RunTestsInSeparateProcesses]
class MediaLibraryAddFormTest extends KernelTestBase {

  use FieldGroupTestTrait;
  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'media',
    'media_library',
    'file',
    'field',
    'field_group',
    'filter',
    'image',
    'system',
    'views',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', 'file_usage');
    $this->installEntitySchema('media');
    $this->installConfig([
      'field',
      'system',
      'file',
      'image',
      'media',
      'media_library',
    ]);

    // Create an account with special UID 1.
    $this->createUser([]);

    // This creates the "default" form display, but no "media_library" one.
    $this->createMediaType('image', ['id' => 'image']);

    // The "default" form display has a group, which holds the name.
    $this->createGroup('media', 'image', 'form', 'default', [
      'group_name' => 'group_default',
      'label' => 'Default group',
      'children' => ['name'],
      'format_type' => 'details',
    ]);
  }

  /**
   * Tests the groups of an enabled "media_library" form display.
   */
  public function testMediaLibraryFormMode(): void {
    $this->createGroup('media', 'image', 'form', 'media_library', [
      'group_name' => 'group_library',
      'label' => 'Library group',
      'children' => ['name'],
      'format_type' => 'details',
    ]);

    $fields = $this->buildAddedMediaFields();
    $this->assertSame(['group_library'], array_keys($fields['#fieldgroups']));
    $this->assertSame('details', $fields['group_library']['#type']);
    $this->assertSame('media][0][fields][group_library', $fields['name']['#group']);
    $this->assertArrayNotHasKey('group_default', $fields);
  }

  /**
   * Tests the fallback to "default" without a "media_library" form display.
   */
  public function testMissingMediaLibraryFormMode(): void {
    $this->assertNull(EntityFormDisplay::load('media.image.media_library'));

    $fields = $this->buildAddedMediaFields();
    $this->assertSame(['group_default'], array_keys($fields['#fieldgroups']));
    $this->assertSame('details', $fields['group_default']['#type']);
    $this->assertSame('media][0][fields][group_default', $fields['name']['#group']);
  }

  /**
   * Tests the fallback to "default" with a disabled "media_library" display.
   */
  public function testDisabledMediaLibraryFormMode(): void {
    $this->createGroup('media', 'image', 'form', 'media_library', [
      'group_name' => 'group_library',
      'label' => 'Library group',
      'children' => ['name'],
      'format_type' => 'details',
    ]);
    EntityFormDisplay::load('media.image.media_library')->setStatus(FALSE)->save();

    $fields = $this->buildAddedMediaFields();
    $this->assertSame(['group_default'], array_keys($fields['#fieldgroups']));
    $this->assertSame('details', $fields['group_default']['#type']);
    $this->assertSame('media][0][fields][group_default', $fields['name']['#group']);
    $this->assertArrayNotHasKey('group_library', $fields);
  }

  /**
   * Builds the media library add form for a media item that was just added.
   *
   * @return array
   *   The processed "fields" element of the added media item.
   */
  protected function buildAddedMediaFields(): array {
    $form_state = new FormState();
    $form_state->set('media_library_state', MediaLibraryState::create('test', ['image'], 'image', -1));
    $form_state->set('media', [
      Media::create(['bundle' => 'image', 'name' => 'Test image']),
    ]);
    $form = \Drupal::formBuilder()->buildForm(FileUploadForm::class, $form_state);

    return $form['media'][0]['fields'];
  }

}
