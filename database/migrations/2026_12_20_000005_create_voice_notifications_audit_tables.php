<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Jamais d'audio ici : uniquement le texte transcrit et les champs extraits
        Schema::create('voice_transcriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('task_id')->nullable()->constrained();
            $table->string('purpose', 30)->default('task_creation'); // task_creation, reason
            $table->string('language', 10)->nullable();
            $table->unsignedSmallInteger('audio_seconds')->nullable();
            $table->text('transcript')->nullable();   // texte brut du fournisseur
            $table->text('final_text')->nullable();   // texte corrigé par le demandeur
            $table->json('extracted')->nullable();    // champs proposés par l'IA
            $table->json('uncertain_fields')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->string('stt_provider', 40)->nullable();
            $table->string('llm_provider', 40)->nullable();
            $table->string('error_code', 100)->nullable(); // code technique, jamais de contenu dicté
            $table->dateTime('confirmed_at')->nullable();
            $table->timestamps();
        });

        // Suivi des coûts et quotas, sans aucun contenu
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('kind', 20); // stt, extraction
            $table->string('provider', 40);
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('units')->default(0); // secondes d'audio ou tokens
            $table->boolean('success')->default(true);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('type', 60);
            $table->string('title');
            $table->text('body')->nullable();
            $table->boolean('is_sensitive')->default(false); // true : texte générique sur écran verrouillé
            $table->foreignId('task_id')->nullable()->constrained();
            $table->foreignId('event_id')->nullable()->constrained();
            $table->json('data')->nullable();
            $table->string('dedupe_key')->nullable()->unique(); // idempotence des rappels
            $table->dateTime('scheduled_for')->nullable()->index();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('missed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at']);
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('endpoint');
            $table->char('endpoint_hash', 64)->unique();
            $table->string('p256dh_key');
            $table->string('auth_token');
            $table->string('content_encoding', 20)->default('aes128gcm');
            $table->string('user_agent')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('action', 80)->index();
            $table->string('subject_type', 80)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('voice_transcriptions');
    }
};