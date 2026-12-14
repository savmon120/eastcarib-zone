<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel\Plugin\Mail;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests attachments embedded in a multipart/mixed body.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class EmbeddedAttachmentTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'smtp']);
  }

  /**
   * Tests that an encoded attachment part is attached to the message.
   *
   * The attachment is generated from content, as a mail formatter does for a
   * calendar invite, so there is no file on disk and no params attachment.
   */
  public function testEncodedAttachmentPart3619941(): void {
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nSUMMARY:Meeting\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    $body = implode("\n", [
      '--b3619941',
      'Content-Type: text/plain; charset=UTF-8',
      '',
      'See the attached invite.',
      '--b3619941',
      'Content-Type: text/calendar; charset=UTF-8; method=REQUEST; name="invite.ics"',
      'Content-Transfer-Encoding: base64',
      'Content-Disposition: attachment; filename="invite.ics"',
      '',
      chunk_split(base64_encode($ics), 76, "\n"),
      '--b3619941--',
    ]);
    $message = [
      'to' => 'to@example.com',
      'from' => 'from@example.com',
      'subject' => 'Invite',
      'body' => $body,
      'headers' => [
        'Content-Type' => 'multipart/mixed; boundary="b3619941"',
        'From' => 'from@example.com',
      ],
      'params' => [],
    ];

    $mail_system = CapturingSmtpMailSystem::create($this->container, [], 'SMTPMailSystem', []);
    $this->assertTrue($mail_system->mail($message));

    $attachments = $mail_system->sent['mailer']->getAttachments();
    $this->assertCount(1, $attachments);
    // PHPMailer attachment: [content, filename, name, encoding, type, ...].
    $this->assertSame($ics, $attachments[0][0]);
    $this->assertSame('invite.ics', $attachments[0][2]);
    $this->assertSame('text/calendar', $attachments[0][4]);
  }

}
