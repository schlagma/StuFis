<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tells accounts of the optional second login provider (e.g. the admin realm of StuMV) apart from
 * equally named ones of the main realm. NULL is the main realm of the instance (AUTH_REALM).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user', static function (Blueprint $table): void {
            $table->string('realm')->nullable()->after('provider_uid');
        });
    }

    public function down(): void
    {
        Schema::table('user', static function (Blueprint $table): void {
            $table->dropColumn('realm');
        });
    }
};
