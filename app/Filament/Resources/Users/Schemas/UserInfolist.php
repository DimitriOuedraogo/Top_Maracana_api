<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Support\Ui;
use App\Models\SmsMessage;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Compte')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')->label('Nom'),
                        TextEntry::make('phone')->label('Téléphone')->placeholder('Aucun numéro')->formatStateUsing(fn ($state) => Ui::phone($state)),
                        TextEntry::make('email')->label('E-mail')->placeholder('—'),
                        TextEntry::make('role')->label('Rôle')->badge()->formatStateUsing(fn (string $state) => UsersTable::ROLES[$state] ?? $state),
                        TextEntry::make('phone_verified_at')->label('Numéro vérifié le')->dateTime('d/m/Y H:i')->placeholder('Non vérifié'),
                        TextEntry::make('created_at')->label('Inscrit le')->dateTime('d/m/Y H:i'),
                    ]),

                Section::make('Sécurité')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('account_status')->label('Statut')->html()->state(fn (User $record) => Ui::accountStatus($record)),
                        TextEntry::make('blocked_reason')->label('Motif de la suspension')->placeholder('—')->visible(fn (User $record) => $record->isBlocked()),
                        TextEntry::make('blocked_until')->label('Suspendu jusqu\'au')->dateTime('d/m/Y H:i')->placeholder('Suspension définitive')
                            ->visible(fn (User $record) => $record->isBlocked()),
                        TextEntry::make('pin')->label('Code secret')
                            ->state(fn (User $record) => match (true) {
                                !$record->hasPin()                     => 'Aucun',
                                (bool) $record->pin_locked_until?->isFuture() => 'Bloqué jusqu\'à ' . $record->pin_locked_until->format('H:i'),
                                default                                => 'Actif (' . (int) $record->pin_failed_attempts . ' erreur(s))',
                            }),
                        TextEntry::make('devices_count')->label('Téléphones (dont empreinte)')
                            ->state(fn (User $record) => $record->devices()->active()->count()
                                . ' (' . $record->devices()->active()->whereNotNull('biometric_enabled_at')->count() . ')'),
                        TextEntry::make('sms_24h')->label('Demandes de SMS (24 h)')
                            ->state(fn (User $record) => $record->phone
                                ? SmsMessage::where('phone', $record->phone)->where('created_at', '>', now()->subDay())->count() . ' / ' . config('sms.per_phone_per_day')
                                : '—'),
                    ]),
            ]);
    }
}
