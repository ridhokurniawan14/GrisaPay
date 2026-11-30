<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pembayaran otomatis zigzag per bulan:
 *  - fee_categories.zigzag      : kategori yang dicicil per bulan (Pengembangan, Personal, PSM)
 *  - fee_components.installments: jumlah bulan cicilan per rincian tarif
 *  - payments.plan              : pembagian manual dari kasir (JSON id rincian => nominal)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_categories', function (Blueprint $table) {
            $table->boolean('zigzag')->default(false)->after('is_active');
        });

        Schema::table('fee_components', function (Blueprint $table) {
            $table->unsignedTinyInteger('installments')->default(1)->after('amount');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->text('plan')->nullable()->after('focus');
        });

        DB::table('fee_categories')->whereIn('code', ['pengembangan', 'personal', 'psm'])->update(['zigzag' => true]);

        $cat = fn (string $code) => DB::table('fee_categories')->where('code', $code)->value('id');

        if ($id = $cat('pengembangan')) {
            DB::table('fee_components')->where('fee_category_id', $id)->update(['installments' => 10]);
        }
        if ($id = $cat('psm')) {
            DB::table('fee_components')->where('fee_category_id', $id)->update(['installments' => 12]);
        }
        if ($id = $cat('personal')) {
            DB::table('fee_components')->where('fee_category_id', $id)->where('grade', 11)->update(['installments' => 6]);
            DB::table('fee_components')->where('fee_category_id', $id)->where('grade', 12)->update(['installments' => 8]);
        }
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('plan'));
        Schema::table('fee_components', fn (Blueprint $t) => $t->dropColumn('installments'));
        Schema::table('fee_categories', fn (Blueprint $t) => $t->dropColumn('zigzag'));
    }
};
