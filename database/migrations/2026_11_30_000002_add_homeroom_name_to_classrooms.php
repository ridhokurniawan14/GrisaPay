<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nama wali kelas (diisi dari sinkron GrisaID) untuk kop lembar tagihan kelas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classrooms', function (Blueprint $table) {
            $table->string('homeroom_name', 150)->nullable()->after('major_name');
        });
    }

    public function down(): void
    {
        Schema::table('classrooms', fn (Blueprint $t) => $t->dropColumn('homeroom_name'));
    }
};
