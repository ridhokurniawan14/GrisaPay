<?php

namespace App\Filament\Resources\BillReminders;

use App\Filament\Resources\BillReminders\Pages\ManageBillReminders;
use App\Models\BillReminder;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Pengingat pembayaran bulanan: tampil di GrisaKAD untuk siswa (yang masih punya tagihan) dan wali kelas (bila ada siswa belum lunas). */
class BillReminderResource extends Resource
{
    protected static ?string $model = BillReminder::class;
    protected static ?string $recordTitleAttribute = 'title';
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    public static function getModelLabel(): string
    {
        return 'Pengingat';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Pengingat Tagihan';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Pengaturan';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Judul')->required()->maxLength(120)->default('Pengingat pembayaran')->columnSpanFull(),
            Textarea::make('message')->label('Pesan (opsional)')->rows(2)->maxLength(300)->columnSpanFull()
                ->helperText('Kosong = pesan otomatis: siswa "Waktunya pembayaran, sisa tagihan Rp …"; wali kelas "N siswa belum lunas, segera ingatkan wali murid".'),
            DatePicker::make('remind_on')->label('Mulai tampil')->required(),
            TextInput::make('days_visible')->label('Tampil selama (hari)')->numeric()->minValue(1)->maxValue(31)->default(7)->required(),
            Toggle::make('repeat_monthly')->label('Ulangi tiap bulan di tanggal yang sama')->inline(false),
            Toggle::make('is_active')->label('Aktif')->default(true)->inline(false),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label('Judul')->searchable()->wrap(),
                TextColumn::make('remind_on')->label('Mulai')->date('d M Y')->sortable(),
                TextColumn::make('days_visible')->label('Hari'),
                IconColumn::make('repeat_monthly')->label('Tiap bulan')->boolean(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                TextColumn::make('now')->label('Sekarang')->state(fn (BillReminder $r): string => $r->windowStart() ? 'Sedang tampil' : '—')
                    ->badge()->color(fn (string $state): string => $state === '—' ? 'gray' : 'success'),
            ])
            ->defaultSort('remind_on', 'desc')
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBillReminders::route('/')];
    }
}
