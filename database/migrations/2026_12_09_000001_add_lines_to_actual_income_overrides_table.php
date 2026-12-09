<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Actual Income (2026-12-09): every line on a TSA's product card, Gross
 *  Sales down to every Operating Cost, is automated but editable. Typed
 *  values for lines other than the original three columns live here as
 *  {line key: value}; a key that's absent = automatic. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('actual_income_overrides', function (Blueprint $table) {
            $table->json('lines')->nullable()->after('fulfillment_fee');
        });
    }

    public function down(): void
    {
        Schema::table('actual_income_overrides', function (Blueprint $table) {
            $table->dropColumn('lines');
        });
    }
};
