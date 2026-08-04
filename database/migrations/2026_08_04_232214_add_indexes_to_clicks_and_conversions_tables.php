<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clicks', function (Blueprint $table) {
            $table->index(['tracking_link_id', 'clicked_at']);
        });

        Schema::table('conversions', function (Blueprint $table) {
            $table->index(['status', 'holding_ends_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clicks', function (Blueprint $table) {
            $table->dropIndex(['tracking_link_id', 'clicked_at']);
        });

        Schema::table('conversions', function (Blueprint $table) {
            $table->dropIndex(['status', 'holding_ends_at']);
        });
    }
};
