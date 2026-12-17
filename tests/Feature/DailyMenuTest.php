<?php

namespace Tests\Feature;

use App\Filament\Resources\MenuItemResource\Pages\CreateMenuItem;
use App\Models\Address;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class DailyMenuTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;
    private MenuItem $everyDay;
    private MenuItem $monday;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->restaurant = Restaurant::create([
            'name' => 'Estuaire', 'slug' => 'estuaire', 'phone' => '691876209', 'address' => 'Bafoussam',
            'latitude' => 5.48, 'longitude' => 10.41, 'is_active' => true, 'is_open' => true, 'delivery_fee' => 500,
        ]);
        $cat = MenuCategory::create(['restaurant_id' => $this->restaurant->id, 'name' => 'Plats']);
        $base = ['restaurant_id' => $this->restaurant->id, 'menu_category_id' => $cat->id, 'is_available' => true];
        $this->monday = MenuItem::create($base + ['name' => 'Taro du lundi', 'price' => 1500, 'available_days' => [1, 3]]);
        $this->everyDay = MenuItem::create($base + ['name' => 'Omelette', 'price' => 500]);
    }

    private function onDay(string $date): void
    {
        // 23h UTC = minuit au Cameroun : on vérifie le décalage horaire
        Carbon::setTestNow(Carbon::parse($date, 'UTC'));
    }

    public function test_menu_marks_dishes_of_other_days_unavailable(): void
    {
        $this->onDay('2026-11-17 10:00'); // mardi
        $items = collect($this->getJson("/api/restaurants/{$this->restaurant->id}/menu")->assertOk()
            ->assertJsonPath('today', 'mardi')->json('menu.0.items'));

        $this->assertSame(['Omelette', 'Taro du lundi'], $items->pluck('name')->all()); // plats du jour d'abord
        $taro = $items->firstWhere('name', 'Taro du lundi');
        $this->assertFalse($taro['is_available']);
        $this->assertSame('lundi et mercredi', $taro['available_days_label']);
        $this->assertTrue($items->firstWhere('name', 'Omelette')['is_available']);

        $this->onDay('2026-11-16 10:00'); // lundi
        $taro = collect($this->getJson("/api/restaurants/{$this->restaurant->id}/menu")->json('menu.0.items'))->firstWhere('name', 'Taro du lundi');
        $this->assertTrue($taro['is_available']);
    }

    public function test_uses_cameroon_time(): void
    {
        $this->onDay('2026-11-15 23:30'); // dimanche 23h30 UTC = lundi 00h30 à Bafoussam
        $this->assertSame(1, MenuItem::today());
    }

    public function test_order_refuses_dish_not_served_today(): void
    {
        $client = User::create(['name' => 'Client', 'email' => 'c@test.cm', 'phone' => '699887766', 'password' => Hash::make('secret123'), 'role' => 'client', 'status' => 'active']);
        $address = Address::create(['user_id' => $client->id, 'label' => 'Maison', 'address' => 'Tamdja', 'latitude' => 5.47, 'longitude' => 10.42]);
        $payload = fn () => ['restaurant_id' => $this->restaurant->id, 'address_id' => $address->id, 'payment_method' => 'cash',
            'items' => [['menu_item_id' => $this->monday->id, 'quantity' => 1]]];

        $this->onDay('2026-11-17 10:00'); // mardi
        $this->actingAs($client)->postJson('/api/orders', $payload())->assertStatus(422)
            ->assertJsonFragment(['message' => "Le plat 'Taro du lundi' n'est servi que le lundi et mercredi. Retirez-le du panier."]);

        $this->onDay('2026-11-18 10:00'); // mercredi
        $this->actingAs($client)->postJson('/api/orders', $payload())->assertCreated();
    }

    public function test_admin_sets_days_from_the_form(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'a@test.cm', 'phone' => '690000001', 'password' => Hash::make('secret123'), 'role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin);

        Livewire::test(CreateMenuItem::class)
            ->fillForm([
                'restaurant_id' => $this->restaurant->id,
                'menu_category_id' => $this->monday->menu_category_id,
                'name' => 'Okok du vendredi', 'price' => 2000,
                'available_days' => ['5'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([5], MenuItem::where('name', 'Okok du vendredi')->first()->available_days);
    }
}
