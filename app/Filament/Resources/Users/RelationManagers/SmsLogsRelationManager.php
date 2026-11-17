<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\SmsLogs\Tables\SmsLogsTable;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** SMS transmis à son numéro (lecture seule) */
class SmsLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'smsLogs';

    protected static ?string $title = 'SMS reçus';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns(SmsLogsTable::columns())
            ->defaultSort('created_at', 'desc');
    }
}
