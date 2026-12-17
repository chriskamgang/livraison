<?php

namespace App\Services;

use App\Models\CustomNotification;
use App\Models\Order;
use App\Models\ReferralCommission;
use App\Models\ReferralLedgerEntry;
use App\Models\ReferralWithdrawal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Parrainage : codes, relation parrain-filleul, commissions sur les transactions des filleuls, solde et retraits.
 * Toutes les regles financieres sont ici, cote serveur. Chaque mouvement du solde ecrit une ligne dans referral_ledger.
 */
class ReferralService
{
    public const SOURCE_ORDER = 'order';

    /* ------------------------------------------------------------------ Codes */

    /** Code unique et lisible : 4 a 6 lettres du nom + 4 chiffres (ex. KAMGA4821). */
    public static function newCode(?string $name): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z]/', '', Str::ascii((string) $name)));
        $base = substr($base !== '' ? $base : 'RESTO', 0, 6);
        if (strlen($base) < 4) $base = str_pad($base, 4, 'X');
        for ($i = 0; $i < 20; $i++) {
            $code = $base . random_int(1000, 9999);
            if (!User::where('referral_code', $code)->exists()) return $code;
        }
        // Tres improbable : on passe a un code aleatoire plus long.
        do { $code = strtoupper(Str::random(10)); } while (User::where('referral_code', $code)->exists());
        return $code;
    }

    public static function normalize(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code));
    }

    /* --------------------------------------------------- Etape apres l'inscription */

    /**
     * Le filleul saisit le code d'un parrain. Une seule fois, pendant l'etape qui suit sa premiere inscription.
     * @throws ValidationException
     */
    public static function applyCode(User $referee, string $rawCode): User
    {
        $code = self::normalize($rawCode);

        return DB::transaction(function () use ($referee, $code) {
            $referee = User::whereKey($referee->id)->lockForUpdate()->first();

            if ($referee->referred_by) {
                throw ValidationException::withMessages(['code' => 'Vous avez déjà utilisé un code de parrainage.']);
            }
            if ($referee->referral_step_done_at) {
                throw ValidationException::withMessages(['code' => "Le code de parrainage ne peut être saisi qu'à l'inscription."]);
            }
            if ($code === '' || $code === $referee->referral_code) {
                throw ValidationException::withMessages(['code' => $code === '' ? 'Saisissez un code.' : 'Vous ne pouvez pas utiliser votre propre code.']);
            }

            $referrer = User::where('referral_code', $code)->first();
            if (!$referrer) {
                throw ValidationException::withMessages(['code' => "Ce code de parrainage n'existe pas."]);
            }
            if ($referrer->id === $referee->id) {
                throw ValidationException::withMessages(['code' => 'Vous ne pouvez pas utiliser votre propre code.']);
            }
            if ($referrer->status === 'suspended') {
                throw ValidationException::withMessages(['code' => "Ce code de parrainage n'est plus valide."]);
            }
            // Pas de boucle : un parrain ne peut pas devenir le filleul de son propre filleul.
            if ($referrer->referred_by === $referee->id) {
                throw ValidationException::withMessages(['code' => "Ce code de parrainage n'est pas valide pour votre compte."]);
            }

            $referee->forceFill([
                'referred_by' => $referrer->id,
                'referred_at' => now(),
                'referral_step_done_at' => now(),
            ])->save();

            DB::afterCommit(fn () => self::notify(
                $referrer,
                'Nouveau filleul',
                "Félicitations ! Un nouvel utilisateur vient d'utiliser votre code de parrainage.",
                ['type' => 'referral_new', 'referee_id' => $referee->id]
            ));

            return $referee;
        });
    }

    public static function skipStep(User $user): User
    {
        if (!$user->referral_step_done_at) {
            $user->forceFill(['referral_step_done_at' => now()])->save();
        }
        return $user;
    }

    /* ------------------------------------------------------------ Commissions */

    /**
     * A appeler a chaque changement de statut ou de paiement d'une commande.
     * Regles :
     *  - commande payee (et ni annulee ni remboursee) : commission « pending » ;
     *  - commande livree et payee : la commission devient « available » et le solde du parrain est credite ;
     *  - commande annulee, echouee ou remboursee : une commission pending est annulee,
     *    une commission deja creditee est reprise (ecriture negative au journal).
     * Idempotent : une seule commission par commande (index unique), transitions verrouillees.
     */
    public static function syncOrder(Order $order): void
    {
        try {
            $referee = User::find($order->user_id);
            if (!$referee || !$referee->referred_by) return;

            $paid = $order->payment_status === 'paid';
            $voided = in_array($order->status, ['cancelled', 'refunded'], true)
                || in_array($order->payment_status, ['failed', 'refunded'], true);

            DB::transaction(function () use ($order, $referee, $paid, $voided) {
                $c = ReferralCommission::where('source_type', self::SOURCE_ORDER)->where('source_id', $order->id)->lockForUpdate()->first();

                if (!$c) {
                    if (!$paid || $voided) return;
                    $c = self::createCommission($order, $referee);
                    if (!$c) return;
                }

                if ($voided) {
                    $reason = $order->status === 'refunded' || $order->payment_status === 'refunded' ? 'Commande remboursée' : 'Commande annulée';
                    if ($c->status === 'pending') {
                        $c->update(['status' => 'cancelled', 'cancelled_at' => now(), 'reason' => $reason]);
                    } elseif ($c->status === 'available') {
                        self::reverse($c, $reason);
                    }
                    return;
                }

                if ($paid && $order->status === 'delivered' && $c->status === 'pending') {
                    self::credit($c);
                }
            });
        } catch (\Throwable $e) {
            // Le parrainage ne doit jamais bloquer une commande : on journalise et on continue.
            Log::error('Parrainage : synchronisation de commande impossible', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private static function createCommission(Order $order, User $referee): ?ReferralCommission
    {
        $base = (float) (config('referral.base') === 'subtotal' ? $order->subtotal : $order->total);
        $rate = (float) config('referral.rate', 25);
        $amount = round($base * $rate / 100, 2);
        if ($amount <= 0) return null;

        return ReferralCommission::create([
            'referrer_id' => $referee->referred_by,
            'referee_id' => $referee->id,
            'source_type' => self::SOURCE_ORDER,
            'source_id' => $order->id,
            'base_amount' => $base,
            'rate' => $rate,
            'amount' => $amount,
            'status' => 'pending',
        ]);
    }

    private static function credit(ReferralCommission $c): void
    {
        $c->update(['status' => 'available', 'available_at' => now()]);
        $order = Order::find($c->source_id);
        self::post($c->referrer_id, 'commission_credit', (float) $c->amount,
            'Commission ' . rtrim(rtrim((string) $c->rate, '0'), '.') . ' % sur la commande ' . ($order->order_number ?? '#' . $c->source_id),
            commissionId: $c->id);

        $referrer = User::find($c->referrer_id);
        DB::afterCommit(fn () => $referrer && self::notify(
            $referrer,
            'Commission de parrainage',
            'Vous avez gagné ' . self::fcfa($c->amount) . ' grâce à la commande de votre filleul.',
            ['type' => 'referral_commission', 'commission_id' => $c->id]
        ));
    }

    private static function reverse(ReferralCommission $c, string $reason): void
    {
        $c->update(['status' => 'reversed', 'reversed_at' => now(), 'reason' => $reason]);
        self::post($c->referrer_id, 'commission_reversal', -(float) $c->amount, "Commission reprise : {$reason}", commissionId: $c->id);
    }

    /* ---------------------------------------------------------------- Retraits */

    /** @throws ValidationException */
    public static function requestWithdrawal(User $user, float $amount, string $method, string $phone): ReferralWithdrawal
    {
        $methods = config('referral.withdrawal_methods', []);
        if (!isset($methods[$method])) {
            throw ValidationException::withMessages(['method' => 'Moyen de paiement non disponible.']);
        }
        $min = (int) config('referral.min_withdrawal', 1000);
        $amount = round($amount, 2);
        if ($amount < $min) {
            throw ValidationException::withMessages(['amount' => 'Le retrait minimum est de ' . self::fcfa($min) . '.']);
        }

        return DB::transaction(function () use ($user, $amount, $method, $phone, $methods) {
            $u = User::whereKey($user->id)->lockForUpdate()->first();
            if (ReferralWithdrawal::where('user_id', $u->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['amount' => 'Vous avez déjà une demande de retrait en cours.']);
            }
            if ($amount > (float) $u->referral_balance) {
                throw ValidationException::withMessages(['amount' => 'Solde insuffisant (disponible : ' . self::fcfa($u->referral_balance) . ').']);
            }

            $w = ReferralWithdrawal::create([
                'user_id' => $u->id, 'amount' => $amount, 'method' => $method, 'phone' => $phone, 'status' => 'pending',
            ]);
            // Le montant est reserve tout de suite : il ne peut pas etre demande deux fois.
            self::post($u->id, 'withdrawal_hold', -$amount, 'Demande de retrait ' . $methods[$method] . ' (' . $phone . ')', withdrawalId: $w->id);
            return $w;
        });
    }

    /** Admin : retrait verse au client. */
    public static function markWithdrawalPaid(ReferralWithdrawal $w, User $admin, ?string $reference = null): void
    {
        DB::transaction(function () use ($w, $admin, $reference) {
            $w = ReferralWithdrawal::whereKey($w->id)->lockForUpdate()->first();
            if ($w->status !== 'pending') return;
            $w->update(['status' => 'paid', 'payout_reference' => $reference, 'processed_by' => $admin->id, 'processed_at' => now()]);
            $user = User::find($w->user_id);
            DB::afterCommit(fn () => $user && self::notify($user, 'Retrait effectué',
                'Votre retrait de ' . self::fcfa($w->amount) . ' a été envoyé sur le ' . $w->phone . '.',
                ['type' => 'referral_withdrawal', 'withdrawal_id' => $w->id]));
        });
    }

    /** Admin : retrait refuse, le montant revient au solde. */
    public static function rejectWithdrawal(ReferralWithdrawal $w, User $admin, string $note): void
    {
        DB::transaction(function () use ($w, $admin, $note) {
            $w = ReferralWithdrawal::whereKey($w->id)->lockForUpdate()->first();
            if ($w->status !== 'pending') return;
            $w->update(['status' => 'rejected', 'admin_note' => $note, 'processed_by' => $admin->id, 'processed_at' => now()]);
            self::post($w->user_id, 'withdrawal_release', (float) $w->amount, 'Retrait refusé, montant rendu : ' . $note, withdrawalId: $w->id);
            $user = User::find($w->user_id);
            DB::afterCommit(fn () => $user && self::notify($user, 'Retrait refusé',
                'Votre demande de retrait de ' . self::fcfa($w->amount) . " n'a pas pu être traitée : {$note}. Le montant est revenu sur votre solde.",
                ['type' => 'referral_withdrawal', 'withdrawal_id' => $w->id]));
        });
    }

    /* ----------------------------------------------------------- Statistiques */

    public static function dashboard(User $user): array
    {
        $since = now()->subDays((int) config('referral.active_days', 30));
        $refereeIds = User::where('referred_by', $user->id)->pluck('id');

        $active = $refereeIds->isEmpty() ? 0 : Order::whereIn('user_id', $refereeIds)
            ->where('status', 'delivered')->where('payment_status', 'paid')
            ->where('updated_at', '>=', $since)->distinct()->count('user_id');

        $c = ReferralCommission::where('referrer_id', $user->id);
        $earned = (clone $c)->whereIn('status', ['available'])->sum('amount');

        return [
            'total_referrals' => $refereeIds->count(),
            'active_referrals' => $active,
            'commission_transactions' => (clone $c)->whereIn('status', ['pending', 'available'])->count(),
            'total_earned' => (float) $earned,
            'pending_amount' => (float) (clone $c)->where('status', 'pending')->sum('amount'),
            'available_balance' => (float) User::whereKey($user->id)->value('referral_balance'),
            'withdrawn_total' => (float) ReferralWithdrawal::where('user_id', $user->id)->where('status', 'paid')->sum('amount'),
            'pending_withdrawal' => (float) ReferralWithdrawal::where('user_id', $user->id)->where('status', 'pending')->sum('amount'),
        ];
    }

    /* ------------------------------------------------------------------ Outils */

    /** Ecrit une ligne au journal et met a jour le solde, dans la transaction en cours (ligne utilisateur verrouillee). */
    private static function post(int $userId, string $type, float $amount, string $description, ?int $commissionId = null, ?int $withdrawalId = null): void
    {
        $u = User::whereKey($userId)->lockForUpdate()->first();
        $balance = round((float) $u->referral_balance + $amount, 2);
        $u->forceFill(['referral_balance' => $balance])->save();
        ReferralLedgerEntry::create([
            'user_id' => $userId, 'type' => $type, 'amount' => $amount, 'balance_after' => $balance,
            'commission_id' => $commissionId, 'withdrawal_id' => $withdrawalId, 'description' => mb_substr($description, 0, 250),
        ]);
    }

    public static function fcfa($n): string
    {
        return number_format((float) $n, 0, ',', ' ') . ' FCFA';
    }

    private static function notify(User $user, string $title, string $body, array $data): void
    {
        try {
            CustomNotification::create([
                'user_id' => $user->id, 'type' => 'referral', 'title' => $title, 'body' => $body, 'data' => $data,
            ]);
            if ($user->push_token) {
                (new ExpoPushNotificationService())->sendPushNotification($user->push_token, $title, $body, $data);
            }
        } catch (\Throwable $e) {
            Log::warning('Parrainage : notification impossible', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
