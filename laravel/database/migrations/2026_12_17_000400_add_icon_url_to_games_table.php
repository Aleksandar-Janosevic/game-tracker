<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Square SteamGridDB icon, shown on the desktop tracker's library grid.
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->string('icon_url', 2048)->nullable()->after('hero_url');
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn('icon_url');
        });
    }
};
