<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\FeeCategory;
use App\Models\Payment;
use App\Models\StudentEnrollment;
use App\Support\ReportBrand;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lembar tagihan siswa per kelas (untuk wali kelas / disampaikan ke wali murid), format Excel:
 * NO, NAMA, TUNGGAKAN SEBELUMNYA, kategori tagihan kelas itu, DISKON, TOTAL TAGIHAN,
 * RIWAYAT PEMBAYARAN (JAN–DES: tanggal = nominal), SISA TAGIHAN. Satu sheet per kelas.
 *
 * Kolom kategori mengikuti kelas yang dicetak (kelas 10: Pengembangan, Insidental, PSM; kelas 11/12: Personal, Insidental, PSM).
 * TOTAL = tunggakan + tagihan tahun ini − diskon. SISA = TOTAL − pembayaran untuk tagihan tahun ini
 * (tunggakan sudah berupa sisa, jadi pembayaran yang masuk ke tunggakan tidak dikurangkan dua kali).
 */
final class ClassBillSheet
{
    private const MONEY = '#,##0;-#,##0;"-"';

    private const MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];

    private const CARRY = 'Tunggakan Sebelumnya';

    /** @param  Collection<int, Classroom>  $classrooms */
    public static function download(Collection $classrooms, AcademicYear $year, ?string $homeroom, string $filename): StreamedResponse
    {
        $book = self::build($classrooms, $year, $homeroom);

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @param  Collection<int, Classroom>  $classrooms */
    public static function binary(Collection $classrooms, AcademicYear $year, ?string $homeroom): string
    {
        $book = self::build($classrooms, $year, $homeroom);
        ob_start();
        (new Xlsx($book))->save('php://output');

        return (string) ob_get_clean();
    }

    /** @param  Collection<int, Classroom>  $classrooms */
    public static function build(Collection $classrooms, AcademicYear $year, ?string $homeroom = null): Spreadsheet
    {
        set_time_limit(300);

        $book = new Spreadsheet();
        $used = [];

        foreach ($classrooms->sortBy('name')->values() as $i => $class) {
            $ws = $i === 0 ? $book->getActiveSheet() : $book->createSheet();
            $title = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', (string) $class->name) ?: 'Kelas', 0, 31);
            $title = isset($used[$title]) ? mb_substr($title, 0, 28) . '-' . ($i + 1) : $title;
            $used[$title] = true;
            $ws->setTitle($title);

            self::sheet($ws, $class, $year, $homeroom);
        }

        if ($classrooms->isEmpty()) {
            $book->getActiveSheet()->setTitle('Kosong');
        }

        $book->setActiveSheetIndex(0);

        return $book;
    }

    private static function sheet($ws, Classroom $class, AcademicYear $year, ?string $homeroomOverride): void
    {
        $brand = ReportBrand::get();
        $primary = 'FF' . strtoupper(ltrim($brand['color'], '#'));
        $onPrimary = 'FF' . strtoupper(ltrim(ReportBrand::textOn($brand['color']), '#'));
        $center = Alignment::HORIZONTAL_CENTER;

        // ---- data
        $enrollments = StudentEnrollment::query()
            ->where('classroom_id', $class->id)->where('academic_year_id', $year->id)->where('status', 'aktif')
            ->with('student')->get()
            ->filter(fn($e) => $e->student !== null)
            ->sortBy(fn($e) => mb_strtolower($e->student->name))->values();

        $cats = FeeCategory::query()->where('is_active', true)->where('code', '!=', FeeCategory::CARRYOVER)->orderBy('sort_order')->get();

        // Kolom tunggakan hanya untuk kelas 11 dan 12 (kelas 10 belum punya tunggakan).
        $hasCarry = (int) $class->grade >= 11;

        $people = [];
        $usedLabels = [];

        foreach ($enrollments as $e) {
            $s = $e->student;
            $summary = BillSummary::forStudent($s, $year);
            $byLabel = collect($summary['rows'])->keyBy('label');
            $current = collect($summary['rows'])->reject(fn(array $r): bool => $r['label'] === self::CARRY);

            foreach ($current as $r) {
                if ((int) $r['bill'] > 0) {
                    $usedLabels[$r['label']] = true;
                }
            }

            $payments = Payment::query()
                ->where('student_id', $s->id)->where('academic_year_id', $year->id)->where('status', Payment::PAID)
                ->orderBy('paid_at')->get(['paid_at', 'amount']);

            $people[] = [
                'name' => $s->name,
                'carry' => (int) ($byLabel[self::CARRY]['remaining'] ?? 0),
                'bills' => $current->mapWithKeys(fn(array $r): array => [$r['label'] => (int) $r['bill']])->all(),
                'discount' => (int) $current->sum('discount'),
                'paid_current' => (int) $current->sum('paid'),
                'payments' => $payments,
            ];
        }

        $catLabels = $cats->pluck('receipt_label')->filter(fn($l) => isset($usedLabels[$l]))->values()->all();

        // ---- kolom
        $firstNum = 3;
        $colCarry = $hasCarry ? 3 : null;
        $firstCat = $hasCarry ? 4 : 3;
        $colDiscount = $firstCat + count($catLabels);
        $colTotal = $colDiscount + 1;
        $firstMonth = $colTotal + 1;
        $colSisa = $firstMonth + 24; // tiap bulan 2 kolom: tanggal | nominal
        $L = fn(int $c): string => Coordinate::stringFromColumnIndex($c);
        $last = $L($colSisa);

        // ---- kop
        $ws->setCellValue('A1', $brand['name']);
        $ws->mergeCells("A1:{$last}1");
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(18)->getColor()->setARGB($primary);
        $ws->getStyle('A1')->getAlignment()->setHorizontal($center)->setVertical(Alignment::VERTICAL_CENTER);
        $ws->getRowDimension(1)->setRowHeight(30);

        $ws->setCellValue('A2', $brand['address'] !== '' ? $brand['address'] : ' ');
        $ws->mergeCells("A2:{$last}2");
        $ws->getStyle('A2')->getFont()->setSize(10)->getColor()->setARGB('FF4B5563');
        $ws->getStyle('A2')->getAlignment()->setHorizontal($center);

        $ws->setCellValue('A3', $brand['phone'] !== '' ? 'Telp. ' . $brand['phone'] : ' ');
        $ws->mergeCells("A3:{$last}3");
        $ws->getStyle('A3')->getFont()->setSize(9)->getColor()->setARGB('FF6B7280');
        $ws->getStyle('A3')->getAlignment()->setHorizontal($center);
        $ws->getStyle("A3:{$last}3")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THICK)->getColor()->setARGB($primary);

        self::logo($ws, $brand['logo']);

        // judul berwarna
        $ws->setCellValue('A5', 'DATA PEMBAYARAN SISWA');
        $ws->mergeCells("A5:{$last}5");
        $ws->getStyle("A5:{$last}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($primary);
        $ws->getStyle('A5')->getFont()->setBold(true)->setSize(14)->getColor()->setARGB($onPrimary);
        $ws->getStyle('A5')->getAlignment()->setHorizontal($center)->setVertical(Alignment::VERTICAL_CENTER);
        $ws->getRowDimension(5)->setRowHeight(26);

        $ws->setCellValue('A6', 'TAHUN PELAJARAN ' . str_replace('/', '-', (string) $year->code));
        $ws->mergeCells("A6:{$last}6");
        $ws->getStyle('A6')->getFont()->setBold(true)->setSize(11);
        $ws->getStyle('A6')->getAlignment()->setHorizontal($center);

        $homeroom = trim((string) ($homeroomOverride ?: ($class->homeroom_name ?? '')));
        $ws->setCellValue('A7', 'KELAS : ' . $class->name . '   |   WALI KELAS : ' . ($homeroom !== '' ? mb_strtoupper($homeroom) : '..............................'));
        $ws->mergeCells("A7:{$last}7");
        $ws->getStyle("A7:{$last}7")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF3F4F6');
        $ws->getStyle('A7')->getFont()->setBold(true)->setSize(11);
        $ws->getStyle('A7')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER)->setIndent(1);
        $ws->getRowDimension(7)->setRowHeight(22);

        // ---- header (dua baris)
        $h1 = 9;
        $h2 = 10;
        $heads = [1 => 'NO', 2 => 'NAMA', $colDiscount => 'DISKON', $colTotal => 'TOTAL TAGIHAN', $colSisa => 'SISA TAGIHAN'];

        if ($colCarry !== null) {
            $heads[$colCarry] = 'TUNGGAKAN SEBELUMNYA';
        }

        foreach ($catLabels as $k => $label) {
            $heads[$firstCat + $k] = mb_strtoupper($label);
        }

        foreach ($heads as $c => $text) {
            $ws->setCellValue($L($c) . $h1, $text);
            $ws->mergeCells($L($c) . $h1 . ':' . $L($c) . $h2);
        }

        $ws->setCellValue($L($firstMonth) . $h1, 'RIWAYAT PEMBAYARAN');
        $ws->mergeCells($L($firstMonth) . $h1 . ':' . $L($firstMonth + 23) . $h1);

        foreach (self::MONTHS as $m => $name) {
            $ws->setCellValue($L($firstMonth + 2 * $m) . $h2, $name);
            $ws->mergeCells($L($firstMonth + 2 * $m) . $h2 . ':' . $L($firstMonth + 2 * $m + 1) . $h2);
        }

        $head = $ws->getStyle("A{$h1}:{$last}{$h2}");
        $head->getFont()->setBold(true)->getColor()->setARGB($onPrimary);
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($primary);
        $head->getAlignment()->setHorizontal($center)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $head->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFFFFFFF');
        $ws->getRowDimension($h1)->setRowHeight(24);
        $ws->getRowDimension($h2)->setRowHeight(24);

        // ---- isi
        $row = $h2 + 1;
        $first = $row;

        foreach ($people as $n => $p) {
            $ws->setCellValue("A{$row}", $n + 1);
            $ws->setCellValue("B{$row}", $p['name']);

            if ($colCarry !== null) {
                $ws->setCellValue($L($colCarry) . $row, $p['carry'] ?: null);
            }

            foreach ($catLabels as $k => $label) {
                $ws->setCellValue($L($firstCat + $k) . $row, ($p['bills'][$label] ?? 0) ?: null);
            }

            $ws->setCellValue($L($colDiscount) . $row, $p['discount'] ?: null);

            $from = $L($firstNum);
            $to = $L($colDiscount - 1);
            $ws->setCellValue($L($colTotal) . $row, "=SUM({$from}{$row}:{$to}{$row})-N({$L($colDiscount)}{$row})");

            $maxLines = 1;
            $dates = [];
            $amounts = [];

            foreach ($p['payments'] as $pay) {
                $m = (int) $pay->paid_at->format('n') - 1;
                $dates[$m][] = $pay->paid_at->format('d/m/y');
                $amounts[$m][] = '= ' . number_format((int) $pay->amount, 0, ',', '.');
            }

            foreach ($dates as $m => $lines) {
                $ws->setCellValue($L($firstMonth + 2 * $m) . $row, implode("\n", $lines));
                // Diawali "=" → harus dipaksa teks, kalau tidak dibaca sebagai rumus (#NAME? / 500).
                $ws->setCellValueExplicit($L($firstMonth + 2 * $m + 1) . $row, implode("\n", $amounts[$m]), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $maxLines = max($maxLines, count($lines));
            }

            $ws->setCellValue($L($colSisa) . $row, '=' . $L($colTotal) . $row . ($p['paid_current'] > 0 ? '-' . $p['paid_current'] : ''));
            $ws->getRowDimension($row)->setRowHeight(max(18, 15 * $maxLines));

            if ($n % 2 === 1) {
                $ws->getStyle("A{$row}:{$last}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF9FAFB');
            }

            $row++;
        }

        $lastData = $row - 1;

        // ---- jumlah
        if ($people !== []) {
            $ws->setCellValue("B{$row}", 'JUMLAH');
            for ($c = $firstNum; $c <= $colTotal; $c++) {
                $ws->setCellValue($L($c) . $row, "=SUM({$L($c)}{$first}:{$L($c)}{$lastData})");
            }
            $ws->setCellValue($L($colSisa) . $row, "=SUM({$L($colSisa)}{$first}:{$L($colSisa)}{$lastData})");
            $ws->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
            $ws->getStyle("A{$row}:{$last}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE5E7EB');
            $lastData = $row;
            $row++;
        }

        // ---- gaya isi
        $ws->getStyle("A{$first}:{$last}{$lastData}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF9CA3AF');
        $ws->getStyle("A{$first}:A{$lastData}")->getAlignment()->setHorizontal($center);
        $ws->getStyle($L($firstNum) . $first . ':' . $L($colTotal) . $lastData)->getNumberFormat()->setFormatCode(self::MONEY);
        $ws->getStyle($L($colSisa) . $first . ':' . $L($colSisa) . $lastData)->getNumberFormat()->setFormatCode(self::MONEY);
        $ws->getStyle($L($colTotal) . $first . ':' . $L($colTotal) . $lastData)->getFont()->setBold(true);
        $ws->getStyle($L($colSisa) . $first . ':' . $L($colSisa) . $lastData)->getFont()->setBold(true);
        $ws->getStyle($L($firstMonth) . $first . ':' . $L($firstMonth + 23) . $lastData)->getAlignment()->setWrapText(true);
        // Semua isi rata tengah secara vertikal (nama, nominal, riwayat pembayaran).
        $ws->getStyle("A{$first}:{$last}{$lastData}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        $ws->setCellValue('A' . ($row + 1), 'Catatan: TOTAL TAGIHAN = ' . ($hasCarry ? 'tunggakan + ' : '') . 'tagihan tahun ini − diskon. SISA TAGIHAN = TOTAL − pembayaran untuk tagihan tahun ini.');
        $ws->getStyle('A' . ($row + 1))->getFont()->setItalic(true)->setSize(9)->getColor()->setARGB('FF6B7280');

        // ---- lebar kolom, cetak
        $ws->getColumnDimension('A')->setWidth(5);
        $ws->getColumnDimension('B')->setWidth(32);

        for ($c = $firstNum; $c <= $colTotal; $c++) {
            $ws->getColumnDimension($L($c))->setWidth(15);
        }

        for ($c = $firstMonth; $c < $firstMonth + 24; $c++) {
            $ws->getColumnDimension($L($c))->setWidth(($c - $firstMonth) % 2 === 0 ? 10 : 12);
        }

        $ws->getColumnDimension($L($colSisa))->setWidth(16);
        $ws->freezePane('C' . ($h2 + 1));
        $ws->setShowGridlines(false);
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $ws->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($h1, $h2);
        $ws->getPageMargins()->setTop(0.5)->setBottom(0.6)->setLeft(0.4)->setRight(0.4);
        $ws->getHeaderFooter()->setOddFooter('&L&8' . $brand['name'] . '&R&8Halaman &P dari &N');
    }

    /** Logo sekolah di kiri kop (dilewati bila tidak ada logo / ekstensi GD tidak tersedia). */
    private static function logo($ws, ?string $dataUri): void
    {
        if (! $dataUri || ! str_contains($dataUri, 'base64,')) {
            return;
        }

        try {
            $image = @imagecreatefromstring((string) base64_decode(substr($dataUri, strpos($dataUri, 'base64,') + 7)));

            if ($image === false) {
                return;
            }

            $drawing = new \PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing();
            $drawing->setImageResource($image);
            $drawing->setRenderingFunction(\PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing::RENDERING_PNG);
            $drawing->setMimeType(\PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing::MIMETYPE_DEFAULT);
            $drawing->setHeight(62);
            $drawing->setCoordinates('A1');
            $drawing->setOffsetX(6);
            $drawing->setOffsetY(4);
            $drawing->setWorksheet($ws);
        } catch (\Throwable) {
            // logo opsional
        }
    }
}
