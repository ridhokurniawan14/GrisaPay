<?php

namespace App\Filament\Resources\BillReminders\Pages;

use App\Filament\Resources\BillReminders\BillReminderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBillReminders extends ManageRecords
{
    protected static string $resource = BillReminderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
