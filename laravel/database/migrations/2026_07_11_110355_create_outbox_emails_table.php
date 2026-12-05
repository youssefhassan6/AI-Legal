<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainee_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('mission_id');
            $table->string('kind', 12);
            $table->string('to_email');
            $table->string('from_name');
            $table->string('subject');
            $table->text('body');
            $table->json('attachments');
            $table->dateTime('send_after')->index();
            $table->dateTime('sent_at')->nullable();
            $table->string('delivery', 12)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_emails');
    }
};
