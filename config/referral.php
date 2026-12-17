<?php

return [
    // Commission du parrain, en % du montant de la transaction du filleul.
    'rate' => (float) env('REFERRAL_COMMISSION_RATE', 25),

    // Base de calcul : 'total' = montant reellement paye (frais de livraison inclus, remise deduite),
    // 'subtotal' = plats seuls.
    'base' => env('REFERRAL_COMMISSION_BASE', 'total'),

    // Retraits
    'min_withdrawal' => (int) env('REFERRAL_MIN_WITHDRAWAL', 1000),
    'withdrawal_methods' => [
        'mtn_momo' => 'MTN Mobile Money',
        'orange_money' => 'Orange Money',
    ],

    // Un filleul est « actif » s'il a une commande livree et payee sur cette periode (jours).
    'active_days' => 30,
];
