<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The first step was changed once after some panels had run it. This one brings those to the same tables and does nothing on all others. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('signin_links', 'password_print')) {
            Schema::table('signin_links', fn (Blueprint $table) => $table->char('password_print', 64)->nullable()->after('name'));
        }
        // Without these, SigninProvider hears of a deleted person while the links are still there.
        foreach (['signin_links', 'signin_accounts'] as $name) {
            foreach (Schema::getForeignKeys($name) as $key) {
                if ($key['columns'] === ['user_id']) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropForeign($key['name']));
                }
            }
        }
        if (! Schema::hasTable('signin_proven')) {
            Schema::create('signin_proven', function (Blueprint $table): void {
                $table->unsignedInteger('user_id')->primary();
                $table->char('email', 64);
                $table->timestamp('created_at');
            });
        }
        if (! Schema::hasTable('signin_gone')) {
            Schema::create('signin_gone', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('provider_id');
                $table->char('subject', 64);
                $table->string('name', 191);
                $table->string('why', 10);
                $table->timestamp('created_at');
                $table->unique(['provider_id', 'subject']);
                $table->foreign('provider_id')->references('id')->on('signin_providers')->cascadeOnDelete();
            });
        }
    }

    /** Nothing: the first step takes all tables away. */
    public function down(): void {}
};
