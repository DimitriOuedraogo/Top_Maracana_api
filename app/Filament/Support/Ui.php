<?php

namespace App\Filament\Support;

use App\Models\GameMatch;
use App\Models\Team;
use Illuminate\Support\HtmlString;

/**
 * Éléments visuels du tableau de bord, identiques à l'app mobile (docs/design-system.md de l'app) :
 * pilules de statut, statuts de match, écussons d'équipe, numéros formatés.
 */
final class Ui
{
    /** Statut de tournoi → [libellé, couleur de la pilule] (section 2.3 du design system v2) ; les variables --mrc-* changent avec le thème */
    public const COMPETITION_STATUSES = [
        'registration_open' => ['INSCRIPTIONS', 'var(--mrc-primary)'],
        'full'              => ['COMPLET', '#D97706'],
        'ongoing'           => ['EN COURS', '#F59E0B'],
        'finished'          => ['TERMINÉ', 'var(--mrc-status-finished)'],
        'draft'             => ['BROUILLON', 'var(--mrc-status-draft)'],
        'pending_review'    => ['EN ATTENTE', '#F59E0B'],
        'failed'            => ['ÉCHOUÉ', 'var(--mrc-status-finished)'],
    ];

    /** Couleurs proposées aux équipes dans l'app, réutilisées pour les écussons sans logo */
    private const TEAM_COLORS = ['#2563EB', '#EA580C', '#DC2626', '#7C3AED', '#064E3B', '#1B7A3E', '#D97706', '#374151'];

    /** Pilule pleine : point blanc + libellé en majuscules (« ● TERMINÉ ») */
    public static function pill(string $label, string $color): HtmlString
    {
        return new HtmlString('<span class="mrc-pill" style="background:' . e($color) . '"><span class="mrc-pill-dot"></span>' . e($label) . '</span>');
    }

    /** $rejected : brouillon refusé par l'équipe (à corriger) → REFUSÉ */
    public static function competitionStatus(?string $status, bool $suspended = false, bool $hidden = false, bool $rejected = false): HtmlString
    {
        [$label, $color] = $rejected && $status === 'draft'
            ? ['REFUSÉ', '#EF4444']
            : (self::COMPETITION_STATUSES[$status] ?? [strtoupper((string) $status), 'var(--mrc-status-draft)']);
        $html = self::pill($label, $color)->toHtml();

        if ($suspended) {
            $html .= ' ' . self::pill('SUSPENDU', '#EF4444')->toHtml();
        }
        if ($hidden) {
            $html .= ' ' . self::pill('MASQUÉ', 'var(--mrc-status-finished)')->toHtml();
        }

        return new HtmlString($html);
    }

    /** Statut d'un match en texte coloré, comme dans l'app (« EN DIRECT · 23' », « RÉSULTAT À SAISIR »…) */
    public static function matchStatus(GameMatch $match): HtmlString
    {
        [$label, $color] = match (true) {
            $match->status === 'ongoing'   => ['EN DIRECT' . ($match->currentMinute() !== null ? ' · ' . $match->currentMinute() . "'" : ''), '#EF4444'],
            $match->isForfeit()            => ['FORFAIT · ' . mb_strtoupper((string) $match->forfeitWinner?->name), '#B45309'],
            $match->status === 'played'    => ['TERMINÉ', 'var(--mrc-text-2)'],
            $match->status === 'cancelled' => ['ANNULÉ', 'var(--mrc-text-2)'],
            $match->status === 'postponed' => ['REPORTÉ' . ($match->match_date ? '' : ' · DATE À FIXER'), '#B45309'],
            self::isLate($match)           => ['RÉSULTAT À SAISIR', '#B45309'],
            default                        => ['PROGRAMMÉ', 'var(--mrc-primary)'],
        };

        return new HtmlString('<span class="mrc-match-status" style="color:' . $color . '">' . e($label) . '</span>');
    }

    /** Match programmé dont le coup d'envoi est dépassé du délai configuré */
    public static function isLate(GameMatch $match): bool
    {
        return $match->status === 'scheduled' && $match->match_date && $match->match_time
            && $match->kickoff()->addMinutes((int) config('admin.late_match_minutes'))->isPast();
    }

    /** Écusson d'équipe : son logo, sinon l'initiale sur une couleur stable (comme TeamAvatar dans l'app) */
    public static function teamAvatarUrl(?Team $team): string
    {
        if ($team?->logo) {
            return $team->logo;
        }

        $name = trim((string) $team?->name) ?: '?';
        $color = self::TEAM_COLORS[abs(crc32(mb_strtolower($name))) % count(self::TEAM_COLORS)];
        $initials = mb_strtoupper(collect(preg_split('/\s+/', $name))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode(''));

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><circle cx="32" cy="32" r="32" fill="' . $color . '"/>'
            . '<text x="32" y="33" text-anchor="middle" dominant-baseline="central" font-family="Satoshi,Arial,sans-serif" font-size="24" font-weight="800" fill="#fff">'
            . e($initials) . '</text></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** Statut d'un compte : ACTIF, SUSPENDU (jusqu'au …) */
    public static function accountStatus(\App\Models\User $user): HtmlString
    {
        if (!$user->isBlocked()) {
            return self::pill('ACTIF', 'var(--mrc-primary)');
        }

        return self::pill($user->blocked_until ? 'SUSPENDU → ' . $user->blocked_until->format('d/m') : 'SUSPENDU', '#EF4444');
    }

    /** « +22670123456 » → « +226 70 12 34 56 » */
    public static function phone(?string $phone): ?string
    {
        if (!$phone || !preg_match('/^\+226(\d{8})$/', $phone, $m)) {
            return $phone;
        }

        return '+226 ' . implode(' ', str_split($m[1], 2));
    }
}
