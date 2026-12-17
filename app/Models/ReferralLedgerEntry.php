<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Journal des operations du solde de parrainage : on n'y ajoute que des lignes, on n'en modifie jamais. */
class ReferralLedgerEntry extends Model
{
    protected $table = 'referral_ledger';

    protected $fillable = ['user_id', 'type', 'amount', 'balance_after', 'commission_id', 'withdrawal_id', 'description'];

    protected $casts = ['amount' => 'decimal:2', 'balance_after' => 'decimal:2'];

    public function user() { return $this->belongsTo(User::class); }
}
