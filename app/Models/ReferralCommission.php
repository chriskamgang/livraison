<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralCommission extends Model
{
    protected $fillable = [
        'referrer_id', 'referee_id', 'source_type', 'source_id', 'base_amount', 'rate', 'amount',
        'status', 'available_at', 'cancelled_at', 'reversed_at', 'reason',
    ];

    protected $casts = [
        'base_amount' => 'decimal:2', 'rate' => 'decimal:2', 'amount' => 'decimal:2',
        'available_at' => 'datetime', 'cancelled_at' => 'datetime', 'reversed_at' => 'datetime',
    ];

    public function referrer() { return $this->belongsTo(User::class, 'referrer_id'); }
    public function referee() { return $this->belongsTo(User::class, 'referee_id'); }
    public function order() { return $this->belongsTo(Order::class, 'source_id'); }
}
