<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->string('driver_status', 20)->default('Present')->after('backup_collector_id');
            $table->date('driver_status_date')->nullable()->after('driver_status');
        });
    }

    public function down(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $table->dropColumn(['driver_status', 'driver_status_date']);
        });
    }
};
