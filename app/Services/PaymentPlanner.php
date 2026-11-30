<?php

namespace App\Services;

/**
 * Hitungan murni (tanpa database) untuk membagi uang ke item tagihan.
 *
 * Mode OTOMATIS, urutan prioritas:
 *   1. Tunggakan tahun lalu (tertua dulu, penuh).
 *   2. Kategori "wajib" tahun ini (mis. Insidental) — harus lunas dulu, tidak zigzag.
 *   3. Kategori "zigzag" (Pengembangan, Personal, PSM) per BULAN: bulan 1 semua kategori, bulan 2, dst.
 *      Item dicicil N bulan (installments); porsi bulanan dibulatkan ke atas kelipatan STEP, bulan terakhir = sisa.
 *      Porsi bulan yang sudah terbayar dikenali dari total yang sudah dibayar pada item (tanpa tabel bulan).
 *
 * Mode MANUAL: kasir menentukan sendiri nominal per rincian.
 */
final class PaymentPlanner
{
    /** Pembulatan porsi bulanan: 550.000/6 = 91.667 -> 92.000; 1.300.000/8 = 162.500 tetap. */
    public const STEP = 500;

    /** Urutan kategori di dalam satu bulan (kode kategori). Kategori lain menyusul sesuai urutan tarif. */
    public const ZIGZAG_ORDER = ['pengembangan', 'personal', 'psm'];

    /** Nama bulan sesuai urutan cicilan (tahun ajaran mulai Juli). */
    public const MONTHS = ['Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni'];

    /**
     * @param  list<array{id:int, remaining:int, carry:bool, zigzag:bool, installments:int, net:int, code:string}>  $rows  urut tertua/kategori dulu
     * @return array{allocations: array<int,int>, leftover: int, months: array<int, list<array{m:int, amount:int, full:bool}>>}
     */
    public static function auto(array $rows, int $amount): array
    {
        $left = max(0, $amount);
        $alloc = [];
        $detail = [];
        $take = function (int $id, int $want, ?int $m = null) use (&$left, &$alloc, &$detail): void {
            $t = min(max(0, $want), $left);
            if ($t > 0) {
                $alloc[$id] = ($alloc[$id] ?? 0) + $t;
                $left -= $t;
                if ($m !== null) {
                    $detail[$id][] = ['m' => $m, 'amount' => $t, 'full' => $t === $want];
                }
            }
        };

        foreach ($rows as $r) {
            if ($r['carry']) {
                $take($r['id'], $r['remaining']);
            }
        }
        foreach ($rows as $r) {
            if (! $r['carry'] && ! $r['zigzag']) {
                $take($r['id'], $r['remaining']);
            }
        }

        $zig = array_values(array_filter($rows, fn($r) => ! $r['carry'] && $r['zigzag']));
        usort($zig, function ($a, $b): int {
            $ia = array_search($a['code'], self::ZIGZAG_ORDER, true);
            $ib = array_search($b['code'], self::ZIGZAG_ORDER, true);

            return [$ia === false ? 99 : $ia] <=> [$ib === false ? 99 : $ib];
        });

        $months = $zig === [] ? 0 : max(array_map(fn($r) => max(1, $r['installments']), $zig));
        $sizes = [];
        foreach ($zig as $r) {
            $sizes[$r['id']] = self::sizes($r['net'], max(1, $r['installments']));
        }

        for ($m = 1; $m <= $months; $m++) {
            foreach ($zig as $r) {
                $n = max(1, $r['installments']);
                if ($m > $n) {
                    continue;
                }
                $paid = max(0, $r['net'] - $r['remaining']);
                $cum = array_sum(array_slice($sizes[$r['id']], 0, $m));
                $size = $sizes[$r['id']][$m - 1];
                $unitLeft = max(0, min($size, $cum - $paid - ($alloc[$r['id']] ?? 0)));
                $take($r['id'], $unitLeft, $m);
            }
        }

        return ['allocations' => $alloc, 'leftover' => $left, 'months' => $detail];
    }

    /**
     * @param  array<int,int>  $wanted  id item => nominal
     * @param  array<int,int>  $remaining  id item => sisa
     * @return array{allocations: array<int,int>, leftover: int, error: ?string}
     */
    public static function manual(array $wanted, array $remaining, int $amount): array
    {
        $alloc = [];
        $sum = 0;
        foreach ($wanted as $id => $v) {
            $v = (int) $v;
            if ($v <= 0) {
                continue;
            }
            if (! isset($remaining[$id])) {
                return ['allocations' => [], 'leftover' => 0, 'error' => 'Ada rincian yang bukan tagihan siswa ini.'];
            }
            if ($v > $remaining[$id]) {
                return ['allocations' => [], 'leftover' => 0, 'error' => 'Ada nominal yang melebihi sisa rincian.'];
            }
            $alloc[(int) $id] = $v;
            $sum += $v;
        }

        return ['allocations' => $alloc, 'leftover' => $amount - $sum, 'error' => $sum === $amount ? null : 'Total pembagian harus sama dengan jumlah yang dibayar.'];
    }

    /** Cadangan bila rincian tarif sudah dihapus: pengembangan 10, PSM 12, personal kelas 11 = 6 / kelas 12 = 8 bulan. */
    public static function defaultInstallments(string $code, int $grade): int
    {
        return match (true) {
            $code === 'pengembangan' => 10,
            $code === 'psm' => 12,
            $code === 'personal' && $grade === 11 => 6,
            $code === 'personal' && $grade === 12 => 8,
            default => 1,
        };
    }

    /** Porsi tiap bulan: dibulatkan ke atas kelipatan STEP, bulan terakhir mengambil sisa (tidak boleh negatif). @return list<int> */
    public static function sizes(int $net, int $n): array
    {
        $net = max(0, $net);
        if ($n <= 1) {
            return [$net];
        }
        $each = (int) (ceil($net / $n / self::STEP) * self::STEP);
        $out = [];
        $used = 0;
        for ($i = 1; $i < $n; $i++) {
            $part = max(0, min($each, $net - $used));
            $out[] = $part;
            $used += $part;
        }
        $out[] = $net - $used;

        return $out;
    }
}
