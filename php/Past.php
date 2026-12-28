<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The settings as they were before a change. Never with a password in it.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property array<string, ?string> $data
 * @property \Carbon\CarbonInterface $created_at
 */
final class Past extends Model
{
    private const int MOST = 50;

    protected $table = 'valheim_past';

    protected $guarded = [];

    protected $casts = ['data' => 'array'];

    /** @param array<string, ?string> $values */
    public static function keep(Server $server, ?User $user, array $values): void
    {
        self::query()->create(['server_id' => $server->id, 'user_id' => $user?->id, 'data' => $values]);
        $old = self::query()->where('server_id', $server->id)->latest('id')->skip(self::MOST)->take(100)->pluck('id');
        $old->isEmpty() || self::query()->whereIn('id', $old)->delete();
    }

    /** @return list<array{id: int, at: string}> */
    public static function of(Server $server): array
    {
        return self::query()->where('server_id', $server->id)->latest('id')->limit(self::MOST)->get(['id', 'created_at'])->map(fn (self $one): array => ['id' => $one->id, 'at' => $one->created_at->toAtomString()])->all();
    }
}
