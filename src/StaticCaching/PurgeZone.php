<?php

namespace Kraenkvisuell\StatamicReps\StaticCaching;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Kraenkvisuell\StatamicReps\Reps;
use Throwable;

/**
 * Purges the whole Bunny pull zone once the warm queues are empty (BunnyPurge::later(): too many
 * single URLs for Bunny's rate limit). Until then it checks again every minute, for at most two
 * hours; then it purges anyway. Waits only for queues of their own (Statamic's
 * static_caching.warm_queue, kraenk-statamic-reps.static_caching.warm_queue): on the default queue
 * it would wait for itself.
 */
class PurgeZone implements ShouldQueue
{
    use Queueable;

    public int $until;

    public function __construct()
    {
        $this->until = now()->addHours(2)->getTimestamp();
    }

    /** Releasing counts as an attempt: the deadline replaces the worker's --tries. */
    public function retryUntil(): int
    {
        return $this->until + 600;
    }

    public function handle(): void
    {
        if (time() < $this->until && $this->warming()) {
            $this->release(60);

            return;
        }

        Cache::forget(BunnyPurge::PENDING);
        BunnyPurge::all();
    }

    protected function warming(): bool
    {
        $connection = config('statamic.static_caching.warm_queue_connection') ?? config('queue.default');
        $default = config("queue.connections.$connection.queue", 'default');

        try {
            return collect([config('statamic.static_caching.warm_queue'), Reps::config('static_caching.warm_queue')])
                ->filter(fn ($queue) => $queue && $queue !== $default)
                ->unique()
                ->contains(fn ($queue) => Queue::connection($connection)->size($queue) > 0);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
