<?php

// A server and an egg of our own on the real panel and a real node, for panel.php. The server is game.py, which only pretends to be the game.
// Whatever begins with valh-, "Valheim test" and the settings of this extension are ours and go away at the end.
declare(strict_types=1);

namespace Plans {
    /** A stand-in for the extension Plans: what the test sets, else open and the default of plans.json. */
    final class Plans
    {
        public static bool $open = true;

        /** @var array<string, mixed> */
        public static array $limits = [];

        public static function open(string $extension, mixed $server): bool
        {
            return self::$open;
        }

        public static function limit(string $extension, mixed $server, string $key): mixed
        {
            return self::$limits[$key] ?? ($key === 'copies' ? 0 : true);
        }
    }
}

namespace ZrzurBot {
    /** A stand-in for Zrzur Bot: it only writes down what it was told. */
    final class Hand
    {
        /** @var list<string> */
        public static array $told = [];

        /** @var list<?string> */
        public static array $links = [];

        public static function event(string $extension, string $kind, mixed $server, array $facts, ?string $url = null): bool
        {
            self::$told[] = "event $kind";
            self::$links[] = $url;

            return true;
        }

        public static function person(string $extension, mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = "person $kind";

            return true;
        }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Pterodactyl\Contracts\Servers\CreatesServers;
    use Pterodactyl\Contracts\Servers\DeletesServers;
    use Pterodactyl\Facades\Daemon;
    use Pterodactyl\Models\Allocation;
    use Pterodactyl\Models\Egg;
    use Pterodactyl\Models\EggVariable;
    use Pterodactyl\Models\Node;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\Subuser;
    use Pterodactyl\Models\User;

