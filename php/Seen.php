<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Database\Eloquent\Model;

/**
 * What the log of a server said so far.
 *
 * @property int $server_id
 * @property array<string, mixed> $data
 */
final class Seen extends Model
{
    protected $table = 'valheim_seen';

    protected $primaryKey = 'server_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['data' => 'array'];
}
