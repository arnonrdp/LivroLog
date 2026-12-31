<?php

namespace Tests\Feature;

use App\Mail\MonthlyDigestMail;
use App\Mail\ShelfReminderMail;
use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReaderMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2027-03-01 13:00:00');
        config(['mail.shelf_reminder' => true, 'mail.monthly_digest' => true]);
    }

    private function reader(array $attributes = []): User
    {
        return User::factory()->create(['created_at' => now()->subDays(2)->subHour(), 'locale' => 'pt-BR', ...$attributes]);
    }

    public function test_both_mails_are_off_by_default(): void
    {
        $defaults = require config_path('mail.php');
        $this->assertFalse($defaults['shelf_reminder']);
        $this->assertFalse($defaults['monthly_digest']);

        config(['mail.shelf_reminder' => false, 'mail.monthly_digest' => false]);
        $this->reader();
        $this->reader()->books()->attach(Book::factory()->create()->id, ['added_at' => '2027-02-10', 'reading_status' => 'reading']);

        $this->artisan('emails:shelf-reminder')->assertSuccessful();
        $this->artisan('emails:monthly-digest')->assertSuccessful();

        Mail::assertNothingOutgoing();
    }

    public function test_reminder_goes_once_to_new_readers_with_an_empty_shelf(): void
    {
        $empty = $this->reader();
        $this->reader(['created_at' => now()->subDay()]);
        $this->reader(['created_at' => now()->subDays(5)]);
        $this->reader(['email_verified_at' => null]);
        $gone = $this->reader();
        User::whereKey($gone->id)->toBase()->update(['emails_unsubscribed_at' => now()]);
        $this->reader()->books()->attach(Book::factory()->create()->id, ['added_at' => now()]);

        $this->artisan('emails:shelf-reminder')->assertSuccessful();
        $this->artisan('emails:shelf-reminder')->assertSuccessful();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ShelfReminderMail::class, fn (ShelfReminderMail $mail) => $mail->hasTo($empty->email));
    }

    public function test_digest_covers_last_month_and_skips_readers_without_news(): void
    {
        [$read, $added, $old] = Book::factory()->count(3)->create();
        $reader = $this->reader();
        $reader->books()->attach($read->id, ['added_at' => '2026-05-01', 'read_at' => '2027-02-01', 'reading_status' => 'read']);
        $reader->books()->attach($added->id, ['added_at' => '2027-02-10', 'reading_status' => 'reading']);
        $reader->books()->attach($old->id, ['added_at' => '2027-01-31', 'read_at' => '2027-01-31', 'reading_status' => 'read']);
        $this->reader();

        $this->artisan('emails:monthly-digest')->assertSuccessful();
        $this->artisan('emails:monthly-digest')->assertSuccessful();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(MonthlyDigestMail::class, fn (MonthlyDigestMail $mail) => $mail->hasTo($reader->email)
            && $mail->readTitles === [$read->title] && $mail->addedCount === 1);
    }

    public function test_mails_follow_the_reader_language_and_carry_the_unsubscribe_link(): void
    {
        $reminder = new ShelfReminderMail($this->reader(['display_name' => 'Ana']));
        $reminder->assertHasSubject('Sua estante ainda está vazia');
        $reminder->assertSeeInHtml('Olá, Ana!');
        $reminder->assertSeeInHtml($reminder->unsubscribeUrl);
        $reminder->assertSeeInText($reminder->unsubscribeUrl);
        $this->assertSame("<{$reminder->unsubscribeUrl}>", $reminder->headers()->text['List-Unsubscribe']);

        $digest = new MonthlyDigestMail($this->reader(['locale' => 'ja']), ['Dune', 'Emma'], 3);
        $digest->assertHasSubject('Your month in books on LivroLog');
        $digest->assertSeeInOrderInHtml(['Last month you finished 2 books', 'Dune', 'Emma', '3 books joined your shelf', 'Stop these emails']);
    }

    public function test_unsubscribe_link_asks_first_and_only_the_post_opts_out(): void
    {
        $reader = $this->reader();
        $url = (new ShelfReminderMail($reader))->unsubscribeUrl;

        $this->get($url)->assertOk()->assertSee('Parar de receber');
        $this->assertNull($reader->fresh()->emails_unsubscribed_at);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Pronto.');
        $this->assertNotNull($reader->fresh()->emails_unsubscribed_at);

        $other = $this->reader();
        $this->post(str_replace($reader->id, $other->id, $url))->assertForbidden();
        $this->assertNull($other->fresh()->emails_unsubscribed_at);
    }
}
