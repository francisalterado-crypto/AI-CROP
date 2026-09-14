<?php
/**
 * WPU BEE-CropToStock AI — Chat backend
 * Receives the conversation from the browser, calls the configured
 * LLM provider, and returns the assistant's reply as JSON.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$config = require __DIR__ . '/config.php';

/** Send a JSON error and stop. */
function cm_fail(int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    cm_fail(405, 'Method not allowed. Use POST.');
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body) || !isset($body['messages']) || !is_array($body['messages'])) {
    cm_fail(400, 'Invalid request. Expected JSON with a "messages" array.');
}

// Sanitize incoming messages -> user/assistant turns with optional images.
$history = [];
foreach ($body['messages'] as $m) {
    if (!is_array($m) || !isset($m['role'], $m['content'])) {
        continue;
    }
    $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
    $content = trim((string) $m['content']);
    $images = cm_sanitize_images($m['images'] ?? []);
    if ($content === '' && empty($images)) {
        continue;
    }
    if ($content !== '' && mb_strlen($content) > 6000) {
        $content = mb_substr($content, 0, 6000);
    }
    $entry = ['role' => $role, 'content' => $content];
    if (!empty($images)) {
        $entry['images'] = $images;
    }
    $history[] = $entry;
}

if (empty($history)) {
    cm_fail(400, 'No message content provided.');
}

// Keep only the most recent turns to control cost / context size.
$maxTurns = 20;
if (count($history) > $maxTurns) {
    $history = array_slice($history, -$maxTurns);
}

$provider = $config['provider'] ?? 'gemini';

$hasImages = false;
foreach ($history as $m) {
    if (!empty($m['images'])) {
        $hasImages = true;
        break;
    }
}
if ($hasImages && $provider !== 'gemini') {
    cm_fail(400, 'Photo analysis requires the Gemini provider. Open Settings and switch to Gemini, then try again.');
}

