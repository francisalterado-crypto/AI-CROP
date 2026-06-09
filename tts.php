<?php
/**
 * BEE-CropToStock AI — Text-to-Speech endpoint
 * Turns reply text into playable audio and streams it back to the browser.
 *
 * Two providers, picked automatically:
 *   1. Google Translate TTS  — FREE, no API key needed. Default. Returns MP3
 *      and speaks Tagalog (tl) and English (en) naturally enough for replies.
 *      Limit: ~200 chars/request, so we chunk the text and stitch the MP3s.
 *   2. Google Gemini TTS      — higher quality, used ONLY if a valid Gemini API
 *      key (starts with "AIza") is configured. Returns raw PCM we wrap as WAV.
 *
 * On any failure this returns a small JSON error (non-audio Content-Type), which
 * tells the frontend to fall back to the browser's built-in SpeechSynthesis.
 */

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');

$config = require __DIR__ . '/config.php';

/** Send a JSON error (non-audio) and stop, so the client falls back to browser TTS. */
function tts_fail(int $code, string $message): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    tts_fail(405, 'Method not allowed. Use POST.');
}

$tts = $config['tts'] ?? [];
if (empty($tts['enabled'])) {
    tts_fail(503, 'Cloud voice is disabled.');
}

if (!function_exists('curl_init')) {
    tts_fail(500, 'PHP cURL extension is not enabled.');
}

$body = json_decode(file_get_contents('php://input'), true);
$text = is_array($body) ? trim((string) ($body['text'] ?? '')) : '';
if ($text === '') {
    tts_fail(400, 'No text provided.');
}
if (mb_strlen($text) > 5000) {
    $text = mb_substr($text, 0, 5000);
}

// A real Gemini key (starts with "AIza") unlocks the higher-quality voice.
// Anything else (empty, placeholder, OAuth-style "AQ." tokens) falls through
// to the free Google Translate voice so audio always works.
$geminiKey = trim((string) ($tts['api_key'] ?? ''));
$useGemini = (stripos($geminiKey, 'AIza') === 0);

if ($useGemini) {
    tts_speak_gemini($text, $tts, $geminiKey);
} else {
    tts_speak_google_translate($text);
}

/* ------------------------------------------------------------------ */
/* Free provider: Google Translate TTS (no API key required)           */
/* ------------------------------------------------------------------ */

function tts_speak_google_translate(string $text): void {
    $lang   = tts_is_tagalog($text) ? 'tl' : 'en';
    $chunks = tts_chunk($text, 190);
    if (!$chunks) {
        tts_fail(400, 'Nothing to speak.');
    }

    $parts = tts_fetch_translate_chunks($chunks, $lang);
    $mp3   = implode('', $parts);

    header('Content-Type: audio/mpeg');
    header('Content-Length: ' . strlen($mp3));
    header('Cache-Control: no-store');
    echo $mp3;
    exit;
}

/** Build a cURL handle for one Google Translate TTS chunk. */
function tts_translate_curl(string $chunk, string $lang) {
    $url = 'https://translate.google.com/translate_tts'
        . '?ie=UTF-8&client=tw-ob&total=1&idx=0'
        . '&tl=' . rawurlencode($lang)
        . '&q='  . rawurlencode($chunk)
        . '&textlen=' . mb_strlen($chunk);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        // The endpoint refuses requests without a normal browser User-Agent.
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
                . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Referer: https://translate.google.com/',
        ],
    ]);
    return $ch;
}

/** Fetch one chunk and validate the response. */
function tts_fetch_translate_chunk(string $chunk, string $lang): string {
    $ch = tts_translate_curl($chunk, $lang);
    $part   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if ($part === false) {
        tts_fail(502, 'Voice connection failed: ' . $err);
    }
    if ($status < 200 || $status >= 300 || $part === '') {
        tts_fail(502, 'Voice provider returned HTTP ' . $status . '.');
    }
    return $part;
}

/** Fetch all chunks in parallel so long replies don't wait on each sentence. */
function tts_fetch_translate_chunks(array $chunks, string $lang): array {
    if (count($chunks) === 1) {
        return [tts_fetch_translate_chunk($chunks[0], $lang)];
    }

    $mh      = curl_multi_init();
    $handles = [];
    foreach ($chunks as $i => $chunk) {
        $handles[$i] = tts_translate_curl($chunk, $lang);
        curl_multi_add_handle($mh, $handles[$i]);
    }

    $running = null;
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $parts = [];
    foreach ($handles as $i => $ch) {
        $part   = curl_multi_getcontent($ch);
        $code   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);

        if ($part === false || $part === '') {
            curl_multi_close($mh);
            tts_fail(502, 'Voice connection failed: ' . $err);
        }
        if ($code < 200 || $code >= 300) {
            curl_multi_close($mh);
            tts_fail(502, 'Voice provider returned HTTP ' . $code . '.');
        }
        $parts[$i] = $part;
    }
    curl_multi_close($mh);

    ksort($parts);
    return array_values($parts);
}

