<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_reminders', function (Blueprint $t): void {
            $t->id();
            $t->string('title', 120)->default('Pengingat pembayaran');
            $t->string('message', 300)->nullable();      // kosong = pesan otomatis
            $t->date('remind_on');                        // tanggal mulai tampil
            $t->unsignedTinyInteger('days_visible')->default(7);
            $t->boolean('repeat_monthly')->default(false); // ulangi tiap bulan di tanggal yang sama
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_reminders');
    }
};
