<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_images\Kernel\Plugin\AuditAnalyzer;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\audit_images\Plugin\AuditAnalyzer\ImagesAnalyzer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that image styles in use are not reported as unused.
 *
 * Reproduces a site where the media library uses "medium" for the thumbnail
 * base field and "media_library" in its view, a custom style is used by a
 * base field display, core ships "wide" and text content embeds the URLs of
 * another style. Following the recommendation must never break any of them.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ImagesUnusedStylesTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'image',
    'text',
    'media',
    'media_library',
    'views',
    'entity_test',
    'audit',
    'audit_images',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('entity_test');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'filter', 'image', 'media', 'media_library', 'views', 'audit']);
  }

  /**
   * Tests that config dependents, shipped styles and content count as usage.
   */
  public function testStylesInUseAreNotReportedAsUnused(): void {
    // The media library view display uses "medium" for the thumbnail base
    // field, as media_library sets it up for every media type.
    $this->createMediaType('image', ['id' => 'image']);
    EntityViewDisplay::create([
      'targetEntityType' => 'media',
      'bundle' => 'image',
      'mode' => 'media_library',
      'status' => TRUE,
    ])->setComponent('thumbnail', [
      'type' => 'image',
      'settings' => ['image_style' => 'medium'],
    ])->save();

    // A custom style used by the thumbnail base field of the default display.
    foreach (['card', 'banner', 'orphan'] as $style_id) {
      ImageStyle::create(['name' => $style_id, 'label' => ucfirst($style_id)])->save();
    }
    \Drupal::service('entity_display.repository')
      ->getViewDisplay('media', 'image')
      ->setComponent('thumbnail', [
        'type' => 'image',
        'settings' => ['image_style' => 'card'],
      ])
      ->save();

    // Text content embedding a derivative URL of "banner".
    FieldStorageConfig::create([
      'field_name' => 'body',
      'entity_type' => 'entity_test',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
    EntityTest::create([
      'body' => [
        'value' => '<p><img src="/sites/default/files/styles/banner/public/inline-images/photo.jpg?itok=abc" alt=""></p>',
        'format' => 'plain_text',
      ],
    ])->save();

    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('images');
    $this->assertInstanceOf(ImagesAnalyzer::class, $analyzer);
    $result = $analyzer->analyze();

    $codes = [];
    foreach ($result['_files']['unused_styles']['results'] as $item) {
      $codes[$item['details']['style_id']] = [$item['code'], $item['severity']];
    }

    // Used through config dependencies: displays of base fields and Views.
    foreach (['medium', 'card', 'media_library'] as $style_id) {
      $this->assertArrayNotHasKey($style_id, $codes, "Style '$style_id' is used by config.");
      $this->assertTrue($result['data']['image_styles_summary'][$style_id]['is_used'], "Style '$style_id' is marked as used.");
    }
    // Shipped by an installed extension (core image module): informational.
    $this->assertSame(['IMAGE_STYLE_PROVIDED_BY_EXTENSION', 'info'], $codes['wide']);
    $this->assertSame('extension', $result['data']['image_styles_summary']['wide']['likely_used']);
    // Found in text content: informational.
    $this->assertSame(['IMAGE_STYLE_POSSIBLY_USED_IN_CONTENT', 'info'], $codes['banner']);
    $this->assertSame('content', $result['data']['image_styles_summary']['banner']['likely_used']);
    // Really unused.
    $this->assertSame(['UNUSED_IMAGE_STYLE', 'notice'], $codes['orphan']);

    // Only the really unused style lowers the score.
    $this->assertSame(['orphan'], array_keys($result['data']['unused_styles']['unused_image_styles']));
    $this->assertSame(1, $result['_files']['unused_styles']['summary']['notices']);
    $this->assertSame(95, $result['score']['factors']['unused_styles']['score']);
  }

}
