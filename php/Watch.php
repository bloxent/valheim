<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Database\Eloquent\Builder;
use Throwable;

/** Every minute, inside the scheduler: only asks what there is to do and hands it to the queue. */
final class Watch
{
    /** Asked before anything runs: is something due or read, or is there something old to forget? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => self::plans()->exists() || Jobs::waits() || self::old()->exists(), false, false);
    }

    /** @return Builder<Plan> */
    private static function plans(): Builder
    {
        return Plan::query()->where(fn (Builder $some) => $some->where('next_at', '<=', time())->orWhere('keeps', true));
    }

    /** What is done is remembered for a while, for the list on the page. @return Builder<Job> */
    private static function old(): Builder
    {
        return Job::query()->whereIn('status', ['done', 'failed'])->where('updated_at', '<', now()->subDays(60));
    }

    public static function tick(): void
    {
        try {
            Jobs::waits() && Round::dispatch();
            foreach (self::plans()->pluck('server_id') as $server) {
                Look::dispatch((int) $server);
            }
            self::old()->limit(500)->delete();
        } catch (Throwable $problem) {
            // During an update or a removal the tables can be missing.
            logger()->warning('valheim: the minute could not be looked at', ['problem' => $problem->getMessage()]);
        }
    }
}
