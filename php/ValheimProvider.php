<?php

declare(strict_types=1);

namespace Valheim;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ValheimProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-valheim::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(
            $all = ['view', 'settings', 'players', 'admins', 'worlds', 'mods', 'restart'],
            array_map(fn (string $right): string => $say("right_$right"), $all),
        ));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('eggs', 'eggs', [])->list(['max:191'], 100)->label($say('eggs'))->help($say('eggs_help')),
            Setting::make('rules', 'rules', true, ['boolean'])->field('toggle')->label($say('rules'))->help($say('rules_help')),
            Setting::make('copies', 'copies', 10, ['integer', 'between:1,100'])->field('number')->label($say('copies'))->help($say('copies_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['fits' => $user->can('ext.valheim.view', $server) && Place::fits($server)]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when there is something: a panel that does not use it runs nothing.
            $schedule->call(Watch::tick(...))->everyMinute()->name('valheim:watch')->withoutOverlapping(5)->when(Watch::waits(...));
        });
        // With a server the names of its players go too.
        Event::listen('eloquent.deleted: '.Server::class, static function (Server $server): void {
            rescue(function () use ($server): void {
                foreach ([Job::class, Plan::class, Seen::class, Past::class] as $kind) {
                    $kind::query()->where('server_id', $server->id)->delete();
                }
            });
        });
        // The panel deletes our files before it says "removed": what clears up must need none of our classes.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier !== 'valheim') {
                return;
            }
            foreach (['jobs', 'plans', 'seen', 'past'] as $table) {
                Schema::dropIfExists("valheim_$table");
            }
            DB::table('migrations')->where('migration', '2026_12_28_040000_create_valheim_tables')->delete();
        });
    }
}
