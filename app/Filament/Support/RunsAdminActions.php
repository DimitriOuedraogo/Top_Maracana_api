<?php

namespace App\Filament\Support;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Exécute une action admin depuis Filament : message de succès, ou message d'erreur (règle non respectée)
 * sans fermer la fenêtre de l'action.
 */
final class RunsAdminActions
{
    public static function admin(): User
    {
        return Auth::guard('web')->user();
    }

    public static function run(Action $action, callable $callback, string $success): void
    {
        try {
            $callback(self::admin());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
            $action->halt();
        }

        Notification::make()->success()->title($success)->send();
    }
}
