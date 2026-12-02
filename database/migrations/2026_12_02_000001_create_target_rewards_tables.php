<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Daily Target rewards (2026-12-02): admins list reward choices; a TSA who
 *  hits today's target picks one. See App\Support\TargetRewards. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('note', 160)->nullable();
            $table->unsignedSmallInteger('daily_stock')->nullable(); // null = unlimited
            $table->string('team')->nullable();                     // order_team; null = everyone
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes(); // removed choices keep their past claims readable
        });

        Schema::create('target_reward_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tsa_shift_id')->constrained('tsa_shifts')->cascadeOnDelete();
            $table->foreignId('target_reward_id')->constrained('target_rewards');
            $table->date('claim_date');
            $table->timestamp('given_at')->nullable();
            $table->foreignId('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tsa_shift_id', 'claim_date']); // one pick per TSA per day
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_reward_claims');
        Schema::dropIfExists('target_rewards');
    }
};