try {
    if ($provider === 'gemini') {
        try {
            $reply = cm_call_gemini($config, $history);
        } catch (RuntimeException $e) {
            // Text-only: fall back to free Groq when Gemini is busy, limited, or unavailable.
            if (!$hasImages && cm_can_openai_fallback($config) && cm_gemini_retryable($e->getMessage())) {
                $reply = cm_call_openai($config, $history);
                echo json_encode([
                    'reply'  => $reply,
                    'notice' => cm_fallback_notice($e->getMessage()),
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            throw $e;
        }
    } else {
        $reply = cm_call_openai($config, $history);
    }
} catch (Throwable $e) {
    cm_fail(502, cm_friendly_provider_error($provider, $e->getMessage()));
}

echo json_encode(['reply' => $reply], JSON_UNESCAPED_UNICODE);

/* ------------------------------------------------------------------ */
/* Provider implementations                                            */
/* ------------------------------------------------------------------ */

/**
 * Perform a JSON HTTP request via cURL and return [statusCode, decodedBody, rawBody].
 */
function cm_http(string $url, array $headers, array $payload): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is not enabled. Enable "extension=curl" in php.ini.');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Connection failed: ' . $err);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode($response, true);
    return [$status, is_array($decoded) ? $decoded : null, $response];
}

/** Validate and normalize base64 data-URL images from the browser. */
function cm_sanitize_images($images): array {
    if (!is_array($images)) {
        return [];
    }

    $out = [];
    foreach (array_slice($images, 0, 2) as $img) {
        if (!is_string($img)) {
            continue;
        }
        if (!preg_match('#^data:(image/(?:jpeg|png|webp|gif));base64,([A-Za-z0-9+/=\r\n]+)$#', $img, $m)) {
            continue;
        }
        $data = base64_decode(str_replace(["\r", "\n"], '', $m[2]), true);
        if ($data === false || strlen($data) > 4 * 1024 * 1024) {
            continue;
        }
        $out[] = ['mime' => $m[1], 'data' => base64_encode($data)];
    }
    return $out;
}

/** Default prompt when the user sends only a photo with no caption. */
function cm_image_only_prompt(array $images): string {
    $n = count($images);
    if ($n > 1) {
        return 'Please analyze these photos. Identify whether they show a crop/plant or a pet/animal. '
            . 'Describe visible disease, pest, or health symptoms; give likely causes with confidence level; '
            . 'and recommend practical next steps. Ask for clearer photos if needed.';
    }
    return 'Please analyze this photo. Identify whether it shows a crop/plant or a pet/animal. '
        . 'Describe visible disease, pest, or health symptoms; give likely causes with confidence level; '
        . 'and recommend practical next steps. Ask for a clearer photo if needed.';
}

/** Build Gemini content parts from text and optional images. */
function cm_gemini_parts(array $message): array {
    $parts = [];
    foreach ($message['images'] ?? [] as $img) {
        $parts[] = [
            'inlineData' => [
                'mimeType' => $img['mime'],
                'data'     => $img['data'],
            ],
        ];
    }

    $text = trim((string) ($message['content'] ?? ''));
    if ($text === '' && !empty($message['images'])) {
        $text = cm_image_only_prompt($message['images']);
    }
    if ($text !== '') {
        $parts[] = ['text' => $text];
    }
    return $parts;
}

/** Build OpenAI-compatible multimodal content from text and optional images. */
function cm_openai_content(array $message) {
    $images = $message['images'] ?? [];
    if (empty($images)) {
        return (string) ($message['content'] ?? '');
    }

    $parts = [];
    foreach ($images as $img) {
        $parts[] = [
            'type'      => 'image_url',
            'image_url' => ['url' => 'data:' . $img['mime'] . ';base64,' . $img['data']],
        ];
    }

    $text = trim((string) ($message['content'] ?? ''));
    if ($text === '') {
        $text = cm_image_only_prompt($images);
    }
    $parts[] = ['type' => 'text', 'text' => $text];
    return $parts;
}

/** Whether a saved Groq/OpenAI-compatible key can answer text-only chat. */
function cm_can_openai_fallback(array $config): bool {
    $key = $config['openai']['api_key'] ?? '';
    return $key !== '' && $key !== 'PASTE_YOUR_KEY_HERE';
}

/** True when another Gemini model or Groq fallback might work. */
function cm_gemini_retryable(string $message, int $status = 0): bool {
    $m = strtolower($message);
    if ($status === 429 || $status === 503 || $status === 502) {
        return true;
    }
    if (strpos($m, 'quota') !== false || strpos($m, '429') !== false) {
        return true;
    }
    if (strpos($m, 'high demand') !== false || strpos($m, 'overloaded') !== false) {
        return true;
    }
    if (strpos($m, 'try again') !== false || strpos($m, 'unavailable') !== false) {
        return true;
    }
    if (strpos($m, 'not found') !== false || strpos($m, 'does not exist') !== false) {
        return true;
    }
    if (strpos($m, 'shut down') !== false || strpos($m, 'deprecated') !== false) {
        return true;
    }
    if (strpos($m, 'gemini-2.0') !== false || strpos($m, 'gemini-2.5') !== false) {
        return true;
    }
    if (strpos($m, 'no longer available') !== false) {
        return true;
    }
    return false;
}

/** User-visible note when Groq answers instead of Gemini. */
function cm_fallback_notice(string $geminiError): string {
    $m = strtolower($geminiError);
    if (strpos($m, 'high demand') !== false || strpos($m, 'overloaded') !== false || strpos($m, 'try again') !== false) {
        return 'Gemini is busy — this reply used your free Groq key. Photo analysis still needs Gemini.';
    }
    if (strpos($m, 'quota') !== false || strpos($m, '429') !== false) {
        return 'Gemini free limit reached — this reply used Groq instead. Photo analysis still needs Gemini.';
    }
    return 'Gemini unavailable — this reply used your free Groq key. Photo analysis still needs Gemini.';
}

/** Ordered Gemini models to try (configured first, then free-tier fallbacks). */
function cm_gemini_model_candidates(array $config): array {
    $primary = cm_normalize_gemini_model((string) ($config['gemini']['model'] ?? 'gemini-3.6-flash'));
    $list = [$primary, 'gemini-3.6-flash'];
    return array_values(array_unique(array_filter($list)));
}

/** Short, actionable errors instead of raw API dumps. */
function cm_friendly_provider_error(string $provider, string $message): string {
    $m = strtolower($message);
    if ($provider === 'gemini') {
        if (strpos($m, 'gemini-2.0') !== false || strpos($m, 'gemini-2.5') !== false
            || strpos($m, 'no longer available') !== false
            || (strpos($m, 'quota') !== false && strpos($m, 'limit: 0') !== false)) {
            return 'That Gemini model is no longer available to new users. Reload this page — the app now uses gemini-3.6-flash. '
                . 'If it still fails, create a new key at aistudio.google.com/apikey (starts with AIza).';
        }
        if (strpos($m, 'quota') !== false || strpos($m, '429') !== false) {
            return 'Gemini free-tier limit reached. Wait about a minute, then try again. '
                . 'Text chat can use free Groq — switch provider in Settings, or reload and Groq may auto-answer.';
        }
        if (strpos($m, 'high demand') !== false || strpos($m, 'overloaded') !== false || strpos($m, 'try again later') !== false) {
            return 'Gemini is temporarily busy. Wait a minute and retry. '
                . 'For reliable free text chat, switch to Groq in Settings (you already have a Groq key saved). '
                . 'Photos still need Gemini when demand clears.';
        }
        if (strpos($m, 'api key') !== false || strpos($m, 'permission') !== false || strpos($m, 'invalid') !== false) {
            return 'Gemini API key problem. Open Settings and paste a key from aistudio.google.com/apikey (starts with AIza).';
        }
    }
    return 'Provider error: ' . $message;
}

/** Call an OpenAI-compatible /chat/completions endpoint. */
function cm_call_openai(array $config, array $history): string {
    $cfg = $config['openai'];
    $key = $cfg['api_key'] ?? '';
    if ($key === '' || $key === 'PASTE_YOUR_KEY_HERE') {
        throw new RuntimeException('No OpenAI-compatible API key set in config.php.');
    }

    $messages = [['role' => 'system', 'content' => $config['system_prompt']]];
    foreach ($history as $m) {
        $messages[] = [
            'role'    => $m['role'],
            'content' => cm_openai_content($m),
        ];
    }

    $url = rtrim($cfg['base_url'], '/') . '/chat/completions';
    [$status, $data, $raw] = cm_http($url, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $key,
    ], [
        'model'       => $cfg['model'],
        'messages'    => $messages,
        'temperature' => $config['temperature'],
        'max_tokens'  => $config['max_tokens'],
    ]);

    if ($status < 200 || $status >= 300) {
        $msg = $data['error']['message'] ?? ('HTTP ' . $status);
        throw new RuntimeException($msg);
    }

    $text = $data['choices'][0]['message']['content'] ?? null;
    if ($text === null) {
        throw new RuntimeException('Unexpected response: ' . mb_substr($raw, 0, 300));
    }
    return trim($text);
}

