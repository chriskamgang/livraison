<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RestaurantCategory extends Model
{
    protected $fillable = ['name', 'slug', 'icon', 'color', 'is_active', 'sort_order'];
    protected $casts = ['is_active' => 'boolean'];

    protected static function boot()
    {
        parent::boot();

        // Slug genere a partir du nom quand le champ est laisse vide (28/11/2026),
        // rendu unique (« pizza », « pizza-2 »…) car la colonne l'exige.
        static::saving(function ($category) {
            if (blank($category->slug)) {
                $base = Str::slug($category->name) ?: 'categorie';
                $slug = $base;
                $i = 2;
                while (static::where('slug', $slug)->when($category->exists, fn ($q) => $q->where('id', '!=', $category->id))->exists()) {
                    $slug = $base . '-' . $i++;
                }
                $category->slug = $slug;
            }
        });
    }

    public function restaurants() { return $this->hasMany(Restaurant::class, 'category_id'); }
    public function scopeActive($query) { return $query->where('is_active', true)->orderBy('sort_order'); }
}
