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
        'model' => env('SD_CLI_MODEL', 'C:\\pinokio\\api\\local-ai-image-generator\\app\\models\\v1-5-pruned-emaonly.safetensors'),
        'width' => (int) env('SD_CLI_WIDTH', 1024),
        'height' => (int) env('SD_CLI_HEIGHT', 768),
        'steps' => (int) env('SD_CLI_STEPS', 20),
        'cfg_scale' => (float) env('SD_CLI_CFG_SCALE', 7.0),
        'vae_on_cpu' => (bool) env('SD_CLI_VAE_ON_CPU', true),
        'timeout' => (int) env('SD_CLI_TIMEOUT', 900),
        // Shared by every generated image unless the job overrides it.
        'negative_prompt' => env('SD_CLI_NEGATIVE', 'text, watermark, logo, signature, blurry, deformed, extra limbs, cartoon, illustration, oversaturated, identifiable real person, celebrity'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Prompt template
    |--------------------------------------------------------------------------
    | {title} {category} {venue} {city} are substituted per event. The suffix keeps
    | every generation photorealistic, diverse and free of branding or real people.
    */
    'prompt_template' => env(
        'IMAGE_PROMPT_TEMPLATE',
        'Professional commercial event photography of {title}: {category} at {venue}, {city}. '
        .'Candid crowd enjoying the event, natural lighting, realistic people and environment, '
        .'high-end magazine quality, shot on a full-frame camera.'
    ),

    // Where raw generated files wait before they are validated and attached (storage/app path).
    'work_dir' => 'image-generation',

];
