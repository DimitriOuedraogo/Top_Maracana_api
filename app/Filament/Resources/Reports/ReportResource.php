<?php

namespace App\Filament\Resources\Reports;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Resources\Teams\TeamResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\RunsAdminActions;
use App\Filament\Support\Ui;
use App\Models\Competition;
use App\Models\Report;
use App\Models\Team;
use App\Services\ReportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** File des signalements envoyés depuis l'app : traiter (mesure prise) ou rejeter, le signaleur est prévenu */
class ReportResource extends Resource
{
    protected static ?string $model = Report::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?string $modelLabel = 'signalement';

    protected static ?string $navigationLabel = 'Signalements';

    protected static string|UnitEnum|null $navigationGroup = 'Modération';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'signalements';

    public static function getNavigationBadge(): ?string
    {
        $open = Report::where('status', Report::OPEN)->count();

        return $open ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function targetUrl(Report $report): ?string
    {
        return match (true) {
            $report->reportable instanceof Competition => CompetitionResource::getUrl('view', ['record' => $report->reportable]),
            $report->reportable instanceof Team        => TeamResource::getUrl('view', ['record' => $report->reportable]),
            default                                    => null,
        };
    }

    public static function table(Table $table): Table
    {
        $handle = fn (string $status, string $label, string $color, $icon, string $done) => Action::make($status)
            ->label($label)->icon($icon)->color($color)
            ->visible(fn (Report $record) => $record->status === Report::OPEN)
            ->schema([TextInput::make('resolution')->label('Note (mesure prise ou raison du rejet)')->required()->maxLength(255)])
            ->action(fn (Action $action, Report $record, array $data) => RunsAdminActions::run($action,
                fn ($admin) => app(ReportService::class)->handle($admin, $record, $status, $data['resolution']), $done));

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['reporter', 'reportable', 'handler']))
            ->columns([
                TextColumn::make('created_at')->label('Reçu le')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('target')->label('Signalé')->weight('bold')
                    ->state(fn (Report $record) => $record->targetLabel())
                    ->url(fn (Report $record) => self::targetUrl($record))
                    ->description(fn (Report $record) => ($count = Report::where('reportable_type', $record->reportable_type)
                        ->where('reportable_id', $record->reportable_id)->count()) > 1 ? "$count signalements au total" : null),
                TextColumn::make('reason')->label('Motif')->badge()->color('warning')
                    ->formatStateUsing(fn (string $state) => Report::REASONS[$state] ?? $state),
                TextColumn::make('message')->label('Message')->limit(80)->tooltip(fn (Report $record) => $record->message)->wrap()->placeholder('—'),
                TextColumn::make('reporter.name')->label('Par')
                    ->description(fn (Report $record) => Ui::phone($record->reporter?->phone))
                    ->url(fn (Report $record) => $record->reporter ? UserResource::getUrl('view', ['record' => $record->reporter]) : null),
                TextColumn::make('status')->label('Statut')->html()->state(fn (Report $record) => match ($record->status) {
                    Report::OPEN      => Ui::pill('À TRAITER', '#EF4444'),
                    Report::RESOLVED  => Ui::pill('TRAITÉ', '#1B7A3E'),
                    default           => Ui::pill('REJETÉ', '#6B7280'),
                })->description(fn (Report $record) => $record->resolution),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('reason')->label('Motif')->options(Report::REASONS),
            ])
            ->recordActions([
                $handle(Report::RESOLVED, 'Traiter', 'success', Heroicon::OutlinedCheckCircle, 'Signalement traité.'),
                $handle(Report::DISMISSED, 'Rejeter', 'gray', Heroicon::OutlinedXMark, 'Signalement rejeté.'),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReports::route('/'),
        ];
    }
}
