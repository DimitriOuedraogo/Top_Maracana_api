<?php

namespace App\Filament\Widgets;

use App\Services\Admin\ActivityFeed;
use Filament\Widgets\Widget;

/** Les 30 derniers événements de l'application, rafraîchis toutes les 30 secondes */
class RecentActivity extends Widget
{
    protected string $view = 'filament.widgets.recent-activity';

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        return ['events' => app(ActivityFeed::class)->recent(30)];
    }
}
