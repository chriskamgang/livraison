<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ReferralWithdrawalResource\Pages;
use App\Models\ReferralWithdrawal;
use App\Services\ReferralService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Parrainage : demandes de retrait des gains, versees a la main par l'admin puis marquees « versees ». */
class ReferralWithdrawalResource extends Resource
{
    protected static ?string $model = ReferralWithdrawal::class;
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationGroup = 'Parrainage';
    protected static ?string $navigationLabel = 'Retraits';
    protected static ?string $modelLabel = 'retrait';
    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function canCreate(): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $n = ReferralWithdrawal::where('status', 'pending')->count();
        return $n ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Demandé le')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('user.name')->label('Utilisateur')->searchable(),
                Tables\Columns\TextColumn::make('amount')->label('Montant')->formatStateUsing(fn ($state) => ReferralService::fcfa($state))->sortable(),
                Tables\Columns\TextColumn::make('method')->label('Moyen')->formatStateUsing(fn ($state) => config("referral.withdrawal_methods.$state", $state)),
                Tables\Columns\TextColumn::make('phone')->label('Numéro')->copyable(),
                Tables\Columns\TextColumn::make('user.referral_balance')->label('Solde restant')->formatStateUsing(fn ($state) => ReferralService::fcfa($state)),
                Tables\Columns\TextColumn::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn ($state) => ['pending' => 'En attente', 'paid' => 'Versé', 'rejected' => 'Refusé'][$state] ?? $state)
                    ->color(fn ($state) => ['pending' => 'warning', 'paid' => 'success', 'rejected' => 'danger'][$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('payout_reference')->label('Référence')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('processor.name')->label('Traité par')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('admin_note')->label('Note')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Statut')
                    ->options(['pending' => 'En attente', 'paid' => 'Versé', 'rejected' => 'Refusé']),
            ])
            ->actions([
                Tables\Actions\Action::make('paid')
                    ->label('Marquer versé')->icon('heroicon-o-check-circle')->color('success')
                    ->visible(fn (ReferralWithdrawal $r) => $r->status === 'pending')
                    ->requiresConfirmation()
                    ->modalDescription(fn (ReferralWithdrawal $r) => 'Confirmez que ' . ReferralService::fcfa($r->amount) . ' ont bien été envoyés au ' . $r->phone . '.')
                    ->form([Forms\Components\TextInput::make('reference')->label('Référence du transfert Mobile Money')->required()->maxLength(100)])
                    ->action(function (ReferralWithdrawal $r, array $data) {
                        ReferralService::markWithdrawalPaid($r, auth()->user(), $data['reference']);
                        Notification::make()->title('Retrait marqué comme versé')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Refuser')->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (ReferralWithdrawal $r) => $r->status === 'pending')
                    ->requiresConfirmation()
                    ->form([Forms\Components\TextInput::make('note')->label('Motif (envoyé à l\'utilisateur)')->required()->maxLength(200)])
                    ->action(function (ReferralWithdrawal $r, array $data) {
                        ReferralService::rejectWithdrawal($r, auth()->user(), $data['note']);
                        Notification::make()->title('Retrait refusé, montant rendu au solde')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReferralWithdrawals::route('/')];
    }
}
