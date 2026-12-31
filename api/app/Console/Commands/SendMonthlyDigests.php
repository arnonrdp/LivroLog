<?php

namespace App\Console\Commands;

use App\Mail\MonthlyDigestMail;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendMonthlyDigests extends Command
{
    protected $signature = 'emails:monthly-digest';

    protected $description = 'Send last month\'s reading summary to readers who had one (MAIL_MONTHLY_DIGEST)';

    public function handle(): int
    {
        if (! config('mail.monthly_digest')) {
            $this->info('Off: set MAIL_MONTHLY_DIGEST=true to send.');

            return self::SUCCESS;
        }

        $month = [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()];
        $queued = 0;

        $readers = User::acceptsEmails()
            ->where(fn ($query) => $query->whereNull('monthly_digest_sent_at')->orWhere('monthly_digest_sent_at', '<', now()->startOfMonth()))
            ->lazyById();

        foreach ($readers as $reader) {
            $read = $reader->books()->wherePivot('reading_status', 'read')->wherePivotBetween('read_at', $month)->orderByPivot('read_at')->pluck('title')->all();
            $added = $reader->books()->wherePivotBetween('added_at', $month)->count();

            // Nothing happened, nothing to say
            if (! $read && ! $added) {
                continue;
            }

            User::whereKey($reader->id)->toBase()->update(['monthly_digest_sent_at' => now()]);
            Mail::queue(new MonthlyDigestMail($reader, $read, $added));
            $queued++;
        }

        $this->info("Queued {$queued} digests.");

        return self::SUCCESS;
    }
}
