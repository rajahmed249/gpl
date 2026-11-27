<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            if (! Schema::hasColumn('teams', 'owner_name')) {
                $table->string('owner_name')->nullable()->after('location');
            }
            if (! Schema::hasColumn('teams', 'owner_designation')) {
                $table->string('owner_designation')->nullable()->after('owner_name');
            }
            if (! Schema::hasColumn('teams', 'owner_photo')) {
                $table->string('owner_photo')->nullable()->after('owner_designation');
            }
            if (! Schema::hasColumn('teams', 'owner_phone')) {
                $table->string('owner_phone', 50)->nullable()->after('owner_photo');
            }
            if (! Schema::hasColumn('teams', 'owner_email')) {
                $table->string('owner_email')->nullable()->after('owner_phone');
            }
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            foreach (['owner_name', 'owner_designation', 'owner_photo', 'owner_phone', 'owner_email'] as $column) {
                if (Schema::hasColumn('teams', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
