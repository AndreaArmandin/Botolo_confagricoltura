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
            $table->string('header_format')->nullable()->after('body');
            $table->string('header_media_path')->nullable()->after('header_format');
            $table->string('header_media_name')->nullable()->after('header_media_path');
            $table->string('header_send_media_path')->nullable()->after('header_media_name');
            $table->string('header_send_media_name')->nullable()->after('header_send_media_path');
            $table->json('buttons')->nullable()->after('header_send_media_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn([
                'header_format',
                'header_media_path',
                'header_media_name',
                'header_send_media_path',
                'header_send_media_name',
                'buttons',
            ]);
        });
    }
};
