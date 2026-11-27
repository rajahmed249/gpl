<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_applications', function (Blueprint $table) {
            $table->id();
            $table->string('team_name');
            $table->string('short_name', 30)->nullable();
            $table->string('captain_name');
            $table->string('phone', 30);
            $table->string('email')->nullable();
            $table->string('village')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->unsignedBigInteger('thana_id')->nullable();
            $table->unsignedTinyInteger('player_count')->nullable();
            $table->string('color')->nullable();
            $table->string('logo')->nullable();
            $table->text('message')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_applications');
    }
};
