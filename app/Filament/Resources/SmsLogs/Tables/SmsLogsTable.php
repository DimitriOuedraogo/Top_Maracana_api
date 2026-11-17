<?php

namespace App\Filament\Resources\SmsLogs\Tables;

use App\Models\SmsLog;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SmsLogsTable
{
    public const TYPES = ['code' => 'Code', 'convocation' => 'Convocation', 'reminder' => 'Rappel', 'result' => 'Résultat', 'manual' => 'Manuel'];

    public const STATUSES = [
        SmsLog::QUEUED    => 'En file',
        SmsLog::PENDING   => 'En attente',
        SmsLog::DELIVERED => 'Remis',
        SmsLog::FAILED    => 'Échec',
    ];

    /** Colonnes partagées avec la fiche utilisateur */
    public static function columns(): array
    {
        return [
            TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i:s')->sortable(),
            TextColumn::make('recipient')->label('Numéro')->searchable(),
            TextColumn::make('type')->label('Type')->badge()->formatStateUsing(fn (string $state) => self::TYPES[$state] ?? $state),
            TextColumn::make('status')->label('Statut')->badge()
                ->formatStateUsing(fn (string $state) => self::STATUSES[$state] ?? $state)
                ->color(fn (string $state) => match ($state) {
                    SmsLog::DELIVERED => 'success',
                    SmsLog::FAILED    => 'danger',
                    default           => 'warning',
                })
                ->description(fn (SmsLog $record) => $record->provider_status),
            TextColumn::make('cost')->label('Coût')->formatStateUsing(fn ($state, SmsLog $record) => $state !== null ? (float) $state . ' ' . ($record->currency ?? 'XOF') : '—'),
            TextColumn::make('text')->label('Texte')->limit(50)->tooltip(fn (SmsLog $record) => $record->text)->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('error')->label('Erreur')->limit(60)->tooltip(fn (SmsLog $record) => $record->error)->placeholder('—'),
        ];
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns(self::columns())
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Statut')->options(self::STATUSES),
                SelectFilter::make('type')->label('Type')->options(self::TYPES),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label('Du'),
                        DatePicker::make('until')->label('Au'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ]);
    }
}
