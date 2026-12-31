<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Mail we send on our own initiative, so every one of them carries an unsubscribe link
 */
abstract class ReaderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $unsubscribeUrl;

    public function __construct(public User $reader)
    {
        $this->to($reader->email, $reader->display_name);
        $this->locale(self::localeOf($reader));

        // Signed without the host: Laravel does not see the public one behind every proxy
        $this->unsubscribeUrl = rtrim(config('app.url'), '/')
            .URL::signedRoute('emails.unsubscribe', ['user' => $reader->id], absolute: false);
    }

    /**
     * These mails exist in Portuguese and English only
     */
    public static function localeOf(User $reader): string
    {
        return str_starts_with(strtolower((string) $reader->locale), 'pt') ? 'pt' : 'en';
    }

    /**
     * Unsubscribe button of the mail client itself (RFC 8058); Gmail and Yahoo require it from bulk senders
     */
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
