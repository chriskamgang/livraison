<?php

// Menus envoyés par Samantha sur WhatsApp (15 et 17/11/2026).
// Lancer une seule fois : php artisan tinker database/scripts/menus_samantha_2026_11.php
// Les plats déjà présents (même nom dans le même restaurant) ne sont pas recréés.

use App\Models\MenuCategory;
use App\Models\MenuItem;

$LUN = 1; $MAR = 2; $MER = 3; $JEU = 4; $VEN = 5;

$add = function (int $restaurantId, string $category, array $items) {
    $cat = MenuCategory::firstOrCreate(
        ['restaurant_id' => $restaurantId, 'name' => $category],
        ['is_active' => true, 'sort_order' => 0]
    );
    foreach ($items as [$name, $price, $days, $desc]) {
        $exists = MenuItem::where('restaurant_id', $restaurantId)->where('name', $name)->first();
        if ($exists) {
            echo "  = déjà là : {$name}\n";
            continue;
        }
        MenuItem::create([
            'restaurant_id'    => $restaurantId,
            'menu_category_id' => $cat->id,
            'name'             => $name,
            'description'      => $desc,
            'price'            => $price,
            'available_days'   => $days,
            'is_available'     => true,
        ]);
        echo "  + {$name} ({$price} F)\n";
    }
};

// Restaurant de l'estuaire (23) — liste du 17/11
echo "Restaurant de l'estuaire\n";
$add(23, 'menu', [
    ['Spaghettis sautés', 500, null, null],
    ['Haricots frits et complément', 500, null, null],
    ['Purée et pain', 500, null, null],
    ['Crêpes nature', 150, null, null],
    ['Brochette de porc / poulet', 200, null, null],
    ['Crêpes au chocolat', 200, null, null],
]);

// LE MAN'S (16) — menu par jour du 15/11
echo "LE MAN'S\n";
$add(16, 'Menu du jour', [
    ['Riz sauce arachide', 3000, [$LUN], null],
    ['Foufou et Eru', 3000, [$LUN], null],
    ['Mbongo Tchobi plantain / riz', 3000, [$MAR], 'Avec plantain ou riz'],
    ['Ndolè plantain mûr', 3000, [$MAR], null],
    ['Okok sucré', 2000, [$MER], null],
    ['Okok salé', 3000, [$MER], null],
    ['Macabo râpé sauce d\'arachide', 3000, [$MER], null],
    ['Koki plantain mûr', 1500, [$JEU], '1500 F ou 2000 F selon la portion'],
    ['Couscous et légumes pistache', 3000, [$JEU], null],
    ['Couscous gombo', 3000, [$JEU], null],
    ['Kondrè', 3000, [$VEN], null],
    ['Riz sauté poulet', 2000, [$VEN], null],
    ['Riz sauté Mbounga', 1500, [$VEN], null],
]);

// Restaurant le plaisir (18) — du lundi au vendredi
echo "Restaurant le plaisir\n";
$add(18, 'Spécialités', [
    ['Taro', 2000, [$LUN, $MAR, $MER, $JEU, $VEN], null],
    ['Eru', 2000, [$LUN, $MAR, $MER, $JEU, $VEN], null],
    ['Couscous légumes', 2000, [$LUN, $MAR, $MER, $JEU, $VEN], null],
]);

echo "Terminé.\n";
