<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapter_members', function (Blueprint $table) {
            // president | vice_president | secretary — null for ordinary members.
            $table->string('leadership_role', 20)->nullable()->after('business_type');
            // One holder per role per chapter (NULLs don't clash).
            $table->unique(['chapter_id', 'leadership_role']);
        });
    }

    public function down(): void
    {
        Schema::table('chapter_members', function (Blueprint $table) {
            $table->dropUnique(['chapter_id', 'leadership_role']);
            $table->dropColumn('leadership_role');
        });
    }
};
