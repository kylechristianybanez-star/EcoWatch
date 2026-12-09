<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->foreignId('backup_collector_id')
                ->nullable()
                ->after('collector_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->unique('backup_collector_id');
        });
    }

    public function down(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->dropUnique(['backup_collector_id']);
            $table->dropConstrainedForeignId('backup_collector_id');
        });
    }
};
