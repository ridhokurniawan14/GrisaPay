<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Services\BillAccess;
use App\Services\ClassBillSheet;
use App\Support\BillActor;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Unduhan Excel lembar tagihan satu kelas untuk wali kelas (atau staf). 404 yang sama untuk "tidak ada" dan "tidak berhak". */
class BillSheetController extends Controller
{
    public function __construct(private readonly BillAccess $access)
    {
    }

    /** GET /api/v1/classes/{uuid}/bill-sheet */
    public function show(Request $request, string $uuid)
    {
        /** @var BillActor $actor */
        $actor = $request->attributes->get('bill_actor');
        $class = Classroom::query()->where('grisaid_id', strtolower($uuid))->first();
        $year = AcademicYear::current();

        abort_if($year === null || $class === null || ! $this->access->classroom($actor, $class), 404, 'Kelas tidak ditemukan.');

        $homeroom = $actor->type === 'teacher' ? $actor->name : null;
        $binary = ClassBillSheet::binary(collect([$class]), $year, $homeroom);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lembar-tagihan-'.Str::slug($class->name).'.xlsx"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
