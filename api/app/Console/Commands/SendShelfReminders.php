<?php

namespace App\Console\Commands;

use App\Mail\ShelfReminderMail;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendShelfReminders extends Command
{
    protected $signature = 'emails:shelf-reminder';

    protected $description = 'Remind readers who signed up 2 days ago and still have an empty shelf (MAIL_SHELF_REMINDER)';

    public function handle(): int
    {
        if (! config('mail.shelf_reminder')) {
            $this->info('Off: set MAIL_SHELF_REMINDER=true to send.');

            return self::SUCCESS;
        }

        // The window closes at 4 days, so turning this on never writes to old accounts, while a
        // missed daily run still catches up
        $readers = User::acceptsEmails()
            ->whereNull('shelf_reminder_sent_at')
            ->whereBetween('created_at', [now()->subDays(4), now()->subDays(2)])
            ->doesntHave('books')
            ->get();

        foreach ($readers as $reader) {
            // Marked first: a crash in between costs one mail, not a repeated one
            User::whereKey($reader->id)->toBase()->update(['shelf_reminder_sent_at' => now()]);
            Mail::queue(new ShelfReminderMail($reader));
        }

        $this->info("Queued {$readers->count()} reminders.");

        return self::SUCCESS;
    }
}
