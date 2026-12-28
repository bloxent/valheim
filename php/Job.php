<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Something that changes the server, step by step: stop, do it, start again.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $kind
 * @property string $status
 * @property string $step
 * @property string|null $note
 * @property int $tick
 * @property array<string, mixed> $data
 * @property \Carbon\CarbonInterface $created_at
 * @property \Carbon\CarbonInterface $updated_at
 */
final class Job extends Model
{
    protected $attributes = ['tick' => 0];

    protected $table = 'valheim_jobs';

    protected $guarded = [];

    protected $casts = ['data' => 'array'];

    protected static function booted(): void
    {
        // What is over needs no more than the list on the page shows, but for one whose way back is still to be walked.
        self::saving(function (self $job): void {
            if ($job->status !== 'running') {
                $job->data = array_diff_key($job->data, $job->note === 'half' ? ['do' => 0] : ['do' => 0, 's' => 0]);
            }
        });
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return $this->user_id === null ? null : User::query()->find($this->user_id);
    }

    public static function running(Server $server): ?self
    {
        // A job that only waits to look at what it wrote once more stands in nobody's way.
        return self::query()->where('server_id', $server->id)->where('status', 'running')->where('data', 'not like', '%"check":%')->first();
    }

    /** One that broke off in the middle, and whose way back did too. */
    public static function half(Server $server): ?self
    {
        return self::query()->where(['server_id' => $server->id, 'status' => 'failed', 'note' => 'half'])->latest('id')->first();
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'status' => $this->status, 'step' => $this->step, 'note' => $this->note, 'at' => $this->created_at->toAtomString(),
            'about' => (object) ($this->data['about'] ?? []), 'with' => (object) ($this->data['with'] ?? []), 'part' => count($this->data['do'] ?? []) > 2 ? [(int) ($this->data['i'] ?? 0) + 1, count($this->data['do'])] : null];
    }
}
