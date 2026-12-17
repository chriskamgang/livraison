<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ReferrerResource\Pages;
use App\Models\User;
use App\Services\ReferralService;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Parrainage : chaque client avec son code, ses filleuls, ses gains et son solde. */
class ReferrerResource extends Resource
{
    protected static ?string $model = User::class;
    protected static ?string $slug = 'parrains';
    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?string $navigationGroup = 'Parrainage';
    protected static ?string $navigationLabel = 'Parrains et codes';
    protected static ?string $modelLabel = 'parrain';
    protected static ?string $pluralModelLabel = 'parrains';
    protected static ?int $navigationSort = 0;

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function canCreate(): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('role', 'client')
            ->withCount('referees')
            ->withSum(['referralCommissions as earned' => fn ($q) => $q->where('status', 'available')], 'amount')
            ->withSum(['referralCommissions as pending' => fn ($q) => $q->where('status', 'pending')], 'amount');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('referees_count', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Client')->searchable(),
                Tables\Columns\TextColumn::make('referral_code')->label('Code')->searchable()->copyable()->weight('bold'),
                Tables\Columns\TextColumn::make('phone')->label('Téléphone')->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('referees_count')->label('Filleuls')->badge()->color('info')->sortable(),
                Tables\Columns\TextColumn::make('earned')->label('Gagné')->formatStateUsing(fn ($state) => ReferralService::fcfa($state ?? 0))->sortable(),
                Tables\Columns\TextColumn::make('pending')->label('En attente')->formatStateUsing(fn ($state) => ReferralService::fcfa($state ?? 0))->toggleable(),
                Tables\Columns\TextColumn::make('referral_balance')->label('Solde')->formatStateUsing(fn ($state) => ReferralService::fcfa($state))->sortable(),
                Tables\Columns\TextColumn::make('referrer.name')->label('Parrainé par')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->label('Inscrit le')->dateTime('d/m/Y')->sortable()->toggleable(),
            ])
            ->filters([
                Tables\Filters\Filter::make('avec_filleuls')->label('Avec au moins un filleul')
                    ->query(fn (Builder $q) => $q->has('referees')),
                Tables\Filters\Filter::make('parraines')->label('Clients parrainés')
                    ->query(fn (Builder $q) => $q->whereNotNull('referred_by')),
            ])
            ->actions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReferrers::route('/')];
    }
}
