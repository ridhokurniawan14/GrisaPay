<?php

namespace App\Exports;

use App\Models\FeeCategory;
use App\Models\InstitutionSetting;
use App\Models\FeeComponent;
use App\Models\Payment;
use App\Services\CashRecap;
use Illuminate\Support\Collection;

/**
 * Buku penerimaan HARIAN (untuk Kepala Sekolah: ttd KS + Bendahara) atau versi KOMITE ($komite = true: ttd Ketua Komite + KS + Bendahara).
 * Tiap tanggal terdiri dari empat baris keterangan: Kelas X, Kelas XI, Kelas XII, Alumni (menurut kelas siswa), uang dijumlah menurut rincian tarif.
 * Versi komite hanya berisi kolom: Tgl, Ket, PSM, Pengembangan, Kesiswaan, PKL, UKK (tanpa tunggakan dan tanpa rincian lain).
 * Susunan kolom dinamis dari tarif yang ada:
 *  - Tunggakan Alumni / XI / XII (menurut kelas siswa saat ini; X hanya bila ada datanya)
 *  - Tiap kategori tarif: kategori berisi 1 rincian = satu kolom; berisi 2+ rincian = header kategori digabung
 *    dengan rincian di bawahnya. Kolom tarif tahun ajaran aktif selalu tampil (kosong bila tak ada pemasukan).
 */
final class DailyLedgerReport
{
    /** Urutan baris keterangan per tanggal (0 = alumni). */
    private const CLASS_ROWS = [10 => 'Kelas X', 11 => 'Kelas XI', 12 => 'Kelas XII', 0 => 'Alumni'];

    /** Kolom laporan komite: kunci => label. */
    private const KOMITE_COLS = ['k_psm' => 'PSM', 'k_pengembangan' => 'Pengembangan', 'k_kesiswaan' => 'Kesiswaan', 'k_pkl' => 'PKL', 'k_ukk' => 'UKK'];

    private const ARREAR_LABELS = [0 => 'Tunggakan Alumni', 10 => 'Tunggakan Kelas X', 11 => 'Tunggakan Kelas XI', 12 => 'Tunggakan Kelas XII'];

