<?php

namespace App\Filament\Resources\Teams\RelationManagers;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Filament\Support\Ui;
use App\Models\Registration;
use App\Services\Admin\TeamStats;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Compétitions de l'équipe : inscription et parcours dans chacune */
class RegistrationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Compétitions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('competition'))
            ->columns([
                TextColumn::make('competition.name')->label('Maracana')->weight('bold')
                    ->url(fn (Registration $record) => CompetitionResource::getUrl('view', ['record' => $record->competition_id])),
                TextColumn::make('competition.status')->label('Tournoi')->html()
                    ->formatStateUsing(fn ($state) => Ui::competitionStatus($state)),
                TextColumn::make('status')->label('Inscription')->badge()
                    ->formatStateUsing(fn (string $state) => RegistrationResource::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'][$state] ?? 'gray'),
                TextColumn::make('journey')->label('Parcours')
                    ->state(fn (Registration $record) => $record->status === 'approved' && $record->competition
                        ? app(TeamStats::class)->journey($this->getOwnerRecord(), $record->competition) : '—'),
                TextColumn::make('created_at')->label('Inscrite le')->date('d/m/Y'),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
