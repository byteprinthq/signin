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
     * The panel deletes our settings when the extension is removed. Tables without the mark in the settings are therefore left over
     * from an install that was removed while it was switched off, and nobody may come in through what stands in them.
     */
    public static function lookAround(): void
    {
        $settings = Extensions::settings('signin');
        if ($settings->get('here', false) === true) {
            return;
        }
        $old = DB::table('signin_providers')->exists();
        if ($old) {
            DB::table('signin_providers')->update(['enabled' => false, 'main' => false]);
        }
        $settings->setMany(['here' => true, 'found' => $old]);
    }

    public static function setAbove(bool $above): void
    {
        Extensions::settings('signin')->set('above', $above);
    }
}
