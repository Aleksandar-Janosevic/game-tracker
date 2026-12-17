<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Private, per-user play sessions. Timestamps are stored in UTC.
     */
    public function up(): void
    {
        Schema::create('game_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->uuid('session_uuid')->unique();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->integer('duration_seconds');
            $table->timestamps();

            $table->index(['user_id', 'started_at']);
            $table->index(['user_id', 'game_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_sessions');
    }
};
