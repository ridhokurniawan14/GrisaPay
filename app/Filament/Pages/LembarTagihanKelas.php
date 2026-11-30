<?php

namespace App\Filament\Pages;

use App\Enums\PermissionName;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Services\ClassBillSheet;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;
use UnitEnum;

/** Bendahara mencetak/mengunduh lembar tagihan per kelas (Excel) untuk diserahkan ke wali kelas. */
class LembarTagihanKelas extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-arrow-down';

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static ?string $navigationLabel = 'Lembar Tagihan Kelas';

    protected static ?string $title = 'Lembar Tagihan Kelas';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.lembar-tagihan-kelas';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can(PermissionName::BillsView->value);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduh')
                ->label('Unduh Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->modalHeading('Unduh lembar tagihan kelas')
                ->modalSubmitActionLabel('Unduh')
                ->modalWidth('lg')
                ->schema([
                    Toggle::make('all')->label('Semua kelas (satu sheet per kelas)')->live()->default(false),
                    Select::make('classes')
                        ->label('Pilih kelas')
                        ->multiple()
                        ->searchable()
                        ->options(fn (): array => $this->classOptions())
                        ->hidden(fn (Get $get): bool => (bool) $get('all'))
                        ->required(fn (Get $get): bool => ! $get('all')),
                    TextInput::make('homeroom')
                        ->label('Nama wali kelas (opsional)')
                        ->helperText('Dipakai bila hanya satu kelas dipilih dan nama wali kelas belum tercatat.')
                        ->maxLength(120),
                ])
                ->action(function (array $data) {
                    $year = AcademicYear::current();

                    if ($year === null) {
                        Notification::make()->danger()->title('Tahun ajaran aktif belum ada.')->send();

                        return null;
                    }

                    $query = Classroom::query()->where('academic_year_id', $year->id)->orderBy('name');

                    if (empty($data['all'])) {
                        $query->whereIn('id', $data['classes'] ?? []);
                    }

                    $classes = $query->get();

                    if ($classes->isEmpty()) {
                        Notification::make()->warning()->title('Tidak ada kelas yang dipilih.')->send();

                        return null;
                    }

                    $name = $classes->count() === 1 ? Str::slug($classes->first()->name) : 'semua-kelas';
                    $homeroom = $classes->count() === 1 ? ($data['homeroom'] ?? null) : null;

                    return ClassBillSheet::download($classes, $year, $homeroom, "lembar-tagihan-{$name}.xlsx");
                }),
        ];
    }

    /** @return array<int, string> */
    private function classOptions(): array
    {
        $year = AcademicYear::current();

        return $year
            ? Classroom::query()->where('academic_year_id', $year->id)->orderBy('grade')->orderBy('name')->pluck('name', 'id')->all()
            : [];
    }
}
