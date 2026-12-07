<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per weekly meeting of a chapter.
        Schema::create('chapter_meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained('chapters')->cascadeOnDelete();
            $table->date('held_on');
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['chapter_id', 'held_on']);
        });

        // Roll call: how each member showed up to a meeting.
        Schema::create('chapter_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_meeting_id')->constrained('chapter_meetings')->cascadeOnDelete();
            $table->foreignId('chapter_member_id')->constrained('chapter_members')->cascadeOnDelete();
            $table->string('status', 12); // present | late | substitute | absent
            $table->timestamps();

            $table->unique(['chapter_meeting_id', 'chapter_member_id']);
        });

        // A business lead one member passes to another in the same chapter.
        Schema::create('chapter_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained('chapters')->cascadeOnDelete();
            $table->foreignId('from_member_id')->constrained('chapter_members')->cascadeOnDelete();
            $table->foreignId('to_member_id')->constrained('chapter_members')->cascadeOnDelete();
            $table->string('contact_name');
            $table->string('contact_phone', 32)->nullable();
            $table->string('details', 1000)->nullable();
            $table->string('status', 8)->default('open'); // open | won | lost
            $table->decimal('business_value', 12, 2)->nullable(); // value of business closed, when won
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['chapter_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapter_referrals');
        Schema::dropIfExists('chapter_attendances');
        Schema::dropIfExists('chapter_meetings');
    }
};
