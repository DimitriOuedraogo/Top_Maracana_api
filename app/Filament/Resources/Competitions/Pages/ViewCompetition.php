<?php

namespace App\Filament\Resources\Competitions\Pages;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Support\RunsAdminActions;
use App\Models\Competition;
use App\Services\Admin\AdminActionService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/** Fiche d'une compétition : vérifier, masquer, réafficher (actions tracées, organisateur prévenu du masquage) */
class ViewCompetition extends ViewRecord
{
    protected static string $resource = CompetitionResource::class;

    /** Titre : le nom du Maracana (et non « Afficher … ») */
    /** Non publié : ni inscriptions ni matchs, le récapitulatif suffit */
    public function getRelationManagers(): array
    {
        return $this->getRecord()->isPublished() ? parent::getRelationManagers() : [];
    }

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    /** Toujours visibles : écrire aux participants, vérifier ; le reste dans le menu « Modération » */
    protected function getHeaderActions(): array
    {
        $actions = collect($this->allHeaderActions())->keyBy(fn (Action $action) => $action->getName());

        return [
            $actions['approve'],
            $actions['reject'],
            $actions['delete'],
            $actions['message'],
            $actions['verify'],
            \Filament\Actions\ActionGroup::make($actions->except(['approve', 'reject', 'delete', 'message', 'verify'])->values()->all())
                ->label('Modération')
                ->icon(Heroicon::OutlinedShieldExclamation)
                ->color('gray')
                ->button(),
        ];
    }

