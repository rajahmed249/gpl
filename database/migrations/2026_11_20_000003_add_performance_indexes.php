<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news_posts', function (Blueprint $table) {
            $table->index('published_at');
        });

        Schema::table('matches', function (Blueprint $table) {
            $table->index('status');
            $table->index('match_date');
        });

        Schema::table('players', function (Blueprint $table) {
            $table->index(['frontend_show', 'team_id']);
        });
    }

    public function down(): void
    {
        Schema::table('news_posts', function (Blueprint $table) {
            $table->dropIndex(['published_at']);
        });

        Schema::table('matches', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['match_date']);
        });

        Schema::table('players', function (Blueprint $table) {
            $table->dropIndex(['frontend_show', 'team_id']);
        });
    }
};
