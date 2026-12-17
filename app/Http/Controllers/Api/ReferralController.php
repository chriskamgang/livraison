<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ReferralCommission;
use App\Models\ReferralLedgerEntry;
use App\Models\ReferralWithdrawal;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Http\Request;

/** Parrainage (16/12/2026) : etape apres l'inscription, espace « Code de parrainage » du profil, retraits. */
class ReferralController extends Controller
{
    // GET /api/referral : tableau de bord complet
    public function show(Request $request)
    {
        $user = $request->user();
        if (!$user->referral_code) {
            $user->forceFill(['referral_code' => ReferralService::newCode($user->name)])->save();
        }

        return response()->json([
            'code' => $user->referral_code,
            'share_message' => "Commande tes repas sur Estuaire Eat et utilise mon code de parrainage {$user->referral_code} à l'inscription !",
            'rate' => (float) config('referral.rate'),
            'stats' => ReferralService::dashboard($user),
            'referrals' => $this->refereesQuery($user)->limit(50)->get(),
            'commissions' => $this->commissionsQuery($user)->limit(20)->get(),
            'withdrawals' => ReferralWithdrawal::where('user_id', $user->id)->latest()->limit(20)
                ->get(['id', 'amount', 'method', 'phone', 'status', 'admin_note', 'created_at', 'processed_at']),
            'withdrawal' => [
                'min' => (int) config('referral.min_withdrawal'),
                'methods' => collect(config('referral.withdrawal_methods'))->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            ],
            'referred_by' => $user->referrer ? ['name' => $user->referrer->name] : null,
        ]);
    }

    // POST /api/referral/apply {code} : etape qui suit la premiere inscription
    public function apply(Request $request)
    {
        $data = $request->validate(['code' => 'required|string|max:30']);
        $user = ReferralService::applyCode($request->user(), $data['code']);
        $referrer = User::find($user->referred_by);

        return response()->json([
            'message' => 'Code de parrainage enregistré.' . ($referrer ? " Vous êtes parrainé par {$referrer->name}." : ''),
            'user' => $user->fresh(),
        ]);
    }

    // POST /api/referral/skip : passer l'etape sans code
    public function skip(Request $request)
    {
        return response()->json(['user' => ReferralService::skipStep($request->user())->fresh()]);
    }

    // GET /api/referral/referrals
    public function referrals(Request $request)
    {
        return response()->json($this->refereesQuery($request->user())->paginate(30));
    }

    // GET /api/referral/commissions
    public function commissions(Request $request)
    {
        return response()->json($this->commissionsQuery($request->user())->paginate(30));
    }

    // GET /api/referral/ledger : historique complet du solde
    public function ledger(Request $request)
    {
        return response()->json(ReferralLedgerEntry::where('user_id', $request->user()->id)->latest('id')
            ->paginate(30, ['id', 'type', 'amount', 'balance_after', 'description', 'created_at']));
    }

    // GET /api/referral/withdrawals
    public function withdrawals(Request $request)
    {
        return response()->json(ReferralWithdrawal::where('user_id', $request->user()->id)->latest()
            ->paginate(30, ['id', 'amount', 'method', 'phone', 'status', 'admin_note', 'created_at', 'processed_at']));
    }

    // POST /api/referral/withdrawals {amount, method, phone}
    public function requestWithdrawal(Request $request)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:1',
            'method' => 'required|string|in:' . implode(',', array_keys(config('referral.withdrawal_methods'))),
            'phone' => ['required', 'string', 'regex:/^(\+?237)?\s?6[\d\s]{8,11}$/'],
        ], [
            'phone.regex' => 'Numéro Mobile Money camerounais invalide (ex. 6XXXXXXXX).',
        ]);
        $phone = preg_replace('/\D/', '', $data['phone']);
        $phone = substr($phone, -9);

        $w = ReferralService::requestWithdrawal($request->user(), (float) $data['amount'], $data['method'], $phone);

        return response()->json([
            'message' => 'Demande de retrait enregistrée. Vous serez notifié dès le versement.',
            'withdrawal' => $w,
            'stats' => ReferralService::dashboard($request->user()),
        ], 201);
    }

    private function refereesQuery(User $user)
    {
        return User::where('referred_by', $user->id)->latest('referred_at')
            ->select('id', 'name', 'avatar', 'referred_at')
            ->withCount(['orders as paid_orders_count' => fn ($q) => $q->where('payment_status', 'paid')->where('status', 'delivered')])
            ->withSum(['referralCommissionsAsReferee as commissions_total' => fn ($q) => $q->where('referrer_id', $user->id)->whereIn('status', ['pending', 'available'])], 'amount');
    }

    private function commissionsQuery(User $user)
    {
        return ReferralCommission::where('referrer_id', $user->id)->latest('id')
            ->with(['referee:id,name', 'order:id,order_number'])
            ->select('id', 'referee_id', 'source_type', 'source_id', 'base_amount', 'rate', 'amount', 'status', 'reason', 'available_at', 'created_at');
    }
}
