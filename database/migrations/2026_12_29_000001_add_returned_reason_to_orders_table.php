<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Why a returned order came back — see App\Support\ReturnReason. */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('returned_reason', 255)->nullable()->after('province');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('returned_reason');
        });
    }
};
