<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('players', function (Blueprint $table) {
            if (! Schema::hasColumn('players', 'origin')) {
                $table->string('origin', 20)->nullable()->default('Local')->after('nationality');
            }
        });

        Schema::table('player_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('player_applications', 'origin')) {
                $table->string('origin', 20)->nullable()->after('preferred_role');
            }
        });
    }

    public function down(): void
    {
        Schema::table('players', function (Blueprint $table) {
            if (Schema::hasColumn('players', 'origin')) {
                $table->dropColumn('origin');
            }
        });

        Schema::table('player_applications', function (Blueprint $table) {
            if (Schema::hasColumn('player_applications', 'origin')) {
                $table->dropColumn('origin');
            }
        });
    }
};
