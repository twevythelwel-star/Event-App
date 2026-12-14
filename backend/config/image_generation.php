<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Image generation driver
    |--------------------------------------------------------------------------
    | 'sd_cli' shells out to a local stable-diffusion.cpp binary (offline, no
    | per-image cost). Set driver to null to disable generation entirely —
    | queued jobs then fail fast with a clear reason instead of hanging.
    */
    'driver' => env('IMAGE_GENERATION_DRIVER', 'sd_cli'),

    'sd_cli' => [
        'binary' => env('SD_CLI_BINARY', 'C:\\pinokio\\api\\local-ai-image-generator\\app\\backend\\win\\vulkan\\sd-cli.exe'),
        // A photorealistic Stable Diffusion 1.5 fine-tune, paired with Stability's MSE VAE for true colours.
        'model' => env('SD_CLI_MODEL', 'C:\\pinokio\\api\\local-ai-image-generator\\app\\models\\Realistic_Vision_V6.0_NV_B1_fp16.safetensors'),
        'vae' => env('SD_CLI_VAE', 'C:\\pinokio\\api\\local-ai-image-generator\\app\\models\\vae-ft-mse-840000-ema-pruned.safetensors'),
        // SD 1.5 models are trained at 512px; 768x512 is native 3:2 and fits integrated GPUs.
        'width' => (int) env('SD_CLI_WIDTH', 768),
        'height' => (int) env('SD_CLI_HEIGHT', 512),
        'steps' => (int) env('SD_CLI_STEPS', 25),
        'cfg_scale' => (float) env('SD_CLI_CFG_SCALE', 6.0),
        'sampling_method' => env('SD_CLI_SAMPLING_METHOD', 'dpm++2m'),
        'scheduler' => env('SD_CLI_SCHEDULER', 'karras'),
        'vae_on_cpu' => (bool) env('SD_CLI_VAE_ON_CPU', true),
        'timeout' => (int) env('SD_CLI_TIMEOUT', 1200),
        // Shared by every generated image unless the job overrides it. Readable text, brands and dull,
        // empty or gloomy scenes are pushed away so every image stays inviting.
        'negative_prompt' => env('SD_CLI_NEGATIVE', 'text, words, letters, writing, sign text, banner text, watermark, logo, brand name, label, signature, '
            .'swimsuit, bikini, underwear, lingerie, nudity, cleavage, revealing clothes, low-cut top, crop top, bare midriff, shirtless, blurry, out of focus, deformed face, distorted face, bad hands, extra fingers, extra limbs, cartoon, illustration, painting, 3d render, '
            .'dull, gloomy, grey, washed out, dark, empty, lonely, sad, bored, low quality, lowres, jpeg artifacts, identifiable real person, celebrity'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Prompt template
    |--------------------------------------------------------------------------
    | Every event image is a fun, vibrant, photorealistic scene that makes people want to come.
    | {scene} comes from the event's photo subject (subject_scenes), {city} and {light} from its place
    | and start time, {activities} from what happens there (activity_looks) and {food} from the first
    | dish on its own menu, so no two events share a brief.
    | The title is left out on purpose: the model would paint it as garbled lettering.
    */
    'prompt_template' => env(
        'IMAGE_PROMPT_TEMPLATE',
        'Vibrant joyful photo of {scene} in {city}, {light}{activities}{food}. Happy diverse people of all ages in modest colourful everyday clothes, '
        .'t-shirts, polo shirts and knee-length sundresses, smiling, laughing and dancing, '
        .'bright saturated colours, festive decorations, energetic celebratory atmosphere that makes you want to be there. '
        .'Photorealistic professional event photography, sharp focus, natural skin texture, 35mm lens, high detail.'
    ),

    // The scene for each photo subject (config/photo_library.php); 'default' covers anything else.
    'subject_scenes' => [
        'caribbean_food_festival' => 'a lively Caribbean food festival with colourful vendor tents, smoke rising from jerk drum grills and a cheerful crowd sampling food',
        'cultural_celebration' => 'an exuberant multicultural street celebration with colourful flags, traditional costumes, drummers and dancers',
        'cultural_heritage' => 'a proud community heritage day with traditional dress, live drumming, craft stalls and families dancing together',
        'outdoor_cookout' => 'a big backyard cookout party with smoking grills, picnic tables piled with food and friends cheering and dancing',
        'community_gathering' => 'a warm community block party with long shared tables, balloons, live music and neighbours laughing together',
        'international_food_festival' => 'a bustling international food festival with rows of bright food stalls from many countries and a crowd tasting dishes',
        'street_food_market' => 'a buzzing street food market under strings of festoon lights with sizzling food stalls and a happy crowd',
        'dancehall_event' => 'a packed open-air dancehall night with a sound system, coloured stage lights, haze and dancers mid-move',
        'jamaican_fish_fry' => 'a seaside Jamaican fish fry with platters of crispy fried fish and golden fried dough sticks, a beach bar and families dancing by the shore',
        'family_festival' => 'a sunny family festival with face painting, bouncy games, colourful food stands and kids laughing with their parents',
        'default' => 'a lively outdoor festival with colourful food stalls, live music on a small stage and a happy crowd',
    ],

    /*
    | What each kind of activity looks like, keyed by a word or phrase that may appear in the event's
    | tagline, summary, category, public activities or performer roles. The first two found, in the order
    | they appear, join the brief as {activities}, so the picture shows what actually happens there.
    */
    'activity_looks' => [
        'steel pan' => 'a steel pan band playing shiny steel drums',
        'gospel' => 'a joyful gospel choir in bright robes singing',
        'storytelling' => 'a storyteller entertaining a laughing seated crowd',
        'piñata' => 'children swinging at a colourful piñata',
        'pinata' => 'children swinging at a colourful piñata',
        'soca' => 'soca dancers waving colourful flags',
        'kompa' => 'couples dancing close to kompa music',
        'acoustic' => 'an acoustic guitarist performing on a small stage',
        'reggae' => 'a live reggae band playing on a small stage',
        'live band' => 'a live band playing on a small stage',
        'live music' => 'a live band playing on a small stage',
        'selector' => 'a DJ at a towering sound system',
        'dj' => 'a DJ at a towering sound system',
        'folk' => 'dancers in traditional costume performing',
        'performances' => 'dancers in traditional costume performing',
        'kids' => 'children playing games with painted faces',
        'family' => 'children playing games with painted faces',
        'string lights' => 'strings of glowing festoon lights overhead',
        'grill' => 'cooks tending smoking grills',
        'fryer' => 'cooks frying fish in big pans',
        'harbor' => 'boats on the harbour in the background',
        'vendors' => 'rows of busy food vendor stalls',
        'kitchens' => 'rows of busy food vendor stalls',
        'cuisines' => 'rows of busy food vendor stalls',
    ],

    /*
    |--------------------------------------------------------------------------
    | Checks on every generated event image
    |--------------------------------------------------------------------------
    | A picture is redrawn with a new seed, up to max_tries times, when it looks like another event's
    | image (perceptual hashes within similar_distance of 64 bits; unrelated photos sit about 32 apart)
    | or when it reads dull: too dark, too grey or too flat. Thresholds are set from the photos generated
    | for the demo events (decision 0016).
    */
    'checks' => [
        'max_tries' => (int) env('IMAGE_CHECK_MAX_TRIES', 3),
        'similar_distance' => (int) env('IMAGE_CHECK_SIMILAR_DISTANCE', 10),
        'min_brightness' => (float) env('IMAGE_CHECK_MIN_BRIGHTNESS', 70),
        'min_colourfulness' => (float) env('IMAGE_CHECK_MIN_COLOURFULNESS', 55),
        'min_contrast' => (float) env('IMAGE_CHECK_MIN_CONTRAST', 35),
    ],

    /*
    | What a dish looks like, keyed by its food type: the name of its menu photo (/images/<type>.jpg).
    | The model does not know Caribbean or regional dish names and guesses from the words, so an event's
    | signature dish is described by sight, as the whole phrase that sits in the foreground. A type missing
    | here falls back to "a delicious plate of <menu item name>".
    */
    'dish_looks' => [
        'jerk_chicken' => 'a plate of smoky charred jerk chicken quarters with grill marks, rice and peas and a slice of fried plantain',
        'escovitch_fish' => 'a whole crispy fried red snapper topped with bright pickled onions, carrots and scotch bonnet peppers',
        'crispy_island_wings' => 'a plate of glossy spicy grilled chicken wings with lime wedges',
        'jerk_pork' => 'a plate of sliced smoky jerk pork with crisp charred edges, rice and peas and a slice of fried plantain',
        'fried_fish' => 'a plate of golden crispy fried fish fillets with fried dumplings and lemon wedges',
        'jollof_rice' => 'a plate of bright orange-red jollof rice with grilled chicken and fried plantain',
        'ackee_saltfish' => 'a plate of soft yellow ackee, like scrambled egg, with flaked salted cod, peppers and onions, beside fried dumplings',
        'low_country_boil' => 'a heap of red shrimp, corn on the cob, red potatoes and smoked sausage spread on a table',
        'oxtail' => 'a plate of rich glossy brown braised oxtail stew with butter beans over rice',
        'feijoada' => 'a bowl of dark black bean stew with pork, white rice and orange slices',
        'momo_dumplings' => 'a plate of pleated steamed dumplings with a bright red dipping sauce',
        'brown_stew_chicken' => 'a plate of chicken pieces in a rich glossy gravy with carrots and peppers over white rice',
        'fried_snapper' => 'a whole golden crispy fried snapper with lime wedges and fresh salad',
        'cuban_sandwich' => 'a pressed toasted Cuban sandwich cut in half showing ham, roast pork, Swiss cheese and pickles',
    ],

    // Where raw generated files wait before they are validated and attached (storage/app path).
    'work_dir' => 'image-generation',

];
