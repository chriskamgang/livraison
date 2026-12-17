<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory, Notifiable, HasApiTokens;

    protected $fillable = [
        'name', 'first_name', 'last_name',
        'email', 'phone', 'avatar',
        'google_id', 'apple_id',
        'role', 'status', 'restaurant_id',
        'vehicle_type', 'vehicle_number', 'license_number', 'driver_type',
        'id_card_front', 'id_card_back',
        'is_online', 'is_verified',
        'current_latitude', 'current_longitude',
        'rating', 'ratings_count', 'wallet_balance',
        'fcm_token', 'push_token', 'password',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    // Parrainage (16/12/2026) : l'application sait si l'etape « code de parrainage » reste a faire.
    protected $appends = ['needs_referral_step'];

    protected static function booted(): void
    {
        // Chaque compte recoit son code de parrainage des sa creation (inscription, Google, Apple, admin…).
        static::creating(function (User $user) {
            if (!$user->referral_code) {
                $user->referral_code = \App\Services\ReferralService::newCode($user->name);
            }
        });
    }

    public function getNeedsReferralStepAttribute(): bool
    {
        return $this->role === 'client' && $this->exists && $this->referral_step_done_at === null;
    }

    public function referrer() { return $this->belongsTo(User::class, 'referred_by'); }
    public function referees() { return $this->hasMany(User::class, 'referred_by'); }
    public function referralCommissionsAsReferee() { return $this->hasMany(ReferralCommission::class, 'referee_id'); }
    public function referralCommissions() { return $this->hasMany(ReferralCommission::class, 'referrer_id'); }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_online' => 'boolean',
            'is_verified' => 'boolean',
            'current_latitude' => 'decimal:8',
            'current_longitude' => 'decimal:8',
            'referred_at' => 'datetime',
            'referral_step_done_at' => 'datetime',
            'referral_balance' => 'decimal:2',
        ];
    }

    // Scopes
    public function scopeDrivers($query) { return $query->where('role', 'driver'); }
    public function scopeClients($query) { return $query->where('role', 'client'); }
    public function scopeOnline($query) { return $query->where('is_online', true); }

    // Relations
    public function orders() { return $this->hasMany(Order::class); }
    public function addresses() { return $this->hasMany(Address::class); }
    public function deliveries() { return $this->hasMany(Delivery::class, 'driver_id'); }
    public function ratings() { return $this->hasMany(Rating::class); }
    public function driverRatings() { return $this->hasMany(Rating::class, 'driver_id'); }
    public function notifications_custom() { return $this->hasMany(CustomNotification::class); }
    public function restaurant() { return $this->belongsTo(Restaurant::class); }

    // Helpers
    public function isDriver(): bool { return $this->role === 'driver'; }
    public function isClient(): bool { return $this->role === 'client'; }
    public function isAdmin(): bool { return in_array($this->role, ['admin', 'super_admin']); }
    public function isRestaurantAdmin(): bool { return $this->role === 'restaurant_admin'; }
    public function isSuperAdmin(): bool { return in_array($this->role, ['admin', 'super_admin']); }

    // Filament: admins et restaurant_admins peuvent accéder au panel
    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($this->role, ['admin', 'super_admin', 'restaurant_admin'])
            && $this->status === 'active';
    }
}
