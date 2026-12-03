<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Admin cheers (2026-12-03): an admin sends one TSA a cheer from the team
 *  card; it waits here until it has played on her screen. See TsaCheers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tsa_cheers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tsa_shift_id')->constrained('tsa_shifts')->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sender_name', 60);
            $table->string('message', 120);
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->index(['tsa_shift_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tsa_cheers');
    }
};
