<?php

namespace App\Filament\Resources\Competitions\Schemas;

use App\Filament\Resources\Organizers\OrganizerResource;
use App\Models\Competition;
use App\Services\Admin\CompetitionOverview;
use App\Services\Admin\CompetitionRecap;
use App\Services\Admin\Timeline;
use App\Support\Money;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Fiche d'un Maracana, comme dans l'app : en-tête, puis onglets Aperçu (palmarès, statistiques),
 * Groupes (classements), Phase finale (tableau), Infos (réglages, récompenses), Historique.
 * Les inscriptions et les matchs sont listés sous la fiche.
 */
class CompetitionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $overview = fn () => app(CompetitionOverview::class);

        return $schema
            ->components([
                // En-tête : carte de tournoi de l'app (affiche, nom, statut, infos, organisateur)
                View::make('filament.competition.header')
                    ->columnSpanFull()
                    ->viewData(fn (Competition $record) => [
                        'competition'  => $record,
                        'approved'     => $record->registrations()->where('status', 'approved')->count(),
                        'organizerUrl' => $record->organizer ? OrganizerResource::getUrl('view', ['record' => $record->organizer]) : null,
                    ]),

                Tabs::make('fiche')
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        // Non publié (brouillon, en attente, échoué) : tout ce que l'organisateur a saisi + planning prévu
                        Tab::make('Récapitulatif')->icon('heroicon-o-clipboard-document-list')
                            ->visible(fn (Competition $record) => !$record->isPublished())
                            ->schema([
                                View::make('filament.competition.recap')->viewData(fn (Competition $record) => [
                                    'competition' => $record,
                                    'recap'       => app(CompetitionRecap::class)->build($record),
                                    'review'      => self::reviewSummary($record),
                                ]),
                            ]),
                        Tab::make('Aperçu')->icon('heroicon-o-star')->visible(fn (Competition $record) => $record->isPublished())->schema([
                            View::make('filament.competition.overview')->viewData(fn (Competition $record) => [
                                'honours' => $overview()->honours($record),
                                'stats'   => $overview()->statistics($record),
                            ]),
                        ]),
                        Tab::make('Groupes')->icon('heroicon-o-table-cells')->visible(fn (Competition $record) => $record->isPublished())->schema([
                            View::make('filament.competition.standings')->viewData(fn (Competition $record) => ['groups' => $overview()->standings($record)]),
                        ]),
                        Tab::make('Phase finale')->icon('heroicon-o-trophy')->visible(fn (Competition $record) => $record->isPublished())->schema([
                            View::make('filament.competition.bracket')->viewData(fn (Competition $record) => ['rounds' => $overview()->bracket($record)]),
                        ]),
                        Tab::make('Infos')->icon('heroicon-o-information-circle')->visible(fn (Competition $record) => $record->isPublished())->columns(3)->schema([
                            TextEntry::make('start_date')->label('Début')->date('d/m/Y'),
                            TextEntry::make('end_date')->label('Fin prévue')->date('d/m/Y')->placeholder('—'),
                            TextEntry::make('registration_fee')->label('Frais d\'inscription')->formatStateUsing(fn ($state) => Money::fcfa($state)),
                            TextEntry::make('players_per_team')->label('Joueurs par équipe'),
                            TextEntry::make('matches_per_day')->label('Matchs par jour'),
                            TextEntry::make('knockout_matches_per_day')->label('Matchs par jour en phase finale')->placeholder('Comme en poule'),
                            IconEntry::make('has_third_place')->label('Petite finale')->boolean(),
                            TextEntry::make('ages')->label('Âges')->state(fn (Competition $record) => $record->age_min || $record->age_max
                                ? trim(($record->age_min ? "{$record->age_min} ans" : '') . ' – ' . ($record->age_max ? "{$record->age_max} ans" : '')) : 'Tous âges'),
                            IconEntry::make('is_verified')->label('Vérifié')->boolean(),
                            TextEntry::make('prize_description')->label('Récompenses')->placeholder('Aucune')->columnSpanFull(),
                            TextEntry::make('hidden_reason')->label('Motif du masquage')->visible(fn (Competition $record) => $record->hidden_at !== null)->columnSpanFull(),
                            TextEntry::make('suspended_reason')->label('Motif de la suspension')->visible(fn (Competition $record) => $record->suspended_at !== null)->columnSpanFull(),
                        ]),
                        // Envoyé pour validation au moins une fois : décisions et profil de l'organisateur
                        Tab::make('Validation')->icon('heroicon-o-check-badge')->columns(3)
                            ->visible(fn (Competition $record) => $record->submissions_count > 0 || $record->status === Competition::PENDING_REVIEW)
                            ->schema([
                                TextEntry::make('submitted_at')->label('Dernier envoi')->dateTime('d/m/Y H:i')->placeholder('—'),
                                TextEntry::make('submissions_count')->label('Envois'),
                                TextEntry::make('resubmits')->label('Renvois restants')
                                    ->state(fn (Competition $record) => $record->resubmitsLeft() ?? 'Aucun refus pour l\'instant'),
                                TextEntry::make('organizer_since')->label('Organisateur inscrit le')
                                    ->state(fn (Competition $record) => $record->organizer?->created_at?->format('d/m/Y') ?? '—'),
                                TextEntry::make('organizer_history')->label('Ses Maracanas')
                                    ->state(function (Competition $record) {
                                        $all = Competition::where('organizer_id', $record->organizer_id)->whereKeyNot($record->id);
                                        $published = (clone $all)->whereNotIn('status', Competition::UNPUBLISHED_STATUSES)->count();
                                        $failed = (clone $all)->where('status', Competition::FAILED)->count();

                                        return "$published publié(s), $failed échoué(s)";
                                    }),
                                TextEntry::make('organizer_sanctions')->label('Ses sanctions')
                                    ->state(fn (Competition $record) => \App\Models\UserSanction::where('user_id', $record->organizer_id)->count() ?: 'Aucune'),
                                TextEntry::make('review_history')->label('Décisions')->columnSpanFull()->listWithLineBreaks()->placeholder('Aucune décision pour l\'instant')
                                    ->state(fn (Competition $record) => $record->reviews()->with('admin')->get()->map(fn (\App\Models\CompetitionReview $review) =>
                                        $review->created_at->format('d/m/Y H:i') . ' · '
                                        . ['approved' => 'Approuvé', 'rejected' => 'Refusé', 'failed' => 'Échoué'][$review->decision]
                                        . ($review->reason ? ' · ' . Competition::rejectionLabel($review->reason) : '')
                                        . ($review->step ? " (étape {$review->step})" : '')
                                        . ($review->message ? " : {$review->message}" : '')
                                        . ' · ' . ($review->admin?->name ?? 'automatique'))->all()),
                            ]),
                        Tab::make('Historique')->icon('heroicon-o-clock')->schema([
                            View::make('filament.components.timeline')->viewData(fn (Competition $record) => ['events' => app(Timeline::class)->competition($record)]),
                        ]),
                    ]),
            ]);
    }

    /** Bandeau de suivi au-dessus du récapitulatif : envoi, échéance, dernier refus */
    private static function reviewSummary(Competition $record): ?array
    {
        $rows = [];
        if ($record->status === Competition::PENDING_REVIEW) {
            $rows['Envoyé le'] = $record->submitted_at?->format('d/m/Y à H:i') ?? '—';
            $rows['Répondre avant'] = ($record->reviewDueAt()?->format('d/m/Y à H:i') ?? '—') . ($record->isReviewOverdue() ? ' (en retard)' : '');
            $rows['Envoi'] = 'n° ' . $record->submissions_count;
        }
        if ($record->status === Competition::FAILED) {
            $rows['Échoué le'] = $record->failed_at?->format('d/m/Y') ?? '—';
        }
        if ($record->rejections_count > 0) {
            $rows['Refus'] = (string) $record->rejections_count;
            $rows['Dernier refus'] = Competition::rejectionLabel($record->rejection_reason)
                . ($record->rejection_step ? " (étape {$record->rejection_step})" : '')
                . ($record->rejection_message ? ' : ' . $record->rejection_message : '');
        }

        return $rows ? ['rows' => $rows, 'late' => $record->isReviewOverdue()] : null;
    }
}
