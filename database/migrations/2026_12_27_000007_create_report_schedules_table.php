<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('report_templates')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unsignedTinyInteger('day_of_month')->default(1);
            $table->json('options')->nullable();
            $table->string('last_period', 7)->nullable();   // mois déjà traité, au format AAAA-MM
            $table->foreignId('last_report_id')->nullable()->constrained('reports')->nullOnDelete();
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedTinyInteger('failures')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};