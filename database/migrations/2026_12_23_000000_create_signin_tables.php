<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signin_providers', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('slug', 40)->unique();
            $table->string('kind', 20);
            $table->string('label', 40);
            $table->boolean('enabled')->default(false);
            $table->boolean('main')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->string('client_id', 300);
            $table->text('client_secret')->nullable();
            $table->json('addresses');
            $table->json('fields');
            $table->json('rules');
            $table->json('last_problem')->nullable();
            $table->timestamps();
        });

        Schema::create('signin_links', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('provider_id');
            // No foreign key: it would lock the panel's table of people during an install. SigninProvider listens for deleted people.
            $table->unsignedInteger('user_id')->index();
            // A hash, because the database compares text without looking at case or accents.
            $table->char('subject', 64);
            $table->string('name', 191);
            // Of the password hash when this was linked. When it differs later, the password was changed since.
            $table->char('password_print', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['provider_id', 'subject']);
            $table->unique(['provider_id', 'user_id']);
            $table->foreign('provider_id')->references('id')->on('signin_providers')->cascadeOnDelete();
        });

        // Accounts made by this extension, whose password nobody knows until the person sets one.
        Schema::create('signin_accounts', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->char('password_print', 64);
        });

        // People who proved with a code that the e-mail address of their account is theirs, and a hash of that address.
        Schema::create('signin_proven', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->char('email', 64);
            $table->timestamp('created_at');
        });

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

    public function down(): void
    {
        Schema::dropIfExists('signin_gone');
        Schema::dropIfExists('signin_proven');
        Schema::dropIfExists('signin_accounts');
        Schema::dropIfExists('signin_links');
        Schema::dropIfExists('signin_providers');
    }
};
