<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organisation_requests', function (Blueprint $table) {
            $table->id();

            // Registered user making the request
            $table->foreignId('requested_by')
                ->constrained('users')
                ->restrictOnDelete();

            // Proposed organisation details
            $table->string('organisation_name');

            $table->foreignId('denomination_id')
                ->constrained('denominations')
                ->restrictOnDelete();

            $table->text('description')->nullable();
            $table->string('country')->default('United Kingdom');
            $table->string('city')->nullable();
            $table->string('address_line')->nullable();
            $table->string('postcode', 20);

            // Requester contact details
            $table->string('contact_name');
            $table->string('contact_email');
            $table->string('contact_phone', 30);

            // Approval workflow
            $table->enum('status', [
                'pending',
                'approved',
                'rejected',
            ])->default('pending');

            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();

            // Initial organisation administrator selected by platform admin
            $table->foreignId('assigned_admin_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Organisation created following approval
          $table->foreignId('organisation_id')
                ->nullable()
                ->constrained('organizations')
                ->nullOnDelete();

            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organisation_requests');
    }
};