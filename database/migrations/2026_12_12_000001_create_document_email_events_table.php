<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_email_events', function (Blueprint $table) {
            $table->id();
            // Keep the historical snapshot even when a document/account is deleted.
            $table->unsignedBigInteger('document_id')->index();
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->unsignedInteger('sequence');
            $table->string('type', 32);
            $table->json('snapshot');
            $table->string('status', 16)->default('pending')->index();
            $table->string('reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['document_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_email_events');
    }
};
