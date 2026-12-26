<?php

// What the tests need to know or to set inside the test panel. Only for tests/flow.mjs.
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PragmaRX\Google2FA\Google2FA;
use Pterodactyl\Models\User;

$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
while (($line = fgets(STDIN)) !== false) {
    $asked = json_decode($line, true);
    try {
        echo 'OK '.json_encode(match ($asked['do']) {
    'calm' => Cache::flush(),
    // Starts from nothing: no providers, no people but the four of the tests.
    'fresh' => (function () use ($secret): bool {
        array_map('unlink', glob('/app/storage/logs/laravel-*.log'));
        DB::table('signin_accounts')->delete();
        DB::table('signin_links')->delete();
        foreach (['signin_providers', 'signin_proven', 'signin_passkeys'] as $table) {
            Schema::hasTable($table) && DB::table($table)->delete();
        }
        Schema::dropIfExists('signin_tests_staff');
        DB::table('activity_logs')->delete();
        User::query()->whereNotIn('username', ['admin', 'mira', 'theo', 'olaf'])->get()->each->delete();
        foreach (['admin' => true, 'mira' => false, 'theo' => false, 'olaf' => true] as $name => $admin) {
            $user = User::query()->where('username', $name)->first() ?? app(Pterodactyl\Contracts\Users\CreatesUsers::class)->create([
                'email' => "$name@example.test", 'username' => $name, 'name_first' => ucfirst($name), 'name_last' => 'Example', 'root_admin' => $admin, 'password' => 'only-for-tests-1',
            ]);
            $user->forceFill(['root_admin' => $admin, 'language' => 'en', 'email' => "$name@example.test", 'password' => Illuminate\Support\Facades\Hash::make('only-for-tests-1'), 'use_totp' => $name === 'theo', 'totp_secret' => $name === 'theo' ? Crypt::encrypt($secret) : null])->saveQuietly();
        }
        // With Sign-up beside it nobody new comes in until its owner says so. The tests that ask about it change this themselves.
        class_exists('Signup\\Options') && Pterodactyl\Facades\Extensions::settings('signup')->set('options', ['way' => 'open'] + Signup\Options::all());
        Cache::flush();

        return true;
    })(),
    // What tests/look.sh shows: a set of providers, and people who are linked with the first of them.
    'set' => (function () use ($asked): bool {
        DB::table('signin_providers')->delete();
        foreach ($asked['providers'] as $place => $one) {
            $provider = new Signin\Provider($one + ['client_id' => 'panel', 'client_secret' => 'only-for-tests', 'enabled' => true, 'main' => false, 'addresses' => [], 'fields' => [], 'rules' => [], 'position' => $place]);
            $provider->save();
            if ($place > 0) {
                continue;
            }
            foreach ($asked['links'] as $username => [$subject, $name]) {
                $user = User::query()->where('username', $username)->first() ?? app(Pterodactyl\Contracts\Users\CreatesUsers::class)->create([
                    'email' => "$username@example.test", 'username' => $username, 'name_first' => ucfirst($username), 'name_last' => 'Example', 'root_admin' => false,
                ]);
                if ($username === 'lena') {
                    DB::table('signin_accounts')->updateOrInsert(['user_id' => $user->id], ['password_print' => hash('sha256', $user->password)]);
                }
                Signin\Link::query()->forceCreate(['provider_id' => $provider->id, 'user_id' => $user->id, 'subject' => $provider->subject($subject), 'name' => $name, 'last_used_at' => now()->subHours(3)]);
            }
        }
        Cache::flush();

        return true;
    })(),
    // As a role of the extension Staff lies in the database. Without that extension the table is made for a moment.
    'staff' => (function () use ($asked): bool {
        $made = ! Schema::hasTable('staff_members');
        $user = User::query()->where('username', $asked['username'])->value('id');
        if ($asked['on'] && $made) {
            Schema::create('staff_members', fn ($table) => $table->unsignedInteger('user_id'));
            Schema::create('signin_tests_staff', fn ($table) => $table->id());
        }
        // The real table wants a role.
        $role = Schema::hasTable('staff_roles') ? ['role_id' => DB::table('staff_roles')->value('id') ?? DB::table('staff_roles')->insertGetId(['name' => 'Tests', 'color' => 'blue', 'rights' => '[]', 'limits' => '[]'])] : [];
        $asked['on'] ? DB::table('staff_members')->insert(['user_id' => $user] + $role) : DB::table('staff_members')->where('user_id', $user)->delete();
        if (! $asked['on'] && Schema::hasTable('signin_tests_staff')) {
            Schema::drop('staff_members');
            Schema::drop('signin_tests_staff');
        }

        return true;
    })(),
    // The panel forgot our settings, as after a removal while the extension was off. The tables are still there.
    'forgotten' => Pterodactyl\Facades\Extensions::settings('signin')->forgetByPrefix(''),
    'signup' => class_exists('Signup\\Options') ? (function () use ($asked): bool {
        Pterodactyl\Facades\Extensions::settings('signup')->set('options', ['way' => $asked['way']] + ($asked['more'] ?? []) + Signup\Options::all());

        return true;
    })() : false,
    'language' => User::query()->where('username', $asked['username'])->update(['language' => $asked['language']]),
    // What Zrzur Bot asks. The bot itself is not here, so it is played: only where it is at.
    'zrzur' => (function () use ($asked): array {
        class_exists('ZrzurBot\\Bot') || eval('namespace ZrzurBot; class Bot { public static string $at; public static function api(): string { return self::$at; } public static function ready(): bool { return true; } }');
        ZrzurBot\Bot::$at = $asked['api'];

        return ['of' => Signin\Zrzur::of(User::query()->where('username', $asked['username'])->first()), 'user' => Signin\Zrzur::user($asked['id'])?->username];
    })(),
    // Takes a table away for a while and brings it back.
    'away' => (function () use ($asked): bool {
        Schema::rename($asked['on'] ? $asked['table'] : 'away_'.$asked['table'], $asked['on'] ? 'away_'.$asked['table'] : $asked['table']);

        return true;
    })(),
    // A panel that ran the first version of our first step, brought up to date by the last one.
    'complete' => (function (): array {
        Schema::drop('signin_gone');
        Schema::drop('signin_proven');
        Schema::table('signin_links', fn ($table) => $table->dropColumn('password_print'));
        Schema::table('signin_links', fn ($table) => $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete());
        $step = require '/app/extensions/signin/database/migrations/2026_12_23_120000_complete_signin_tables.php';
        $step->up();
        $step->up();

        return [Schema::hasTable('signin_gone'), Schema::hasTable('signin_proven'), Schema::hasColumn('signin_links', 'password_print'), count(Schema::getForeignKeys('signin_links')), DB::table('signin_links')->count()];
    })(),
    'passkeys' => (function () use ($asked): bool {
        Signin\Settings::setPasskeys($asked['on']);

        return Signin\Settings::passkeys();
    })(),
    'leave' => User::query()->where('username', $asked['username'])->firstOrFail()->delete(),
    'totp' => app(Google2FA::class)->getCurrentOtp($secret),
    'rows' => DB::select($asked['sql'], $asked['with'] ?? []),
    'run' => DB::affectingStatement($asked['sql'], $asked['with'] ?? []),
    // The test panel writes letters into its log.
    'letters' => array_values(array_filter(array_map(function (string $letter) use ($asked): ?array {
        $text = quoted_printable_decode($letter);

        return str_contains($text, 'To: '.$asked['to']) ? ['subject' => preg_match('/^Subject: (.*)$/m', $letter, $m) ? trim($m[1]) : '', 'code' => preg_match('/(?<![\d#])(\d{6})(?!\d)/', strip_tags(preg_split('/\R\R/', $text, 2)[1] ?? ''), $m) ? $m[1] : null] : null;
    }, preg_split('/(?=^\[\d{4}-.*From: )/m', implode('', array_map('file_get_contents', glob('/app/storage/logs/*.log'))))))),
})."\n";
    } catch (Throwable $exception) {
        echo str_replace("\n", ' ', $exception->getMessage())."\n";
    }
}
