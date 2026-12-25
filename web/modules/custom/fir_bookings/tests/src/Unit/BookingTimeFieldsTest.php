<?php

declare(strict_types=1);

namespace Drupal\Tests\fir_bookings\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Form\FormErrorHandlerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\FormValidator;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Utility\CallableResolver;
use Drupal\fir_bookings\Form\BookingFormBase;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Stations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests form option and notice validation for booking time changes.
 */
#[Group('fir_bookings')]
final class BookingTimeFieldsTest extends TestCase {

  private const NOW = 1735725600;

  private int $now = self::NOW;

  /**
   * Saved fir_bookings.settings values.
   */
  private array $settings = [];

  private BookingTimeFieldsHarness $formObject;

  private FormValidator $validator;

  protected function setUp(): void {
    parent::setUp();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(fn(): int => $this->now);
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $name): mixed => $this->settings[$name] ?? NULL);
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);
    $manager = (new \ReflectionClass(BookingManager::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(BookingManager::class, 'time'))->setValue($manager, $clock);
    (new \ReflectionProperty(BookingManager::class, 'configFactory'))->setValue($manager, $config_factory);
    $stations = (new \ReflectionClass(Stations::class))->newInstanceWithoutConstructor();
    $translation = $this->createMock(TranslationInterface::class);
    $this->formObject = new BookingTimeFieldsHarness($manager, $stations);
    $this->formObject->setStringTranslation($translation);
    $this->validator = new FormValidator(
      new RequestStack(),
      $translation,
      $this->createMock(CsrfTokenGenerator::class),
      new NullLogger(),
      $this->createMock(FormErrorHandlerInterface::class),
      new CallableResolver($this->createMock(ClassResolverInterface::class)),
    );
  }

  /**
   * A time excluded for the original date remains valid on a later date.
   */
  public function testChangingDateAllowsAnEarlierTimeOfDay(): void {
    $state = $this->validate('2025-01-02', '09:00', '10:00');
    self::assertSame([], $state->getErrors());
    self::assertSame(strtotime('2025-01-02 09:00 UTC'), $state->get('start'));
  }

  /**
   * The submitted date and time still have to meet the notice requirement.
   */
  public function testNoticeBoundaryIsEnforced(): void {
    $too_early = $this->validate('2025-01-01', '11:45', '13:00');
    self::assertArrayHasKey('start_time', $too_early->getErrors());
    $too_early->clearErrors();

    $at_boundary = $this->validate('2025-01-01', '12:00', '13:00');
    self::assertSame([], $at_boundary->getErrors());
  }

  /**
   * Core must still reject options that were not supplied by the form.
   */
  public function testUnknownTimeIsRejected(): void {
    $state = $this->validate('2025-01-02', '09:07', '10:00');
    self::assertArrayHasKey('start_time', $state->getErrors());
    $state->clearErrors();
  }

  /**
   * Notice is rechecked when a previously built form is submitted.
   */
  public function testCutoffIsRecheckedAtSubmission(): void {
    $state = $this->validate('2025-01-01', '12:00', '13:00', advance: 1);
    self::assertArrayHasKey('start_time', $state->getErrors());
    $state->clearErrors();
  }

  /**
   * Existing bookings can retain times outside the usual 15-minute steps.
   */
  public function testExistingOffStepTimeRemainsAvailable(): void {
    $state = $this->validate('2025-01-02', '14:07', '15:15', '2025-01-01 14:07 UTC');
    self::assertSame([], $state->getErrors());
  }

  /**
   * The notice period is read from the settings, with a safe lower limit.
   */
  public function testNoticeFollowsSettings(): void {
    $manager = $this->formObject->manager();
    self::assertSame(7200, $manager->minNotice());
    self::assertSame(3600, $manager->minLength());
    self::assertSame(0, $manager->maxAdvance());

    $this->settings = ['min_notice' => 30, 'min_length' => 90, 'max_advance_days' => 14];
    self::assertSame(1800, $manager->minNotice());
    self::assertSame(5400, $manager->minLength());
    self::assertSame(14 * 86400, $manager->maxAdvance());
    self::assertSame(self::NOW + 1800, $manager->minimumStartTime());

    $this->settings = ['min_notice' => 0];
    self::assertSame(900, $manager->minNotice());
  }

  /**
   * A shorter notice setting lets earlier starts through validation.
   */
  public function testShorterNoticeAcceptsEarlierStart(): void {
    $this->settings = ['min_notice' => 30];
    // Now is 10:00, so 10:30 is exactly the boundary.
    $state = $this->validate('2025-01-01', '10:30', '12:00');
    self::assertSame([], $state->getErrors());
    $state = $this->validate('2025-01-01', '10:15', '12:00');
    self::assertArrayHasKey('start_time', $state->getErrors());
    $state->clearErrors();
  }

  /**
   * Durations read naturally in messages.
   */
  public function testDescribeDuration(): void {
    self::assertSame('2 hours', BookingManager::describeDuration(7200));
    self::assertSame('1 hour', BookingManager::describeDuration(3600));
    self::assertSame('90 minutes', BookingManager::describeDuration(5400));
    self::assertSame('1 day', BookingManager::describeDuration(86400));
  }

  /**
   * The initial render hides times that cannot be booked.
   */
  public function testInitialRenderHidesEarlyTimes(): void {
    // Now is 2025-01-01 10:00, so the earliest start is 12:00 and the earliest
    // end for a 14:00 booking is 15:00.
    $form = $this->formObject->timeFields(strtotime('2025-01-01 14:00 UTC'), strtotime('2025-01-01 16:00 UTC'));
    $start = BookingFormBase::hideEarlyTimes($form['start_time']);
    $end = BookingFormBase::hideEarlyTimes($form['end_time']);
    self::assertArrayNotHasKey('11:45', $start['#options']);
    self::assertArrayHasKey('12:00', $start['#options']);
    self::assertArrayNotHasKey('14:45', $end['#options']);
    self::assertArrayHasKey('15:00', $end['#options']);
    // The submitted options remain complete.
    self::assertArrayHasKey('08:00', $form['start_time']['#options']);
  }

  /**
   * Validates against the form options built for the original booking date.
   */
  private function validate(string $date, string $start, string $end, string $original = '2025-01-01 14:00 UTC', int $advance = 0): FormState {
    $state = new FormState();
    $state->setValues([
      'start_date' => $date,
      'start_time' => $start,
      'end_date' => $date,
      'end_time' => $end,
    ]);
    $form = $this->formObject->timeFields(strtotime($original), strtotime('2025-01-01 15:15 UTC'));
    $this->now += $advance;
    // FormBuilder normally adds these properties before invoking FormValidator.
    foreach (['start_time', 'end_time'] as $name) {
      $form[$name]['#parents'] = [$name];
      $form[$name]['#value'] = $state->getValue($name);
      $form[$name]['#needs_validation'] = TRUE;
      $form[$name]['#multiple'] = FALSE;
    }
    $form['#validate'] = [[$this->formObject, 'validateForm']];
    $this->validator->validateForm('booking_time_test', $form, $state);
    return $state;
  }

}

/**
 * Exposes the shared fields without requiring a stored booking or API call.
 */
final class BookingTimeFieldsHarness extends BookingFormBase {

  public function getFormId(): string {
    return 'booking_time_test';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  public function timeFields(int $start, int $end): array {
    $form = [];
    $this->addTimeFields($form, $start, $end);
    return $form;
  }

  public function manager(): BookingManager {
    return $this->manager;
  }

}