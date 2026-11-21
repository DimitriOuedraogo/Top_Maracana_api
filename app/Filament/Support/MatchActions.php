<?php

namespace App\Filament\Support;

use App\Models\GameMatch;
use App\Services\Admin\CompetitionOperations;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Support\Icons\Heroicon;

/**
 * Décisions sur un match (listes des matchs) : reporter, reprogrammer, forfait, annuler.
 * Chaque décision demande un motif, est tracée et prévient les capitaines et l'organisateur.
 */
final class MatchActions
{
    public static function make(): ActionGroup
    {
        $ops = app(CompetitionOperations::class);

        return ActionGroup::make([
            Action::make('postpone')
                ->label('Reporter')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->visible(fn (GameMatch $record) => in_array($record->status, ['scheduled', 'postponed'], true) && !$record->isForfeit())
                ->modalDescription('Sans nouvelle date, le match passe en « date à fixer » : l\'admin ou l\'organisateur le reprogrammera.')
                ->schema([
                    TextInput::make('reason')->label('Motif (envoyé aux équipes)')->required()->maxLength(255),
                    DatePicker::make('date')->label('Nouvelle date (facultatif)')->native(false)->minDate(today()),
                    TimePicker::make('time')->label('Nouvelle heure')->seconds(false),
                ])
                ->action(fn (Action $action, GameMatch $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->postpone($admin, $record, $data['reason'], $data['date'] ?? null, isset($data['time']) ? substr($data['time'], 0, 5) : null),
                    'Match reporté.')),

            Action::make('reschedule')
                ->label('Reprogrammer')
                ->icon(Heroicon::OutlinedCalendar)
                ->visible(fn (GameMatch $record) => $record->status === 'postponed')
                ->schema([
                    DatePicker::make('date')->label('Date')->required()->native(false)->minDate(today()),
                    TimePicker::make('time')->label('Heure')->required()->seconds(false),
                ])
                ->action(fn (Action $action, GameMatch $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->reschedule($admin, $record, $data['date'], substr($data['time'], 0, 5)), 'Match reprogrammé.')),

            Action::make('forfeit')
                ->label('Forfait')
                ->icon(Heroicon::OutlinedFlag)
                ->color('warning')
                ->visible(fn (GameMatch $record) => in_array($record->status, ['scheduled', 'postponed', 'ongoing'], true) && !$record->isForfeit())
                ->modalDescription('L\'équipe choisie gagne 3-0. Pour un match en cours, le score actuel est remplacé. Le classement et la phase finale avancent comme pour un match joué.')
                ->schema(fn (GameMatch $record) => [
                    Radio::make('winner')->label('Équipe gagnante')->required()
                        ->options([$record->home_team_id => $record->homeTeam?->name, $record->away_team_id => $record->awayTeam?->name]),
                    TextInput::make('reason')->label('Motif (envoyé aux équipes)')->required()->maxLength(255),
                ])
                ->action(fn (Action $action, GameMatch $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->forfeit($admin, $record, $data['winner'], $data['reason']), 'Forfait enregistré (3-0).')),

            Action::make('cancel')
                ->label('Annuler')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (GameMatch $record) => $record->round_type === 'group' && in_array($record->status, ['scheduled', 'postponed'], true))
                ->modalDescription('Le match ne se jouera pas et ne compte pas au classement. Réservé à la phase de groupes.')
                ->schema([TextInput::make('reason')->label('Motif (envoyé aux équipes)')->required()->maxLength(255)])
                ->action(fn (Action $action, GameMatch $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->cancel($admin, $record, $data['reason']), 'Match annulé.')),
        ])->label('Décision')->icon(Heroicon::OutlinedEllipsisVertical);
    }
}
