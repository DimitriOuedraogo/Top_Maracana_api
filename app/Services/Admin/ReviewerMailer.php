<?php

namespace App\Services\Admin;

use App\Mail\CompetitionSubmittedMail;
use App\Models\Competition;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * E-mails aux admins qui valident les Maracanas : l'administrateur principal et les administrateurs Maracanas
 * actifs. Un e-mail par admin (personne ne voit l'adresse des autres), envoyé par la file d'attente.
 */
class ReviewerMailer
{
    /** @return Collection<int, User> */
    public function reviewers(): Collection
    {
        return User::where('role', 'admin')->whereNotNull('email')->get()
            ->filter(fn (User $admin) => !$admin->isBlocked()
                && ($admin->isPrincipalAdmin() || $admin->admin_role === User::ADMIN_COMPETITIONS))
            ->values();
    }

    public function competitionSubmitted(Competition $competition): void
    {
        if (!config('admin.review_emails')) {
            return;
        }

        foreach ($this->reviewers() as $admin) {
            Mail::to($admin->email, $admin->name)->queue(new CompetitionSubmittedMail($competition, $admin->name));
        }
    }
}
