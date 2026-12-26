<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('signin_passkeys')) {
            return;
        }
        Schema::create('signin_passkeys', function (Blueprint $table): void {
            $table->increments('id');
            // Like the links: no foreign key, so that SigninProvider hears of a deleted person first.
            $table->unsignedInteger('user_id')->index();
            $table->char('print', 64)->unique();
            $table->text('credential');
            $table->char('handle', 43);
            $table->text('public_key');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->boolean('copies')->default(false);
            $table->boolean('copied')->default(false);
            $table->text('transports');
            $table->string('name', 60);
            $table->char('password_print', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signin_passkeys');
    }
};
