<?php

namespace App\Listeners;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Resend\Laravel\Events\EmailReceived;
use Symfony\Component\Mime\Address;

/**
 * Mail sent to any @livrolog.com address lands in Resend (the domain's MX), which only keeps it in
 * its dashboard. This forwards each one to a real inbox; replying there answers the original sender.
 */
class ForwardReceivedEmail
{
    public function handle(EmailReceived $event): void
    {
        $to = config('services.resend.forward_to');
        $id = $event->payload['data']['email_id'] ?? null;

        // Without the signing secret the package skips signature checks, so never act on those calls
        if (! $to || ! $id || ! config('resend.webhook.secret')) {
            return;
        }

        $receiving = app('resend')->emails->receiving;
        $email = $receiving->get($id);
        $sender = Address::create($email->from);
        $attachments = $email->attachments ? $receiving->attachments->list($id) : [];

        Mail::html($email->html ?? nl2br(e($email->text ?? '')), function (Message $message) use ($to, $email, $sender, $attachments) {
            $message->to($to)
                ->from(config('mail.from.address'), ($sender->getName() ?: $sender->getAddress()).' via LivroLog')
                ->replyTo($sender->getAddress(), $sender->getName())
                ->subject($email->subject ?: '(no subject)');

            // Download links expire after an hour, so they are fetched right away
            foreach ($attachments as $file) {
                $message->attachData(Http::get($file->download_url)->throw()->body(), $file->filename, ['mime' => $file->content_type]);
            }
        });
    }
}
