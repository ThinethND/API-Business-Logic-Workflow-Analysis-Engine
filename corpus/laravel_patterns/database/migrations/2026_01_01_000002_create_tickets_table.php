<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->string('subject');
            $table->enum('status', ['open', 'assigned', 'closed'])->default('open');
            $table->timestamps();
        });
    }
};
