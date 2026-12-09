<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Resend\Emails\Attachment;
use Resend\Emails\Receiving;
use Resend\Laravel\Events\EmailReceived;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ForwardReceivedEmailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'array',
            'mail.from.address' => 'noreply@livrolog.com',
            'services.resend.forward_to' => 'inbox@example.com',
            'resend.webhook.secret' => 'whsec_test',
        ]);

        $email = Receiving::from([
            'id' => 'em_1',
            'from' => 'Ana Reader <ana@example.org>',
            'to' => ['contato@livrolog.com'],
            'subject' => 'Book suggestion',
            'html' => '<p>Hi there</p>',
            'text' => 'Hi there',
            'attachments' => [['id' => 'att_1']],
        ]);
        $files = [Attachment::from([
            'id' => 'att_1',
            'filename' => 'list.pdf',
            'content_type' => 'application/pdf',
            'download_url' => 'https://files.example/att_1',
        ])];

        // Only the slice of the Resend client the listener touches
        $receiving = new class($email, $files)
        {
            public object $attachments;

            public function __construct(private Receiving $email, array $files)
            {
                $this->attachments = new class($files)
                {
                    public function __construct(private array $files) {}

                    public function list(string $id): array
                    {
                        return $this->files;
                    }
                };
            }

            public function get(string $id): Receiving
            {
                return $this->email;
            }
        };
        $this->app->instance('resend', (object) ['emails' => (object) ['receiving' => $receiving]]);

        Http::fake(['files.example/*' => Http::response('PDF-BYTES')]);
    }

    private function sent(): array
    {
        return array_map(
            fn ($sent) => $sent->getOriginalMessage(),
            iterator_to_array(app('mailer')->getSymfonyTransport()->messages()),
        );
    }

    public function test_received_email_is_forwarded_with_reply_to_the_sender(): void
    {
        EmailReceived::dispatch(['type' => 'email.received', 'data' => ['email_id' => 'em_1']]);

        $this->assertCount(1, $this->sent());
        /** @var Email $mail */
        $mail = $this->sent()[0];
        $this->assertSame('inbox@example.com', $mail->getTo()[0]->getAddress());
        $this->assertSame('ana@example.org', $mail->getReplyTo()[0]->getAddress());
        $this->assertSame('Ana Reader via LivroLog', $mail->getFrom()[0]->getName());
        $this->assertSame('noreply@livrolog.com', $mail->getFrom()[0]->getAddress());
        $this->assertSame('Book suggestion', $mail->getSubject());
        $this->assertStringContainsString('Hi there', $mail->getHtmlBody());
        $this->assertSame('list.pdf', $mail->getAttachments()[0]->getFilename());
        $this->assertSame('PDF-BYTES', $mail->getAttachments()[0]->getBody());
    }

    public function test_nothing_is_forwarded_without_the_webhook_secret(): void
    {
        config(['resend.webhook.secret' => null]);

        EmailReceived::dispatch(['type' => 'email.received', 'data' => ['email_id' => 'em_1']]);

        $this->assertCount(0, $this->sent());
    }
}
