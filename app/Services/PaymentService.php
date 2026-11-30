<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\BillItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentVoid;
use App\Models\Student;
use App\Models\User;
use App\Support\PendingNotifier;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Alur pembayaran:
 *  tunai            -> langsung sah (alokasi + nomor kwitansi)
 *  transfer / QRIS  -> menunggu -> (verifikasi bendahara) sah | ditolak
 *  sah              -> (ajukan void -> ACC bendahara) void
 * Pembagian: OTOMATIS (tunggakan -> kategori wajib -> zigzag per bulan, lihat PaymentPlanner) atau MANUAL per rincian. Kelebihan bayar ditolak (tidak ada saldo/titipan).
 */
final class PaymentService
{
    public function record(array $data, User $by): Payment
    {
        $amount = (int) ($data['amount'] ?? 0);

        if ($amount < 1) {
            throw new DomainException('Jumlah pembayaran harus lebih dari 0.');
        }

        if (! isset(Payment::METHODS[$data['method'] ?? ''])) {
            throw new DomainException('Metode pembayaran tidak dikenal.');
        }

        return DB::transaction(function () use ($data, $amount, $by): Payment {
            $student = Student::query()->lockForUpdate()->findOrFail($data['student_id']);
            $focus = $data['focus'] ?? null;
            $plan = ($data['mode'] ?? 'auto') === 'manual' ? array_filter(array_map('intval', (array) ($data['plan'] ?? [])), fn (int $v): bool => $v > 0) : null;
            $key = $this->clean($data['idempotency_key'] ?? null);

            // Pengiriman yang sama (klik ganda, koneksi putus lalu kirim ulang) mengembalikan pembayaran yang sudah ada.
            if ($key !== null && ($existing = Payment::query()->where('idempotency_key', $key)->first()) !== null) {
                return $existing;
            }

            $shift = app(CashShiftService::class)->requireOpen($by);

            $this->assertFits($student, $focus, $amount, $plan);

            $payment = Payment::query()->create([
                'idempotency_key' => $key,
                'student_id' => $student->id,
                'academic_year_id' => AcademicYear::current()?->id ?? throw new DomainException('Tahun ajaran aktif belum ada.'),
                'paid_at' => now(),
                'method' => $data['method'],
                'amount' => $amount,
                'focus' => $focus ?: null,
                'plan' => $plan ? json_encode($plan) : null, // pembagian manual dari kasir (id rincian => nominal)
                'reference' => $this->clean($data['reference'] ?? null),
                'payer_name' => $this->clean($data['payer_name'] ?? null),
                'note' => $this->clean($data['note'] ?? null),
                'status' => Payment::PENDING,
                'created_by' => $by->id,
                'cash_shift_id' => $shift?->id,
            ]);

            if ($payment->method === Payment::CASH) {
                $this->finalize($payment, $by);
                $this->log($payment, $by, 'Pembayaran tunai dicatat');
            } else {
                $this->log($payment, $by, 'Pembayaran dicatat, menunggu verifikasi');
                DB::afterCommit(fn () => PendingNotifier::paymentPending($payment, $by));
            }

            return $payment->refresh();
        });
    }

