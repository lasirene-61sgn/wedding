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
        Schema::table('host', function (Blueprint $table) {
            if (!Schema::hasColumn('host', 'reminder_video')) {
                $table->string('reminder_video')->nullable()->after('reminder_image');
            }
            if (!Schema::hasColumn('host', 'reminder_media_type')) {
                $table->string('reminder_media_type', 20)->default('image')->after('reminder_video');
            }
        });

        Schema::table('guest_lists', function (Blueprint $table) {
            if (!Schema::hasColumn('guest_lists', 'reminder_media_type')) {
                $table->string('reminder_media_type', 20)->nullable()->after('reminder_sent');
            }
            if (!Schema::hasColumn('guest_lists', 'reminder_status')) {
                $table->string('reminder_status', 30)->nullable()->after('reminder_media_type');
            }
            if (!Schema::hasColumn('guest_lists', 'reminder_sent_at')) {
                $table->timestamp('reminder_sent_at')->nullable()->after('reminder_status');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('host', function (Blueprint $table) {
            $table->dropColumn(['reminder_video', 'reminder_media_type']);
        });

        Schema::table('guest_lists', function (Blueprint $table) {
            $table->dropColumn(['reminder_media_type', 'reminder_status', 'reminder_sent_at']);
        });
    }
};
