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
        Schema::table('templates', function (Blueprint $table) {
            $table->string('header_media_source')->nullable()->after('header_format');
            $table->text('header_media_url')->nullable()->after('header_media_path');
            $table->text('header_send_media_url')->nullable()->after('header_send_media_path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn(['header_media_source', 'header_media_url', 'header_send_media_url']);
        });
    }
};
