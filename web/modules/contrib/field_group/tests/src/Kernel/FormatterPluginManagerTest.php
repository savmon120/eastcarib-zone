<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field_group\FieldGroupFormatterInterface;
use Drupal\field_group\FormatterHelper;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the field group formatter plugin manager and the formatter plugins.
 *
 * @group field_group
 */
class FormatterPluginManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'field',
    'field_group',
    'field_group_kernel_test',
  ];

  /**
   * The formatter plugin manager.
   *
   * @var \Drupal\field_group\FieldGroupFormatterPluginManager
   */
  protected $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->manager = $this->container->get('plugin.manager.field_group.formatters');
  }

  /**
   * Creates a group object for the given formatter and context.
   *
   * @param string $format_type
   *   The formatter plugin ID.
   * @param string $context
   *   The context, "form" or "view".
   * @param array $settings
   *   The formatter settings.
   *
   * @return object
   *   The group.
   */
  protected function createGroupObject(string $format_type, string $context = 'view', array $settings = []): object {
    return (object) [
      'group_name' => 'group_test',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'context' => $context,
      'children' => [],
      'parent_name' => '',
      'weight' => 0,
      'label' => 'Test group',
      'format_type' => $format_type,
      'format_settings' => $settings,
      'region' => 'content',
    ];
  }

  /**
   * Gets a formatter instance.
   *
   * @param string $format_type
   *   The formatter plugin ID.
   * @param string $context
   *   The context, "form" or "view".
   * @param array $settings
   *   The formatter settings.
   *
   * @return \Drupal\field_group\FieldGroupFormatterInterface|null
   *   The formatter, or NULL if it isn't available.
   */
  protected function getFormatter(string $format_type, string $context = 'view', array $settings = []): ?FieldGroupFormatterInterface {
    return $this->manager->getInstance([
      'format_type' => $format_type,
      'configuration' => [
        'label' => 'Test group',
        'settings' => $settings,
      ],
      'group' => $this->createGroupObject($format_type, $context, $settings),
    ]);
  }

  /**
   * Tests the plugin definitions.
   */
  public function testDefinitions(): void {
    $definitions = $this->manager->getDefinitions();
    foreach (['details', 'details_sidebar', 'fieldset', 'html_element', 'tab', 'tabs', 'field_group_view_only_test'] as $plugin_id) {
      $this->assertArrayHasKey($plugin_id, $definitions);
    }
    // The accordion formatters are provided by a submodule.
    $this->assertArrayNotHasKey('accordion', $definitions);
    $this->assertSame(['form', 'view'], $definitions['details']['supported_contexts']);
    $this->assertSame(['view'], $definitions['field_group_view_only_test']['supported_contexts']);
    $this->assertSame(['open', 'closed'], $definitions['tab']['format_types']);
  }

  /**
   * Tests creating formatter instances.
   */
  public function testGetInstance(): void {
    $formatter = $this->getFormatter('details', 'form', ['open' => TRUE]);
    $this->assertInstanceOf(FieldGroupFormatterInterface::class, $formatter);
    $this->assertSame('Test group', $formatter->getLabel());
    // Missing settings are filled with the defaults of the context.
    $this->assertTrue($formatter->getSetting('open'));
    $this->assertEquals(1, $formatter->getSetting('required_fields'));
    $this->assertSame('', $formatter->getSetting('classes'));

    // Unknown formatters and formatters that don't support the context are
    // not instantiated.
    $this->assertNull($this->getFormatter('does_not_exist'));
    $this->assertNull($this->getFormatter('field_group_view_only_test', 'form'));
    $this->assertNotNull($this->getFormatter('field_group_view_only_test', 'view'));

    // Defaults are not merged in when "prepare" is FALSE.
    $formatter = $this->manager->getInstance([
      'format_type' => 'details',
      'prepare' => FALSE,
      'configuration' => ['label' => 'No defaults', 'settings' => []],
      'group' => $this->createGroupObject('details'),
    ]);
    $this->assertNull($formatter->getSetting('open'));
  }

  /**
   * Tests merging default settings.
   */
  public function testDefaultSettings(): void {
    $this->assertSame([], $this->manager->getDefaultSettings('does_not_exist', 'view'));

    // Required fields is only available on forms.
    $this->assertArrayHasKey('required_fields', $this->manager->getDefaultSettings('html_element', 'form'));
    $this->assertArrayNotHasKey('required_fields', $this->manager->getDefaultSettings('html_element', 'view'));
    $this->assertArrayHasKey('required_fields', $this->manager->getDefaultSettings('fieldset', 'form'));
    $this->assertArrayNotHasKey('required_fields', $this->manager->getDefaultSettings('fieldset', 'view'));
    $this->assertArrayHasKey('weight', $this->manager->getDefaultSettings('details_sidebar', 'view'));
    $this->assertSame('vertical', $this->manager->getDefaultSettings('tabs', 'view')['direction']);
    $this->assertSame('closed', $this->manager->getDefaultSettings('tab', 'view')['formatter']);

    $configuration = $this->manager->prepareConfiguration('html_element', 'view', [
      'settings' => ['element' => 'section'],
    ]);
    $this->assertSame('', $configuration['label']);
    $this->assertSame('section', $configuration['settings']['element']);
    $this->assertSame('h3', $configuration['settings']['label_element']);

    // Invalid settings are replaced with the defaults.
    $configuration = $this->manager->prepareConfiguration('html_element', 'view', [
      'label' => 'Label',
      'settings' => 'invalid',
    ]);
    $this->assertSame('Label', $configuration['label']);
    $this->assertSame('div', $configuration['settings']['element']);
  }

  /**
   * Tests the formatter options for the Field UI.
   */
  public function testFormatterOptions(): void {
    $options = FormatterHelper::formatterOptions('view');
    $this->assertArrayHasKey('details', $options);
    $this->assertArrayHasKey('field_group_view_only_test', $options);
    $this->assertEquals('Details', $options['details']);

    // The options are specific to the context.
    $options = FormatterHelper::formatterOptions('form');
    $this->assertArrayHasKey('details', $options);
    $this->assertArrayNotHasKey('field_group_view_only_test', $options);
  }

  /**
   * Tests the settings forms of the formatters.
   */
  public function testSettingsForms(): void {
    $common = ['label', 'show_empty_fields', 'label_as_html', 'id', 'classes'];
    $expected = [
      'details' => ['description', 'open'],
      'details_sidebar' => ['description', 'open', 'weight'],
      'fieldset' => ['description'],
      'html_element' => [
        'element',
        'show_label',
        'label_element',
        'label_element_classes',
        'attributes',
        'effect',
        'speed',
      ],
      'tab' => ['description', 'formatter'],
      'tabs' => ['direction', 'width_breakpoint'],
    ];
    foreach ($expected as $format_type => $keys) {
      foreach (['view', 'form'] as $context) {
        $form = $this->getFormatter($format_type, $context)->settingsForm([], new FormState());
        foreach (array_merge($common, $keys) as $key) {
          $this->assertArrayHasKey($key, $form, "$format_type ($context) has setting $key.");
        }
        $this->assertSame('Test group', $form['label']['#default_value']);
      }
    }

    // Required fields can only be configured on forms.
    foreach (['details', 'fieldset', 'html_element', 'tab'] as $format_type) {
      $this->assertArrayHasKey('required_fields', $this->getFormatter($format_type, 'form')->settingsForm([], new FormState()));
      $this->assertArrayNotHasKey('required_fields', $this->getFormatter($format_type, 'view')->settingsForm([], new FormState()));
    }
  }

  /**
   * Tests the settings summaries of the formatters.
   */
  public function testSettingsSummaries(): void {
    $summary = $this->getSummary('html_element', 'form', [
      'element' => 'section',
      'show_label' => 1,
      'label_element' => 'h2',
      'label_element_classes' => 'label-class',
      'attributes' => 'data-foo="bar"',
      'classes' => 'my-class',
      'id' => 'my-id',
      'show_empty_fields' => TRUE,
      'label_as_html' => TRUE,
    ]);
    $this->assertContains('Element: section', $summary);
    $this->assertContains('Label element: h2', $summary);
    $this->assertContains('Label element HTML classes: label-class', $summary);
    $this->assertContains('Attributes: data-foo=&quot;bar&quot;', $summary);
    $this->assertContains('Mark as required', $summary);
    $this->assertContains('Extra CSS classes: my-class', $summary);
    $this->assertContains('Id: my-id', $summary);
    $this->assertContains('Show Empty Fields', $summary);
    $this->assertContains('Allow HTML in label: 1', $summary);

    $summary = $this->getSummary('html_element', 'view');
    $this->assertSame(['Element: div'], $summary);

    $this->assertSame(['Default state open', 'Mark as required'], $this->getSummary('details', 'form', ['open' => TRUE]));
    $this->assertSame(['Default state closed'], $this->getSummary('details', 'view'));
    $this->assertSame(['Default state closed', 'Weight: 5'], $this->getSummary('details_sidebar', 'view', ['weight' => 5]));
    $this->assertSame(['Mark as required'], $this->getSummary('fieldset', 'form'));
    $this->assertSame([], $this->getSummary('fieldset', 'view'));
    $this->assertSame(['Direction: horizontal'], $this->getSummary('tabs', 'view', ['direction' => 'horizontal']));
    $this->assertSame(['Tab: open'], $this->getSummary('tab', 'view', ['formatter' => 'open']));
  }

  /**
   * Gets the settings summary of a formatter as strings.
   *
   * @param string $format_type
   *   The formatter plugin ID.
   * @param string $context
   *   The context, "form" or "view".
   * @param array $settings
   *   The formatter settings.
   *
   * @return string[]
   *   The summary lines.
   */
  protected function getSummary(string $format_type, string $context, array $settings = []): array {
    return array_map('strval', $this->getFormatter($format_type, $context, $settings)->settingsSummary());
  }

  /**
   * Tests the validation of the ID and CSS classes settings.
   */
  public function testSettingsValidation(): void {
    $cases = [
      ['id', 'valid-id_1', TRUE],
      ['id', 'invalid id', FALSE],
      ['id', 'invalid"id', FALSE],
      ['classes', 'class-one class_two', TRUE],
      ['classes', 'class"><script>', FALSE],
    ];
    $class = $this->manager->getDefinition('details')['class'];
    foreach ($cases as [$setting, $value, $valid]) {
      $form_state = new FormState();
      $form_state->set('plugin_settings_edit', 'group_test');
      $form_state->setValue(['fields', 'group_test', 'settings_edit_form', 'settings', $setting], $value);
      $element = ['#parents' => [$setting]];
      if ($setting === 'id') {
        $class::validateId($element, $form_state);
      }
      else {
        $class::validateCssClass($element, $form_state);
      }
      $this->assertSame($valid, empty($form_state->getErrors()), "Validation of $setting value '$value'.");
    }
  }

}
