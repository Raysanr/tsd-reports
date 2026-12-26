<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Delivery province for the RTS Heatmap — see App\Support\OrderProvince. */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('province', 60)->nullable()->after('customer_phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('province');
        });
    }
};
