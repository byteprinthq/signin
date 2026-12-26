<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Extensions;

final class Settings
{
    public static function above(): bool
    {
        return Extensions::settings('signin')->get('above', false) === true;
    }

    /** Providers of an earlier install were found, and the owner has not said yet what happens to them. */
    public static function found(): bool
    {
        return Extensions::settings('signin')->get('found', false) === true;
    }

    public static function answerFound(): void
    {
        Extensions::settings('signin')->set('found', false);
    }

    /**
     * The panel deletes our settings when the extension is removed. Tables with something in them and without the mark in the settings are therefore left over
     * from an install that was removed while it was switched off, and nobody may come in through what stands in them.
     */
    public static function lookAround(): void
    {
        $settings = Extensions::settings('signin');
        if ($settings->get('here', false) === true) {
            return;
        }
        $old = DB::table('signin_providers')->exists() || DB::table('signin_passkeys')->exists();
        if ($old) {
            // Passkeys are off anyway as long as the settings say nothing.
            DB::table('signin_providers')->update(['enabled' => false, 'main' => false]);
        }
        $settings->setMany(['here' => true, 'found' => $old]);
    }

    /** Does the owner want them, and can they work at the address of this panel? */
    public static function passkeys(): bool
    {
        return Extensions::settings('signin')->get('passkeys', false) === true && WebAuthn::home(config()->string('app.url')) !== null;
    }

    public static function setPasskeys(bool $on): void
    {
        Extensions::settings('signin')->set('passkeys', $on);
    }

    public static function setAbove(bool $above): void
    {
        Extensions::settings('signin')->set('above', $above);
    }
}
