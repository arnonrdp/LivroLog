<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MonthlyDigestMail extends ReaderMail
{
    /**
     * @param  list<string>  $readTitles
     */
    public function __construct(User $reader, public array $readTitles, public int $addedCount)
    {
        parent::__construct($reader);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('emails.digest.subject'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.monthly-digest');
    }
}
