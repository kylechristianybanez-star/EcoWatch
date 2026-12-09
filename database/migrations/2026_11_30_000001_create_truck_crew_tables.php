<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('truck_crew_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('truck_id')->constrained('trucks')->cascadeOnDelete();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('crew_daily_deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('truck_crew_member_id')
                ->constrained('truck_crew_members')
                ->cascadeOnDelete();
            $table->date('work_date')->index();
            $table->string('status', 20)->default('Present');
            $table->foreignId('assigned_truck_id')
                ->nullable()
                ->constrained('trucks')
                ->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['truck_crew_member_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crew_daily_deployments');
        Schema::dropIfExists('truck_crew_members');
    }
};
