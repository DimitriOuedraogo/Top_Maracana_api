<?php

namespace App\Filament\Resources\Organizers;

use App\Filament\Resources\Organizers\Pages\ListOrganizers;
use App\Filament\Resources\Organizers\Pages\ViewOrganizer;
use App\Filament\Resources\Users\RelationManagers\OrganizedCompetitionsRelationManager;
use App\Filament\Resources\Users\RelationManagers\SanctionsRelationManager;
use App\Filament\Resources\Users\RelationManagers\SmsLogsRelationManager;
use App\Filament\Support\Ui;
use App\Models\User;
use App\Services\Admin\OrganizerStats;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Comptes organisateurs : leurs Maracanas et leur indice de confiance */
class OrganizerResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-annonce';

    protected static ?string $modelLabel = 'organisateur';

    protected static ?string $navigationLabel = 'Organisateurs';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'organisateurs';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('role', 'organizer');
    }

    /** Pilule de l'indice de confiance */
    public static function trustPill(User $organizer): \Illuminate\Support\HtmlString
    {
        $stats = app(OrganizerStats::class)->summary($organizer);

        return Ui::pill($stats['label'], ['good' => 'var(--mrc-primary)', 'watch' => '#B45309', 'risk' => '#EF4444'][$stats['level']]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'organizedCompetitions as maracanas_count' => fn (Builder $q) => $q->whereNotIn('status', \App\Models\Competition::UNPUBLISHED_STATUSES),
                'organizedCompetitions as ongoing_count' => fn (Builder $q) => $q->where('status', 'ongoing'),
            ]))
            ->columns([
                TextColumn::make('name')->label('Organisateur')->searchable()->sortable()->weight('bold')
                    ->description(fn (User $record) => Ui::phone($record->phone)),
                TextColumn::make('phone')->label('Téléphone')->searchable()->hidden(),
                TextColumn::make('email_state')->label('E-mail')->state(fn (User $record) => $record->verifiedEmail() ?? 'Pas d\'e-mail')
                    ->color(fn (User $record) => $record->verifiedEmail() ? null : 'gray')->toggleable(),
                TextColumn::make('maracanas_count')->label('Maracanas')->sortable(),
                TextColumn::make('ongoing_count')->label('En cours')->sortable(),
                TextColumn::make('trust')->label('Confiance')->html()->state(fn (User $record) => self::trustPill($record)),
                TextColumn::make('account_status')->label('Compte')->html()->state(fn (User $record) => Ui::accountStatus($record)),
                TextColumn::make('created_at')->label('Inscrit le')->date('d/m/Y')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $stat = fn (string $key, string $label) => TextEntry::make("trust_$key")->label($label)
            ->state(fn (User $record) => app(OrganizerStats::class)->summary($record)[$key]);

        return $schema->components([
            Section::make('Organisateur')->columns(4)->schema([
                TextEntry::make('name')->label('Nom'),
                TextEntry::make('phone')->label('Téléphone')->formatStateUsing(fn ($state) => Ui::phone($state))->placeholder('—'),
                TextEntry::make('email_state')->label('E-mail')->state(fn (User $record) => $record->verifiedEmail() ? $record->verifiedEmail() . ' (vérifié)' : 'Pas d\'e-mail : les décisions lui arrivent seulement dans l\'app'),
                TextEntry::make('account_status')->label('Compte')->html()->state(fn (User $record) => Ui::accountStatus($record)),
                TextEntry::make('created_at')->label('Inscrit le')->date('d/m/Y'),
            ]),
            Section::make('Indice de confiance')
                ->description('Tournois menés à bien et signaux à surveiller.')
                ->columns(4)
                ->schema([
                    TextEntry::make('trust')->label('Évaluation')->html()->state(fn (User $record) => self::trustPill($record))->columnSpanFull(),
                    $stat('total', 'Maracanas publiés'),
                    $stat('finished', 'Menés jusqu\'au bout'),
                    $stat('ongoing', 'En cours'),
                    $stat('abandoned', 'Abandonnés (inscriptions ouvertes 30 j après le début)'),
                    $stat('corrections_30d', 'Résultats corrigés (30 j)'),
                    $stat('stale_registrations', 'Inscriptions sans réponse (+3 j)'),
                    $stat('sanctions', 'Sanctions reçues'),
                    $stat('reports', 'Signalements de ses Maracanas'),
                ]),
        ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getRelations(): array
    {
        return [
            OrganizedCompetitionsRelationManager::class,
            SanctionsRelationManager::class,
            SmsLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrganizers::route('/'),
            'view'  => ViewOrganizer::route('/{record}'),
        ];
    }
}
