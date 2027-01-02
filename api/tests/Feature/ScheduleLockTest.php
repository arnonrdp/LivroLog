<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ScheduleLockTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A deploy kills the queue worker without releasing its lock, which once stopped the imports
     */
    public function test_the_lock_of_a_killed_worker_does_not_hold_the_queue(): void
    {
        // The same store as in production: its locks live in cache_locks, which cache:clear does not touch
        config(['cache.default' => 'database']);
        Artisan::call('schedule:list');
        $worker = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains($event->command, 'queue:work'));

        $this->assertTrue($worker->mutex->create($worker));
        $this->assertFalse($worker->mutex->create($worker));
        $this->travel(11)->minutes();
        $this->assertTrue($worker->mutex->create($worker), 'The lock expires by itself');

        // What the container runs when it starts
        Artisan::call('schedule:clear-cache');
        $this->assertTrue($worker->mutex->create($worker), 'The start of the container releases it');
    }
}
