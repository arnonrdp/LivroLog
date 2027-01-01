<?php

namespace Tests\Feature;

use App\Exceptions\GoogleBooksDailyLimitException;
use App\Jobs\ImportGoodReadsBooks;
use App\Models\Book;
use App\Models\User;
use App\Services\BrazilianEditionFinder;
use App\Services\GoodReadsImportService;
use App\Services\GoogleBooksQuota;
use App\Services\Providers\GoogleBooksProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleBooksQuotaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.amazon.creators_api.enabled' => false, 'services.amazon.pa_api_key' => null]);
        Carbon::setTestNow('2027-01-15 20:00:00 UTC'); // noon in California
    }

    private function google(int $status, array $body): void
    {
        Http::swap(new HttpFactory);
        Http::fake(['*' => Http::response($body, $status)]);
    }

    /**
     * As Google writes it. Both limits come as a 429 with the same reason.
     */
    private static function limit(string $period): array
    {
        return ['error' => [
            'code' => 429,
            'message' => "Quota exceeded for quota metric 'Queries' and limit 'Queries per {$period}' of service 'books.googleapis.com' for consumer 'project_number:1'.",
            'errors' => [['domain' => 'global', 'reason' => 'rateLimitExceeded']],
        ]];
    }

    #[DataProvider('dailyLimits')]
    public function test_daily_limit_stops_every_query_until_the_day_turns(int $status, array $body): void
    {
        $google = new GoogleBooksProvider;
        $this->google($status, $body);

        $result = $google->search('Duna');
        $this->assertSame([false, true, true], [$result['success'], $result['retry'], $result['daily_limit']]);

        Book::factory()->create(['title' => 'Duna', 'authors' => 'Frank Herbert', 'isbn' => '9789896605858', 'language' => 'pt-BR']);
        $this->google(200, ['items' => [['id' => 'g1', 'volumeInfo' => ['title' => 'Messias de Duna', 'authors' => ['Frank Herbert']]]]]);

        // The import, the search of the site and the finder: none of them asks
        $this->assertTrue($google->search('Duna')['daily_limit']);
        $this->assertThrows(fn () => app(BrazilianEditionFinder::class)->find('Duna', 'Frank Herbert'), GoogleBooksDailyLimitException::class);
        $this->getJson('/books?search=Duna')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.isbn', '9789896605858');
        Http::assertNothingSent();

        // 00:09 and 00:11 in California
        $this->travelTo('2027-01-16 08:09:00 UTC');
        $this->assertFalse($google->search('Duna')['success']);
        $this->travelTo('2027-01-16 08:11:00 UTC');
        $this->assertTrue($google->search('Duna')['success']);

        // The empty answer of the day before was not kept as "nothing found"
        $this->getJson('/books?search=Duna')->assertJsonCount(2, 'data');
    }

    public static function dailyLimits(): array
    {
        return [
            'as it is today' => [429, self::limit('day')],
            'as in the old documentation' => [403, ['error' => ['code' => 403, 'errors' => [['domain' => 'usageLimits', 'reason' => 'dailyLimitExceeded']]]]],
        ];
    }

    public function test_imports_stop_earlier_and_leave_the_rest_to_the_search(): void
    {
        $google = new GoogleBooksProvider;
        $this->google(200, ['items' => [['id' => 'g1', 'volumeInfo' => ['title' => 'Duna', 'authors' => ['Frank Herbert']]]]]);

        // Searches count too: it is one quota for everyone
        foreach (range(1, GoogleBooksQuota::IMPORT_LIMIT - 1) as $i) {
            GoogleBooksQuota::count();
        }
        $this->assertTrue($google->search('Duna', ['import' => true])['success']);
        $this->assertSame(800, GoogleBooksQuota::used());

        $this->assertTrue($google->search('Duna', ['import' => true])['daily_limit']);
        $this->assertThrows(fn () => app(BrazilianEditionFinder::class)->find('Duna', 'Frank Herbert', import: true), GoogleBooksDailyLimitException::class);
        Http::assertSentCount(1);

        // An import started now waits, while whoever searches still gets an answer
        Queue::fake();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/user/goodreads-imports', ['list' => 'Duna - Frank Herbert', 'reading_status' => 'read'])->assertAccepted();
        Queue::pushed(ImportGoodReadsBooks::class)->sole()->handle(app(GoodReadsImportService::class));
        $this->getJson('/user/goodreads-imports/latest')->assertJson(['import' => ['waiting' => 1, 'paused' => true]]);
        $this->assertSame(800, GoogleBooksQuota::used());
        $this->getJson('/books?search=Duna')->assertJsonCount(1, 'data');
        $this->assertSame(801, GoogleBooksQuota::used());

        $this->travelTo('2027-01-16 08:11:00 UTC');
        $this->assertSame(0, GoogleBooksQuota::used());
        $this->assertTrue($google->search('Duna', ['import' => true])['success']);
    }

    public function test_limit_per_minute_is_only_a_pause(): void
    {
        $google = new GoogleBooksProvider;
        $this->google(429, self::limit('minute'));

        $result = $google->search('Duna');

        $this->assertTrue($result['retry']);
        $this->assertArrayNotHasKey('daily_limit', $result);
        $this->assertFalse(GoogleBooksQuota::isOver());
        $google->search('Duna');
        Http::assertSentCount(2);
    }

    public function test_day_turns_at_midnight_pacific_all_year_round(): void
    {
        $renewal = function (string $now): string {
            Carbon::setTestNow($now);

            return GoogleBooksQuota::renewsAt()->format('m-d H:i');
        };

        $this->assertSame('01-16 08:10', $renewal('2027-01-15 20:00:00 UTC'));
        $this->assertSame('07-16 07:10', $renewal('2027-07-15 20:00:00 UTC')); // daylight saving time
        $this->assertSame('01-15 08:10', $renewal('2027-01-15 08:05:00 UTC')); // a late answer of the day before
    }
}
