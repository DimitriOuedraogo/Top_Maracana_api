<?php

namespace App\Filament\Resources\SmsLogs;

use App\Filament\Resources\SmsLogs\Pages\ListSmsLogs;
use App\Filament\Resources\SmsLogs\Tables\SmsLogsTable;
use App\Models\SmsLog;
use BackedEnum;
use UnitEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** Journal des SMS transmis à AQILAS (lecture seule) */
class SmsLogResource extends Resource
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $model = SmsLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $modelLabel = 'SMS';

    protected static ?string $pluralModelLabel = 'SMS';

    protected static ?string $navigationLabel = 'SMS';

    protected static string|UnitEnum|null $navigationGroup = 'SMS';

    protected static ?int $navigationSort = 1;

    public static function table(Table $table): Table
    {
        return SmsLogsTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSmsLogs::route('/'),
        ];
    }
}