    /**
     * @param  Collection<int, Payment>  $payments
     * @param  list<string>  $subtitle
     */
    public static function build(Collection $payments, array $subtitle, string $stamp, bool $komite = false, string $komiteName = ''): GroupedReport
    {
        $sah = $payments->where('status', Payment::PAID)->values();
        $place = CashRecap::placement($sah);

        $isArrear = fn (Payment $p, $a): bool => ($a->billItem?->category?->code === FeeCategory::CARRYOVER)
            || ($a->billItem?->bill && (int) $a->billItem->bill->academic_year_id !== (int) $p->academic_year_id);

        $keyOf = fn (int $catId, string $name): string => 'f'.$catId.'_'.md5(mb_strtolower(trim($name)));

        // Kolom tunggakan
        $arrearGrades = [0 => true, 11 => true, 12 => true];

        foreach ($sah as $p) {
            foreach ($p->allocations as $a) {
                if ($isArrear($p, $a)) {
                    $arrearGrades[$place[$p->id]['grade']] = true;
                }
            }
        }

        // Kolom tarif: tarif tahun-tahun yang terlibat + tahun ajaran aktif + nama yang muncul di data.
        $years = $sah->pluck('academic_year_id')->unique()->filter()->all();

        if (($current = \App\Models\AcademicYear::current()) !== null) {
            $years[] = $current->id;
        }

        $cats = FeeCategory::query()->get()->keyBy('id');
        $tariff = []; // key => [cat, name, order]

        $add = function (int $catId, string $name, int $sort) use (&$tariff, $cats, $keyOf): void {
            $key = $keyOf($catId, $name);
            $catSort = (int) ($cats->get($catId)?->sort_order ?? 999);

            if (! isset($tariff[$key])) {
                $tariff[$key] = ['cat' => $catId, 'name' => trim($name), 'order' => [$catSort, $catId, $sort, mb_strtolower(trim($name))]];
            } else {
                $tariff[$key]['order'][2] = min($tariff[$key]['order'][2], $sort);
            }
        };

        FeeComponent::query()->whereIn('academic_year_id', array_unique($years))
            ->where('fee_category_id', '!=', $cats->firstWhere('code', FeeCategory::CARRYOVER)?->id ?? 0)
            ->get()
            ->each(fn (FeeComponent $c) => $add((int) $c->fee_category_id, $c->name, (int) $c->sort_order));

        foreach ($sah as $p) {
            foreach ($p->allocations as $a) {
                if (! $isArrear($p, $a) && $a->billItem) {
                    $add((int) $a->billItem->fee_category_id, (string) $a->billItem->name, (int) $a->billItem->sort_order);
                }
            }
        }

        uasort($tariff, fn (array $x, array $y): int => $x['order'] <=> $y['order']);

        // Susun grup
        $groups = [];

        foreach ($komite ? [] : [0, 10, 11, 12] as $g) {
            if (isset($arrearGrades[$g])) {
                $groups[] = ['label' => self::ARREAR_LABELS[$g], 'columns' => [['key' => 'arrear_'.$g, 'label' => self::ARREAR_LABELS[$g], 'width' => 14]]];
            }
        }

        $byCat = [];

        foreach ($tariff as $key => $t) {
            $byCat[$t['cat']][] = ['key' => $key, 'label' => $t['name'], 'width' => 14];
        }

        foreach ($byCat as $catId => $columns) {
            $label = (string) ($cats->get($catId)?->receipt_label ?? 'Lainnya');
            $groups[] = ['label' => $label, 'columns' => $columns];
        }

        if ($komite) {
            $groups = [];
            foreach (self::KOMITE_COLS as $key => $label) {
                $groups[] = ['label' => $label, 'columns' => [['key' => $key, 'label' => $label, 'width' => 16]]];
            }
            $groups[] = ['label' => 'Total', 'columns' => [['key' => 'k_total', 'label' => 'Total', 'width' => 16]]];
        }

        // Rincian untuk laporan komite: PSM, Pengembangan (menurut kategori) serta Kesiswaan, PKL, UKK (menurut nama rincian).
        $komiteKey = function ($a): ?string {
            $code = (string) ($a->billItem?->category?->code ?? '');
            $name = mb_strtolower((string) ($a->billItem?->name ?? ''));

            return match (true) {
                $code === 'psm' => 'k_psm',
                $code === 'pengembangan' => 'k_pengembangan',
                str_contains($name, 'kesiswaan') => 'k_kesiswaan',
                str_contains($name, 'pkl') => 'k_pkl',
                str_contains($name, 'ukk') => 'k_ukk',
                default => null,
            };
        };

        $known = [];
        foreach ($groups as $g) {
            foreach ($g['columns'] as $c) {
                $known[$c['key']] = true;
            }
        }

        // Baris per tanggal x kelas
        $days = []; // Y-m-d => [grade => [key => jumlah]]
        foreach ($sah as $p) {
            $grade = (int) ($place[$p->id]['grade'] ?? 0);
            $grade = isset(self::CLASS_ROWS[$grade]) ? $grade : 0;
            $date = $p->paid_at->format('Y-m-d');
            $days[$date][$grade] ??= [];
            $allocated = 0;

            foreach ($p->allocations as $a) {
                $amount = (int) $a->amount;
                $allocated += $amount;
                $arrear = $isArrear($p, $a);

                if ($komite) {
                    $key = $arrear ? null : $komiteKey($a);

                    if ($key === null) {
                        continue;
                    }
                } else {
                    $key = $arrear
                        ? 'arrear_'.$grade
                        : $keyOf((int) ($a->billItem?->fee_category_id ?? 0), (string) ($a->billItem?->name ?? ''));

                    if (! isset($known[$key])) {
                        $key = 'other';
                    }

                    $days[$date][$grade]['total'] = ($days[$date][$grade]['total'] ?? 0) + $amount;
                }

                $days[$date][$grade][$key] = ($days[$date][$grade][$key] ?? 0) + $amount;
            }

            if (! $komite) {
                $rest = (int) $p->amount - $allocated;
                $days[$date][$grade]['other'] = ($days[$date][$grade]['other'] ?? 0) + $rest;
                $days[$date][$grade]['total'] = ($days[$date][$grade]['total'] ?? 0) + $rest;
            }
        }

        if ($komite) {
            // Tanggal yang pembayarannya seluruhnya tunggakan/rincian lain tidak masuk laporan komite.
            $days = array_filter($days, fn (array $byGrade): bool => array_sum(array_map(fn (array $cells): int => (int) array_sum($cells), $byGrade)) > 0);
        }

        ksort($days);
        $rows = [];

        foreach ($days as $date => $byGrade) {
            $first = true;

            foreach (self::CLASS_ROWS as $grade => $label) {
                $row = ['date' => $first ? date('d/m/Y', strtotime($date)) : '', 'note' => $label] + ($byGrade[$grade] ?? []);

                if ($komite) {
                    $row['k_total'] = (int) array_sum(array_map(fn (string $k): int => (int) ($row[$k] ?? 0), array_keys(self::KOMITE_COLS)));
                }

                if ($first) {
                    $row['_span'] = count(self::CLASS_ROWS);
                }

                $rows[] = $row;
                $first = false;
            }
        }

        if (! $komite && array_sum(array_column($rows, 'other')) !== 0) {
            $groups[] = ['label' => 'Lainnya', 'columns' => [['key' => 'other', 'label' => 'Lainnya', 'width' => 12]]];
        }

        if ($komite) {
            $subtitle[] = 'Tidak termasuk tunggakan';
        }

        return new GroupedReport(
            title: $komite ? 'Laporan Penerimaan untuk Komite' : 'Buku Penerimaan Harian',
            filename: ($komite ? 'laporan-komite-' : 'buku-penerimaan-harian-').$stamp,
            subtitle: $subtitle,
            lead: array_values(array_filter([
                ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text', 'width' => 12, 'align' => 'center'],
                ['key' => 'note', 'label' => 'Keterangan', 'type' => 'text', 'width' => 16],
                $komite ? null : ['key' => 'total', 'label' => 'Jumlah', 'type' => 'money', 'width' => 15],
            ])),
            groups: $groups,
            rows: $rows,
            signers: self::signers($komite, $komiteName),
        );
    }

    /** @return list<array{role: string, name: string, nip: string}> */
    private static function signers(bool $komite, string $komiteName): array
    {
        try {
            $s = InstitutionSetting::current();
        } catch (\Throwable) {
            $s = null;
        }

        $ks = ['role' => 'Kepala Sekolah', 'name' => (string) ($s?->principal_name ?? ''), 'nip' => (string) ($s?->principal_nip ?? '')];
        $bendahara = ['role' => 'Bendahara', 'name' => (string) ($s?->treasurer_name ?? ''), 'nip' => (string) ($s?->treasurer_nip ?? '')];

        return $komite
            ? [['role' => 'Ketua Komite', 'name' => trim($komiteName), 'nip' => ''], $ks, $bendahara]
            : [$ks, $bendahara];
    }
}