    private function allHeaderActions(): array
    {
        $service = app(AdminActionService::class);
        $ops = app(\App\Services\Admin\CompetitionOperations::class);

        $reviews = app(\App\Services\Admin\CompetitionReviewService::class);

        return [
            Action::make('approve')
                ->label('Approuver')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (Competition $record) => $record->status === Competition::PENDING_REVIEW)
                ->requiresConfirmation()
                ->modalHeading('Approuver ce Maracana ?')
                ->modalDescription('Les inscriptions s\'ouvrent et le Maracana devient visible par tous, avec le badge « vérifié ». L\'organisateur est prévenu.')
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $reviews->approve($admin, $record), 'Maracana approuvé : les inscriptions sont ouvertes.')),

            Action::make('reject')
                ->label('Refuser')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Competition $record) => $record->status === Competition::PENDING_REVIEW)
                ->modalHeading('Refuser ce Maracana')
                ->modalDescription(function (Competition $record) {
                    $max = (int) config('competitions.max_resubmits');
                    $next = $record->rejections_count + 1;

                    return $next > $max
                        ? "Attention : c'est le refus n° $next. Le Maracana sera échoué définitivement, l'organisateur devra en créer un nouveau."
                        : "L'organisateur reçoit le motif et peut corriger puis renvoyer (" . ($max + 1 - $next) . ' renvoi(s) restant(s) après ce refus).';
                })
                ->schema([
                    \Filament\Forms\Components\Select::make('reason')->label('Motif')->options(Competition::REJECTION_REASONS)->required()->native(false),
                    \Filament\Forms\Components\Select::make('step')->label('Étape à corriger')->placeholder('Non précisée')
                        ->options([1 => '1 · Infos', 2 => '2 · Planning', 3 => '3 · Récompenses et affiche']),
                    \Filament\Forms\Components\Textarea::make('message')->label('Précisions (envoyées à l\'organisateur)')->maxLength(300)->rows(3)
                        ->requiredIf('reason', 'other')
                        ->placeholder('L\'affiche contient un numéro de téléphone : retire-le.'),
                ])
                ->action(fn (Action $action, Competition $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $reviews->reject($admin, $record, $data['reason'], $data['message'] ?? null, isset($data['step']) ? (int) $data['step'] : null),
                    'Maracana refusé : l\'organisateur est prévenu.')),

            Action::make('delete')
                ->label('Supprimer')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->outlined()
                ->visible(fn (Competition $record) => in_array($record->status, [Competition::DRAFT, Competition::PENDING_REVIEW], true))
                ->modalHeading('Supprimer ce Maracana ?')
                ->modalDescription('Suppression définitive : le Maracana disparaît partout, y compris chez l\'organisateur. Il reçoit le motif par notification.')
                ->modalSubmitActionLabel('Supprimer définitivement')
                ->schema([
                    \Filament\Forms\Components\Select::make('reason')->label('Motif')->options(Competition::DELETION_REASONS)->required()->native(false),
                    \Filament\Forms\Components\Textarea::make('message')->label('Précisions (envoyées à l\'organisateur)')->maxLength(300)->rows(3)
                        ->requiredIf('reason', 'other')
                        ->placeholder('Ce Maracana existe déjà : Coupe de Ouaga du 12/01.'),
                ])
                ->action(function (Action $action, Competition $record, array $data) use ($reviews) {
                    RunsAdminActions::run($action, fn ($admin) => $reviews->delete($admin, $record, $data['reason'], $data['message'] ?? null),
                        'Maracana supprimé : l\'organisateur est prévenu.');
                    $this->redirect(CompetitionResource::getUrl('index'));
                }),

            Action::make('message')
                ->label('Écrire aux participants')
                ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                ->color('gray')
                ->outlined()
                ->visible(fn (Competition $record) => $record->isPublished())
                ->modalDescription('L\'organisateur et les capitaines des équipes inscrites reçoivent une notification (gratuite). Le SMS en plus est payant : 1 SMS par destinataire.')
                ->schema([
                    TextInput::make('title')->label('Titre')->required()->maxLength(60)->placeholder('Matchs de samedi reportés'),
                    \Filament\Forms\Components\Textarea::make('body')->label('Message')->required()->maxLength(300)->rows(3)
                        ->placeholder('Le terrain est inondé : les matchs de samedi sont reportés. Nouvelle date bientôt.'),
                    \Filament\Forms\Components\Toggle::make('sms')->label('Envoyer aussi par SMS (payant)'),
                ])
                ->action(fn (Action $action, Competition $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->messageParticipants($admin, $record, $data['title'], $data['body'], (bool) ($data['sms'] ?? false)),
                    'Message envoyé aux participants.')),

            Action::make('suspend')
                ->label('Suspendre')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->visible(fn (Competition $record) => !$record->isSuspended())
                ->modalDescription('Plus d\'inscription, plus de match ni de saisie de résultat. Le Maracana reste visible avec la mention « Suspendu ». L\'organisateur et les capitaines sont prévenus.')
                ->schema([TextInput::make('reason')->label('Motif (envoyé aux participants)')->required()->maxLength(255)])
                ->action(fn (Action $action, Competition $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->suspendCompetition($admin, $record, $data['reason']), 'Maracana suspendu.')),

            Action::make('resume')
                ->label('Reprendre')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (Competition $record) => $record->isSuspended())
                ->requiresConfirmation()
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $ops->resumeCompetition($admin, $record), 'Le Maracana reprend.')),

            Action::make('verify')
                ->label('Vérifier')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (Competition $record) => !$record->is_verified && $record->isPublished())
                ->requiresConfirmation()
                ->modalDescription('Un badge « vérifié » s\'affichera sur ce tournoi dans l\'app.')
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->setCompetitionVerified($admin, $record, true), 'Compétition vérifiée.')),

            Action::make('unverify')
                ->label('Retirer la vérification')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('gray')
                ->visible(fn (Competition $record) => $record->is_verified)
                ->requiresConfirmation()
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->setCompetitionVerified($admin, $record, false), 'Vérification retirée.')),

            Action::make('hide')
                ->label('Masquer')
                ->icon(Heroicon::OutlinedEyeSlash)
                ->color('danger')
                ->visible(fn (Competition $record) => $record->hidden_at === null)
                ->modalDescription('Le tournoi disparaît de la liste publique ; seul son organisateur le voit encore. Il est prévenu avec le motif.')
                ->schema([TextInput::make('reason')->label('Motif (envoyé à l\'organisateur)')->required()->maxLength(255)])
                ->action(fn (Action $action, Competition $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $service->hideCompetition($admin, $record, $data['reason']), 'Compétition masquée.')),

            Action::make('unhide')
                ->label('Réafficher')
                ->icon(Heroicon::OutlinedEye)
                ->color('success')
                ->visible(fn (Competition $record) => $record->hidden_at !== null)
                ->requiresConfirmation()
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->unhideCompetition($admin, $record), 'Compétition de nouveau visible.')),
        ];
    }
}
