<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class WorldsController extends Controller
{
    use Guards, Hands;

    private const array NEW = ['required', 'string', 'max:40', 'regex:'.Worlds::NEW];

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::READ);
        $sheet = new Sheet($place);
        $worlds = new Worlds($place, $sheet);
        $now = (new Console($server))->now();
        $open = $worlds->open($now);

        return new JsonResponse(['state' => $now['state'], 'worlds' => $worlds->all($open), 'sure' => $open !== null, 'copies' => $worlds->copies(), 'arrivals' => $worlds->arrivals(), 'folder' => Worlds::ARRIVALS, 'most' => (int) Allowed::limit($server, 'copies', 0),
            'now' => $sheet->world(), 'chooses' => $place->command->open('world', $request->user())]);
    }

    private static function worlds(Place $place): Worlds
    {
        return new Worlds($place, new Sheet($place));
    }

    private static function open(Worlds $worlds, Server $server, string $name): bool
    {
        $open = $worlds->open((new Console($server))->now());

        return $open === null || in_array($name, $open, true);
    }

    private static function name(Request $request, string $key): string
    {
        $name = $request->validate([$key => ['required', 'string', 'max:140']])[$key];
        throw_unless(Worlds::named($name), new Refused('gone', 404));

        return $name;
    }

    public function copy(Request $request, Server $server): JsonResponse
    {
        $worlds = self::worlds($this->may($request, $server, 'worlds', ...self::FILES));
        $of = self::name($request, 'of');
        throw_if($worlds->pieces($of) === [], new Refused('gone', 404));
        $most = (int) Allowed::limit($server, 'copies', 0);
        throw_if($most > 0 && count(array_filter($worlds->copies(), fn (array $copy): bool => $copy['why'] === 'hand')) >= $most, new Refused('most_copies', 403, ['most' => $most]));
        $do = [['type' => 'copy', 'of' => $of, 'why' => 'hand']];
        // The surest copy is one of a world that stands still.
        if (self::open($worlds, $server, $of) && $request->input('later') !== true) {
            return $this->change($request, $server, 'worlds', 'copy', $do, ['name' => $of], self::FILES);
        }

        return $this->beside($request, $server, 'worlds', 'copy', $do, ['name' => $of], self::FILES);
    }

    /** A copy, a backup of the game, an upload or another world comes into place under a name. */
    public function bring(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::FILES);
        $data = $request->validate(['from' => ['required', 'in:copy,auto,world,file'], 'id' => ['required', 'string', 'max:220'], 'as' => ['required', 'string', 'max:100'], 'replace' => ['nullable', 'boolean']]);
        [$from, $id, $as, $replace] = [$data['from'], $data['id'], $data['as'], (bool) ($data['replace'] ?? false)];
        $worlds = self::worlds($place);
        $there = match ($from) {
            'copy' => $worlds->note($id) !== null,
            'file' => Mods::archive($id) ? $place->files->has(Worlds::ARRIVALS."/$id") : Worlds::named($id) && $place->files->has(Worlds::ARRIVALS."/$id.fwl"),
            default => Worlds::named($id) && Worlds::backup($id) === ($from === 'auto') && $worlds->pieces($id) !== [],
        };
        throw_unless($there, new Refused('gone', 404));
        // A new name keeps to the plain signs; one that is there may have others.
        throw_unless(preg_match(Worlds::NEW, $as) === 1 || (Worlds::named($as) && $worlds->pieces($as) !== []), new Refused('value_of', 422, ['name' => 'world']));
        throw_if($worlds->pieces($as) !== [] && ! $replace, new Refused('there', 409, ['name' => $as]));
        throw_if($from === 'world' && $as === $id, new Refused('there', 409, ['name' => $as]));
        $do = [['type' => 'bring', 'from' => $from, 'id' => $id, 'as' => $as, 'replace' => $replace]];

        return self::open($worlds, $server, $as) ? $this->change($request, $server, 'worlds', 'bring', $do, ['name' => $as], self::FILES) : $this->beside($request, $server, 'worlds', 'bring', $do, ['name' => $as], self::FILES);
    }

    public function rename(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::WRITE);
        $of = self::name($request, 'of');
        $as = $request->validate(['as' => self::NEW])['as'];
        $sheet = new Sheet($place);
        $worlds = new Worlds($place, $sheet);
        throw_if($worlds->pieces($of) === [], new Refused('gone', 404));
        throw_if($worlds->pieces($as) !== [], new Refused('there', 409, ['name' => $as]));
        $do = ['type' => 'rename', 'of' => $of, 'as' => $as];
        $rights = self::WRITE;
        if ($sheet->world() === $of) {
            // The start command follows, or the game would begin a new world under the old name.
            $sheet->plan(['world' => $as], $request->user());
            $do = [...$sheet->task(['world' => $as]), ...$do];
            $rights[] = 'startup.update';
        }

        return self::open($worlds, $server, $of) ? $this->change($request, $server, 'worlds', 'rename', [$do], ['name' => $as], $rights) : $this->beside($request, $server, 'worlds', 'rename', [$do], ['name' => $as], $rights);
    }

    /** Another world at the next start. */
    public function choose(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::READ);
        $name = self::name($request, 'name');
        $sheet = new Sheet($place);
        throw_if(new Worlds($place, $sheet)->pieces($name) === [] || Worlds::backup($name), new Refused('gone', 404));
        throw_if($name === $sheet->world(), new Refused('used'));

        return $this->next($request, $server, $sheet, 'choose', $name, null);
    }

    /** A world from its first day, with a seed or without. */
    public function fresh(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::WRITE);
        $data = $request->validate(['name' => self::NEW, 'seed' => ['nullable', 'string', 'regex:'.Seed::WORD]]);
        $sheet = new Sheet($place);
        // An old one of this name would be continued, not begun.
        throw_if(array_any(new Worlds($place, $sheet)->names(), fn (string $one): bool => mb_strtolower($one) === mb_strtolower($data['name'])), new Refused('there', 409, ['name' => $data['name']]));

        return $this->next($request, $server, $sheet, 'fresh', $data['name'], $data['seed'] ?? null);
    }

    private function next(Request $request, Server $server, Sheet $sheet, string $kind, string $name, ?string $seed): JsonResponse
    {
        $values = ['world' => $name];
        $sheet->plan($values, $request->user());
        $do = $kind === 'fresh' ? ['name' => $name, 'seed' => $seed, ...$sheet->task($values), 'type' => 'fresh'] : $sheet->task($values);

        return $this->change($request, $server, 'worlds', $kind, [$do], ['name' => $name], ['startup.update', ...($kind === 'fresh' ? self::WRITE : self::READ)]);
    }

    public function drop(Request $request, Server $server): JsonResponse
    {
        $worlds = self::worlds($this->may($request, $server, 'worlds', ...self::FILES));
        $of = self::name($request, 'of');
        throw_if($worlds->pieces($of) === [], new Refused('gone', 404));
        throw_if(self::open($worlds, $server, $of), new Refused('open'));

        return $this->beside($request, $server, 'worlds', 'drop', [['type' => 'drop', 'of' => $of]], ['name' => $of], self::FILES);
    }

    public function link(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::READ);
        $copy = (string) $request->validate(['copy' => ['required', 'string', 'max:40']])['copy'];
        throw_unless((self::worlds($place)->note($copy)['packed'] ?? false) && $place->files->has(Worlds::COPIES."/$copy/world.tar.gz"), new Refused('gone', 404));

        return new JsonResponse(['url' => $this->download($request, $server, Worlds::COPIES."/$copy/world.tar.gz")]);
    }

    public function upload(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'worlds', ...self::FILES);

        return new JsonResponse($this->uploading($request, $server, Worlds::ARRIVALS));
    }

    /** A copy or an upload goes for good. */
    public function forget(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'worlds', ...self::FILES);
        $data = $request->validate(['what' => ['required', 'in:copy,file'], 'id' => ['required', 'string', 'max:220']]);
        [$copy, $id] = [$data['what'] === 'copy', $data['id']];
        throw_unless($copy ? preg_match(Keep::STAMP, $id) === 1 : Mods::archive($id) || Worlds::named(preg_replace('/\.(?:db|fwl)$/D', '', $id)), new Refused('gone', 404));
        $this->alone($server, function () use ($place, $copy, $id): void {
            $some = $copy ? [Worlds::COPIES."/$id"] : array_map(fn (string $end): string => Worlds::ARRIVALS."/$id$end", ['', '.db', '.fwl']);
            $some = array_values(array_filter($some, $place->files->has(...)));
            throw_if($some === [], new Refused('gone', 404));
            $place->files->remove(...$some);
        });
        $this->log($server, $copy ? 'copy_dropped' : 'upload_dropped', ['name' => $id]);

        return new JsonResponse(['ok' => true]);
    }
}
