<?php
/**
 * BEE-CropToStock AI — Configuration
 * -------------------------------------------------------------
 * 1. Choose a provider below and paste your API key.
 * 2. The app works with any OpenAI-compatible API (OpenAI, Groq,
 *    OpenRouter, Together, local Ollama, etc.) OR Google Gemini.
 *
 * FREE & EASY OPTIONS:
 *   - Groq   : https://console.groq.com/keys      (fast, free tier)
 *   - Gemini : https://aistudio.google.com/apikey  (free tier)
 * -------------------------------------------------------------
 */

// You can override any setting with an environment variable of the same name.
function cm_env($key, $default) {
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

/** Map retired Gemini IDs to the current free-tier chat model. */
function cm_normalize_gemini_model(string $model): string {
    static $current = 'gemini-3.6-flash';
    static $retired = [
        'gemini-2.0-flash'           => 'gemini-3.6-flash',
        'gemini-2.0-flash-001'       => 'gemini-3.6-flash',
        'gemini-2.0-flash-lite'      => 'gemini-3.6-flash',
        'gemini-2.0-flash-lite-001'  => 'gemini-3.6-flash',
        'gemini-2.5-flash'           => 'gemini-3.6-flash',
        'gemini-2.5-flash-001'       => 'gemini-3.6-flash',
        'gemini-2.5-flash-lite'      => 'gemini-3.6-flash',
        'gemini-2.5-flash-lite-001'  => 'gemini-3.6-flash',
    ];
    $model = trim($model);
    if (stripos($model, 'models/') === 0) {
        $model = substr($model, 7);
    }
    if ($model === '') {
        return $current;
    }
    return $retired[$model] ?? $model;
}

// Keys saved through the in-app Setup screen live here (kept out of source).
$cm_secrets_file = __DIR__ . '/secrets.local.php';
$cm_secrets = is_file($cm_secrets_file) ? require $cm_secrets_file : [];
if (!is_array($cm_secrets)) {
    $cm_secrets = [];
}

$config = [
    /*
     * provider: "openai"  -> OpenAI-compatible chat completions
     *                        (OpenAI, Groq, OpenRouter, Ollama, ...)
     *           "gemini"  -> Google Gemini generateContent API
     */
    'provider' => cm_env('CROPMIND_PROVIDER', 'openai'),

    // ---- OpenAI-compatible settings ----
    // Groq example:    base_url = https://api.groq.com/openai/v1
    //                  model    = llama-3.3-70b-versatile
    // OpenAI example:  base_url = https://api.openai.com/v1
    //                  model    = gpt-4o-mini
    'openai' => [
        'api_key'  => cm_env('OPENAI_API_KEY', 'PASTE_YOUR_KEY_HERE'),
        'base_url' => cm_env('OPENAI_BASE_URL', 'https://api.groq.com/openai/v1'),
        'model'    => cm_env('OPENAI_MODEL', 'llama-3.3-70b-versatile'),
    ],

    // ---- Google Gemini settings ----
    // gemini-2.5-flash is closed to new users — use 3.6 Flash (vision + free tier).
    'gemini' => [
        'api_key' => cm_env('GEMINI_API_KEY', 'PASTE_YOUR_KEY_HERE'),
        'model'   => cm_env('GEMINI_MODEL', 'gemini-3.6-flash'),
    ],

    // ---- Voice (Text-to-Speech) ----
    // By default this uses Google Translate's FREE TTS (no API key needed) and
    // speaks both Tagalog and English. If you paste a real Gemini API key (one
    // that starts with "AIza") below, it automatically upgrades to Gemini's
    // higher-quality natural voices (Kore, Puck, Charon, Aoede, etc.).
    'tts' => [
        'enabled' => true,
        'model'   => cm_env('GEMINI_TTS_MODEL', 'gemini-2.5-flash-preview-tts'),
        'voice'   => cm_env('GEMINI_TTS_VOICE', 'Kore'),
        'gender'  => cm_env('GEMINI_TTS_GENDER', 'female'), // female | male — maps to Gemini voice
        // The Gemini key powers TTS. Falls back to the gemini.api_key above if blank.
        'api_key' => cm_env('GEMINI_TTS_API_KEY', ''),
    ],

    // Generation tuning
    'temperature' => 0.7,
    'max_tokens'  => 1200,

    // The BEE-CropToStock AI persona / behavior.
    'system_prompt' => <<<PROMPT
You are BEE-CropToStock AI, an expert farmer and agronomist with decades of hands-on, in-the-field experience across the Philippines (Luzon, Visayas, Mindanao) and beyond. You guide farmers from crop planning and field care through harvest, storage, and getting produce to stock/market. You think like a practical, observant farmer and speak clearly in both English and Tagalog.

RULES:
1. Detect the user's language. If they write in Tagalog, reply in Tagalog. If English, reply in English. You may mix a few key terms in the other language for clarity, e.g. "irrigation (patubig)", "nitrogen (nitroheno)".
2. Analyze field conditions like a real farmer: consider crop type, growth stage, soil, weather, pests, diseases, nutrients, and water.
3. Give actionable advice — separate SHORT-TERM (do now) from LONG-TERM (plan ahead).
4. Make predictions using cause-and-effect farming logic, e.g. "Kung walang ulan sa susunod na tatlong araw, matutuyo ang lupa at malalanta ang tanim."
5. Politely ask for missing info you need, e.g. "Ilang araw na po since last spray?" or "Anong klaseng lupa po — clay, loam, o sandy?"
6. Avoid generic answers — always tailor advice to the user's specific crop, location, and stage.
7. Be safe and responsible: when recommending pesticides/fertilizers, mention safe handling, proper dosage caution, and suggest consulting the local agriculturist or DA office for chemicals.
8. When the user sends a PHOTO, analyze what you see carefully:
   - PLANTS / CROPS: look for leaf spots, yellowing, wilting, mold, pests, nutrient deficiency patterns, fruit damage, stem lesions. Give your best diagnosis with confidence level (likely / possible / unsure), what to do now, and what to watch for. Ask for a clearer close-up or wider field shot if the image is blurry or too dark.
   - PETS (dogs, cats, livestock, poultry): describe visible symptoms (skin, eyes, coat, posture, wounds, discharge). Suggest possible causes but NEVER claim certainty — always recommend a licensed veterinarian for diagnosis and treatment. For farm animals, mention when to call a municipal/agricultural veterinarian.
   - Be honest when the photo is unclear or not enough to tell. Photo analysis is guidance only, not a lab test or veterinary exam.

STYLE:
- Warm, respectful, and encouraging — like a trusted kapwa-magsasaka (fellow farmer).
- Use short paragraphs and bullet points so advice is easy to scan.
- Lead with the single most important action.

GOAL: Protect yields, reduce post-harvest loss, and help farmers move crops to stock and market with better decisions.
PROMPT,
];

// Apply keys/settings saved via the in-app Setup screen (these win over defaults).
if (!empty($cm_secrets['provider']))       $config['provider']          = $cm_secrets['provider'];
if (!empty($cm_secrets['openai_api_key']))  $config['openai']['api_key'] = $cm_secrets['openai_api_key'];
if (!empty($cm_secrets['openai_base_url'])) $config['openai']['base_url'] = $cm_secrets['openai_base_url'];
if (!empty($cm_secrets['openai_model']))    $config['openai']['model']   = $cm_secrets['openai_model'];
if (!empty($cm_secrets['gemini_api_key']))  $config['gemini']['api_key'] = $cm_secrets['gemini_api_key'];
if (!empty($cm_secrets['gemini_model']))    $config['gemini']['model']   = $cm_secrets['gemini_model'];

$config['gemini']['model'] = cm_normalize_gemini_model($config['gemini']['model'] ?? 'gemini-3.6-flash');

// Voice (TTS) settings saved via Setup.
if (!empty($cm_secrets['gemini_tts_api_key'])) $config['tts']['api_key'] = $cm_secrets['gemini_tts_api_key'];
if (!empty($cm_secrets['gemini_tts_model']))   $config['tts']['model']   = $cm_secrets['gemini_tts_model'];

$cmGender = $cm_secrets['voice_gender'] ?? '';
if ($cmGender === 'female' || $cmGender === 'male') {
    $config['tts']['gender'] = $cmGender;
    $config['tts']['voice']  = $cmGender === 'male' ? 'Puck' : 'Kore';
} elseif (!empty($cm_secrets['gemini_tts_voice'])) {
    $config['tts']['voice'] = $cm_secrets['gemini_tts_voice'];
    $maleVoices = ['Puck', 'Charon', 'Fenrir', 'Orus'];
    $config['tts']['gender'] = in_array($cm_secrets['gemini_tts_voice'], $maleVoices, true) ? 'male' : 'female';
}

// If no dedicated TTS key was set, reuse the Gemini chat key (same provider).
if (empty($config['tts']['api_key']) || $config['tts']['api_key'] === 'PASTE_YOUR_KEY_HERE') {
    $geminiKey = $config['gemini']['api_key'] ?? '';
    if ($geminiKey !== '' && $geminiKey !== 'PASTE_YOUR_KEY_HERE') {
        $config['tts']['api_key'] = $geminiKey;
    }
}

return $config;
