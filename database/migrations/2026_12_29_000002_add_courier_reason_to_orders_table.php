<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What J&T recorded on a returned order — see App\Support\CourierNotes. */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('courier_reason', 255)->nullable()->after('returned_reason');
            $table->unsignedTinyInteger('failed_days')->nullable()->after('courier_reason');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['courier_reason', 'failed_days']);
        });
    }
};
