<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MenuItem extends Model
{
    protected $fillable = [
        'restaurant_id', 'menu_category_id', 'name', 'description', 'image', 'images',
        'price', 'discount_price', 'options',
        'is_available', 'available_days', 'is_featured', 'preparation_time',
        'calories', 'is_vegetarian', 'is_spicy', 'sort_order',
    ];

    protected $casts = [
        'options' => 'array',
        'available_days' => 'array',
        'images' => 'array',
        'is_available' => 'boolean',
        'is_featured' => 'boolean',
        'is_vegetarian' => 'boolean',
        'is_spicy' => 'boolean',
        'price' => 'decimal:2',
    ];

    public function restaurant() { return $this->belongsTo(Restaurant::class); }
    public function category() { return $this->belongsTo(MenuCategory::class, 'menu_category_id'); }
    public function orderItems() { return $this->hasMany(OrderItem::class); }
    public function optionGroups() { return $this->belongsToMany(OptionGroup::class, 'menu_item_option_group')->withPivot('sort_order')->orderByPivot('sort_order'); }

    public function getEffectivePriceAttribute(): float
    {
        return $this->discount_price ?? $this->price;
    }

    public function scopeAvailable($query) { return $query->where('is_available', true); }

    // Jours de la semaine (ISO : 1 = lundi … 7 = dimanche)
    public const DAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

    // Le Cameroun est en UTC+1 alors que l'application tourne en UTC
    public static function today(): int
    {
        return (int) now('Africa/Douala')->dayOfWeekIso;
    }

    /** @return int[] jours de service, vide = tous les jours */
    public function servedDays(): array
    {
        $days = array_map('intval', (array) ($this->available_days ?? []));
        return count(array_intersect($days, array_keys(self::DAYS))) ? array_values(array_unique($days)) : [];
    }

    public function isServedOn(int $day): bool
    {
        $days = $this->servedDays();
        return !$days || in_array($day, $days, true);
    }

    public function isServedToday(): bool
    {
        return $this->isServedOn(self::today());
    }

    // « lundi et mercredi », null si servi tous les jours
    public function servedDaysLabel(): ?string
    {
        $days = $this->servedDays();
        if (!$days) {
            return null;
        }
        sort($days);
        $names = array_map(fn ($d) => mb_strtolower(self::DAYS[$d]), $days);
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' et ' . $last : $last;
    }
}
