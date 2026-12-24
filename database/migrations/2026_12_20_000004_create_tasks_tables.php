<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('task_recurrence_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users');
            $table->foreignId('assignee_id')->constrained('users');
            $table->json('template'); // titre, description, priorité, visibilité, catégorie, lieu...
            $table->string('frequency', 20);
            $table->unsignedSmallInteger('interval_value')->default(1);
            $table->json('weekdays')->nullable();          // ex. [1,3,5]
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->time('start_time');                    // heure locale
            $table->unsignedSmallInteger('duration_minutes');
            $table->boolean('skip_non_working_days')->default(true);
            $table->date('generated_until')->nullable();
            $table->string('status', 20)->default('active')->index(); // active, suspended, ended
            $table->timestamps();
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->foreignId('requester_id')->constrained('users'); // demandeur initial, jamais modifié
            $table->foreignId('assignee_id')->constrained('users');  // exécutant courant
            $table->foreignId('category_id')->nullable()->constrained('task_categories');
            $table->string('location')->nullable();
            $table->string('client_reference')->nullable();

            $table->string('planning_mode', 20)->default('fixed_slot');
            $table->dateTime('planned_start_at')->nullable();
            $table->dateTime('planned_end_at')->nullable();
            $table->unsignedInteger('estimated_minutes_requester')->nullable();
            $table->unsignedInteger('estimated_minutes_assignee')->nullable();
            $table->dateTime('due_at')->nullable();           // échéance active
            $table->dateTime('original_due_at')->nullable();  // échéance initiale

            $table->string('priority', 20)->default('normal');
            $table->string('visibility', 20)->default('normal');
            $table->string('status', 30)->default('pending_acceptance');
            $table->string('source', 20)->default('manual'); // manual, voice, recurrence

            $table->foreignId('recurrence_rule_id')->nullable()->constrained('task_recurrence_rules');
            $table->date('occurrence_date')->nullable();
            $table->foreignId('event_id')->nullable()->constrained('events');

            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('actual_start_at')->nullable();
            $table->dateTime('actual_end_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->unsignedInteger('version')->default(1); // verrouillage optimiste
            $table->timestamps();

            $table->index(['assignee_id', 'planned_start_at']);
            $table->index(['requester_id', 'status']);
            $table->index(['status', 'planned_start_at']);
            $table->index('due_at');
            $table->unique(['recurrence_rule_id', 'occurrence_date']); // anti-doublon de génération
        });

        Schema::create('task_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('assigned_by')->constrained('users');
            $table->string('type', 20)->default('initial'); // initial, reassignment, transfer
            $table->string('status', 20)->default('pending'); // pending, accepted, rejected, replaced
            $table->text('rejection_reason')->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'status']);
        });

        // Journal en ajout seul : jamais modifié ni supprimé
        Schema::create('task_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users'); // null = système
            $table->string('action', 50);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['task_id', 'created_at']);
        });

        Schema::create('task_transfer_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('from_user_id')->constrained('users');
            $table->foreignId('to_user_id')->constrained('users');
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('response_reason')->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'status']);
            $table->index(['to_user_id', 'status']);
        });

        Schema::create('task_extension_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('requested_by')->constrained('users');
            $table->text('reason');
            $table->dateTime('previous_due_at')->nullable();
            $table->dateTime('proposed_due_at');
            $table->string('status', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'status']);
        });

        Schema::create('task_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->string('type', 20); // pause (exécutant), suspension (demandeur)
            $table->foreignId('started_by')->constrained('users');
            $table->text('reason');
            $table->string('status_before', 30);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['task_id', 'ended_at']);
        });

        Schema::create('task_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->unique()->constrained();
            $table->foreignId('evaluator_id')->constrained('users'); // toujours le demandeur initial
            $table->string('rating', 20);
            $table->text('comment')->nullable();
            $table->dateTime('evaluated_at');
            $table->dateTime('edited_at')->nullable();
            $table->timestamps();
        });

        Schema::create('task_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->text('body');
            $table->timestamps();
            $table->index(['task_id', 'created_at']);
        });

        // Personnes explicitement autorisées à voir une tâche confidentielle
        Schema::create('task_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('granted_by')->constrained('users');
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_shares');
        Schema::dropIfExists('task_comments');
        Schema::dropIfExists('task_evaluations');
        Schema::dropIfExists('task_pauses');
        Schema::dropIfExists('task_extension_requests');
        Schema::dropIfExists('task_transfer_requests');
        Schema::dropIfExists('task_histories');
        Schema::dropIfExists('task_assignments');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('task_recurrence_rules');
        Schema::dropIfExists('task_categories');
    }
};