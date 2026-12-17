<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shared, global game catalog. Artwork URLs point straight at SteamGridDB's CDN.
     */
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->string('executable_name')->index();
            $table->unsignedBigInteger('steamgrid_id')->nullable();
            $table->string('cover_url', 2048)->nullable();
            $table->string('hero_url', 2048)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('games');
    }
};
