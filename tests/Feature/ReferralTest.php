<?php

namespace Tests\Feature;

use App\Models\CustomNotification;
use App\Models\Order;
use App\Models\ReferralCommission;
use App\Models\ReferralLedgerEntry;
use App\Models\ReferralWithdrawal;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->restaurant = Restaurant::create([
            'name' => 'Estuaire', 'slug' => 'estuaire', 'phone' => '691876209', 'address' => 'Bafoussam',
            'latitude' => 5.48, 'longitude' => 10.41, 'is_active' => true, 'is_open' => true, 'delivery_fee' => 500,
        ]);
    }

    private function client(string $name = 'Jean Client'): User
    {
        static $n = 0; $n++;
        return User::create([
            'name' => $name, 'email' => "c{$n}@test.cm", 'phone' => '69000000' . $n, 'password' => 'secret123',
            'role' => 'client', 'status' => 'active',
        ]);
    }

    private function referred(User $referrer): User
    {
        $u = $this->client('Filleul');
        ReferralService::applyCode($u, $referrer->referral_code);
        return $u->fresh();
    }

    private function order(User $u, float $total = 10000, string $method = 'gfs'): Order
    {
        return Order::create([
            'user_id' => $u->id, 'restaurant_id' => $this->restaurant->id, 'status' => 'pending',
            'subtotal' => $total - 500, 'delivery_fee' => 500, 'total' => $total,
            'payment_method' => $method, 'payment_status' => 'pending',
        ]);
    }

    /* ----- inscription et code ----- */

    public function test_new_account_gets_unique_code_and_must_pass_the_step(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Awa Ngono', 'email' => 'awa@test.cm', 'phone' => '691111111',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertCreated();

        $this->assertTrue($res->json('user.needs_referral_step'));
        $this->assertMatchesRegularExpression('/^AWANGO\d{4}$/', $res->json('user.referral_code'));
        $this->assertNotSame($res->json('user.referral_code'), $this->client('Awa Ngono')->referral_code);
    }

    public function test_applying_a_code_links_and_notifies_the_referrer(): void
    {
        $parrain = $this->client('Paul Parrain');
        $filleul = $this->client('Fifi');

        $this->actingAs($filleul)->postJson('/api/referral/apply', ['code' => strtolower($parrain->referral_code)])
            ->assertOk()->assertJsonPath('user.needs_referral_step', false);

        $this->assertSame($parrain->id, $filleul->fresh()->referred_by);
        $notif = CustomNotification::where('user_id', $parrain->id)->first();
        $this->assertStringContainsString("vient d'utiliser votre code de parrainage", $notif->body);
    }

    public function test_cannot_use_own_code_two_codes_or_an_unknown_code(): void
    {
        $a = $this->client(); $b = $this->client(); $c = $this->client();

        $this->actingAs($a)->postJson('/api/referral/apply', ['code' => $a->referral_code])->assertStatus(422);
        $this->actingAs($a)->postJson('/api/referral/apply', ['code' => 'NOPE0000'])->assertStatus(422);
        $this->actingAs($a)->postJson('/api/referral/apply', ['code' => $b->referral_code])->assertOk();
        $this->actingAs($a)->postJson('/api/referral/apply', ['code' => $c->referral_code])->assertStatus(422);
        $this->assertSame($b->id, $a->fresh()->referred_by);
    }

    public function test_skip_ends_the_step_and_code_cannot_be_entered_later(): void
    {
        $a = $this->client(); $b = $this->client();
        $this->actingAs($a)->postJson('/api/referral/skip')->assertOk()->assertJsonPath('user.needs_referral_step', false);
        $this->actingAs($a)->postJson('/api/referral/apply', ['code' => $b->referral_code])->assertStatus(422);
    }

    public function test_existing_accounts_are_not_asked(): void
    {
        $u = $this->client();
        $u->forceFill(['referral_step_done_at' => now()])->save();
        $this->assertFalse($u->fresh()->needs_referral_step);
        $driver = User::create(['name' => 'Liv', 'email' => 'l@t.cm', 'phone' => '677', 'password' => 'secret123', 'role' => 'driver', 'status' => 'active']);
        $this->assertFalse($driver->needs_referral_step);
    }

    /* ----- commissions ----- */

    public function test_25_percent_credited_once_when_paid_order_is_delivered(): void
    {
        $parrain = $this->client();
        $order = $this->order($this->referred($parrain), 10000);

        $order->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        $c = ReferralCommission::first();
        $this->assertSame('pending', $c->status);
        $this->assertEquals(2500, $c->amount);
        $this->assertEquals(0, $parrain->fresh()->referral_balance);

        $order->update(['status' => 'delivered']);
        $order->update(['status' => 'delivered', 'special_instructions' => 'x']); // pas de double credit
        ReferralService::syncOrder($order->fresh());                               // ni par un second appel

        $this->assertSame(1, ReferralCommission::count());
        $this->assertSame('available', $c->fresh()->status);
        $this->assertEquals(2500, $parrain->fresh()->referral_balance);
        $this->assertSame(1, ReferralLedgerEntry::where('type', 'commission_credit')->count());
    }

    public function test_cash_order_paid_on_delivery(): void
    {
        $parrain = $this->client();
        $order = $this->order($this->referred($parrain), 4000, 'cash');
        $order->update(['status' => 'delivered', 'payment_status' => 'paid']);
        $this->assertEquals(1000, $parrain->fresh()->referral_balance);
    }

    public function test_unpaid_failed_or_cancelled_orders_pay_nothing(): void
    {
        $parrain = $this->client();
        $filleul = $this->referred($parrain);

        $this->order($filleul)->update(['status' => 'delivered']);                  // livree mais jamais payee
        $this->order($filleul)->update(['payment_status' => 'failed']);
        $o = $this->order($filleul);
        $o->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        $o->update(['status' => 'cancelled']);

        $this->assertEquals(0, $parrain->fresh()->referral_balance);
        $this->assertSame(['cancelled'], ReferralCommission::pluck('status')->all());
    }

    public function test_refund_after_credit_reverses_the_commission(): void
    {
        $parrain = $this->client();
        $o = $this->order($this->referred($parrain), 8000);
        $o->update(['payment_status' => 'paid', 'status' => 'delivered']);
        $this->assertEquals(2000, $parrain->fresh()->referral_balance);

        $o->update(['status' => 'refunded', 'payment_status' => 'refunded']);
        $this->assertEquals(0, $parrain->fresh()->referral_balance);
        $this->assertSame('reversed', ReferralCommission::first()->status);
        $this->assertEquals([2000.0, -2000.0], ReferralLedgerEntry::orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());
    }

    public function test_orders_of_non_referred_users_pay_nothing(): void
    {
        $o = $this->order($this->client());
        $o->update(['payment_status' => 'paid', 'status' => 'delivered']);
        $this->assertSame(0, ReferralCommission::count());
    }

    /* ----- retraits ----- */

    public function test_withdrawal_reserves_amount_and_rejection_gives_it_back(): void
    {
        $parrain = $this->client();
        $this->order($this->referred($parrain), 10000)->update(['payment_status' => 'paid', 'status' => 'delivered']);

        $this->actingAs($parrain)->postJson('/api/referral/withdrawals', ['amount' => 5000, 'method' => 'mtn_momo', 'phone' => '677123456'])
            ->assertStatus(422); // solde 2500 insuffisant
        $this->actingAs($parrain)->postJson('/api/referral/withdrawals', ['amount' => 500, 'method' => 'mtn_momo', 'phone' => '677123456'])
            ->assertStatus(422); // sous le minimum
        $this->actingAs($parrain)->postJson('/api/referral/withdrawals', ['amount' => 2000, 'method' => 'mtn_momo', 'phone' => '677 12 34 56'])
            ->assertCreated()->assertJsonPath('stats.available_balance', 500);
        $this->actingAs($parrain)->postJson('/api/referral/withdrawals', ['amount' => 1000, 'method' => 'orange_money', 'phone' => '699123456'])
            ->assertStatus(422); // une seule demande en cours

        $admin = User::create(['name' => 'Admin', 'email' => 'a@t.cm', 'phone' => '600', 'password' => 'secret123', 'role' => 'admin', 'status' => 'active']);
        $w = ReferralWithdrawal::first();
        $this->assertSame('677123456', $w->phone);
        ReferralService::rejectWithdrawal($w, $admin, 'Numéro injoignable');
        ReferralService::rejectWithdrawal($w->fresh(), $admin, 'deux fois'); // sans effet
        $this->assertEquals(2500, $parrain->fresh()->referral_balance);

        $this->actingAs($parrain)->postJson('/api/referral/withdrawals', ['amount' => 2500, 'method' => 'orange_money', 'phone' => '699123456'])->assertCreated();
        ReferralService::markWithdrawalPaid(ReferralWithdrawal::latest('id')->first(), $admin, 'OM-123');
        $this->assertEquals(0, $parrain->fresh()->referral_balance);
        $this->assertSame(['paid', 'rejected'], ReferralWithdrawal::orderByDesc('id')->pluck('status')->all());
    }

    public function test_dashboard_api(): void
    {
        $parrain = $this->client();
        $f = $this->referred($parrain);
        $this->order($f, 10000)->update(['payment_status' => 'paid', 'status' => 'delivered']);
        $this->order($f, 6000)->update(['payment_status' => 'paid', 'status' => 'confirmed']);

        $this->actingAs($parrain)->getJson('/api/referral')->assertOk()
            ->assertJsonPath('code', $parrain->referral_code)
            ->assertJsonPath('stats.total_referrals', 1)
            ->assertJsonPath('stats.active_referrals', 1)
            ->assertJsonPath('stats.commission_transactions', 2)
            ->assertJsonPath('stats.total_earned', 2500)
            ->assertJsonPath('stats.pending_amount', 1500)
            ->assertJsonPath('stats.available_balance', 2500)
            ->assertJsonPath('referrals.0.name', 'Filleul')
            ->assertJsonMissingPath('referrals.0.email');
    }
}
