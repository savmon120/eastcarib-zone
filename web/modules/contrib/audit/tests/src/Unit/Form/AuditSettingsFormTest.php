<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Form;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Form\AuditSettingsForm;
use Drupal\audit\Service\DruscanClientInterface;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Unit tests for the AuditSettingsForm.
 *
 * Verifies DruScan integration form fields, validation logic,
 * submit handler, and absence of old external_dashboard fields.
 *
 * @coversDefaultClass \Drupal\audit\Form\AuditSettingsForm
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditSettingsFormTest extends UnitTestCase {

  /**
   * The form under test.
   *
   * @var \Drupal\audit\Form\AuditSettingsForm
   */
  protected $form;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked typed config manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\TypedConfigManagerInterface
   */
  protected $typedConfigManager;

  /**
   * The mocked plugin manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\AuditAnalyzerPluginManager
   */
  protected $pluginManager;

  /**
   * The mocked HTTP client.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The mocked DruScan client.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\DruscanClientInterface
   */
  protected $druscanClient;

  /**
   * The mocked config object.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\Config
   */
  protected $config;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Set up string translation and messenger services in the container.
    $messenger = $this->createMock(MessengerInterface::class);

    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set('messenger', $messenger);
    \Drupal::setContainer($container);

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->typedConfigManager = $this->createMock(TypedConfigManagerInterface::class);
    $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $this->httpClient = $this->createMock(ClientInterface::class);
    $this->druscanClient = $this->createMock(DruscanClientInterface::class);
    $this->druscanClient->method('getApiUrl')
      ->willReturn('https://app.druscan.com/api/v1');

    // Set up default config mock.
    $this->config = $this->createMock(Config::class);
    $this->config->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => FALSE,
          'druscan.project_api_key' => '',
          'druscan.environment_api_key' => '',
          'user_type' => 'mixed',
          'scan_directories' => "web/modules/custom\nweb/themes/custom",
          'exclude_patterns' => "*Test.php\n*TestBase.php\ntests/\nnode_modules/",
          default => NULL,
        };
      });

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($this->config);

    $this->configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($this->config);

    // Plugin manager returns no definitions by default.
    $this->pluginManager->method('getDefinitions')
      ->willReturn([]);

    $this->form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );
  }

  /**
   * Builds the form array for testing.
   *
   * @return array<string, mixed>
   *   The built form array.
   */
  protected function buildTestForm(): array {
    $form = [];
    $form_state = new FormState();
    return $this->form->buildForm($form, $form_state);
  }

  /**
   * Tests the form ID is correct.
   *
   * @covers ::getFormId
   */
  public function testGetFormId(): void {
    $this->assertEquals('audit_settings', $this->form->getFormId());
  }

  /**
   * Tests the form has a druscan details group.
   *
   * @covers ::buildForm
   * @covers ::buildDruscanSection
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testFormHasDruscanDetailsGroup(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan', $form);
    $this->assertEquals('details', $form['druscan']['#type']);
    $this->assertEquals('DruScan Integration', (string) $form['druscan']['#title']);
    $this->assertEquals(-100, $form['druscan']['#weight']);
  }

  /**
   * Tests the druscan details group is open when enabled.
   *
   * @covers ::buildForm
   * @covers ::buildDruscanSection
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildSubmodulesSection
   */
  public function testDruscanDetailsOpenWhenEnabled(): void {
    $config = $this->createMock(Config::class);
    $config->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => TRUE,
          'druscan.project_api_key' => 'api-key-123',
          'druscan.environment_api_key' => 'env-api-key-456',
          default => NULL,
        };
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($config);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertTrue($result['druscan']['#open']);
  }

  /**
   * Tests the druscan details group is closed when disabled.
   *
   * @covers ::buildForm
   */
  public function testDruscanDetailsClosedWhenDisabled(): void {
    $form = $this->buildTestForm();

    $this->assertFalse($form['druscan']['#open']);
  }

  /**
   * Tests the form has druscan_enabled checkbox.
   *
   * @covers ::buildForm
   */
  public function testFormHasDruscanEnabledCheckbox(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan_enabled', $form['druscan']);
    $this->assertEquals('checkbox', $form['druscan']['druscan_enabled']['#type']);
    $this->assertEquals(
      'Send audit data to DruScan',
      (string) $form['druscan']['druscan_enabled']['#title']
    );
  }

  /**
   * Tests druscan_project_token textfield with settings.php recommendation.
   *
   * @covers ::buildForm
   */
  public function testFormHasDruscanProjectApiKeyWithSettingsPhpRecommendation(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan_project_api_key', $form['druscan']);
    // A password field never sends the stored key back to the browser.
    $this->assertEquals('password', $form['druscan']['druscan_project_api_key']['#type']);
    $this->assertEquals(
      'Project API Key',
      (string) $form['druscan']['druscan_project_api_key']['#title']
    );

    // The sentence is translated alone; the example line is plain text.
    $description = $form['druscan']['druscan_project_api_key']['#description'];
    $text = (string) $description['text']['#markup'];
    $this->assertStringContainsString('<code>settings.php</code>', $text);
    $this->assertStringNotContainsString('<br>', $text);
    $this->assertStringNotContainsString('Example:', $text);
    $this->assertSame('Example:', (string) $description['example']['label']['#markup']);
    $this->assertSame('code', $description['example']['code']['#tag']);
    $this->assertSame(
      "\$config['audit.settings']['druscan']['project_api_key'] = 'your-project-token-here';",
      $description['example']['code']['value']['#plain_text']
    );
  }

  /**
   * Tests druscan_environment_token textfield with settings.php recommendation.
   *
   * @covers ::buildForm
   */
  public function testFormHasDruscanEnvironmentApiKeyWithSettingsPhpRecommendation(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan_environment_api_key', $form['druscan']);
    // A password field never sends the stored key back to the browser.
    $this->assertEquals('password', $form['druscan']['druscan_environment_api_key']['#type']);
    $this->assertEquals(
      'Environment API Key',
      (string) $form['druscan']['druscan_environment_api_key']['#title']
    );

    // The sentence is translated alone; the example line is plain text.
    $description = $form['druscan']['druscan_environment_api_key']['#description'];
    $text = (string) $description['text']['#markup'];
    $this->assertStringContainsString('<code>settings.php</code>', $text);
    $this->assertStringNotContainsString('<br>', $text);
    $this->assertStringNotContainsString('Example:', $text);
    $this->assertSame('Example:', (string) $description['example']['label']['#markup']);
    $this->assertSame('code', $description['example']['code']['#tag']);
    $this->assertSame(
      "\$config['audit.settings']['druscan']['environment_api_key'] = 'your-environment-token-here';",
      $description['example']['code']['value']['#plain_text']
    );
  }

  /**
   * Tests project token has conditional visibility.
   *
   * @covers ::buildForm
   */
  public function testProjectApiKeyHasConditionalVisibility(): void {
    $form = $this->buildTestForm();

    $states = $form['druscan']['druscan_project_api_key']['#states'] ?? [];
    $this->assertArrayHasKey('visible', $states);
    $this->assertEquals(
      ['checked' => TRUE],
      $states['visible'][':input[name="druscan_enabled"]']
    );
  }

  /**
   * Tests environment token has conditional visibility.
   *
   * @covers ::buildForm
   */
  public function testEnvironmentApiKeyHasConditionalVisibility(): void {
    $form = $this->buildTestForm();

    $states = $form['druscan']['druscan_environment_api_key']['#states'] ?? [];
    $this->assertArrayHasKey('visible', $states);
    $this->assertEquals(
      ['checked' => TRUE],
      $states['visible'][':input[name="druscan_enabled"]']
    );
  }

  /**
   * Tests the form has a Test Connection button.
   *
   * @covers ::buildForm
   */
  public function testFormHasTestConnectionButton(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan_test_connection', $form['druscan']);
    $this->assertEquals('button', $form['druscan']['druscan_test_connection']['#type']);
    $this->assertEquals(
      'Test Connection',
      (string) $form['druscan']['druscan_test_connection']['#value']
    );
  }

  /**
   * Tests the Test Connection button has AJAX callback.
   *
   * @covers ::buildForm
   */
  public function testTestConnectionButtonHasAjaxCallback(): void {
    $form = $this->buildTestForm();

    $button = $form['druscan']['druscan_test_connection'];
    $this->assertArrayHasKey('#ajax', $button);
    $this->assertEquals('::testDruscanConnection', $button['#ajax']['callback']);
    $this->assertEquals('druscan-connection-result', $button['#ajax']['wrapper']);
  }

  /**
   * Tests the Test Connection button has conditional visibility.
   *
   * @covers ::buildForm
   */
  public function testTestConnectionButtonHasConditionalVisibility(): void {
    $form = $this->buildTestForm();

    $states = $form['druscan']['druscan_test_connection']['#states'] ?? [];
    $this->assertArrayHasKey('visible', $states);
    $this->assertEquals(
      ['checked' => TRUE],
      $states['visible'][':input[name="druscan_enabled"]']
    );
  }

  /**
   * Tests the form has connection result container.
   *
   * @covers ::buildForm
   */
  public function testFormHasConnectionResultContainer(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('druscan_connection_result', $form['druscan']);
    $this->assertEquals('container', $form['druscan']['druscan_connection_result']['#type']);
    $this->assertEquals(
      'druscan-connection-result',
      $form['druscan']['druscan_connection_result']['#attributes']['id']
    );
  }

  /**
   * Tests the form does NOT have old external_dashboard fields.
   *
   * @covers ::buildForm
   */
  public function testFormDoesNotHaveExternalDashboardFields(): void {
    $form = $this->buildTestForm();

    $this->assertArrayNotHasKey('external_dashboard', $form);
    // Also verify no nested external_dashboard references.
    $formKeys = array_keys($form);
    foreach ($formKeys as $key) {
      $this->assertStringNotContainsString(
        'external_dashboard',
        (string) $key,
        "Form should not contain keys with 'external_dashboard', found: $key"
      );
    }
  }

  /**
   * Tests validation requires project token when DruScan is enabled.
   *
   * @covers ::validateForm
   */
  public function testValidationRequiresProjectApiKeyWhenEnabled(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 1,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => 'env-api-key',
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('druscan_project_api_key', $errors);
    $this->assertStringContainsString(
      'Project API Key is required',
      (string) $errors['druscan_project_api_key']
    );
  }

  /**
   * Tests validation rejects malformed rule overrides.
   *
   * @covers ::validateForm
   */
  public function testValidationRejectsInvalidRuleOverrides(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,
      'rule_overrides' => "CACHE_MAX_AGE_ZERO */Admin* notice\nDEBUG_DPM sometimes",
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('rule_overrides', $errors);
    $this->assertStringContainsString('DEBUG_DPM sometimes', (string) $errors['rule_overrides']);
    $this->assertStringNotContainsString('CACHE_MAX_AGE_ZERO', (string) $errors['rule_overrides']);
  }

  /**
   * Tests validation requires environment token when DruScan is enabled.
   *
   * @covers ::validateForm
   */
  public function testValidationRequiresEnvironmentApiKeyWhenEnabled(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 1,

      'druscan_project_api_key' => 'project-api-key',
      'druscan_environment_api_key' => '',
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('druscan_environment_api_key', $errors);
    $this->assertStringContainsString(
      'Environment API Key is required',
      (string) $errors['druscan_environment_api_key']
    );
  }

  /**
   * Tests validation passes when DruScan is disabled.
   *
   * @covers ::validateForm
   */
  public function testValidationPassesWhenDruscanDisabled(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertEmpty($errors);
  }

  /**
   * Tests validation passes with valid values when DruScan is enabled.
   *
   * @covers ::validateForm
   */
  public function testValidationPassesWithValidValues(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 1,

      'druscan_project_api_key' => 'project-api-key-123',
      'druscan_environment_api_key' => 'env-api-key-456',
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertEmpty($errors);
  }

  /**
   * Tests validation catches all missing fields at once.
   *
   * @covers ::validateForm
   */
  public function testValidationCatchesAllMissingFieldsAtOnce(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 1,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
    ]);

    $this->form->validateForm($form, $form_state);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('druscan_project_api_key', $errors);
    $this->assertArrayHasKey('druscan_environment_api_key', $errors);
  }

  /**
   * Tests submit saves DruScan values to config.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitSavesDruscanValuesToConfig(): void {
    // Create a fresh editable config mock for submit.
    $editableConfig = $this->createMock(Config::class);
    $editableConfig->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => FALSE,
          default => NULL,
        };
      });

    // Track set calls.
    $setCalls = [];
    $editableConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($editableConfig, &$setCalls) {
        $setCalls[$key] = $value;
        return $editableConfig;
      });
    $editableConfig->method('save')->willReturn($editableConfig);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($editableConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($editableConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 1,

      'druscan_project_api_key' => 'my-project-api-key',
      'druscan_environment_api_key' => 'my-env-api-key',
      'user_type' => 'anonymous',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
    ]);

    $form->submitForm($formArray, $form_state);

    // Verify DruScan config values were set.
    $this->assertArrayHasKey('druscan.enabled', $setCalls);
    $this->assertTrue($setCalls['druscan.enabled']);
    $this->assertArrayHasKey('druscan.project_api_key', $setCalls);
    $this->assertEquals('my-project-api-key', $setCalls['druscan.project_api_key']);
    $this->assertArrayHasKey('druscan.environment_api_key', $setCalls);
    $this->assertEquals('my-env-api-key', $setCalls['druscan.environment_api_key']);
  }

  /**
   * Tests submit does not save external_dashboard keys.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitDoesNotSaveExternalDashboardKeys(): void {
    $editableConfig = $this->createMock(Config::class);
    $editableConfig->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => FALSE,
          default => NULL,
        };
      });

    $setCalls = [];
    $editableConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($editableConfig, &$setCalls) {
        $setCalls[$key] = $value;
        return $editableConfig;
      });
    $editableConfig->method('save')->willReturn($editableConfig);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($editableConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($editableConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
    ]);

    $form->submitForm($formArray, $form_state);

    // Verify no external_dashboard keys were set.
    foreach (array_keys($setCalls) as $key) {
      $this->assertStringNotContainsString(
        'external_dashboard',
        $key,
        "Submit should not set external_dashboard config keys, found: $key"
      );
    }
  }

  /**
   * Tests submit saves disabled DruScan as false boolean.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitSavesDisabledDruscanAsFalse(): void {
    $editableConfig = $this->createMock(Config::class);
    $editableConfig->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => FALSE,
          default => NULL,
        };
      });

    $setCalls = [];
    $editableConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($editableConfig, &$setCalls) {
        $setCalls[$key] = $value;
        return $editableConfig;
      });
    $editableConfig->method('save')->willReturn($editableConfig);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($editableConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($editableConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayHasKey('druscan.enabled', $setCalls);
    $this->assertFalse($setCalls['druscan.enabled']);
  }

  /**
   * Tests the form has general settings section.
   *
   * @covers ::buildForm
   */
  public function testFormHasGeneralSettingsSection(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('general', $form);
    $this->assertEquals('details', $form['general']['#type']);
    $this->assertEquals('General Settings', (string) $form['general']['#title']);
  }

  /**
   * Tests druscan section has higher priority than general settings.
   *
   * @covers ::buildForm
   */
  public function testDruscanSectionHasHigherPriorityThanGeneralSettings(): void {
    $form = $this->buildTestForm();

    $druscanWeight = $form['druscan']['#weight'];
    $generalWeight = $form['general']['#weight'];
    $this->assertLessThan($generalWeight, $druscanWeight);
  }

  /**
   * Tests token fields have max length limits.
   *
   * @covers ::buildForm
   */
  public function testApiKeyFieldsHaveMaxLength(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('#maxlength', $form['druscan']['druscan_project_api_key']);
    $this->assertGreaterThan(0, $form['druscan']['druscan_project_api_key']['#maxlength']);

    $this->assertArrayHasKey('#maxlength', $form['druscan']['druscan_environment_api_key']);
    $this->assertGreaterThan(0, $form['druscan']['druscan_environment_api_key']['#maxlength']);
  }

  /**
   * Tests the Test Connection button has limited validation errors scope.
   *
   * @covers ::buildForm
   */
  public function testTestConnectionButtonHasLimitedValidationErrors(): void {
    $form = $this->buildTestForm();

    $button = $form['druscan']['druscan_test_connection'];
    $this->assertArrayHasKey('#limit_validation_errors', $button);
    $this->assertNotEmpty($button['#limit_validation_errors']);
  }

  /**
   * Tests the testDruscanConnection method exists and is callable.
   *
   * @covers ::testDruscanConnection
   */
  public function testTestDruscanConnectionMethodExists(): void {
    // Method existence is guaranteed by the class type.
    // Verify it is callable as a public method.
    $reflection = new \ReflectionMethod($this->form, 'testDruscanConnection');
    $this->assertTrue($reflection->isPublic());
  }

  /**
   * Tests getEditableConfigNames includes audit.settings.
   *
   * @covers ::getEditableConfigNames
   */
  public function testGetEditableConfigNamesIncludesAuditSettings(): void {
    $reflection = new \ReflectionClass($this->form);
    $method = $reflection->getMethod('getEditableConfigNames');

    $names = $method->invoke($this->form);

    $this->assertContains('audit.settings', $names);
  }

  /**
   * Tests getAnalyzerConfig returns empty array for audit provider.
   *
   * @covers ::getAnalyzerConfig
   */
  public function testGetAnalyzerConfigReturnsEmptyForAuditProvider(): void {
    $reflection = new \ReflectionClass($this->form);
    $method = $reflection->getMethod('getAnalyzerConfig');

    $result = $method->invoke($this->form, 'audit');

    $this->assertSame([], $result);
  }

  /**
   * Tests getAnalyzerConfig returns config for submodule provider.
   *
   * @covers ::getAnalyzerConfig
   */
  public function testGetAnalyzerConfigReturnsConfigForSubmodule(): void {
    $submoduleConfig = $this->createMock(Config::class);
    $submoduleConfig->method('get')
      ->willReturnCallback(function (?string $key = NULL): mixed {
        if ($key === NULL || $key === '') {
          return [
            'enabled' => TRUE,
            'threshold' => 80,
          ];
        }
        return NULL;
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($submoduleConfig): Config {
        if ($name === 'audit_status.settings') {
          return $submoduleConfig;
        }
        return $this->config;
      });
    $configFactory->method('getEditable')
      ->willReturn($this->config);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $reflection = new \ReflectionClass($form);
    $method = $reflection->getMethod('getAnalyzerConfig');

    $result = $method->invoke($form, 'audit_status');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('enabled', $result);
    $this->assertTrue($result['enabled']);
    $this->assertArrayHasKey('threshold', $result);
    $this->assertEquals(80, $result['threshold']);
  }

  /**
   * Tests getAnalyzerConfig returns empty array when config is empty.
   *
   * @covers ::getAnalyzerConfig
   */
  public function testGetAnalyzerConfigReturnsEmptyWhenConfigEmpty(): void {
    $emptyConfig = $this->createMock(Config::class);
    $emptyConfig->method('get')
      ->willReturnCallback(function (?string $key = NULL): mixed {
        if ($key === NULL || $key === '') {
          return [];
        }
        return NULL;
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($emptyConfig): Config {
        if ($name === 'audit_seo.settings') {
          return $emptyConfig;
        }
        return $this->config;
      });
    $configFactory->method('getEditable')
      ->willReturn($this->config);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $reflection = new \ReflectionClass($form);
    $method = $reflection->getMethod('getAnalyzerConfig');

    $result = $method->invoke($form, 'audit_seo');

    $this->assertSame([], $result);
  }

  /**
   * Creates a plugin manager mock with definitions.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   * @param array<string, \Drupal\audit\AuditAnalyzerInterface> $instances
   *   Map of plugin_id => mock analyzer instance.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\AuditAnalyzerPluginManager
   *   The plugin manager mock.
   */
  protected function createPluginManagerWithDefinitions(array $definitions, array $instances = []): AuditAnalyzerPluginManager {
    $manager = $this->createMock(AuditAnalyzerPluginManager::class);
    $manager->method('getDefinitions')->willReturn($definitions);
    if (!empty($instances)) {
      $manager->method('createInstance')
        ->willReturnCallback(function (string $id) use ($instances) {
          return $instances[$id] ?? $this->createMock(AuditAnalyzerInterface::class);
        });
    }
    return $manager;
  }

  /**
   * Creates an editable config mock that tracks set() calls.
   *
   * @param array<string, mixed> &$setCalls
   *   Reference to capture set() calls.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\Config
   *   The config mock.
   */
  protected function createTrackingConfig(array &$setCalls): Config {
    $editableConfig = $this->createMock(Config::class);
    $editableConfig->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => FALSE,
          default => NULL,
        };
      });
    $editableConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($editableConfig, &$setCalls) {
        $setCalls[$key] = $value;
        return $editableConfig;
      });
    $editableConfig->method('save')->willReturn($editableConfig);
    return $editableConfig;
  }

  /**
   * Tests getEditableConfigNames includes submodule settings.
   *
   * @covers ::getEditableConfigNames
   */
  public function testGetEditableConfigNamesIncludesSubmoduleSettings(): void {
    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
      ],
      'security' => [
        'id' => 'security',
        'label' => 'Security',
        'provider' => 'audit_security',
      ],
    ];
    $pluginManager = $this->createPluginManagerWithDefinitions($definitions);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $reflection = new \ReflectionClass($form);
    $method = $reflection->getMethod('getEditableConfigNames');

    $names = $method->invoke($form);

    $this->assertContains('audit.settings', $names);
    $this->assertContains('audit_status.settings', $names);
    $this->assertContains('audit_security.settings', $names);
  }

  /**
   * Tests getEditableConfigNames excludes audit provider plugins.
   *
   * @covers ::getEditableConfigNames
   */
  public function testGetEditableConfigNamesExcludesAuditProvider(): void {
    $definitions = [
      'internal' => [
        'id' => 'internal',
        'label' => 'Internal',
        'provider' => 'audit',
      ],
    ];
    $pluginManager = $this->createPluginManagerWithDefinitions($definitions);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $reflection = new \ReflectionClass($form);
    $method = $reflection->getMethod('getEditableConfigNames');

    $names = $method->invoke($form);

    $this->assertContains('audit.settings', $names);
    $this->assertCount(1, $names);
  }

  /**
   * Tests getEditableConfigNames handles missing provider.
   *
   * @covers ::getEditableConfigNames
   */
  public function testGetEditableConfigNamesHandlesMissingProvider(): void {
    $definitions = [
      'no_provider' => [
        'id' => 'no_provider',
        'label' => 'No Provider',
      ],
    ];
    $pluginManager = $this->createPluginManagerWithDefinitions($definitions);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $reflection = new \ReflectionClass($form);
    $method = $reflection->getMethod('getEditableConfigNames');

    $names = $method->invoke($form);

    $this->assertContains('audit.settings', $names);
    $this->assertCount(1, $names);
  }

  /**
   * Tests buildForm includes general section with user_type field.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   */
  public function testBuildFormHasUserTypeField(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('user_type', $form['general']);
    $this->assertEquals('select', $form['general']['user_type']['#type']);
    $this->assertEquals('mixed', $form['general']['user_type']['#default_value']);
    $this->assertArrayHasKey('anonymous', $form['general']['user_type']['#options']);
    $this->assertArrayHasKey('registered', $form['general']['user_type']['#options']);
    $this->assertArrayHasKey('mixed', $form['general']['user_type']['#options']);
  }

  /**
   * Tests buildForm includes the not_needed_modules textarea.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   */
  public function testBuildFormHasNotNeededModulesField(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('not_needed_modules', $form['general']);
    $this->assertSame('textarea', $form['general']['not_needed_modules']['#type']);
    $this->assertSame('', $form['general']['not_needed_modules']['#default_value']);
    // It is a separate field from the allowed modules list.
    $this->assertNotSame(
      $form['general']['allowed_modules']['#title'],
      $form['general']['not_needed_modules']['#title'],
    );
  }

  /**
   * Tests buildForm includes scan_directories field.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   */
  public function testBuildFormHasScanDirectoriesField(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('scan_directories', $form['general']);
    $this->assertEquals('textarea', $form['general']['scan_directories']['#type']);
    $this->assertStringContainsString(
      'web/modules/custom',
      $form['general']['scan_directories']['#default_value']
    );
  }

  /**
   * Tests buildForm includes exclude_patterns field.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   */
  public function testBuildFormHasExcludePatternsField(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('exclude_patterns', $form['general']);
    $this->assertEquals('textarea', $form['general']['exclude_patterns']['#type']);
    $this->assertStringContainsString(
      '*Test.php',
      $form['general']['exclude_patterns']['#default_value']
    );
  }

  /**
   * Tests buildForm includes execution_timeout field.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   */
  public function testBuildFormHasExecutionTimeoutField(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('execution_timeout', $form['general']);
    $this->assertEquals('number', $form['general']['execution_timeout']['#type']);
    $this->assertEquals(60, $form['general']['execution_timeout']['#default_value']);
    $this->assertEquals(10, $form['general']['execution_timeout']['#min']);
    $this->assertEquals(600, $form['general']['execution_timeout']['#max']);
  }

  /**
   * Creates a config factory that accepts any config name.
   *
   * @param \Drupal\Core\Config\Config|null $mainConfig
   *   Optional main config override.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   *   The config factory mock.
   */
  protected function createFlexibleConfigFactory($mainConfig = NULL): ConfigFactoryInterface {
    $config = $mainConfig ?? $this->config;
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')
      ->willReturnCallback(function (?string $key = NULL): mixed {
        if ($key === NULL || $key === '') {
          return [];
        }
        return NULL;
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($config, $subConfig): Config {
        if ($name === 'audit.settings') {
          return $config;
        }
        return $subConfig;
      });
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($config, $subConfig): Config {
        if ($name === 'audit.settings') {
          return $config;
        }
        return $subConfig;
      });
    return $configFactory;
  }

  /**
   * Tests buildForm includes score multipliers section with plugins.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildDruscanSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testBuildFormHasScoreMultipliersSection(): void {
    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
        'weight' => 4,
      ],
      'security' => [
        'id' => 'security',
        'label' => 'Security',
        'provider' => 'audit_security',
        'weight' => 5,
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);
    $analyzer->method('checkRequirements')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer, 'security' => $analyzer]
    );

    $configFactory = $this->createFlexibleConfigFactory();

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertArrayHasKey('score_multipliers', $result['general']);
    $multipliers = $result['general']['score_multipliers'];
    $this->assertEquals('details', $multipliers['#type']);
    $this->assertTrue($multipliers['#tree']);

    $this->assertArrayHasKey('multiplier_status', $multipliers);
    $this->assertEquals('select', $multipliers['multiplier_status']['#type']);
    $this->assertEquals(4, $multipliers['multiplier_status']['#default_value']);

    $this->assertArrayHasKey('multiplier_security', $multipliers);
    $this->assertEquals(5, $multipliers['multiplier_security']['#default_value']);
  }

  /**
   * Tests buildForm multiplier uses default weight of 3.
   *
   * @covers ::buildForm
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildDruscanSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testBuildFormMultiplierUsesDefaultWeight(): void {
    $definitions = [
      'test' => [
        'id' => 'test',
        'label' => 'Test',
        'provider' => 'audit_test',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);
    $analyzer->method('checkRequirements')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['test' => $analyzer]
    );

    $configFactory = $this->createFlexibleConfigFactory();

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertEquals(
      3,
      $result['general']['score_multipliers']['multiplier_test']['#default_value']
    );
  }

  /**
   * Tests buildForm includes submodules section with config forms.
   *
   * @covers ::buildForm
   * @covers ::buildDruscanSection
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testBuildFormHasSubmodulesSectionWithConfigForms(): void {
    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status Analyzer',
        'provider' => 'audit_status',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'enabled' => [
        '#type' => 'checkbox',
        '#title' => 'Enable',
        '#default_value' => TRUE,
      ],
    ]);
    $analyzer->method('checkRequirements')->willReturn([]);

    $statusConfig = $this->createMock(Config::class);
    $statusConfig->method('get')
      ->willReturnCallback(function (?string $key = NULL): mixed {
        if ($key === NULL || $key === '') {
          return ['enabled' => TRUE];
        }
        return NULL;
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($statusConfig): Config {
        if ($name === 'audit_status.settings') {
          return $statusConfig;
        }
        return $this->config;
      });
    $configFactory->method('getEditable')
      ->willReturn($this->config);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer]
    );

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertArrayHasKey('submodules', $result);
    $this->assertEquals('details', $result['submodules']['#type']);
    $this->assertTrue($result['submodules']['#open']);

    $this->assertArrayHasKey('status', $result['submodules']);
    $this->assertEquals('details', $result['submodules']['status']['#type']);
    $this->assertEquals(
      'Status Analyzer',
      (string) $result['submodules']['status']['#title']
    );
    $this->assertArrayHasKey(
      'audit_status_enabled',
      $result['submodules']['status']
    );
  }

  /**
   * Tests buildForm skips submodules without configuration forms.
   *
   * @covers ::buildForm
   * @covers ::buildDruscanSection
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testBuildFormSkipsSubmodulesWithoutConfigForms(): void {
    $definitions = [
      'noconfig' => [
        'id' => 'noconfig',
        'label' => 'No Config',
        'provider' => 'audit_noconfig',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);
    $analyzer->method('checkRequirements')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['noconfig' => $analyzer]
    );

    $configFactory = $this->createFlexibleConfigFactory();

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertArrayNotHasKey('noconfig', $result['submodules']);
  }

  /**
   * Tests buildForm includes submodule warnings.
   *
   * @covers ::buildForm
   * @covers ::buildDruscanSection
   * @covers ::buildGeneralSection
   * @covers ::buildScoreMultipliersSection
   * @covers ::buildSubmodulesSection
   * @covers ::getAnalyzerConfig
   */
  public function testBuildFormIncludesSubmoduleWarnings(): void {
    $definitions = [
      'phpstan' => [
        'id' => 'phpstan',
        'label' => 'PHPStan',
        'provider' => 'audit_phpstan',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'level' => [
        '#type' => 'select',
        '#title' => 'Level',
        '#default_value' => 5,
      ],
    ]);
    $analyzer->method('checkRequirements')->willReturn([
      'PHPStan binary not found.',
    ]);

    $phpstanConfig = $this->createMock(Config::class);
    $phpstanConfig->method('get')
      ->willReturnCallback(function (?string $key = NULL): mixed {
        if ($key === NULL || $key === '') {
          return ['level' => 5];
        }
        return NULL;
      });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($phpstanConfig): Config {
        if ($name === 'audit_phpstan.settings') {
          return $phpstanConfig;
        }
        return $this->config;
      });
    $configFactory->method('getEditable')
      ->willReturn($this->config);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['phpstan' => $analyzer]
    );

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $result = $form->buildForm($formArray, $form_state);

    $this->assertArrayHasKey('warnings', $result['submodules']['phpstan']);
    $this->assertArrayHasKey('warning_0', $result['submodules']['phpstan']['warnings']);
    $this->assertEquals(
      'audit_message',
      $result['submodules']['phpstan']['warnings']['warning_0']['#theme']
    );
    $this->assertEquals(
      'warning',
      $result['submodules']['phpstan']['warnings']['warning_0']['#type']
    );
    $this->assertStringContainsString(
      'PHPStan binary not found.',
      (string) $result['submodules']['phpstan']['warnings']['warning_0']['#message']
    );
  }

  /**
   * Tests testDruscanConnection returns error when fields are empty.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionEmptyFields(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
    ]);

    $response = $this->form->testDruscanConnection($form, $form_state);

    $this->assertInstanceOf(AjaxResponse::class, $response);
    $commands = $response->getCommands();
    $this->assertNotEmpty($commands);
    $this->assertEquals('insert', $commands[0]['command']);
    $this->assertStringContainsString(
      'messages--error',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Please fill in all DruScan fields',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection with successful API response.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionSuccess(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn('');

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(200);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        $this->anything(),
        // TLS verification must stay on, as set by core's http_client.
        $this->callback(fn (array $options): bool => !array_key_exists('verify', $options)),
      )
      ->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [
        ['category' => 'test', 'score' => 100],
      ],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key-123',
      'druscan_environment_api_key' => 'env-key-456',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $this->assertInstanceOf(AjaxResponse::class, $response);
    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--status',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Connection successful',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection with 401 unauthorized response.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionUnauthorized(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn('Unauthorized');

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(401);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'bad-key',
      'druscan_environment_api_key' => 'bad-env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--error',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Authentication failed',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection with 429 rate limit response.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionRateLimited(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn(
      json_encode(['message' => 'Try again in 60 seconds'])
    );

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(429);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--warning',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'HTTP 429',
      $commands[0]['data']
    );
  }

  /**
   * Runs the connection test against a mocked API response.
   *
   * @param int $status
   *   The HTTP status code.
   * @param array<string, mixed> $body
   *   The decoded JSON body.
   *
   * @return string
   *   The markup of the result container.
   */
  protected function runConnectionTest(int $status, array $body): string {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn((string) json_encode($body));

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn($status);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn(['scores' => []]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $commands = $form->testDruscanConnection($formArray, $form_state)->getCommands();
    return (string) $commands[0]['data'];
  }

  /**
   * Tests the 429 responses by rejection reason.
   *
   * @param array<string, mixed> $body
   *   The decoded JSON body.
   * @param string $severity
   *   The expected message severity class.
   * @param string $text
   *   The expected message text.
   *
   * @covers ::parseConnectionResponse
   *
   * @dataProvider rateLimitReasonProvider
   */
  #[DataProvider('rateLimitReasonProvider')]
  public function testTestDruscanConnectionRateLimitReasons(array $body, string $severity, string $text): void {
    $markup = $this->runConnectionTest(429, $body);
    $this->assertStringContainsString('messages--' . $severity, $markup);
    $this->assertStringContainsString($text, $markup);
  }

  /**
   * Data provider for testTestDruscanConnectionRateLimitReasons().
   *
   * @return array<string, array{array<string, mixed>, string, string}>
   *   The response body, expected severity and expected text.
   */
  public static function rateLimitReasonProvider(): array {
    return [
      'daily test limit' => [
        ['reason' => 'test_limit_exceeded', 'limit' => 3, 'count' => 3, 'retry_after' => 7200],
        'warning',
        '(3 of 3 used today). The counter resets in approximately 2 hours.',
      ],
      'daily test limit rounds up to one hour' => [
        ['reason' => 'test_limit_exceeded', 'limit' => 5, 'count' => 5, 'retry_after' => 10],
        'warning',
        'approximately 1 hours.',
      ],
      'ip rate limited' => [
        ['reason' => 'ip_rate_limited', 'retry_after' => 30],
        'warning',
        'Wait 30 seconds and try again.',
      ],
      'ip rate limited default wait' => [
        ['reason' => 'ip_rate_limited'],
        'warning',
        'Wait 60 seconds and try again.',
      ],
      'ip blocked by admin' => [
        ['reason' => 'ip_blocked_admin'],
        'error',
        'blocked by an administrator',
      ],
      'other reason' => [
        ['reason' => 'something_else'],
        'warning',
        '(HTTP 429, reason: something_else)',
      ],
      'no reason' => [
        [],
        'warning',
        '(HTTP 429, reason: unknown)',
      ],
    ];
  }

  /**
   * Tests that a successful test mirrors the API's next allowed time.
   *
   * @covers ::parseConnectionResponse
   */
  public function testTestDruscanConnectionSuccessStoresRateLimitState(): void {
    $this->druscanClient->expects($this->once())
      ->method('updateRateLimitState')
      ->with(1700000000, 'daily', 30);

    $markup = $this->runConnectionTest(200, [
      'next_allowed' => 1700000000,
      'interval' => 'daily',
      'retry_after' => 30,
    ]);
    $this->assertStringContainsString('messages--status', $markup);
  }

  /**
   * Tests that a successful test without next_allowed stores nothing.
   *
   * @covers ::parseConnectionResponse
   */
  public function testTestDruscanConnectionSuccessWithoutNextAllowed(): void {
    $this->druscanClient->expects($this->never())->method('updateRateLimitState');

    $markup = $this->runConnectionTest(200, ['interval' => 'daily']);
    $this->assertStringContainsString('Connection successful', $markup);
  }

  /**
   * Tests testDruscanConnection with unknown error code.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionUnknownError(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn('Internal Server Error');

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(500);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--error',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'HTTP 500',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Internal Server Error',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection with Guzzle exception.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionGuzzleException(): void {
    $request = $this->createMock(RequestInterface::class);
    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')
      ->willThrowException(new ConnectException(
        'Connection refused',
        $request
      ));

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--error',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Could not connect',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection uses fallback payload on exception.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionFallbackPayloadOnException(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn('');

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(200);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')
      ->willReturnCallback(function (string $method, string $uri, array $options) use ($httpResponse) {
        // Verify the payload contains scores.
        $this->assertArrayHasKey('json', $options);
        $this->assertArrayHasKey('scores', $options['json']);
        $this->assertNotEmpty($options['json']['scores']);
        return $httpResponse;
      });

    // DruscanClient throws exception, so fallback payload is used.
    $druscanClient = $this->createMock(DruscanClientInterface::class);
    $druscanClient->method('buildPayload')
      ->willThrowException(new \Exception('No scores available'));

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $this->assertInstanceOf(AjaxResponse::class, $response);
  }

  /**
   * Tests testDruscanConnection with empty scores uses fallback.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionEmptyScoresUsesFallback(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn('');

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(200);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')
      ->willReturnCallback(function (string $method, string $uri, array $options) use ($httpResponse) {
        // The fallback payload should contain a connectivity_test score.
        $this->assertArrayHasKey('json', $options);
        $scores = $options['json']['scores'] ?? [];
        $this->assertNotEmpty($scores);
        $firstScore = reset($scores);
        $this->assertEquals(
          'connectivity_test',
          $firstScore['category']
        );
        return $httpResponse;
      });

    // DruscanClient returns empty scores, so fallback is used.
    $druscanClient = $this->createMock(DruscanClientInterface::class);
    $druscanClient->method('buildPayload')->willReturn([
      'scores' => [],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'project-key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $this->assertInstanceOf(AjaxResponse::class, $response);
  }

  /**
   * Tests submitForm saves general settings fields.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitFormSavesGeneralSettings(): void {
    $setCalls = [];
    $editableConfig = $this->createTrackingConfig($setCalls);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($editableConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($editableConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'anonymous',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'rule_overrides' => 'T_FUNCTION_XSS disabled',
      'allowed_modules' => 'devel',
      'not_needed_modules' => "big_pipe\nbig_pipe_sessionless",
      'execution_timeout' => 120,
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertEquals('anonymous', $setCalls['user_type']);
    $this->assertEquals('web/modules/custom', $setCalls['scan_directories']);
    $this->assertEquals('*Test.php', $setCalls['exclude_patterns']);
    $this->assertSame('T_FUNCTION_XSS disabled', $setCalls['rule_overrides']);
    $this->assertSame('devel', $setCalls['allowed_modules']);
    $this->assertSame("big_pipe\nbig_pipe_sessionless", $setCalls['not_needed_modules']);
    $this->assertSame(120, $setCalls['execution_timeout']);
  }

  /**
   * Tests submitForm saves score multipliers.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitFormSavesScoreMultipliers(): void {
    $setCalls = [];
    $editableConfig = $this->createTrackingConfig($setCalls);

    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
      ],
      'security' => [
        'id' => 'security',
        'label' => 'Security',
        'provider' => 'audit_security',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer, 'security' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($editableConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($editableConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'score_multipliers' => [
        'multiplier_status' => 4,
        'multiplier_security' => 5,
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertSame(4, $setCalls['multipliers.status']);
    $this->assertSame(5, $setCalls['multipliers.security']);
  }

  /**
   * Tests submitForm saves submodule configurations.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   */
  public function testSubmitFormSavesSubmoduleConfigurations(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $subSetCalls = [];
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($subConfig, &$subSetCalls) {
        $subSetCalls[$key] = $value;
        return $subConfig;
      });
    $subConfig->method('save')->willReturn($subConfig);

    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'enabled' => [
        '#type' => 'checkbox',
        '#title' => 'Enable',
        '#default_value' => TRUE,
      ],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_status.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($mainConfig) {
        return $mainConfig;
      });

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'status' => [
          'audit_status_enabled' => 1,
        ],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayHasKey('enabled', $subSetCalls);
    $this->assertEquals(1, $subSetCalls['enabled']);
  }

  /**
   * Tests submitForm skips submodules with provider 'audit'.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitFormSkipsAuditProviderSubmodules(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $definitions = [
      'internal' => [
        'id' => 'internal',
        'label' => 'Internal',
        'provider' => 'audit',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'option' => ['#type' => 'checkbox'],
    ]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['internal' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($mainConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
    ]);

    // Should not throw; audit provider is skipped.
    $form->submitForm($formArray, $form_state);

    // Verify only audit.settings keys were set.
    $this->assertArrayNotHasKey('audit.option', $mainSetCalls);
  }

  /**
   * Tests submitForm skips submodules without config forms.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitFormSkipsSubmodulesWithoutConfigForms(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $definitions = [
      'noconfig' => [
        'id' => 'noconfig',
        'label' => 'No Config',
        'provider' => 'audit_noconfig',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['noconfig' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturn($mainConfig);
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
    ]);

    // Should not throw even though there's no config form.
    $form->submitForm($formArray, $form_state);
    $this->addToAssertionCount(1);
  }

  /**
   * Tests submitForm handles processConfigurationValue returning NULL.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   */
  public function testSubmitFormSkipsNullProcessedValues(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $subSetCalls = [];
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($subConfig, &$subSetCalls) {
        $subSetCalls[$key] = $value;
        return $subConfig;
      });
    $subConfig->method('save')->willReturn($subConfig);

    $definitions = [
      'test' => [
        'id' => 'test',
        'label' => 'Test',
        'provider' => 'audit_test',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'info_item' => [
        '#type' => 'item',
        '#title' => 'Info',
      ],
      'real_setting' => [
        '#type' => 'textfield',
        '#title' => 'Real',
      ],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        if ($key === 'info_item') {
          return NULL;
        }
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['test' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_test.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'test' => [
          'audit_test_info_item' => 'ignored',
          'audit_test_real_setting' => 'value123',
        ],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayNotHasKey('info_item', $subSetCalls);
    $this->assertArrayHasKey('real_setting', $subSetCalls);
    $this->assertEquals('value123', $subSetCalls['real_setting']);
  }

  /**
   * Tests submitForm flattens container element values.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   * @covers ::saveFlattenedConfigValues
   */
  public function testSubmitFormFlattensContainerValues(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $subSetCalls = [];
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($subConfig, &$subSetCalls) {
        $subSetCalls[$key] = $value;
        return $subConfig;
      });
    $subConfig->method('save')->willReturn($subConfig);

    $definitions = [
      'complex' => [
        'id' => 'complex',
        'label' => 'Complex',
        'provider' => 'audit_complex',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'container_group' => [
        '#type' => 'details',
        '#title' => 'Container Group',
      ],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['complex' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_complex.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'complex' => [
          'audit_complex_container_group' => [
            'sub_key_a' => 'value_a',
            'sub_key_b' => 'value_b',
          ],
        ],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayHasKey('sub_key_a', $subSetCalls);
    $this->assertEquals('value_a', $subSetCalls['sub_key_a']);
    $this->assertArrayHasKey('sub_key_b', $subSetCalls);
    $this->assertEquals('value_b', $subSetCalls['sub_key_b']);
  }

  /**
   * Tests submitForm saves non-container arrays directly.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   */
  public function testSubmitFormSavesNonContainerArraysDirectly(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $subSetCalls = [];
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($subConfig, &$subSetCalls) {
        $subSetCalls[$key] = $value;
        return $subConfig;
      });
    $subConfig->method('save')->willReturn($subConfig);

    $definitions = [
      'multi' => [
        'id' => 'multi',
        'label' => 'Multi',
        'provider' => 'audit_multi',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'checkboxes_field' => [
        '#type' => 'checkboxes',
        '#title' => 'Checks',
      ],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['multi' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_multi.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'multi' => [
          'audit_multi_checkboxes_field' => ['opt_a', 'opt_b'],
        ],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayHasKey('checkboxes_field', $subSetCalls);
    $this->assertEquals(['opt_a', 'opt_b'], $subSetCalls['checkboxes_field']);
  }

  /**
   * Tests submitForm does not save same provider twice.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   */
  public function testSubmitFormDoesNotSaveSameProviderTwice(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $saveCount = 0;
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')->willReturnSelf();
    $subConfig->method('save')
      ->willReturnCallback(function () use ($subConfig, &$saveCount) {
        $saveCount++;
        return $subConfig;
      });

    $definitions = [
      'plugin_a' => [
        'id' => 'plugin_a',
        'label' => 'Plugin A',
        'provider' => 'audit_shared',
      ],
      'plugin_b' => [
        'id' => 'plugin_b',
        'label' => 'Plugin B',
        'provider' => 'audit_shared',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'opt' => ['#type' => 'checkbox'],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['plugin_a' => $analyzer, 'plugin_b' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_shared.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'plugin_a' => ['audit_shared_opt' => 1],
        'plugin_b' => ['audit_shared_opt' => 0],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    // Provider should only be saved once.
    $this->assertEquals(1, $saveCount);
  }

  /**
   * Tests submitForm flattened container skips NULL sub-values.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   * @covers ::saveFlattenedConfigValues
   */
  public function testSubmitFormFlattenedContainerSkipsNullSubValues(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $subSetCalls = [];
    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use ($subConfig, &$subSetCalls) {
        $subSetCalls[$key] = $value;
        return $subConfig;
      });
    $subConfig->method('save')->willReturn($subConfig);

    $definitions = [
      'mixed_container' => [
        'id' => 'mixed_container',
        'label' => 'Mixed',
        'provider' => 'audit_mixed',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'group' => [
        '#type' => 'fieldset',
        '#title' => 'Group',
      ],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        // Container-level call returns the array as-is.
        if ($key === 'group') {
          return $value;
        }
        // Sub-key 'info_only' returns NULL (skip).
        if ($key === 'info_only') {
          return NULL;
        }
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['mixed_container' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_mixed.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      'submodules' => [
        'mixed_container' => [
          'audit_mixed_group' => [
            'info_only' => 'some info',
            'real_value' => 'saved',
          ],
        ],
      ],
    ]);

    $form->submitForm($formArray, $form_state);

    $this->assertArrayNotHasKey('info_only', $subSetCalls);
    $this->assertArrayHasKey('real_value', $subSetCalls);
    $this->assertEquals('saved', $subSetCalls['real_value']);
  }

  /**
   * Tests testDruscanConnection with partial empty fields.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionPartialEmptyFields(): void {
    $form = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'key',
      'druscan_environment_api_key' => '',
    ]);

    $response = $this->form->testDruscanConnection($form, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--error',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'Please fill in all DruScan fields',
      $commands[0]['data']
    );
  }

  /**
   * Tests testDruscanConnection with 429 and missing message in body.
   *
   * @covers ::testDruscanConnection
   * @covers ::buildTestPayload
   * @covers ::sendDruscanTestRequest
   * @covers ::parseConnectionResponse
   * @covers ::buildConnectionResultMarkup
   */
  public function testTestDruscanConnectionRateLimitedUnknownInterval(): void {
    $httpBody = $this->createMock(StreamInterface::class);
    $httpBody->method('__toString')->willReturn(json_encode([]));

    $httpResponse = $this->createMock(ResponseInterface::class);
    $httpResponse->method('getStatusCode')->willReturn(429);
    $httpResponse->method('getBody')->willReturn($httpBody);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('request')->willReturn($httpResponse);

    $this->druscanClient->method('buildPayload')->willReturn([
      'scores' => [['category' => 'test', 'score' => 50]],
    ]);

    $form = new AuditSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([

      'druscan_project_api_key' => 'key',
      'druscan_environment_api_key' => 'env-key',
    ]);

    $response = $form->testDruscanConnection($formArray, $form_state);

    $commands = $response->getCommands();
    $this->assertStringContainsString(
      'messages--warning',
      $commands[0]['data']
    );
    $this->assertStringContainsString(
      'HTTP 429',
      $commands[0]['data']
    );
  }

  /**
   * Tests buildForm submodules section has correct attributes.
   *
   * @covers ::buildForm
   * @covers ::buildSubmodulesSection
   */
  public function testBuildFormSubmodulesSectionAttributes(): void {
    $form = $this->buildTestForm();

    $this->assertArrayHasKey('submodules', $form);
    $submodules = $form['submodules'];
    $this->assertEquals('details', $submodules['#type']);
    $this->assertTrue($submodules['#open']);
    $this->assertEquals(-80, $submodules['#weight']);
    $this->assertTrue($submodules['#tree']);
  }

  /**
   * Tests submitForm handles missing submodules values gracefully.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   * @covers ::saveProviderConfigValues
   */
  public function testSubmitFormHandlesMissingSubmodulesValues(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
      ],
    ];

    $subConfig = $this->createMock(Config::class);
    $subConfig->method('get')->willReturn(NULL);
    $subConfig->method('set')->willReturnSelf();
    $subConfig->method('save')->willReturnSelf();

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([
      'opt' => ['#type' => 'checkbox'],
    ]);
    $analyzer->method('processConfigurationValue')
      ->willReturnCallback(function (string $key, mixed $value): mixed {
        return $value;
      });

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->willReturnCallback(function (string $name) use ($mainConfig, $subConfig) {
        if ($name === 'audit_status.settings') {
          return $subConfig;
        }
        return $mainConfig;
      });
    $configFactory->method('get')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      // No submodules key at all.
    ]);

    // Should handle gracefully without errors.
    $form->submitForm($formArray, $form_state);
    $this->addToAssertionCount(1);
  }

  /**
   * Tests submitForm handles missing score_multipliers gracefully.
   *
   * @covers ::submitForm
   * @covers ::saveScoreMultipliers
   * @covers ::saveSubmoduleConfigurations
   */
  public function testSubmitFormHandlesMissingScoreMultipliers(): void {
    $mainSetCalls = [];
    $mainConfig = $this->createTrackingConfig($mainSetCalls);

    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'provider' => 'audit_status',
      ],
    ];

    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('buildConfigurationForm')->willReturn([]);

    $pluginManager = $this->createPluginManagerWithDefinitions(
      $definitions,
      ['status' => $analyzer]
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')
      ->with('audit.settings')
      ->willReturn($mainConfig);
    $configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($mainConfig);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );

    $formArray = [];
    $form_state = new FormState();
    $form_state->setValues([
      'druscan_enabled' => 0,

      'druscan_project_api_key' => '',
      'druscan_environment_api_key' => '',
      'user_type' => 'mixed',
      'scan_directories' => 'web/modules/custom',
      'exclude_patterns' => '*Test.php',
      'execution_timeout' => 60,
      // No score_multipliers key.
    ]);

    $form->submitForm($formArray, $form_state);

    // Should not have any multiplier keys.
    $this->assertArrayNotHasKey('multipliers.status', $mainSetCalls);
  }

  /**
   * Builds the form with the given stored values and settings.php overrides.
   *
   * @param array<string, mixed> $values
   *   Stored config values, keyed by config key.
   * @param array<int, string> $overridden
   *   Config keys that settings.php overrides.
   *
   * @return array<string, mixed>
   *   The built form array.
   */
  protected function buildFormWithOverrides(array $values, array $overridden): array {
    $config = $this->createMock(Config::class);
    $config->method('get')
      ->willReturnCallback(fn (string $key): mixed => $values[$key] ?? NULL);
    $config->method('hasOverrides')
      ->willReturnCallback(fn (string $key = ''): bool => in_array($key, $overridden, TRUE));

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('audit.settings')->willReturn($config);
    $configFactory->method('getEditable')->with('audit.settings')->willReturn($config);

    $form = new AuditSettingsForm(
      $configFactory,
      $this->typedConfigManager,
      $this->pluginManager,
      $this->httpClient,
      $this->druscanClient,
    );
    $formArray = [];
    return $form->buildForm($formArray, new FormState());
  }

  /**
   * Pins the DruScan section when settings.php overrides every setting.
   *
   * @covers ::buildDruscanSection
   */
  public function testDruscanSectionWhenEverythingIsOverridden(): void {
    $form = $this->buildFormWithOverrides(
      ['druscan.enabled' => FALSE, 'druscan.project_api_key' => 'p', 'druscan.environment_api_key' => 'e'],
      ['druscan.enabled', 'druscan.project_api_key', 'druscan.environment_api_key'],
    );
    $section = $form['druscan'];

    // The overridden value wins over the stored one for the details state.
    $element_keys = array_values(array_filter(array_keys($section), fn ($key) => !str_starts_with((string) $key, '#')));
    $this->assertSame([
      'druscan_enabled',
      'druscan_project_api_key',
      'druscan_environment_api_key',
      'druscan_test_connection',
      'druscan_connection_result',
    ], $element_keys);
    $this->assertTrue($section['druscan_enabled']['#disabled']);
    $this->assertSame(
      'This setting is defined in <code>settings.php</code> and cannot be modified from this form.',
      (string) $section['druscan_enabled']['#description']
    );

    $visible_only = ['visible' => [':input[name="druscan_enabled"]' => ['checked' => TRUE]]];
    $this->assertSame('item', $section['druscan_project_api_key']['#type']);
    $this->assertSame('Project API Key', (string) $section['druscan_project_api_key']['#title']);
    $this->assertSame(
      '<em>The Project API Key is defined in <code>settings.php</code> and cannot be modified from this form.</em>',
      (string) $section['druscan_project_api_key']['#markup']
    );
    $this->assertSame($visible_only, $section['druscan_project_api_key']['#states']);

    $this->assertSame('item', $section['druscan_environment_api_key']['#type']);
    $this->assertSame('Environment API Key', (string) $section['druscan_environment_api_key']['#title']);
    $this->assertSame(
      '<em>The Environment API Key is defined in <code>settings.php</code> and cannot be modified from this form.</em>',
      (string) $section['druscan_environment_api_key']['#markup']
    );
    $this->assertSame($visible_only, $section['druscan_environment_api_key']['#states']);
  }

  /**
   * Pins the key fields when nothing is overridden and keys are stored.
   *
   * @covers ::buildDruscanSection
   */
  public function testDruscanKeyFieldsWhenKeysAreStored(): void {
    $form = $this->buildFormWithOverrides(
      ['druscan.enabled' => TRUE, 'druscan.project_api_key' => 'p', 'druscan.environment_api_key' => ''],
      [],
    );
    $section = $form['druscan'];

    $this->assertTrue($section['#open']);
    $this->assertArrayNotHasKey('#disabled', $section['druscan_enabled']);
    $this->assertArrayNotHasKey('#description', $section['druscan_enabled']);

    $project = $section['druscan_project_api_key'];
    $this->assertSame('password', $project['#type']);
    $this->assertSame(['autocomplete' => 'off'], $project['#attributes']);
    $this->assertSame('A key is saved. Leave empty to keep it.', (string) $project['#placeholder']);
    $this->assertSame(255, $project['#maxlength']);
    $condition = [':input[name="druscan_enabled"]' => ['checked' => TRUE]];
    $this->assertSame(['visible' => $condition, 'required' => $condition], $project['#states']);

    $environment = $section['druscan_environment_api_key'];
    $this->assertSame('password', $environment['#type']);
    $this->assertSame('druscan_env_f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c3b2a1f0e9', $environment['#placeholder']);
    $this->assertSame(255, $environment['#maxlength']);
    $this->assertSame(['visible' => $condition, 'required' => $condition], $environment['#states']);
    $this->assertSame(
      "\$config['audit.settings']['druscan']['environment_api_key'] = 'your-environment-token-here';",
      $environment['#description']['example']['code']['value']['#plain_text']
    );
  }

}
