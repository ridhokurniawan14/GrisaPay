<?php

namespace App\Http\Controllers;

use App\Services\GrisaKadBills;
use App\Support\ReportBrand;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Halaman awal GrisaPay: cek tagihan tanpa login. Pengaman: NISN + tanggal lahir, dibatasi percobaan per IP dan per NISN.
 * Hanya-baca; nama ditampilkan tersamar; tanpa rincian transaksi.
 */
class PublicBillCheckController extends Controller
{
    private const MAX_TRIES = 5;      // salah per NISN
    private const LOCK_SECONDS = 900; // 15 menit

    public function show(): Response
    {
        return $this->page();
    }

    public function check(Request $request, GrisaKadBills $bills): Response|\Illuminate\Http\RedirectResponse
    {
        $data = $request->validate([
            'nisn' => ['required', 'digits:10'],
            'birth_date' => ['required', 'date_format:Y-m-d'],
        ], [
            'nisn.required' => 'NISN wajib diisi.',
            'nisn.digits' => 'NISN terdiri dari 10 angka.',
            'birth_date.required' => 'Tanggal lahir wajib diisi.',
            'birth_date.date_format' => 'Tanggal lahir tidak valid.',
        ]);

        $key = 'cek-tagihan:'.$data['nisn'];

        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            $min = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->withInput()->withErrors(['nisn' => "Terlalu banyak percobaan. Coba lagi sekitar {$min} menit lagi."]);
        }

        $student = $bills->resolve($data['nisn']);
        $born = $student?->birth_date ? Carbon::parse($student->birth_date)->format('Y-m-d') : null;

        if ($student === null || $born === null || ! hash_equals($born, $data['birth_date'])) {
            RateLimiter::hit($key, self::LOCK_SECONDS);

            // Satu pesan untuk semua penyebab agar tidak bisa dipakai menebak data siswa.
            return back()->withInput()->withErrors(['nisn' => 'NISN dan tanggal lahir tidak cocok, atau tanggal lahir belum terdata. Hubungi sekolah bila perlu.']);
        }

        RateLimiter::clear($key);
        $d = $bills->forStudent($student);

        return $this->page([
            'result' => [
                'name' => $this->mask((string) $d['student']['name']),
                'class' => $d['student']['class'],
                'year' => $d['academic_year']['name'] ?? null,
                'status' => $d['status'],
                'categories' => $d['categories'],
                'total' => $d['total'],
                'last_paid_at' => ! empty($d['last_paid_at']) ? Carbon::parse($d['last_paid_at'])->translatedFormat('d F Y') : null,
                'as_of' => now()->translatedFormat('d F Y H:i'),
            ],
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function page(array $extra = []): Response
    {
        $panel = null;

        try {
            $panel = \Filament\Facades\Filament::getDefaultPanel()?->getUrl();
        } catch (Throwable) {
            $panel = url('/admin');
        }

        return response()->view('public.cek-tagihan', [
            'brand' => ReportBrand::get(),
            'kadUrl' => config('services.grisakad.url'),
            'panelUrl' => $panel,
            ...$extra,
        ])->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** "Fairuz Annafi" → "Fa*** An***": cukup dikenali pemiliknya, tidak membocorkan nama lengkap. */
    private function mask(string $name): string
    {
        return collect(preg_split('/\s+/', trim($name)) ?: [])
            ->filter()
            ->map(fn (string $w): string => mb_strlen($w) <= 2 ? $w : mb_substr($w, 0, 2).'***')
            ->implode(' ');
    }
}
