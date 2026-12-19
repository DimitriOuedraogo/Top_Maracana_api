<?php

namespace App\Filament\Resources\Teams;

use App\Filament\Resources\Organizers\OrganizerResource;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Filament\Resources\Teams\RelationManagers\PlayersRelationManager;
use App\Filament\Resources\Teams\RelationManagers\RegistrationsRelationManager;
use App\Filament\Resources\Teams\Widgets\TeamMatchesTable;
use App\Filament\Resources\Teams\Widgets\TeamScorersTable;
use App\Filament\Support\AdminAccess;
use App\Filament\Support\Ui;
use App\Models\Team;
use App\Services\Admin\TeamStats;
use App\Services\Admin\Timeline;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Équipes : capitaine, joueurs, compétitions et parcours, matchs joués et à venir, buteurs, statistiques */
class TeamResource extends Resource
{
    protected static ?string $model = Team::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-equipe';

    protected static ?string $modelLabel = 'équipe';

    protected static ?string $navigationLabel = 'Équipes';

    /** Retiré du menu (tableau de bord simplifié) : la page reste accessible par les liens */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'equipes';

    protected static ?string $recordTitleAttribute = 'name';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('manager')->withCount([
                'players',
                'registrations as ongoing_count' => fn (Builder $q) => $q->where('status', 'approved')
                    ->whereHas('competition', fn (Builder $c) => $c->where('status', 'ongoing')),
            ]))
            ->columns([
                ImageColumn::make('avatar')->label('')->circular()->imageSize(36)->state(fn (Team $record) => Ui::teamAvatarUrl($record)),
                TextColumn::make('name')->label('Équipe')->searchable()->sortable()->weight('bold'),
                TextColumn::make('manager.name')->label('Capitaine')->searchable()
                    ->description(fn (Team $record) => Ui::phone($record->manager?->phone)),
                TextColumn::make('players_count')->label('Joueurs')->sortable(),
                TextColumn::make('ongoing_count')->label('Tournois en cours')->sortable(),
                TextColumn::make('created_at')->label('Créée le')->date('d/m/Y')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $stat = fn (string $key, string $label) => TextEntry::make("stat_$key")->label($label)
            ->state(fn (Team $record) => app(TeamStats::class)->summary($record)[$key]);

        return $schema->components([
            Section::make('Équipe')->columns(4)->schema([
                ImageEntry::make('avatar')->label('')->circular()->imageSize(72)->state(fn (Team $record) => Ui::teamAvatarUrl($record)),
                TextEntry::make('name')->label('Nom')->weight('bold')->size('lg'),
                TextEntry::make('manager.name')->label('Capitaine')
                    ->url(fn (Team $record) => AdminAccess::userUrl($record->manager))
                    ->color('primary'),
                TextEntry::make('manager.phone')->label('Téléphone du capitaine')->formatStateUsing(fn ($state) => Ui::phone($state))->placeholder('—'),
            ]),
            Section::make('Statistiques')
                ->description('Tous tournois confondus. Les forfaits comptent comme des matchs joués.')
                ->columns(6)
                ->schema([
                    $stat('played', 'Matchs joués'),
                    $stat('won', 'Victoires'),
                    $stat('drawn', 'Nuls'),
                    $stat('lost', 'Défaites'),
                    $stat('goals_for', 'Buts marqués'),
                    $stat('goals_against', 'Buts encaissés'),
                    $stat('competitions', 'Tournois disputés'),
                    $stat('titles', 'Titres'),
                    $stat('yellow', 'Cartons jaunes'),
                    $stat('red', 'Cartons rouges'),
                ]),
            Section::make('Historique')
                ->collapsible()
                ->collapsed()
                ->schema([
                    View::make('filament.components.timeline')->viewData(fn (Team $record) => ['events' => app(Timeline::class)->team($record)]),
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
            PlayersRelationManager::class,
            RegistrationsRelationManager::class,
        ];
    }

    public static function getWidgets(): array
    {
        return [TeamMatchesTable::class, TeamScorersTable::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTeams::route('/'),
            'view'  => ViewTeam::route('/{record}'),
        ];
    }
}
