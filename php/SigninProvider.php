<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Auth\DirectLogin;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\User\Deleted;
use Pterodactyl\Extensions\ExtensionProvider;

final class SigninProvider extends ExtensionProvider
{
    /** What listens to the panel catches its own faults: they are written into the log, and the panel goes on. */
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The names of our entries in the activity log live where the panel looks for them.
        $loader = $this->app->make('translator')->getLoader();
        if (method_exists($loader, 'addPath')) {
            $loader->addPath($this->extensionPath('resources', 'panel'));
        }

        foreach (['signin-go' => 30, 'signin-back' => 30, 'signin-person' => 15, 'signin-mark' => 240] as $name => $times) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($times)->by($name.'|'.$request->ip()));
        }
        $this->registerSettings(new Shown($this->settings(), []));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerWebRoutes($this->extensionPath('routes', 'guest.php'));
            $this->registerAuthenticatedWebRoutes($this->extensionPath('routes', 'person.php'));
            $this->registerApiRoutes();
        }

        Event::listen(DirectLogin::class, function (DirectLogin $event): void {
            rescue(fn () => People::entered($event->user));
        });
        Event::listen(Deleted::class, function (Deleted $event): void {
            People::forget($event->user);
        });
        Event::listen(ExtensionRemoved::class, function (ExtensionRemoved $event): void {
            if ($event->identifier === 'signin') {
                rescue(self::forgetEverything(...));
            }
        });
    }

    private static function forgetEverything(): void
    {
        foreach (['signin_passkeys', 'signin_gone', 'signin_proven', 'signin_accounts', 'signin_links', 'signin_providers'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('migrations')->whereIn('migration', ['2026_12_23_000000_create_signin_tables', '2026_12_23_100000_add_mark_to_signin_providers', '2026_12_23_110000_add_zrzur_to_signin_links', '2026_12_23_120000_complete_signin_tables', '2026_12_26_000000_create_signin_passkeys', '2026_12_26_100000_add_home_to_signin_passkeys'])->delete();
    }
}
