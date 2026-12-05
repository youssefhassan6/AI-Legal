<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainee_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('mission_id');
            $table->string('subject')->default('');
            $table->text('body');
            $table->unsignedTinyInteger('score');
            $table->string('status', 12);
            $table->json('competencies');
            $table->json('feedback');
            $table->string('next_action')->default('');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempts');
    }
};
