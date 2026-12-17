<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ReferralCommissionResource\Pages;
use App\Models\ReferralCommission;
use App\Services\ReferralService;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Parrainage : toutes les commissions (lecture seule : elles sont calculees par le serveur). */
class ReferralCommissionResource extends Resource
{
    protected static ?string $model = ReferralCommission::class;
    protected static ?string $navigationIcon = 'heroicon-o-gift';
    protected static ?string $navigationGroup = 'Parrainage';
    protected static ?string $navigationLabel = 'Commissions';
    protected static ?string $modelLabel = 'commission';
    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function canCreate(): bool { return false; }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('referrer.name')->label('Parrain')->searchable(),
                Tables\Columns\TextColumn::make('referee.name')->label('Filleul')->searchable(),
                Tables\Columns\TextColumn::make('order.order_number')->label('Commande'),
                Tables\Columns\TextColumn::make('base_amount')->label('Transaction')->formatStateUsing(fn ($state) => ReferralService::fcfa($state)),
                Tables\Columns\TextColumn::make('rate')->label('Taux')->suffix(' %'),
                Tables\Columns\TextColumn::make('amount')->label('Commission')->formatStateUsing(fn ($state) => ReferralService::fcfa($state))->sortable(),
                Tables\Columns\TextColumn::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn ($state) => ['pending' => 'En attente (commande en cours)', 'available' => 'Créditée', 'cancelled' => 'Annulée', 'reversed' => 'Reprise'][$state] ?? $state)
                    ->color(fn ($state) => ['pending' => 'warning', 'available' => 'success', 'cancelled' => 'gray', 'reversed' => 'danger'][$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('reason')->label('Motif')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Statut')
                    ->options(['pending' => 'En attente', 'available' => 'Créditée', 'cancelled' => 'Annulée', 'reversed' => 'Reprise']),
            ])
            ->actions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReferralCommissions::route('/')];
    }
}
