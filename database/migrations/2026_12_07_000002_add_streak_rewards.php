<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Streak rewards (2026-12-07): a reward can be for an N-day streak instead
 *  of today's target, and a TSA can hold one daily AND one streak pick on
 *  the same day. See App\Support\TargetRewards. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('target_rewards', function (Blueprint $table) {
            $table->string('kind', 10)->default('daily');                 // daily | streak
            $table->unsignedSmallInteger('streak_days')->nullable();      // streak: days in a row on target
        });

        Schema::table('target_reward_claims', function (Blueprint $table) {
            $table->string('kind', 10)->default('daily');
        });
        // New unique first: MySQL's tsa_shift_id foreign key needs an index
        // starting with tsa_shift_id at every moment.
        Schema::table('target_reward_claims', function (Blueprint $table) {
            $table->unique(['tsa_shift_id', 'claim_date', 'kind']);
        });
        Schema::table('target_reward_claims', function (Blueprint $table) {
            $table->dropUnique(['tsa_shift_id', 'claim_date']);
        });
    }

    public function down(): void
    {
        Schema::table('target_reward_claims', function (Blueprint $table) {
            $table->unique(['tsa_shift_id', 'claim_date']);
        });
        Schema::table('target_reward_claims', function (Blueprint $table) {
            $table->dropUnique(['tsa_shift_id', 'claim_date', 'kind']);
            $table->dropColumn('kind');
        });
        Schema::table('target_rewards', function (Blueprint $table) {
            $table->dropColumn(['kind', 'streak_days']);
        });
    }
};
