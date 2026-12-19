{{--
    Design system Maracana v2 (docs/design-system.md de l'app), appliqué au tableau de bord :
    vert de marque + neutres chauds, fond crème / noir chaud, cartes blanches / gris-brun, Satoshi,
    coins 10 (champs) / 12 (boutons) / 16 (cartes) / 20 (pastilles) / 22 (tuiles d'action), ombres seulement en clair.
    La palette « gray » de Filament reprend ces neutres (AdminPanelProvider) : tableaux, formulaires et fenêtres suivent.
    Les vues maison utilisent les variables --mrc-* ci-dessous, qui changent avec le thème.
--}}
<style>
    @font-face { font-family: "Satoshi"; src: url("{{ asset('fonts/satoshi/Satoshi-400.woff2') }}") format("woff2"); font-weight: 400; font-style: normal; font-display: swap; }
    @font-face { font-family: "Satoshi"; src: url("{{ asset('fonts/satoshi/Satoshi-500.woff2') }}") format("woff2"); font-weight: 500; font-style: normal; font-display: swap; }
    @font-face { font-family: "Satoshi"; src: url("{{ asset('fonts/satoshi/Satoshi-700.woff2') }}") format("woff2"); font-weight: 600 800; font-style: normal; font-display: swap; }
    @font-face { font-family: "Satoshi"; src: url("{{ asset('fonts/satoshi/Satoshi-900.woff2') }}") format("woff2"); font-weight: 900; font-style: normal; font-display: swap; }

    :root {
        --mrc-primary: #1B7A3E;
        --mrc-primary-dark: #145C2E;
        --mrc-primary-light: #E8F5EE;
        --mrc-ring: #A7DDB9;
        --mrc-gold: #F5B400;
        --mrc-bg: #FDF7F4;
        --mrc-surface: #F7F1ED;
        --mrc-card: #FFFFFF;
        --mrc-border: #EDE5E0;
        --mrc-divider: #F3EEEA;
        --mrc-text: #111827;
        --mrc-text-2: #6B7280;
        --mrc-hint: #9CA3AF;
        --mrc-status-finished: #374151;
        --mrc-status-draft: #6B7280;
        --mrc-shadow: 0 4px 12px rgba(17, 24, 39, .05);
        --mrc-warning-bg: #FFFBEB;
        --mrc-danger-bg: #FEF2F2;
    }
    .dark {
        --mrc-primary: #2A9D5A;
        --mrc-primary-dark: #1B7A3E;
        --mrc-primary-light: #12301F;
        --mrc-ring: #1F5A36;
        --mrc-bg: #080607;
        --mrc-surface: #14110E;
        --mrc-card: #1E1B16;
        --mrc-border: #2B2722;
        --mrc-divider: #2B2722;
        --mrc-text: #FFFFFF;
        --mrc-text-2: #CAC7C4;
        --mrc-hint: #8A8681;
        --mrc-status-finished: #4B5563;
        --mrc-status-draft: #5B6270;
        --mrc-shadow: none;
        --mrc-warning-bg: #2A2110;
        --mrc-danger-bg: #2A1414;
    }

    /* ── Base ─────────────────────────────────────────────── */
    body, .fi-body { font-family: "Satoshi", Arial, sans-serif; }
    .fi-body { background: var(--mrc-bg); color: var(--mrc-text); }
    .fi-header-heading { font-weight: 800; letter-spacing: -.01em; }
    .fi-section-header-heading, .fi-ta-header-heading, .fi-modal-heading { font-weight: 800; }

    /* Colonne de contenu aérée, 1200 px au plus */
    .fi-main { max-width: 1200px !important; }

    /* Barre du haut et menu : même fond que l'écran, séparés par un trait discret (pas de barre blanche) */
    .fi-topbar, .fi-topbar-ctn > nav, .fi-topbar nav { background: var(--mrc-bg) !important; box-shadow: none !important; }
    .fi-topbar-ctn, .fi-topbar { border-bottom: 1px solid var(--mrc-border); }
    .fi-sidebar, .fi-sidebar-header, .fi-sidebar-nav { background: var(--mrc-bg) !important; }
    .fi-sidebar { border-right: 1px solid var(--mrc-border); }
    .fi-sidebar-header { box-shadow: none !important; border-bottom: 1px solid var(--mrc-border); }

    /* Menu : groupes en sur-titre, élément actif sur une pilule vert pâle (barre du bas de l'app) */
    .fi-sidebar-group-label { text-transform: uppercase; font-size: 11px; font-weight: 700; letter-spacing: .8px; color: var(--mrc-text-2); }
    .fi-sidebar-item-btn { border-radius: 20px; }
    .fi-sidebar-item-label { font-weight: 500; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: var(--mrc-primary-light) !important; }
    .fi-sidebar-item.fi-active .fi-sidebar-item-label { color: var(--mrc-primary) !important; font-weight: 700; }
    .fi-sidebar-item-icon { width: 1.5rem !important; height: 1.5rem !important; }

    /* ── Cartes, fenêtres, menus : fond carte, bordure discrète, coins 16, ombre seulement en clair ── */
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat, .fi-wi-chart, .fi-modal-window, .fi-dropdown-panel, .fi-tabs:not(.fi-contained) {
        border-radius: 16px;
    }
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat, .fi-modal-window, .fi-dropdown-panel {
        background: var(--mrc-card) !important;
        box-shadow: var(--mrc-shadow) !important;
        --tw-ring-color: var(--mrc-border) !important;
    }

    /* Boutons 12, gras ; champs 10 sur fond surface, 2 px vert quand actifs */
    .fi-btn { border-radius: 12px; font-weight: 700; }
    .fi-input-wrp { border-radius: 10px; background: var(--mrc-surface) !important; }
    .fi-input-wrp:focus-within { box-shadow: 0 0 0 2px var(--mrc-primary) !important; }
    .fi-fo-field-label-content { font-weight: 600; }

    /* Tuiles de chiffres : gros chiffre vert */
    .fi-wi-stats-overview-stat-value { color: var(--mrc-primary); font-weight: 800; }
    .fi-wi-stats-overview-stat-label { font-weight: 600; }

    /* Onglets : actif en vert gras sur pilule vert pâle */
    .fi-tabs-item { border-radius: 12px; }
    .fi-tabs-item.fi-active { background: var(--mrc-primary-light) !important; }
    .fi-tabs-item.fi-active .fi-tabs-item-label, .fi-tabs-item.fi-active .fi-icon { color: var(--mrc-primary) !important; font-weight: 700; }

    /* Badges natifs : pilules en majuscules */
    .fi-badge { border-radius: 9999px; font-weight: 800; letter-spacing: .3px; text-transform: uppercase; font-size: 10px; }

    /* ── Éléments maison ──────────────────────────────────── */
    /* Pastille de statut de l'app : fond plein, point blanc, majuscules 10 px 800 */
    .mrc-pill {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 20px;
        color: #fff; font-size: 10px; font-weight: 800; letter-spacing: .3px; text-transform: uppercase; white-space: nowrap; line-height: 1;
    }
    .mrc-pill-dot { width: 6px; height: 6px; border-radius: 50%; background: #fff; }
    .mrc-match-status { font-size: 11px; font-weight: 800; letter-spacing: .5px; white-space: nowrap; }
    .mrc-overline { text-transform: uppercase; font-size: 11px; font-weight: 700; letter-spacing: .8px; color: var(--mrc-text-2); }
    .mrc-card { background: var(--mrc-card); border: 1px solid var(--mrc-border); border-radius: 16px; box-shadow: var(--mrc-shadow); }
    .mrc-team-avatar img { border-radius: 50%; object-fit: cover; }
    .mrc-brand-title { color: var(--mrc-primary); }
    .mrc-brand-sub { color: var(--mrc-text-2); }

    /* Illustrations de l'app (deux tons) : en sombre, les verts s'éclaircissent comme dans l'app */
    .dark svg [fill="#1B7A3E"] { fill: #3DBE6E; }
    .dark svg [stroke="#1B7A3E"] { stroke: #3DBE6E; }
    .dark svg [fill="#A7DDB9"] { fill: #1F5A36; }
    .dark svg [stroke="#A7DDB9"] { stroke: #1F5A36; }
    .dark svg [fill="#fff"], .dark svg [fill="#FFFFFF"] { fill: #E8F5EE; }

    /* ── Connexion : fond décoré (deux disques vert pâle, rond central du terrain) ── */
    .fi-simple-layout { background: var(--mrc-bg); position: relative; overflow: hidden; }
    .fi-simple-layout::before, .fi-simple-layout::after {
        content: ""; position: absolute; border-radius: 50%; background: var(--mrc-primary-light); z-index: 0; pointer-events: none;
    }
    .fi-simple-layout::before { width: 360px; height: 360px; top: -110px; right: -110px; }
    .fi-simple-layout::after { width: 300px; height: 300px; left: -120px; top: 32%; }
    .fi-simple-main-ctn, .fi-simple-main { position: relative; z-index: 1; }
    .fi-simple-main { border-radius: 16px; background: var(--mrc-card) !important; box-shadow: var(--mrc-shadow) !important; }
</style>
