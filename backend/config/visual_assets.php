<?php

/*
| The EventBite visual asset library: one manifest for every reusable graphic, with its alt text, where it is
| used and where it came from. Pages pick assets through App\Support\VisualAssets, never by hard-coded path.
|
| Rules (see docs/VISUAL_ASSET_LIBRARY.md):
| - Original artwork is drawn for EventBite in the brand palette and contains no people, faces, flags or
|   cultural symbols, so it fits any event without speaking for a culture.
| - Real event and food photography comes only from hosts. The bundled photos below are samples: they are always
|   labelled "Illustrative photo" (MenuItem::photoIsIllustrative) and never presented as a host's own food.
| - No generated or stock food photography is added to the library.
*/

return [
    // Category hero artwork (1600 × 900). Event categories map to these in VisualAssets::heroFor().
    'heroes' => [
        'festival' => ['file' => 'images/library/heroes/festival.svg', 'alt' => 'Festival artwork: bunting, lanterns and stage lights', 'source' => 'original'],
        'concert' => ['file' => 'images/library/heroes/concert.svg', 'alt' => 'Concert artwork: a lit stage with light beams and speakers', 'source' => 'original'],
        'food-festival' => ['file' => 'images/library/heroes/food-festival.svg', 'alt' => 'Food festival artwork: market stalls, string lights and steam', 'source' => 'original'],
        'party' => ['file' => 'images/library/heroes/party.svg', 'alt' => 'Party artwork: a mirror ball, neon arcs and confetti', 'source' => 'original'],
        'community' => ['file' => 'images/library/heroes/community.svg', 'alt' => 'Community artwork: long shared tables under a tree and string lights', 'source' => 'original'],
        'fish-fry' => ['file' => 'images/library/heroes/fish-fry.svg', 'alt' => 'Fish fry artwork: a seaside grill under string lights, with smoke rising past palm trees and the moon', 'source' => 'original'],
        'sound-system' => ['file' => 'images/library/heroes/sound-system.svg', 'alt' => 'Sound system artwork: a wall of speakers sending sound waves into crossing light beams', 'source' => 'original'],
        'cultural-celebration' => ['file' => 'images/library/heroes/cultural-celebration.svg', 'alt' => 'Cultural celebration artwork: colourful garlands and lanterns over a plaza, with drums and ribbons', 'source' => 'original'],
        'family-day' => ['file' => 'images/library/heroes/family-day.svg', 'alt' => 'Family day artwork: a sunny park with a picnic blanket, balloons, a kite and a shade tree', 'source' => 'original'],
        'live-performance' => ['file' => 'images/library/heroes/live-performance.svg', 'alt' => 'Live performance artwork: a stage with drawn curtains, a microphone stand and a guitar in a spotlight', 'source' => 'original'],
        'private-celebration' => ['file' => 'images/library/heroes/private-celebration.svg', 'alt' => 'Private celebration artwork: a dressed table with a tiered cake, candles, glasses and balloons', 'source' => 'original'],
        'food-and-music' => ['file' => 'images/library/heroes/food-and-music.svg', 'alt' => 'Food and music artwork: a lit food truck beside a small stage with speakers and music notes', 'source' => 'original'],
    ],

    // Which hero suits each event category, matched case-insensitively against words in the category. The first
    // match wins, so the more specific phrases ("fish fry", "food and music") come before the general ones ("food").
    'category_heroes' => [
        'fish fry' => 'fish-fry', 'fish-fry' => 'fish-fry', 'seafood' => 'fish-fry',
        'food and music' => 'food-and-music', 'food & music' => 'food-and-music', 'food truck' => 'food-and-music',
        'reggae' => 'sound-system', 'dancehall' => 'sound-system', 'sound system' => 'sound-system', 'soca' => 'sound-system',
        'food' => 'food-festival', 'market' => 'food-festival', 'cookout' => 'food-festival', 'tasting' => 'food-festival',
        'live' => 'live-performance', 'performance' => 'live-performance', 'theatre' => 'live-performance', 'theater' => 'live-performance', 'comedy' => 'live-performance', 'open mic' => 'live-performance',
        'music' => 'concert', 'concert' => 'concert', 'nightlife' => 'party', 'party' => 'party', 'dance' => 'party', 'club' => 'party',
        'birthday' => 'private-celebration', 'wedding' => 'private-celebration', 'anniversary' => 'private-celebration', 'private' => 'private-celebration', 'reunion' => 'private-celebration',
        'culture' => 'cultural-celebration', 'cultural' => 'cultural-celebration', 'heritage' => 'cultural-celebration', 'celebration' => 'cultural-celebration',
        'festival' => 'festival', 'carnival' => 'festival',
        'family' => 'family-day', 'kids' => 'family-day', 'children' => 'family-day', 'picnic' => 'family-day',
        'community' => 'community', 'fundraiser' => 'community', 'workshop' => 'community', 'sports' => 'community',
    ],
    'default_hero' => 'festival',

    // Dimensional feature illustrations (600 × 450).
    'illustrations' => [
        'ticket' => ['file' => 'images/library/illustrations/ticket.svg', 'alt' => 'A dimensional admission ticket with a QR code', 'source' => 'original'],
        'event' => ['file' => 'images/library/illustrations/event.svg', 'alt' => 'A dimensional calendar page with a location pin', 'source' => 'original'],
        'payment' => ['file' => 'images/library/illustrations/payment.svg', 'alt' => 'A phone and a payment card with a confirmed check mark', 'source' => 'original'],
        'food-order' => ['file' => 'images/library/illustrations/food-order.svg', 'alt' => 'A takeaway box and a covered bowl ready for pickup', 'source' => 'original'],
        'verification' => ['file' => 'images/library/illustrations/verification.svg', 'alt' => 'A shield with a check mark inside a QR scanning frame', 'source' => 'original'],
        'discover' => ['file' => 'images/library/illustrations/discover.svg', 'alt' => 'A folded map with event pins under a magnifying glass', 'source' => 'original'],
        'qr-scan' => ['file' => 'images/library/illustrations/qr-scan.svg', 'alt' => 'A phone scanning a ticket QR code', 'source' => 'original'],
        'fulfillment' => ['file' => 'images/library/illustrations/fulfillment.svg', 'alt' => 'A packed food bag marked ready beside a service bell', 'source' => 'original'],
        'analytics' => ['file' => 'images/library/illustrations/analytics.svg', 'alt' => 'A dashboard panel with rising bars, a trend line and a summary card', 'source' => 'original'],
        'staff' => ['file' => 'images/library/illustrations/staff.svg', 'alt' => 'Three staff passes on lanyards for gate, food and payments roles', 'source' => 'original'],
        'notifications' => ['file' => 'images/library/illustrations/notifications.svg', 'alt' => 'A bell with an unread badge beside message cards', 'source' => 'original'],
        'success' => ['file' => 'images/library/illustrations/success.svg', 'alt' => 'A large confirmed check mark with a ticket and confetti', 'source' => 'original'],
        'refund' => ['file' => 'images/library/illustrations/refund.svg', 'alt' => 'A payment card with a return arrow and coins coming back', 'source' => 'original'],
    ],

    // The brief's illustration subjects that an existing illustration already covers.
    'illustration_aliases' => [
        'buy-tickets' => 'ticket', 'secure-payment' => 'payment', 'food-customization' => 'food-order',
        'event-management' => 'event', 'ticket-verification' => 'verification', 'order-fulfillment' => 'fulfillment',
        'refund-processing' => 'refund', 'staff-management' => 'staff', 'event-analytics' => 'analytics',
    ],

    // Cuisine artwork (800 × 600): illustrated dishes for a whole cuisine, used for browsing by tradition. They show
    // a cuisine in general, never a particular vendor's dish, so they are not used as a menu item's photo.
    'cuisines' => [
        'caribbean' => ['file' => 'images/library/cuisines/caribbean.svg', 'alt' => 'Caribbean food artwork: grilled chicken with rice and peas, fried plantain and a fruit drink', 'source' => 'original'],
        'african' => ['file' => 'images/library/cuisines/african.svg', 'alt' => 'African food artwork: a shared platter of spiced rice, stews, flatbread and grilled skewers', 'source' => 'original'],
        'latin-american' => ['file' => 'images/library/cuisines/latin-american.svg', 'alt' => 'Latin American food artwork: tacos with salsa and lime, grilled corn and guacamole', 'source' => 'original'],
        'asian' => ['file' => 'images/library/cuisines/asian.svg', 'alt' => 'Asian food artwork: a noodle bowl with chopsticks, dumplings in a steamer and tea', 'source' => 'original'],
        'american' => ['file' => 'images/library/cuisines/american.svg', 'alt' => 'American food artwork: a stacked burger, fries and lemonade', 'source' => 'original'],
        'mediterranean' => ['file' => 'images/library/cuisines/mediterranean.svg', 'alt' => 'Mediterranean food artwork: a mezze board with hummus, olives, tomatoes, flatbread and skewers', 'source' => 'original'],
        'plant-based' => ['file' => 'images/library/cuisines/plant-based.svg', 'alt' => 'Vegetarian and vegan food artwork: a grain bowl with greens, avocado, chickpeas and roasted vegetables', 'source' => 'original'],
        'desserts-drinks' => ['file' => 'images/library/cuisines/desserts-drinks.svg', 'alt' => 'Desserts and drinks artwork: a layered cake slice, an ice cream cone and an iced fruit drink', 'source' => 'original'],
    ],

    // Which cuisine artwork fits each tradition in config/traditions.php. Traditions whose food the artwork would
    // misrepresent are left out on purpose and keep the plain abstract card art.
    'tradition_cuisines' => [
        'caribbean' => 'caribbean', 'african' => 'african', 'latin_american' => 'latin-american',
        'east_southeast_asian' => 'asian', 'southern_us' => 'american', 'middle_eastern' => 'mediterranean',
    ],

    // Decorative backgrounds: an aurora wash (1600 × 900) and a tiling ticket pattern (240 × 240).
    'backgrounds' => [
        'aurora' => ['file' => 'images/library/backgrounds/aurora.svg', 'alt' => '', 'source' => 'original'],
        'ticket-grid' => ['file' => 'images/library/backgrounds/ticket-grid.svg', 'alt' => '', 'source' => 'original'],
    ],

    // Empty-state illustrations (320 × 220); decorative next to the empty state's own title and text.
    'empty' => [
        'events' => ['file' => 'images/library/empty/no-events.svg', 'source' => 'original'],
        'tickets' => ['file' => 'images/library/empty/no-tickets.svg', 'source' => 'original'],
        'orders' => ['file' => 'images/library/empty/no-orders.svg', 'source' => 'original'],
        'notifications' => ['file' => 'images/library/empty/no-notifications.svg', 'source' => 'original'],
    ],

    // Bundled sample photography, catalogued by cuisine. Samples only: always labelled illustrative. Each photo shows
    // one dish, and `matches` lists the dish names it may stand for: App\Support\ImageSubjects shows it only on a
    // menu item whose name contains one of them, so a photo never illustrates a different food. Files not listed
    // here are never shown.
    'sample_photos' => [
        'jamaican' => [
            ['file' => 'images/jerk_chicken.jpg', 'dish' => 'Jerk chicken', 'matches' => ['jerk chicken']],
            ['file' => 'images/escovitch_fish.jpg', 'dish' => 'Escovitch fish', 'matches' => ['escovitch fish', 'escovitch snapper', 'fried escovitch']],
            ['file' => 'images/oxtail.jpg', 'dish' => 'Oxtail', 'matches' => ['oxtail']],
            ['file' => 'images/bammy.jpg', 'dish' => 'Bammy', 'matches' => ['bammy']],
            ['file' => 'images/caribbean_curry_goat.jpg', 'dish' => 'Curry goat', 'matches' => ['curry goat', 'curried goat']],
            ['file' => 'images/ackee_saltfish.jpg', 'dish' => 'Ackee and saltfish', 'matches' => ['ackee and saltfish', 'ackee & saltfish', 'ackee saltfish']],
            ['file' => 'images/festival.jpg', 'dish' => 'Festival', 'matches' => ['festival']],
            ['file' => 'images/fried_fish.jpg', 'dish' => 'Fried fish', 'matches' => ['fried fish']],
            ['file' => 'images/jerk_pork.jpg', 'dish' => 'Jerk pork', 'matches' => ['jerk pork']],
            ['file' => 'images/steamed_fish.jpg', 'dish' => 'Steamed fish', 'matches' => ['steamed fish']],
            ['file' => 'images/rice_and_peas.jpg', 'dish' => 'Rice and peas', 'matches' => ['rice and peas']],
            ['file' => 'images/jerk_wings.jpg', 'dish' => 'Jerk wings', 'matches' => ['jerk wings']],
        ],
        'caribbean' => [
            ['file' => 'images/fried_plantains_sides.jpg', 'dish' => 'Fried plantains', 'matches' => ['fried plantain', 'fried plantains', 'fried sweet plantains', 'sweet plantains']],
            ['file' => 'images/crispy_island_wings.jpg', 'dish' => 'Chicken wings', 'matches' => ['wings', 'chicken wings']],
            ['file' => 'images/fried_chicken.jpg', 'dish' => 'Fried chicken', 'matches' => ['fried chicken', 'chicken tenders']],
            ['file' => 'images/rum_punch.jpg', 'dish' => 'Rum punch', 'matches' => ['rum punch', 'fruit punch']],
            ['file' => 'images/tropical_island_smoothie.jpg', 'dish' => 'Fruit smoothie', 'matches' => ['smoothie']],
            ['file' => 'images/brown_stew_chicken.jpg', 'dish' => 'Brown stew chicken', 'matches' => ['brown stew chicken']],
            ['file' => 'images/conch_fritters.jpg', 'dish' => 'Conch fritters', 'matches' => ['conch fritters', 'conch']],
            ['file' => 'images/plantain_chips.jpg', 'dish' => 'Plantain chips', 'matches' => ['plantain chips']],
            ['file' => 'images/steamed_fish_veg.jpg', 'dish' => 'Steamed fish and vegetables', 'matches' => ['steamed fish and vegetables', 'steamed vegetable', 'steamed vegetables']],
            ['file' => 'images/garlic_shrimp.jpg', 'dish' => 'Garlic shrimp', 'matches' => ['garlic shrimp']],
            ['file' => 'images/fried_snapper.jpg', 'dish' => 'Fried snapper', 'matches' => ['fried snapper', 'fried red snapper']],
            ['file' => 'images/griot.jpg', 'dish' => 'Griot', 'matches' => ['griot']],
            ['file' => 'images/doubles.jpg', 'dish' => 'Doubles', 'matches' => ['doubles']],
            ['file' => 'images/roti.jpg', 'dish' => 'Roti', 'matches' => ['roti']],
        ],
        'latin_american' => [
            ['file' => 'images/yuca_fries.jpg', 'dish' => 'Yuca fries', 'matches' => ['yuca fries']],
            ['file' => 'images/cafe_con_leche.jpg', 'dish' => 'Cafe con leche', 'matches' => ['cafe con leche', 'café con leche']],
            ['file' => 'images/street_tacos.jpg', 'dish' => 'Street tacos', 'matches' => ['tacos', 'street tacos']],
            ['file' => 'images/empanadas.jpg', 'dish' => 'Empanadas', 'matches' => ['empanada', 'empanadas']],
            ['file' => 'images/arepas.jpg', 'dish' => 'Arepas', 'matches' => ['arepa', 'arepas']],
            ['file' => 'images/pupusas.jpg', 'dish' => 'Pupusas', 'matches' => ['pupusas']],
            ['file' => 'images/ropa_vieja.jpg', 'dish' => 'Ropa vieja', 'matches' => ['ropa vieja']],
            ['file' => 'images/pernil.jpg', 'dish' => 'Pernil', 'matches' => ['pernil']],
            ['file' => 'images/cuban_sandwich.jpg', 'dish' => 'Cuban sandwich', 'matches' => ['cuban sandwich']],
            ['file' => 'images/bifana.jpg', 'dish' => 'Bifana', 'matches' => ['bifana']],
            ['file' => 'images/feijoada.jpg', 'dish' => 'Feijoada', 'matches' => ['feijoada', 'black bean stew']],
            ['file' => 'images/pao_de_queijo.jpg', 'dish' => 'Pao de queijo', 'matches' => ['pao de queijo', 'pão de queijo']],
        ],
        'american' => [
            ['file' => 'images/fried_shrimp.jpg', 'dish' => 'Fried shrimp', 'matches' => ['fried shrimp']],
            ['file' => 'images/low_country_boil.jpg', 'dish' => 'Low country boil', 'matches' => ['low country boil', 'seafood boil']],
            ['file' => 'images/collard_greens.jpg', 'dish' => 'Collard greens', 'matches' => ['collard greens']],
            ['file' => 'images/smothered_chicken.jpg', 'dish' => 'Smothered chicken', 'matches' => ['smothered chicken']],
            ['file' => 'images/chicken_and_waffle.jpg', 'dish' => 'Chicken and waffle', 'matches' => ['chicken and waffle']],
            ['file' => 'images/mac_and_cheese.jpg', 'dish' => 'Mac and cheese', 'matches' => ['mac and cheese', 'macaroni pie', 'macaroni and cheese']],
            ['file' => 'images/bbq_sandwich.jpg', 'dish' => 'BBQ sandwich', 'matches' => ['bbq sandwich', 'smoked bbq']],
            ['file' => 'images/clam_chowder.jpg', 'dish' => 'Clam chowder', 'matches' => ['clam chowder']],
            ['file' => 'images/beef_patty.jpg', 'dish' => 'Beef patty', 'matches' => ['beef patty']],
            ['file' => 'images/kids_meal.jpg', 'dish' => 'Kids meal', 'matches' => ['kids meal']],
        ],
        'african' => [
            ['file' => 'images/jollof_rice.jpg', 'dish' => 'Jollof rice', 'matches' => ['jollof rice', 'jollof']],
            ['file' => 'images/puff_puff.jpg', 'dish' => 'Puff puff', 'matches' => ['puff puff', 'puff-puff']],
            ['file' => 'images/injera_vegetable.jpg', 'dish' => 'Injera platter', 'matches' => ['injera']],
        ],
        'asian' => [
            ['file' => 'images/chana_masala.jpg', 'dish' => 'Chana masala', 'matches' => ['chana masala']],
            ['file' => 'images/vegetable_curry.jpg', 'dish' => 'Vegetable curry', 'matches' => ['vegetable curry']],
            ['file' => 'images/momo_dumplings.jpg', 'dish' => 'Momo dumplings', 'matches' => ['momo dumplings', 'momo']],
            ['file' => 'images/vegetable_samosas.jpg', 'dish' => 'Vegetable samosas', 'matches' => ['samosas']],
            ['file' => 'images/pad_thai.jpg', 'dish' => 'Pad thai', 'matches' => ['pad thai']],
            ['file' => 'images/banh_mi.jpg', 'dish' => 'Banh mi', 'matches' => ['banh mi']],
            ['file' => 'images/fried_dumplings.jpg', 'dish' => 'Fried dumplings', 'matches' => ['fried dumplings', 'potstickers']],
            ['file' => 'images/pork_dumplings.jpg', 'dish' => 'Pork dumplings', 'matches' => ['pork dumplings', 'dumplings']],
        ],
        'middle_eastern' => [
            ['file' => 'images/falafel_wrap.jpg', 'dish' => 'Falafel wrap', 'matches' => ['falafel']],
        ],
        'drinks' => [
            ['file' => 'images/sweet_tea.jpg', 'dish' => 'Sweet tea', 'matches' => ['sweet tea']],
            ['file' => 'images/spiced_cider.jpg', 'dish' => 'Spiced cider', 'matches' => ['spiced cider', 'warm cider']],
            ['file' => 'images/fresh_lemonade.jpg', 'dish' => 'Fresh lemonade', 'matches' => ['lemonade', 'fresh lemonade']],
            ['file' => 'images/ginger_beer.jpg', 'dish' => 'Ginger beer', 'matches' => ['ginger beer']],
            ['file' => 'images/sorrel_drink.jpg', 'dish' => 'Sorrel drink', 'matches' => ['sorrel', 'hibiscus', 'bissap']],
            ['file' => 'images/carrot_juice.jpg', 'dish' => 'Carrot juice', 'matches' => ['carrot juice']],
            ['file' => 'images/passion_fruit_juice.jpg', 'dish' => 'Passion fruit juice', 'matches' => ['passion fruit juice']],
            ['file' => 'images/mango_lassi.jpg', 'dish' => 'Mango lassi', 'matches' => ['mango lassi']],
        ],
        'international' => [
            ['file' => 'images/arancini.jpg', 'dish' => 'Arancini', 'matches' => ['arancini']],
            ['file' => 'images/vegetable_rice_bowl.jpg', 'dish' => 'Vegetable rice bowl', 'matches' => ['vegetable rice bowl']],
            ['file' => 'images/steamed_vegetable_plate.jpg', 'dish' => 'Steamed vegetable plate', 'matches' => ['steamed vegetable plate']],
        ],
    ],
];
