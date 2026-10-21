<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Services\Scheduling\CompetitionScheduler;
use Illuminate\Console\Command;

class RefreshCompetitionEndDates extends Command
{
    protected $signature = 'competitions:refresh-end-dates';

    protected $description = 'Recalcule la date de fin (estimée ou réelle) de toutes les compétitions';

    public function handle(CompetitionScheduler $scheduler): int
    {
        $failures = 0;

        Competition::query()->orderBy('created_at')->each(function (Competition $competition) use ($scheduler, &$failures) {
            try {
                $scheduler->refreshEndDate($competition);
                $this->line("✔ {$competition->name} → " . ($competition->end_date?->toDateString() ?? 'non calculable (jours ou créneaux manquants)'));
            } catch (\Exception $e) {
                $failures++;
                $this->error("✘ {$competition->name} : {$e->getMessage()}");
            }
        });

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