/** Call Google Gemini generateContent (tries current + fallback models). */
function cm_call_gemini(array $config, array $history): string {
    $cfg = $config['gemini'];
    $key = $cfg['api_key'] ?? '';
    if ($key === '' || $key === 'PASTE_YOUR_KEY_HERE') {
        throw new RuntimeException('No Gemini API key set in config.php.');
    }

    $contents = [];
    foreach ($history as $m) {
        $parts = cm_gemini_parts($m);
        if (empty($parts)) {
            continue;
        }
        $contents[] = [
            'role'  => $m['role'] === 'assistant' ? 'model' : 'user',
            'parts' => $parts,
        ];
    }

    $payload = [
        'systemInstruction' => ['parts' => [['text' => $config['system_prompt']]]],
        'contents'          => $contents,
        'generationConfig'  => [
            'temperature'     => $config['temperature'],
            'maxOutputTokens' => $config['max_tokens'],
        ],
    ];

    $lastError = 'Gemini request failed.';
    foreach (cm_gemini_model_candidates($config) as $model) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);

        [$status, $data, $raw] = cm_http($url, [
            'Content-Type: application/json',
        ], $payload);

        if ($status >= 200 && $status < 300) {
            $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if ($text === null) {
                $blocked = $data['promptFeedback']['blockReason'] ?? null;
                if ($blocked) {
                    throw new RuntimeException('Response blocked by safety filter (' . $blocked . ').');
                }
                throw new RuntimeException('Unexpected response: ' . mb_substr($raw, 0, 300));
            }
            return trim($text);
        }

        $lastError = $data['error']['message'] ?? ('HTTP ' . $status);
        if (!cm_gemini_retryable($lastError, $status)) {
            break;
        }
        // Brief pause before trying the next model on transient overload.
        if ($status === 503 || $status === 429 || stripos($lastError, 'high demand') !== false) {
            usleep(800000);
        }
    }

    throw new RuntimeException($lastError);
}
