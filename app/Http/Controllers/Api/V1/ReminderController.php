<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\BillReminder;
use App\Models\Classroom;
use App\Models\Student;
use App\Services\GrisaKadBills;
use App\Support\BillActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/me/reminder — pengingat pembayaran yang sedang aktif untuk siswa/wali kelas yang masuk; data null bila tidak ada atau tidak relevan. */
class ReminderController extends Controller
{
    public function __construct(private readonly GrisaKadBills $bills)
    {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var BillActor $actor */
        $actor = $request->attributes->get('bill_actor');
        $year = AcademicYear::current();
        $cur = BillReminder::current();

        if (! $cur || ! $year) {
            return response()->json(['data' => null]);
        }

        [$r, $start] = $cur;
        $key = 'rem'.$r->id.'-'.$start->toDateString();
        $rp = fn (int $n): string => 'Rp '.number_format($n, 0, ',', '.');

        if ($actor->type === 'student') {
            $student = Student::query()->where('grisaid_id', $actor->studentUuid)->first();
            $left = $student ? (int) $this->bills->forStudent($student, $year)['total']['remaining'] : 0;

            return response()->json(['data' => $left > 0 ? [
                'kind' => 'student', 'key' => $key, 'title' => $r->title,
                'message' => $r->message ?: 'Waktunya pembayaran. Sisa tagihan '.$rp($left).'.', 'remaining' => $left,
            ] : null]);
        }

        if ($actor->type === 'teacher') {
            $classes = Classroom::query()->where('academic_year_id', $year->id)->whereIn('grisaid_id', $actor->classroomUuids)->orderBy('name')->get();
            $rows = $classes->map(fn (Classroom $c): array => [
                'name' => $c->name,
                'unpaid' => collect($this->bills->forClassroom($c->id, $year))->whereIn('status', ['belum', 'sebagian'])->count(),
            ])->filter(fn (array $c): bool => $c['unpaid'] > 0)->values();
            $total = (int) $rows->sum('unpaid');

            return response()->json(['data' => $total > 0 ? [
                'kind' => 'teacher', 'key' => $key, 'title' => $r->title,
                'message' => $r->message ?: "{$total} siswa belum lunas. Segera ingatkan wali murid.", 'unpaid' => $total, 'classes' => $rows->all(),
            ] : null]);
        }

        return response()->json(['data' => null]);
    }
}
