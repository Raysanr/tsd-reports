<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Partner cheers (2026-12-07): an admin cheers a partner TSA from the
 *  Partners target card; it waits here until that partner app pulls it
 *  (GET /api/partner/v1/cheers) and plays it on her screen. Main DB only
 *  (App\Models\PartnerCheer pins it); the partners copy stays empty. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_cheers', function (Blueprint $table) {
            $table->id();
            $table->string('partner', 20);                       // config('partners.partners') slug
            $table->unsignedBigInteger('source_tsa_id');         // tsa_shifts.id in the partner app
            $table->unsignedBigInteger('partners_tsa_id');       // tsa_shifts.id on the partners DB (card row id)
            $table->string('tsa_name', 120);
            $table->unsignedBigInteger('sender_id')->nullable(); // users.id, main DB
            $table->string('sender_name', 60);
            $table->string('message', 120);
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['partner', 'delivered_at', 'created_at']);
            $table->index(['sender_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_cheers');
    }
};
