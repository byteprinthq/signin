<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The owner's own picture for a provider that has no mark of its own: a small PNG as a data address. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signin_providers', fn (Blueprint $table) => $table->mediumText('mark')->nullable()->after('label'));
    }

    public function down(): void
    {
        Schema::table('signin_providers', fn (Blueprint $table) => $table->dropColumn('mark'));
    }
};
