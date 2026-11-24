<?php

/*
|--------------------------------------------------------------------------
| Event photography library
|--------------------------------------------------------------------------
|
| The kinds of event the library holds photographs of. A host picks one for their event ("What kind of event is
| this?"), and an approved photo of that kind is shown, labelled "Illustrative photo", only when the event has no
| flyer of its own. Each subject has a brief for producing its photographs (by a photographer, a stock library or a
| generator) that meets the standards below.
|
| Photos are added and approved in the admin console (Photo library). Nothing here is a photograph of a real
| EventBite event, venue, vendor, customer or partnership, and pages never say it is.
|
*/

$common = 'Documentary-style professional event photograph, natural available light, realistic skin texture, natural '
    .'expressions and candid poses, anatomically correct hands and faces, varied ages, body types and Caribbean and '
    .'American diversity, no duplicated people. No visible text, signs, banners, logos, brand names, watermarks or '
    .'recognisable real venues or landmarks. 3:2 landscape, 50mm look, shallow depth of field.';

return [
    // Minimum size accepted for library photos (they are shown large: hero and cards).
    'min_width' => 1600,
    'min_height' => 1000,

    'groups' => [
        'music' => 'Music and entertainment',
        'food' => 'Food and cultural events',
        'community' => 'Community and family events',
        'private' => 'Private and premium events',
        'venues' => 'Venues and settings',
    ],

    // What a reviewer confirms before approving a photo (each must be ticked).
    'standards' => [
        'genuine' => 'Looks like a genuine professional photograph of this kind of event',
        'people' => 'Realistic people with natural expressions, anatomy and proportions; no duplicated people, distorted hands or artificial faces',
        'subject' => 'Shows the actual type of event it is filed under',
        'setting' => 'Believable lighting, venue, crowd and stage equipment for this kind of event',
        'no_text' => 'No fake event logos, promotional text, brand names or watermarks',
        'no_real_venue' => 'Does not depict, or suggest, a real named venue or real named event',
        'rights' => 'The licence allows commercial use, and consent or a model release covers any identifiable people',
    ],

    'subjects' => [
        // Music and entertainment
        'reggae_concert' => ['group' => 'music', 'label' => 'Reggae concert',
            'brief' => "Outdoor evening reggae concert: a live band on a modest stage with warm stage lights, bass player and singer mid-performance, an audience of all ages swaying with arms raised, palm trees silhouetted against dusk. {$common}"],
        'dancehall_event' => ['group' => 'music', 'label' => 'Dancehall event',
            'brief' => "Energetic dancehall night: a selector at a sound system with stacked speaker boxes, dancers in a circle mid-move, coloured lights and haze, crowd cheering. {$common}"],
        'live_band' => ['group' => 'music', 'label' => 'Live band',
            'brief' => "Live band performing in a mid-size venue: drummer, guitarist and singer under warm spotlights, cables and amplifiers visible, audience close to the stage. {$common}"],
        'dj_set' => ['group' => 'music', 'label' => 'DJ set',
            'brief' => "DJ performing at decks with headphones on one ear, hands on the mixer, crowd dancing in front under moving lights. {$common}"],
        'music_festival' => ['group' => 'music', 'label' => 'Music festival',
            'brief' => "Daytime outdoor music festival: a large crowd on grass in front of a big stage with lighting rig and screens, people in summer clothes, flags without text. {$common}"],
        'outdoor_concert' => ['group' => 'music', 'label' => 'Outdoor concert',
            'brief' => "Open-air concert at golden hour in a park: people on blankets and standing near the stage, musicians performing, string lights. {$common}"],
        'nightlife' => ['group' => 'music', 'label' => 'Nightlife event',
            'brief' => "Upscale nightlife evening: friends laughing at a lounge bar with cocktails, soft neon accents without text, dance floor in the background. {$common}"],
        'rooftop_party' => ['group' => 'music', 'label' => 'Rooftop party',
            'brief' => "Rooftop party at sunset: friends dancing and talking on an open-air terrace with string lights and plants, a city skyline softly out of focus with no recognisable buildings. {$common}"],
        'arts_entertainment' => ['group' => 'music', 'label' => 'Art, dance and entertainment',
            'brief' => "Live dance performance on a small outdoor stage: dancers mid-move in colourful costumes, an audience watching from benches, painted backdrop without text. {$common}"],

        // Food and cultural events
        'jamaican_fish_fry' => ['group' => 'food', 'label' => 'Jamaican fish fry',
            'brief' => "Seaside Jamaican fish fry at dusk: whole fried snapper with escovitch pickle and festival dumplings on a cook's table, vendors frying fish in large pots, families eating at picnic tables near the beach. {$common}"],
        'caribbean_food_festival' => ['group' => 'food', 'label' => 'Caribbean food festival',
            'brief' => "Caribbean food festival: jerk chicken on oil-drum grills with smoke, curry goat and rice and peas being served, festival-goers queuing at vendor tents. {$common}"],
        'international_food_festival' => ['group' => 'food', 'label' => 'International food festival',
            'brief' => "International food festival: a row of vendor tents serving dishes from several cuisines, people sharing plates at communal tables. {$common}"],
        'cultural_celebration' => ['group' => 'food', 'label' => 'Cultural celebration',
            'brief' => "Cultural celebration: dancers in traditional costumes performing in an open square, drummers, smiling spectators. {$common}"],
        'outdoor_cookout' => ['group' => 'food', 'label' => 'Outdoor cookout',
            'brief' => "Backyard cookout: friends and family around a grill with skewers and corn, coolers and folding chairs, afternoon sun. {$common}"],
        'street_food_market' => ['group' => 'food', 'label' => 'Street food market',
            'brief' => "Evening street food market: stalls lit by string lights, cooks plating food, customers browsing and eating. {$common}"],
        'food_vendor_gathering' => ['group' => 'food', 'label' => 'Food vendor gathering',
            'brief' => "Food vendor gathering: several food trucks and tents in a lot, vendors handing food to customers, people eating standing. {$common}"],

        // Community and family events
        'family_festival' => ['group' => 'community', 'label' => 'Family festival',
            'brief' => "Daytime family festival: parents and children at activity stations, face painting, bubbles, grassy park. {$common}"],
        'community_gathering' => ['group' => 'community', 'label' => 'Community gathering',
            'brief' => "Neighbourhood community gathering: people of all ages chatting around tables under shade tents, food being shared. {$common}"],
        'outdoor_picnic' => ['group' => 'community', 'label' => 'Outdoor picnic',
            'brief' => "Family picnic in a park: blankets, baskets and fruit, children playing nearby, relaxed adults, dappled sunlight. No stage, no band, no DJ. {$common}"],
        'cultural_heritage' => ['group' => 'community', 'label' => 'Cultural heritage event',
            'brief' => "Cultural heritage day: elders showing traditional crafts to young people, handmade goods on tables, storytelling. {$common}"],
        'community_fundraiser' => ['group' => 'community', 'label' => 'Community fundraising event',
            'brief' => "Community fundraiser: volunteers serving food at a bake-and-food table, families donating, cheerful outdoor setting. No visible charity names or logos. {$common}"],
        'family_entertainment_day' => ['group' => 'community', 'label' => 'Family entertainment day',
            'brief' => "Family entertainment day: children watching a magician or entertainer, parents laughing, games and bouncy castle in the background. {$common}"],
        'sports_outdoor' => ['group' => 'community', 'label' => 'Sports and outdoor activities',
            'brief' => "Community sports day in a park: a friendly football match on grass, families cheering from the sideline with coolers and folding chairs, bright afternoon light, plain kits without logos or numbers. {$common}"],

        // Private and premium events
        'wedding' => ['group' => 'private', 'label' => 'Wedding',
            'brief' => "Wedding reception: couple's first dance under string lights, guests smiling at round tables with floral centrepieces. {$common}"],
        'birthday_celebration' => ['group' => 'private', 'label' => 'Birthday celebration',
            'brief' => "Birthday celebration: friends gathered around a cake with candles, laughter, balloons without text. {$common}"],
        'formal_dinner' => ['group' => 'private', 'label' => 'Formal dinner',
            'brief' => "Formal dinner: long table with white linen, candles and plated courses, guests in evening wear in conversation. {$common}"],
        'private_party' => ['group' => 'private', 'label' => 'Private party',
            'brief' => "Private house party: friends dancing and talking in a stylish living room or terrace, evening lights. {$common}"],
        'vip_experience' => ['group' => 'private', 'label' => 'VIP entertainment experience',
            'brief' => "VIP lounge at a concert: guests on a raised terrace with table service overlooking a stage and crowd. {$common}"],
        'corporate_event' => ['group' => 'private', 'label' => 'Corporate event',
            'brief' => "Corporate evening event: colleagues networking with drinks in a modern event space, speaker at a lectern in the background. No company names or logos. {$common}"],
        // Venues and settings: where the event happens. A host picks the setting that matches their event;
        // the photo illustrates the kind of place, never a named venue.
        'venue_beach' => ['group' => 'venues', 'label' => 'Beach or waterfront',
            'brief' => "Beachside event setting: sand, gentle surf and a casual gathering area with a few food tables and string lights, golden-hour light, palm trees. No piers or buildings that look like a real named resort. {$common}"],
        'venue_rooftop' => ['group' => 'venues', 'label' => 'Rooftop or terrace',
            'brief' => "Rooftop terrace party setting: open-air deck with string lights, planters and a small bar area, distant city skyline soft and out of focus with no recognisable buildings. {$common}"],
        'venue_ballroom' => ['group' => 'venues', 'label' => 'Ballroom or banquet hall',
            'brief' => "Banquet hall or ballroom setting: round tables with white linen and simple floral centrepieces, warm chandeliers, a small stage or dance floor at one end, guests mingling in evening wear. {$common}"],
        'venue_park' => ['group' => 'venues', 'label' => 'Park or garden',
            'brief' => "Park or garden event setting: green lawn, shade trees, a few folding tables and a small stage or picnic area, families and friends relaxing in daylight. {$common}"],
        'venue_nightclub' => ['group' => 'venues', 'label' => 'Nightclub or dance hall',
            'brief' => "Nightclub or dance hall setting: a dance floor with people mid-dance, a DJ booth with lights, bar glow in the background, energetic but not explicit. {$common}"],
        'venue_street' => ['group' => 'venues', 'label' => 'Street or boardwalk',
            'brief' => "Street festival or boardwalk setting: a pedestrian street or seaside promenade with vendor stalls, string lights and people browsing and eating, evening or late afternoon. No readable shop signs. {$common}"],
        'venue_backyard' => ['group' => 'venues', 'label' => 'Backyard or home',
            'brief' => "Backyard or home celebration setting: a fenced yard or patio with a grill, folding tables, string lights and guests relaxing, warm evening light. {$common}"],
        'venue_community_hall' => ['group' => 'venues', 'label' => 'Community hall or church',
            'brief' => "Community hall or church hall setting: a simple indoor room with folding chairs, a stage area, food tables along one wall, a community gathering in progress. {$common}"],
        'venue_festival_grounds' => ['group' => 'venues', 'label' => 'Festival grounds or field',
            'brief' => "Open festival grounds setting: a large grass field with a main stage and lighting rig in the distance, food vendor tents, people spread across the field in daylight. {$common}"],
        'venue_harbor' => ['group' => 'venues', 'label' => 'Harbor or marina',
            'brief' => "Harbor or marina event setting: dockside promenade with boats moored, bunting and food stalls, guests walking along the waterfront at sunset. {$common}"],
        'venue_indoor_hall' => ['group' => 'venues', 'label' => 'Indoor venue or convention centre',
            'brief' => "Indoor venue setting: a modern hall with high ceilings, exhibitor or food stalls, people walking between booths, bright even lighting, no readable signage. {$common}"],
        'venue_resort' => ['group' => 'venues', 'label' => 'Resort or poolside',
            'brief' => "Resort poolside setting: a pool deck with loungers, a cabana or two, tropical plants and soft daylight, guests relaxing with drinks. No recognisable resort branding. {$common}"],
    ],
];
