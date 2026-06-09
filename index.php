<?php
$config = require __DIR__ . '/config.php';
$provider = $config['provider'] ?? 'gemini';
$key = $config[$provider]['api_key'] ?? '';
$needsKey = ($key === '' || $key === 'PASTE_YOUR_KEY_HERE');
$model = $config[$provider]['model'] ?? '';
$voiceGender = ($config['tts']['gender'] ?? 'female') === 'male' ? 'male' : 'female';
$ttsKey = trim((string) ($config['tts']['api_key'] ?? ''));
$ttsChunked = (stripos($ttsKey, 'AIza') === 0) ? '0' : '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BEE-CropToStock AI — Farm to Market Advisor</title>
    <meta name="description" content="BEE-CropToStock AI — expert farmer & agronomist from planting to harvest and stock. Tagalog at English. Para sa magsasaka.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>&#127807;</text></svg>">
</head>
<body data-voice-gender="<?= htmlspecialchars($voiceGender) ?>" data-provider="<?= htmlspecialchars($provider) ?>" data-tts-chunked="<?= $ttsChunked ?>">
    <div class="app">
        <header class="topbar">
            <div class="brand">
                <span class="brand-mark" aria-hidden="true">&#127807;</span>
                <div class="brand-text">
                    <h1>BEE-CropToStock AI</h1>
                    <p>Crop to stock &middot; farm-to-market advisor &middot; Tagalog &amp; English</p>
                </div>
            </div>
            <div class="top-actions">
                <button id="toggle-key-echo" class="icon-btn" type="button" title="Speak keys as you type (accessibility)" aria-label="Speak keys as you type" aria-pressed="false">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M6 10h.01M10 10h.01M14 10h.01M18 10h.01M8 14h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
                <button id="toggle-tts" class="icon-btn" type="button" title="Read replies aloud" aria-label="Read replies aloud" aria-pressed="false">
                    <svg class="tts-on" viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M11 5 6 9H3v6h3l5 4z" fill="currentColor"/><path d="M16 9a4 4 0 0 1 0 6M19 6a8 8 0 0 1 0 12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    <svg class="tts-off" viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M11 5 6 9H3v6h3l5 4z" fill="currentColor"/><path d="m17 9 5 6m0-6-5 6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
                <button id="new-chat" class="icon-btn" type="button" title="New chat / clear conversation" aria-label="New chat">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                </button>
                <button id="open-settings" class="icon-btn" type="button" title="Settings / change API key" aria-label="Settings">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" stroke="currentColor" stroke-width="1.6"/></svg>
                </button>
                <div class="status" title="Model: <?= htmlspecialchars($model) ?>">
                    <span class="dot"></span><?= htmlspecialchars(strtoupper($provider)) ?>
                </div>
            </div>
        </header>

        <div class="setup-overlay" id="setup-overlay" data-needs-key="<?= $needsKey ? '1' : '0' ?>" hidden>
            <div class="setup-card" id="setup-card" role="dialog" aria-modal="true" aria-label="Settings">
                <button type="button" class="setup-close" id="setup-close" aria-label="Close">&times;</button>
                <h2><?= $needsKey ? 'One-time setup &middot; Isang beses lang' : 'Settings &middot; API key' ?></h2>
                <p class="setup-sub">Paste a free API key and BEE-CropToStock AI saves it for you — no code editing.</p>

                <form id="setup-form" autocomplete="off">
                    <label class="setup-label">Choose a provider</label>
                    <div class="provider-pick">
                        <label class="pill"><input type="radio" name="provider" value="openai" <?= $provider !== 'gemini' ? 'checked' : '' ?>> Groq <span>(free, fast)</span></label>
                        <label class="pill"><input type="radio" name="provider" value="gemini" <?= $provider === 'gemini' ? 'checked' : '' ?>> Gemini <span>(free)</span></label>
                    </div>

                    <p class="setup-step" data-for="openai" <?= $provider === 'gemini' ? 'hidden' : '' ?>>
                        1. Get a key at <a href="https://console.groq.com/keys" target="_blank" rel="noopener">console.groq.com/keys</a> (starts with <code>gsk_</code>).
                    </p>
                    <p class="setup-step" data-for="gemini" <?= $provider === 'gemini' ? '' : 'hidden' ?>>
                        1. Get a key at <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">aistudio.google.com/apikey</a> (starts with <code>AIza</code>). Uses <code>gemini-2.5-flash</code> for chat &amp; photos.
                    </p>

                    <label class="setup-label" for="api-key">2. Paste your key here</label>
                    <div class="setup-row">
                        <input type="password" id="api-key" placeholder="<?= $needsKey ? 'Paste API key…' : 'Leave blank to keep current key…' ?>" <?= $needsKey ? 'required' : '' ?>>
                        <button type="button" id="toggle-key" class="ghost-btn" aria-label="Show or hide key">Show</button>
                    </div>

                    <label class="setup-label">Read-aloud voice</label>
                    <div class="provider-pick">
                        <label class="pill"><input type="radio" name="voice_gender" value="female" <?= $voiceGender === 'female' ? 'checked' : '' ?>> Female <span>(Kore)</span></label>
                        <label class="pill"><input type="radio" name="voice_gender" value="male" <?= $voiceGender === 'male' ? 'checked' : '' ?>> Male <span>(Puck)</span></label>
                    </div>
                    <p class="setup-hint">Applies to reply audio. Premium Gemini voices need an <code>AIza…</code> key; free voice uses your browser when cloud audio is unavailable.</p>

                    <button type="submit" class="setup-save" id="setup-save"><?= $needsKey ? 'Save &amp; Start' : 'Save settings' ?></button>
                    <p class="setup-msg" id="setup-msg" role="status"></p>
                </form>
            </div>
        </div>

        <main id="chat" class="chat" aria-live="polite">
            <div class="msg assistant intro">
                <div class="avatar" aria-hidden="true">&#127807;</div>
                <div class="bubble">
                    <p><strong>Kumusta, kaibigang magsasaka!</strong> Ako si BEE-CropToStock AI. 🌾</p>
                    <p>Sabihin mo lang sa akin ang tungkol sa iyong taniman — mula sa pagtatanim hanggang ani at pagdadala sa stock — anong pananim, gaano na katanda, anong lagay ng panahon, o anong problema (peste, sakit, tubig, abono, post-harvest). Tutulungan kita.</p>
                    <p>📷 Pwede ka ring mag-attach ng larawan ng halaman o alaga para suriin ang posibleng sakit o peste.</p>
                    <p class="muted">Tell me about your crop, its stage, the weather, and any problems — or attach a photo of a plant or pet for disease/health guidance.</p>
                </div>
            </div>
        </main>

        <div class="suggestions" id="suggestions">
            <button class="chip" type="button">Palay ko, may dilaw na dahon. Ano gagawin ko?</button>
            <button class="chip" type="button">My tomato plants have yellowing leaves at flowering stage.</button>
            <button class="chip" type="button">Walang ulan 5 araw na, mais 3 weeks old. Patubig ba?</button>
            <button class="chip" type="button">Best fertilizer schedule for rice in Nueva Ecija?</button>
            <button class="chip" type="button">Analyze this plant photo for disease (attach image)</button>
        </div>

        <div id="image-preview" class="image-preview" hidden></div>

        <form id="composer" class="composer" autocomplete="off">
            <input type="file" id="image-input" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
            <button id="attach-image" type="button" class="attach-btn" aria-label="Attach photo" title="Attach photo of plant or pet">
                <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M21 19V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2M8.5 13.5l2.5 3 3.5-4.5 4.5 6H5z"/></svg>
            </button>
            <textarea id="input" rows="1" placeholder="Type your question or attach a photo… (Tagalog o English)"></textarea>
            <button id="send" type="submit" class="send-btn" aria-label="Send">
                <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M3 20.5v-6l8-2.5-8-2.5v-6l19 8.5z"/></svg>
            </button>
        </form>
        <p class="disclaimer">Photo analysis is guidance only — not a lab test or vet exam. For chemicals &amp; serious plant issues, consult your local agriculturist o DA office. For pets, see a licensed veterinarian.</p>
    </div>

    <script src="assets/app.js"></script>
</body>
</html>