/**
 * Split text into pieces no longer than $max characters, preferring sentence
 * boundaries, then word boundaries, so the free endpoint accepts each request.
 */
function tts_chunk(string $text, int $max): array {
    $text = preg_replace('/\s+/u', ' ', trim($text));
    if ($text === '') return [];

    // Break into sentences first.
    $sentences = preg_split('/(?<=[.!?。！？])\s+/u', $text) ?: [$text];

    $chunks = [];
    foreach ($sentences as $sentence) {
        $sentence = trim($sentence);
        if ($sentence === '') continue;

        if (mb_strlen($sentence) <= $max) {
            $chunks[] = $sentence;
            continue;
        }
        // Sentence too long — pack words until we hit the limit.
        $buf = '';
        foreach (explode(' ', $sentence) as $word) {
            if ($buf === '') {
                $buf = $word;
            } elseif (mb_strlen($buf) + 1 + mb_strlen($word) <= $max) {
                $buf .= ' ' . $word;
            } else {
                $chunks[] = $buf;
                $buf = $word;
            }
            // A single word longer than $max: hard-split it.
            while (mb_strlen($buf) > $max) {
                $chunks[] = mb_substr($buf, 0, $max);
                $buf = mb_substr($buf, $max);
            }
        }
        if ($buf !== '') $chunks[] = $buf;
    }
    return $chunks;
}

/** Rough heuristic: detect Tagalog/Filipino so we request the right voice. */
function tts_is_tagalog(string $text): bool {
    $t = ' ' . mb_strtolower($text) . ' ';
    $words = ['ang', 'ng', 'mga', 'po', 'ako', 'ikaw', 'iyong', 'iyo', 'sa',
        'naman', 'kayo', 'kami', 'tayo', 'hindi', 'oo', 'wala', 'meron',
        'dahil', 'kung', 'para', 'lupa', 'tanim', 'ulan', 'araw', 'magsasaka',
        'patubig', 'pataba', 'ani', 'pananim', 'halaman'];
    $hits = 0;
    foreach ($words as $w) {
        if (strpos($t, ' ' . $w . ' ') !== false) {
            $hits++;
            if ($hits >= 2) return true;
        }
    }
    return false;
}

/* ------------------------------------------------------------------ */
/* Premium provider: Google Gemini TTS (needs a valid AIza... key)     */
/* ------------------------------------------------------------------ */

function tts_speak_gemini(string $text, array $tts, string $key): void {
    $model = (string) ($tts['model'] ?? 'gemini-2.5-flash-preview-tts');
    $voice = preg_replace('/[^A-Za-z]/', '', (string) ($tts['voice'] ?? 'Kore')) ?: 'Kore';

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);

    $payload = [
        'contents' => [[
            'parts' => [['text' => $text]],
        ]],
        'generationConfig' => [
            'responseModalities' => ['AUDIO'],
            'speechConfig' => [
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => ['voiceName' => $voice],
                ],
            ],
        ],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        curl_close($ch);
        tts_fail(502, 'Connection failed: ' . $err);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode($response, true);
    if ($status < 200 || $status >= 300) {
        $msg = is_array($data) ? ($data['error']['message'] ?? ('HTTP ' . $status)) : ('HTTP ' . $status);
        tts_fail(502, 'Voice provider error: ' . $msg);
    }

    $part = $data['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
    if (!is_array($part) || empty($part['data'])) {
        tts_fail(502, 'No audio returned by the voice provider.');
    }

    $pcm = base64_decode((string) $part['data'], true);
    if ($pcm === false || $pcm === '') {
        tts_fail(502, 'Could not decode audio data.');
    }

    // Gemini returns signed 16-bit little-endian PCM; sample rate is in mimeType,
    // e.g. "audio/L16;codec=pcm;rate=24000" — default to 24000 if absent.
    $sampleRate = 24000;
    $mime = (string) ($part['mimeType'] ?? '');
    if (preg_match('/rate=(\d+)/', $mime, $m)) {
        $sampleRate = (int) $m[1];
    }

    $wav = tts_pcm_to_wav($pcm, $sampleRate, 1, 16);

    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($wav));
    header('Cache-Control: no-store');
    echo $wav;
    exit;
}

/** Wrap raw PCM samples in a minimal WAV (RIFF) container. */
function tts_pcm_to_wav(string $pcm, int $sampleRate, int $channels, int $bits): string {
    $bytesPerSample = (int) ($bits / 8);
    $byteRate   = $sampleRate * $channels * $bytesPerSample;
    $blockAlign = $channels * $bytesPerSample;
    $dataLen    = strlen($pcm);

    return 'RIFF'
        . pack('V', 36 + $dataLen)   // overall file size - 8
        . 'WAVE'
        . 'fmt '
        . pack('V', 16)              // fmt chunk size
        . pack('v', 1)               // audio format = PCM
        . pack('v', $channels)
        . pack('V', $sampleRate)
        . pack('V', $byteRate)
        . pack('v', $blockAlign)
        . pack('v', $bits)
        . 'data'
        . pack('V', $dataLen)
        . $pcm;
}
