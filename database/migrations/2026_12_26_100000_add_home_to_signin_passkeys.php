<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The name of the panel a passkey was made for. Under another name no device offers it any more, so it is no way in either. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('signin_passkeys', 'home')) {
            return;
        }
        Schema::table('signin_passkeys', fn (Blueprint $table) => $table->string('home', 253)->default('')->after('user_id'));
        DB::table('signin_passkeys')->update(['home' => strtolower((string) parse_url(config()->string('app.url'), PHP_URL_HOST))]);
    }

    public function down(): void
    {
        Schema::table('signin_passkeys', fn (Blueprint $table) => $table->dropColumn('home'));
    }
};