    ini_set('memory_limit', '1G');
    require '/app/vendor/autoload.php';
    require __DIR__.'/own.php';
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $own = getenv('VALHX') ?: null;
    if ($own !== null && ! str_starts_with((string) (new ReflectionClass(Valheim\Worlds::class))->getFileName(), $own)) {
        exit("The installed code would be tested, not the one of this folder.\n");
    }
    // Without these a failure outside the tests' own catch ends with code 0, and a panel without a request cannot write the
    // link of the mail that making a subuser sends.
    set_exception_handler(function (Throwable $problem): void {
        echo $problem, "\n";
        exit(1);
    });
    $app->instance('request', Request::create((string) config('app.url')));
    Illuminate\Support\Facades\Notification::fake();
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });

    // The panel's own worker runs the installed code: here nothing is handed to it, and $work does the jobs.
    config(['queue.default' => 'nothing', 'queue.connections.nothing' => ['driver' => 'null']]);
    // Every step of a job, here in this process, with the waiting between them cut short.
    $work = function (int $seconds = 400) use (&$server, &$state, &$until): ?Valheim\Job {
        for ($end = time() + $seconds; time() < $end; usleep(700_000)) {
            $job = Valheim\Job::query()->where('server_id', $server->id)->where('status', 'running')->first();
            if ($job === null) {
                break;
            }
            (new Valheim\Work($job->id, $job->tick))->handle(app(Valheim\Steps::class));
        }

        $job = Valheim\Job::query()->where('server_id', $server->id)->latest('updated_at')->latest('id')->first();
        // The job ends when the start is given; the pretended game needs a moment more.
        ($job?->data['start'] ?? false) && $until(fn (): bool => $state() === 'running', 25);

        return $job;
    };

    $wrong = $asked = 0;
    $is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
        $asked++;
        if ($want !== $got) {
            $wrong++;
            echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
        }
    };
    $last = null;
    $waits = $again = 0;
    $limits = false;
    $ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server, &$ask, &$waits, &$again, &$limits): int {
        $app->forgetScopedInstances();
        // Our stand-ins for Plans and Zrzur Bot count as installed, in this process only.
        $on = $app->make(Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled();
        foreach (['plans', 'zrzurbot'] as $other) {
            $on->has($other) || $on->put($other, $on->get('valheim'));
        }
        $request = Request::create("/api/client/servers/$server->uuid/extensions/valheim$path", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body, JSON_PRESERVE_ZERO_FRACTION));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        if ($user) {
            $app['auth']->guard('web')->setUser($user->fresh());
        }
        $last = $kernel->handle($request);
        // Our own limits start anew for our own people; one test asks whether they are there. The limit of the panel stays as it is: we wait as long as it says.
        if ($last->getStatusCode() === 429 && $user !== null && ! $limits && (int) $last->headers->get('X-RateLimit-Limit') < 100) {
            foreach (['settings', 'players', 'worlds', 'mods', 'server', 'store', 'overview', 'people', 'link'] as $kind) {
                Illuminate\Support\Facades\RateLimiter::clear("valheim-$kind".sha1((string) $user->id));
            }
            if ($again++ < 400) {
                return $ask($user, $method, $path, $body);
            }
        }
        if ($last->getStatusCode() === 429 && ! $limits && $waits < 20) {
            $waits++;
            $pause = min(61, max(1, (int) $last->headers->get('Retry-After', '60')));
            echo "waited {$pause} s for the request limit ($path)\n";
            sleep($pause + 1);

            return $ask($user, $method, $path, $body);
        }
        if ($last->getStatusCode() >= 500) {
            echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
        }

        return $last->getStatusCode();
    };
    $json = function (?string $key = null) use (&$last): mixed {
        return data_get(json_decode((string) $last->getContent(), true), $key);
    };
    $until = function (callable $good, int $seconds = 40): bool {
        for ($end = time() + $seconds; time() < $end; usleep(500_000)) {
            if ($good()) {
                return true;
            }
        }

        return false;
    };

    $clean = function (): void {
        foreach (Server::query()->where('name', 'Valheim test')->get() as $old) {
            app(DeletesServers::class)->withForce()->delete($old);
        }
        $egg = Egg::query()->where('name', 'Valheim test egg')->first();
        if ($egg !== null) {
            EggVariable::query()->where('egg_id', $egg->id)->delete();
            $egg->delete();
        }
        User::query()->where('username', 'like', 'valh-%')->delete();
        Allocation::query()->where('ip_alias', 'valh-test')->delete();
    };
    if (($argv[1] ?? '') === 'clean') {
        $clean();
        exit("Cleaned.\n");
    }
    $clean();

    $admin = User::query()->where('username', 'admin')->firstOrFail();
    $person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "valh-$name", 'email' => "valh-$name@example.test", 'name_first' => 'Valheim', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
    [$owner, $full, $some, $viewer, $stranger] = [$person('owner'), $person('full'), $person('some'), $person('viewer'), $person('stranger')];
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    // The start command of the usual egg, to the letter, with our own program in front.
    $line = 'python game.py ./valheim_server.x86_64 -nographics -batchmode -name "{{SERVER_NAME}}" -port {{SERVER_PORT}} -world "{{WORLD}}" -password "{{PASSWORD}}" -public {{PUBLIC_SERVER}} -saveinterval {{BACKUP_INTERVAL}} -backups {{BACKUP_COUNT}} -backupshort {{BACKUP_SHORTTIME}} -backuplong {{BACKUP_LONGTIME}} $( [[ {{ENABLE_CROSSPLAY}} -eq 1 ]] && echo " -crossplay ") > >(sed -uE "{{CONSOLE_FILTER}}")';
    $egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Valheim test egg', 'description' => 'A pretended server of the game.', 'docker_images' => ['Test' => '~byteprint-valheim-test:1'],
        'startup' => $line, 'script_install' => "#!/bin/bash\n", 'config_startup' => '{"done": "Game server connected"}', 'config_stop' => '^C'])->save();
    $start = ['SERVER_NAME' => ['My Server', 'required|string|max:60', true], 'PASSWORD' => ['let-me-in', 'required|string|min:5|max:20', true], 'WORLD' => ['Midgard', 'required|string|max:20', true], 'PUBLIC_SERVER' => ['1', 'required|boolean', true], 'ENABLE_CROSSPLAY' => ['0', 'required|boolean', true],
        'BACKUP_INTERVAL' => ['1800', 'required|numeric|min:0', true], 'BACKUP_COUNT' => ['4', 'required|numeric|min:0', true], 'BACKUP_SHORTTIME' => ['7200', 'required|numeric|min:0', true], 'BACKUP_LONGTIME' => ['43200', 'required|numeric|min:0', true], 'CONSOLE_FILTER' => ['/never this/d', 'required|string', false]];
    foreach ($start as $name => [$default, $rules, $open]) {
        EggVariable::query()->forceCreate(['egg_id' => $egg->id, 'name' => $name, 'description' => '', 'env_variable' => $name, 'default_value' => $default, 'user_viewable' => $open, 'user_editable' => $open, 'rules' => $rules]);
    }
    // The panels here share one Docker: a port of its own for each, or the second server does not start.
    $spot = Allocation::query()->forceCreate(['node_id' => Server::query()->where('name', 'Survival')->value('node_id') ?? Node::query()->value('id'), 'ip' => '127.0.0.1', 'ip_alias' => 'valh-test', 'port' => 48700 + crc32((string) config('app.url')) % 300]);
    $server = app(CreatesServers::class)->create(['name' => 'Valheim test', 'description' => '', 'owner_id' => $owner->id, 'egg_id' => $egg->id, 'image' => '~byteprint-valheim-test:1', 'startup' => $egg->startup,
        'environment' => array_map(fn (array $one): string => $one[0], $start), 'memory' => 256, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => $spot->id]);
    $until(fn (): bool => $server->fresh()->status === null, 90);
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $files = Daemon::server($server)->files();
    require __DIR__.'/made.php';
    $files->putContent('/game.py', (string) file_get_contents(__DIR__.'/game.py'));
    $state = fn (): string => (string) (json_decode((string) json_encode(Daemon::server($server)->details()), true)['state'] ?? '');
    $power = function (string $signal) use (&$server, $state, $until): void {
        // The node drops a signal that comes while the one before is still being carried out, which a busy computer makes long.
        for ($try = 0; $try < 4; $try++) {
            Daemon::server($server)->power($signal);
            if ($until(fn (): bool => $state() === ($signal === 'start' ? 'running' : 'offline'), 20)) {
                return;
            }
        }
    };
    // Every right a helper can have here. "some" lacks only the panel's right for the values of the start.
    $all = ['startup.read', 'startup.update', 'control.console', 'control.start', 'control.stop', 'control.restart', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive', ...array_map(fn ($r) => "ext.valheim.$r", ['view', 'settings', 'players', 'admins', 'worlds', 'mods', 'restart'])];
    foreach ([[$full, $all], [$some, array_values(array_diff($all, ['startup.update']))], [$viewer, ['file.read', 'ext.valheim.view']]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
}
