<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ShelfReminderMail extends ReaderMail
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('emails.reminder.subject'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.shelf-reminder');
    }
}
