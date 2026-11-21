{{--
    Identité de l'app mobile appliquée au tableau de bord (docs/design-system.md de l'app) :
    vert #1B7A3E, gris Tailwind de l'app, Roboto, coins 10/12/16/20 px, ombres légères.
--}}
<style>
    :root {
        --mrc-primary: #1B7A3E;
        --mrc-primary-dark: #145C2E;
        --mrc-primary-light: #E8F5EE;
        --mrc-surface: #F9FAFB;
        --mrc-border: #E5E7EB;
        --mrc-text: #111827;
        --mrc-text-secondary: #6B7280;
    }

    body { font-family: "Roboto", Arial, sans-serif; color: var(--mrc-text); }
    .fi-body, .fi-main-ctn { background: var(--mrc-surface); }

    /* Titres : le style de l'app est gras */
    .fi-header-heading { font-weight: 800; letter-spacing: 0; }
    .fi-section-header-heading, .fi-ta-header-heading { font-weight: 800; }

    /* Barre du haut blanche avec séparateur, comme les barres d'en-tête de l'app */
    .fi-topbar, .fi-topbar-ctn { background: #fff; box-shadow: none; border-bottom: 1px solid var(--mrc-border); }

    /* Menu latéral : groupes en sur-titre, élément actif sur une pilule vert pâle (barre du bas de l'app) */
    .fi-sidebar { background: #fff; border-right: 1px solid var(--mrc-border); }
    .fi-sidebar-group-label { text-transform: uppercase; font-size: 11px; font-weight: 700; letter-spacing: .8px; color: var(--mrc-text-secondary); }
    .fi-sidebar-item-btn { border-radius: 20px; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: var(--mrc-primary-light); }
    .fi-sidebar-item.fi-active .fi-sidebar-item-label, .fi-sidebar-item.fi-active .fi-sidebar-item-icon { color: var(--mrc-primary); font-weight: 700; }

    /* Boutons 12 px, gras ; champs 10 px sur fond surface, focus vert 2 px */
    .fi-btn { border-radius: 12px; font-weight: 700; }
    .fi-input-wrp { border-radius: 10px; background: var(--mrc-surface); }
    .fi-input-wrp:focus-within { box-shadow: 0 0 0 2px var(--mrc-primary) !important; }

    /* Cartes : coins 16 px, bordure grise, ombre légère de la carte de tournoi */
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat, .fi-modal-window, .fi-dropdown-panel {
        border-radius: 16px;
    }
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat {
        box-shadow: 0 4px 12px rgba(0, 0, 0, .06);
    }

    /* Tuiles de statistiques : gros chiffre vert, comme l'écran « Statistiques » de l'app */
    .fi-wi-stats-overview-stat-value { color: var(--mrc-primary); font-weight: 800; }
    .fi-wi-stats-overview-stat-label { font-weight: 600; }

    /* Onglets : actif en vert gras */
    .fi-tabs-item.fi-active .fi-tabs-item-label { color: var(--mrc-primary); font-weight: 700; }

    /* Badges natifs : pilules en majuscules */
    .fi-badge { border-radius: 9999px; font-weight: 800; letter-spacing: .3px; text-transform: uppercase; font-size: 10px; }

    /* Pilule de statut de l'app : fond plein, point blanc, majuscules 10 px 800 */
    .mrc-pill {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 20px;
        color: #fff; font-size: 10px; font-weight: 800; letter-spacing: .3px; text-transform: uppercase; white-space: nowrap; line-height: 1;
    }
    .mrc-pill-dot { width: 6px; height: 6px; border-radius: 50%; background: #fff; }

    /* Statut de match en texte coloré (EN DIRECT · 23', RÉSULTAT À SAISIR…) */
    .mrc-match-status { font-size: 11px; font-weight: 800; letter-spacing: .5px; white-space: nowrap; }

    /* Sur-titre de section (« MEILLEURS BUTEURS », « DÉROULÉ DU MATCH ») */
    .mrc-overline { text-transform: uppercase; font-size: 11px; font-weight: 700; letter-spacing: .8px; color: var(--mrc-text-secondary); }

    /* Page de connexion : fond blanc décoré comme les écrans d'auth de l'app (cercles vert pâle, rond central du terrain) */
    .fi-simple-layout { background: #fff; position: relative; overflow: hidden; }
    .fi-simple-layout::before, .fi-simple-layout::after {
        content: ""; position: absolute; border-radius: 50%; background: var(--mrc-primary-light); z-index: 0; pointer-events: none;
    }
    .fi-simple-layout::before { width: 360px; height: 360px; top: -110px; right: -110px; }
    .fi-simple-layout::after { width: 300px; height: 300px; left: -120px; top: 32%; }
    .fi-simple-layout { background-image:
        linear-gradient(rgba(27,122,62,.08), rgba(27,122,62,.08)),
        radial-gradient(circle at 82% 90%, transparent 89px, rgba(27,122,62,.08) 90px, rgba(27,122,62,.08) 92px, transparent 93px);
        background-size: 100% 2px, 100% 100%; background-position: 0 90%, 0 0; background-repeat: no-repeat; }
    .fi-simple-main-ctn, .fi-simple-main { position: relative; z-index: 1; }
    .fi-simple-main { border-radius: 16px; box-shadow: 0 4px 12px rgba(0, 0, 0, .06); }

    /* Écussons d'équipe ronds */
    .mrc-team-avatar img { border-radius: 50%; object-fit: cover; }
</style>
