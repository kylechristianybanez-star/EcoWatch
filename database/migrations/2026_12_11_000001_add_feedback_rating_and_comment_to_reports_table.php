<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->unsignedTinyInteger('feedback_rating')->nullable()->after('resident_feedback');
            $table->string('feedback_comment', 500)->nullable()->after('feedback_rating');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['feedback_rating', 'feedback_comment']);
        });
    }
};
