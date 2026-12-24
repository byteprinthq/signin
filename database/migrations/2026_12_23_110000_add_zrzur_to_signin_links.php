<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The number of a person at Zrzur, encrypted. Zrzur Bot needs it to write to them; older links get it at their next sign-in. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signin_links', fn (Blueprint $table) => $table->text('zrzur_id')->nullable()->after('subject'));
    }

    public function down(): void
    {
        Schema::table('signin_links', fn (Blueprint $table) => $table->dropColumn('zrzur_id'));
    }
};