    public function verify(Payment $payment, User $by): Payment
    {
        return DB::transaction(function () use ($payment, $by): Payment {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status !== Payment::PENDING) {
                throw new DomainException('Pembayaran ini sudah diputuskan.');
            }

            Student::query()->lockForUpdate()->findOrFail($locked->student_id);
            $this->finalize($locked, $by);
            $this->log($locked, $by, 'Pembayaran diverifikasi');

            return $locked->refresh();
        });
    }

    public function reject(Payment $payment, User $by, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $by, $reason): Payment {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status !== Payment::PENDING) {
                throw new DomainException('Pembayaran ini sudah diputuskan.');
            }

            $locked->update([
                'status' => Payment::REJECTED,
                'reject_reason' => $reason,
                'verified_by' => $by->id,
                'verified_at' => now(),
            ]);
            $this->log($locked, $by, 'Pembayaran ditolak', ['alasan' => $reason]);

            return $locked;
        });
    }

    public function requestVoid(Payment $payment, User $by, string $reason): PaymentVoid
    {
        return DB::transaction(function () use ($payment, $by, $reason): PaymentVoid {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status !== Payment::PAID) {
                throw new DomainException('Hanya pembayaran berstatus Sah yang bisa di-void.');
            }

            if ($locked->voids()->where('status', PaymentVoid::REQUESTED)->exists()) {
                throw new DomainException('Sudah ada pengajuan void yang menunggu persetujuan.');
            }

            $void = $locked->voids()->create(['reason' => $reason, 'status' => PaymentVoid::REQUESTED, 'requested_by' => $by->id]);
            $this->log($locked, $by, 'Void diajukan', ['alasan' => $reason]);
            DB::afterCommit(fn () => PendingNotifier::voidRequested($locked, $by));

            return $void;
        });
    }

    public function approveVoid(PaymentVoid $void, User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($void, $by, $note): void {
            $lockedVoid = PaymentVoid::query()->lockForUpdate()->findOrFail($void->id);

            if ($lockedVoid->status !== PaymentVoid::REQUESTED) {
                throw new DomainException('Pengajuan void ini sudah diputuskan.');
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($lockedVoid->payment_id);

            if ($payment->status !== Payment::PAID) {
                throw new DomainException('Pembayaran ini tidak lagi berstatus Sah.');
            }

            // Alokasi tetap tersimpan sebagai jejak; yang dihitung sebagai "dibayar" hanya pembayaran berstatus Sah.
            $payment->update(['status' => Payment::VOID]);
            $lockedVoid->update(['status' => PaymentVoid::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->log($payment, $by, 'Void disetujui', ['alasan_void' => $lockedVoid->reason]);
        });
    }

    public function rejectVoid(PaymentVoid $void, User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($void, $by, $note): void {
            $lockedVoid = PaymentVoid::query()->lockForUpdate()->findOrFail($void->id);

            if ($lockedVoid->status !== PaymentVoid::REQUESTED) {
                throw new DomainException('Pengajuan void ini sudah diputuskan.');
            }

            $lockedVoid->update(['status' => PaymentVoid::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->log($lockedVoid->payment, $by, 'Void ditolak');
        });
    }

    /** Total sisa yang masih bisa dibayar (sesuai fokus). */
    public function outstandingTotal(Student $student, ?string $focus = null): int
    {
        return (int) array_sum($this->outstanding($student, $focus));
    }

    /**
     * Sisa per item tagihan, urut tertua dulu: tahun ajaran lama -> kategori -> urutan rincian.
     *
     * @return array<int, int> id item => sisa
     */
    public function outstanding(Student $student, ?string $focus = null): array
    {
        $result = [];

        foreach ($this->outstandingDetail($student, $focus) as $row) {
            $result[$row['id']] = $row['remaining'];
        }

        return $result;
    }

    /**
     * Sama seperti outstanding(), lengkap dengan label struk (Tunggakan Sebelumnya / nama kategori).
     *
     * @return list<array{id: int, remaining: int, label: string, name: string, year: string, carry: bool, current: bool, category_id: int, category: string, code: string, zigzag: bool, net: int, installments: int}>
     */
    public function outstandingDetail(Student $student, ?string $focus = null): array
    {
        $current = AcademicYear::current();
        $currentStart = $current?->start_date->format('Y-m-d');

        $items = BillItem::query()
            ->join('bills', 'bills.id', '=', 'bill_items.bill_id')
            ->join('academic_years', 'academic_years.id', '=', 'bills.academic_year_id')
            ->join('fee_categories', 'fee_categories.id', '=', 'bill_items.fee_category_id')
            ->leftJoin('fee_components', 'fee_components.id', '=', 'bill_items.fee_component_id')
            ->where('bills.student_id', $student->id)
            ->select(
                'bill_items.*', 'academic_years.start_date as ay_start', 'bills.academic_year_id as ay_id', 'bills.grade as bill_grade',
                'fee_categories.receipt_label as cat_label', 'fee_categories.code as cat_code', 'fee_categories.zigzag as cat_zigzag',
                'fee_components.installments as comp_installments', 'academic_years.code as ay_code',
            )
            ->orderBy('academic_years.start_date')
            ->orderBy('fee_categories.sort_order')
            ->orderBy('bill_items.sort_order')
            ->orderBy('bill_items.id')
            ->get();

        if ($focus === 'carry' && $current !== null) {
            $items = $items->filter(fn ($i): bool => substr((string) $i->ay_start, 0, 10) < $currentStart);
        } elseif (is_string($focus) && str_starts_with($focus, 'cat:') && $current !== null) {
            $categoryId = (int) substr($focus, 4);
            $items = $items->filter(fn ($i): bool => (int) $i->ay_id === $current->id && (int) $i->fee_category_id === $categoryId);
        } elseif (is_string($focus) && str_starts_with($focus, 'item:')) {
            $itemId = (int) substr($focus, 5);
            $items = $items->filter(fn ($i): bool => (int) $i->id === $itemId);
        }

        $paid = BillSummary::paidByItem($items->pluck('id')->all());
        $result = [];

        foreach ($items as $item) {
            $remaining = max(0, (int) $item->amount - (int) $item->discount_amount - (int) ($paid[$item->id] ?? 0));

            if ($remaining > 0) {
                $isCarry = $currentStart !== null && substr((string) $item->ay_start, 0, 10) < $currentStart;

                $result[] = [
                    'id' => (int) $item->id,
                    'remaining' => $remaining,
                    'label' => $isCarry ? ReceiptSnapshot::CARRY : (string) $item->cat_label,
                    'name' => (string) $item->name,
                    'year' => (string) $item->ay_code,
                    'carry' => $isCarry,
                    'current' => $current !== null && (int) $item->ay_id === $current->id,
                    'category_id' => (int) $item->fee_category_id,
                    'category' => (string) $item->cat_label,
                    // untuk pembagian otomatis (zigzag per bulan)
                    'code' => (string) $item->cat_code,
                    'zigzag' => (bool) $item->cat_zigzag,
                    'net' => max(0, (int) $item->amount - (int) $item->discount_amount),
                    'installments' => $item->comp_installments !== null
                        ? max(1, (int) $item->comp_installments)
                        : PaymentPlanner::defaultInstallments((string) $item->cat_code, (int) $item->bill_grade),
                ];
            }
        }

        return $result;
    }

    /**
     * Rencana pembagian uang. Otomatis: tunggakan -> kategori wajib -> zigzag per bulan.
     * Manual: sesuai nominal per rincian yang diisi kasir. $focus (lama) hanya untuk pembayaran lama yang masih menunggu.
     *
     * @param  array<int, int>  $manual  id rincian => nominal
     * @return array{allocations: array<int,int>, leftover: int, months: array<int, list<array{m:int, amount:int, full:bool}>>, error: ?string}
     */
    public function plan(Student $student, int $amount, ?string $focus = null, ?array $manual = null): array
    {
        if ($manual !== null) {
            $r = PaymentPlanner::manual($manual, $this->outstanding($student, null), $amount);

            return $r + ['months' => []];
        }

        if ($focus) {
            $r = PaymentAllocator::allocate($this->outstanding($student, $focus), $amount);

            return $r + ['months' => [], 'error' => null];
        }

        return PaymentPlanner::auto($this->outstandingDetail($student, null), $amount) + ['error' => null];
    }

    /**
     * Pratinjau pembagian uang untuk layar kasir (per kategori, dengan keterangan bulan untuk cicilan).
     *
     * @param  array<int, int>|null  $manual
     * @return array{rows: list<array{label: string, amount: int, months: ?string}>, leftover: int, max: int, error: ?string}
     */
    public function preview(Student $student, ?string $focus, int $amount, ?array $manual = null): array
    {
        $detail = $this->outstandingDetail($student, $focus ?: null);
        $labels = array_column($detail, 'label', 'id');
        $plan = $this->plan($student, $amount, $focus, $manual);

        $rows = [];
        $months = [];

        foreach ($plan['allocations'] as $id => $part) {
            $label = $labels[$id] ?? 'Pembayaran';
            $rows[$label] = ($rows[$label] ?? 0) + $part;

            if (! empty($plan['months'][$id])) {
                $months[$label] = trim(($months[$label] ?? '').' '.self::monthsText($plan['months'][$id]));
            }
        }

        return [
            'rows' => array_map(fn (string $l, int $a): array => ['label' => $l, 'amount' => $a, 'months' => $months[$l] ?? null], array_keys($rows), array_values($rows)),
            'leftover' => $plan['leftover'],
            'max' => (int) array_sum(array_column($detail, 'remaining')),
            'error' => $plan['error'],
        ];
    }

    /** "Juli–September" atau "Juli, Agustus (sebagian)". @param list<array{m:int, amount:int, full:bool}> $entries */
    private static function monthsText(array $entries): string
    {
        $name = fn (array $e): string => PaymentPlanner::MONTHS[($e['m'] - 1) % 12];
        $full = array_values(array_filter($entries, fn (array $e): bool => $e['full']));
        $part = array_values(array_filter($entries, fn (array $e): bool => ! $e['full']));

        $text = match (true) {
            count($full) > 2 => $name($full[0]).'–'.$name($full[count($full) - 1]),
            default => implode(', ', array_map($name, $full)),
        };

        foreach ($part as $e) {
            $text .= ($text !== '' ? ', ' : '').$name($e).' (sebagian)';
        }

        return $text;
    }

    /** @param array<int,int>|null $plan pembagian manual */
    private function assertFits(Student $student, ?string $focus, int $amount, ?array $plan = null): void
    {
        $total = $this->outstandingTotal($student, $focus ?: null);

        if ($total === 0) {
            throw new DomainException('Siswa ini tidak punya tagihan yang belum terbayar'.($focus ? ' untuk pilihan tersebut.' : '.'));
        }

        if ($amount > $total) {
            throw new DomainException('Jumlah melebihi sisa tagihan (Rp '.number_format($total, 0, ',', '.').'). Kelebihan bayar tidak diterima.');
        }

        if ($plan !== null) {
            $check = PaymentPlanner::manual($plan, $this->outstanding($student, null), $amount);

            if ($check['error'] !== null) {
                throw new DomainException($check['error']);
            }
        }
    }

    /** Membagi uang ke item, memberi nomor kwitansi, dan menjadikan pembayaran Sah. Dipanggil di dalam transaksi. */
    private function finalize(Payment $payment, User $by): void
    {
        $student = Student::query()->findOrFail($payment->student_id);
        $manual = $payment->plan ? array_map('intval', (array) json_decode((string) $payment->plan, true)) : null;
        $plan = $this->plan($student, (int) $payment->amount, $payment->focus, $manual);

        if (($plan['error'] ?? null) !== null) {
            throw new DomainException($plan['error'].' (tagihan berubah sejak dicatat)');
        }

        if ($plan['leftover'] > 0 || $plan['allocations'] === []) {
            throw new DomainException('Jumlah melebihi sisa tagihan saat ini (tagihan berubah sejak dicatat).');
        }

        foreach ($plan['allocations'] as $itemId => $amount) {
            PaymentAllocation::query()->create(['payment_id' => $payment->id, 'bill_item_id' => $itemId, 'amount' => $amount]);
        }

        $payment->update([
            'receipt_no' => $this->nextReceiptNumber(),
            'status' => Payment::PAID,
            'verified_by' => $by->id,
            'verified_at' => now(),
        ]);

        // Isi struk dibekukan sekarang (status sudah Sah, jadi pembayaran ini ikut terhitung).
        $payment->update(['receipt_snapshot' => ReceiptSnapshot::build($payment->refresh())]);
    }

    /** Berurutan per tahun kalender, tanpa lompatan: dikunci selama transaksi. */
    private function nextReceiptNumber(): string
    {
        $year = (int) now()->format('Y');

        DB::table('receipt_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);

        $row = DB::table('receipt_sequences')->where('year', $year)->lockForUpdate()->first();
        $next = (int) $row->last_number + 1;

        DB::table('receipt_sequences')->where('year', $year)->update(['last_number' => $next]);

        return sprintf('KW/%d/%05d', $year, $next);
    }

    private function clean(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $extra */
    private function log(Payment $payment, User $by, string $message, array $extra = []): void
    {
        $payment->loadMissing('student');

        activity('pembayaran')
            ->causedBy($by)
            ->performedOn($payment)
            ->withProperties([
                'no_kwitansi' => $payment->receipt_no ?? '(belum ada)',
                'siswa' => $payment->student->name,
                'metode' => $payment->methodText(),
                'jumlah' => 'Rp '.number_format($payment->amount, 0, ',', '.'),
            ] + $extra)
            ->log($message);
    }
}
