<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('description', 500)->nullable();
            $table->json('sections');
            $table->boolean('is_default')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('template_id')->nullable()->constrained('report_templates')->nullOnDelete();
            $table->string('title', 200);
            $table->date('period_from');
            $table->date('period_to');
            $table->json('filters')->nullable();
            $table->json('content');   // métadonnées + sections (tableaux et textes)
            $table->json('snapshot')->nullable(); // données envoyées à l'IA (avec codes) pour régénérer une section
            $table->string('status', 20)->default('draft');
            $table->string('ai_model', 150)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
        Schema::dropIfExists('report_templates');
    }
};