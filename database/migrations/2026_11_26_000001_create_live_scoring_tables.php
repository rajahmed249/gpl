<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('match_live_states')) {
            Schema::create('match_live_states', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('match_id')->unique();
                $table->string('batting_side', 10)->default('rcb');
                $table->string('first_batting_side', 10)->nullable();
                $table->unsignedTinyInteger('innings_no')->default(1);
                $table->unsignedBigInteger('striker_id')->nullable();
                $table->unsignedBigInteger('non_striker_id')->nullable();
                $table->unsignedBigInteger('bowler_id')->nullable();
                $table->unsignedSmallInteger('max_overs')->default(15);
                $table->unsignedInteger('target')->nullable();
                $table->string('note')->nullable();
                $table->string('last_token', 64)->nullable();
                $table->unsignedBigInteger('version')->default(0);
                $table->longText('snapshot')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('match_live_balls')) {
            Schema::create('match_live_balls', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('match_id');
                $table->string('side', 10)->default('rcb');
                $table->unsignedInteger('seq');
                $table->unsignedBigInteger('striker_id')->nullable();
                $table->unsignedBigInteger('non_striker_id')->nullable();
                $table->unsignedBigInteger('bowler_id')->nullable();
                $table->unsignedTinyInteger('runs_bat')->default(0);
                $table->string('extra_type', 5)->nullable();
                $table->unsignedTinyInteger('extra_runs')->default(0);
                $table->boolean('is_wicket')->default(false);
                $table->string('wicket_type', 20)->nullable();
                $table->unsignedBigInteger('out_id')->nullable();
                $table->unsignedBigInteger('fielder_id')->nullable();
                $table->string('comment')->nullable();
                $table->timestamps();

                $table->index(['match_id', 'side', 'seq']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('match_live_balls');
        Schema::dropIfExists('match_live_states');
    }
};
