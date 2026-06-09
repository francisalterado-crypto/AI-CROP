(function () {
    'use strict';

    const chat = document.getElementById('chat');
    const form = document.getElementById('composer');
    const input = document.getElementById('input');
    const sendBtn = document.getElementById('send');
    const suggestions = document.getElementById('suggestions');
    const newChatBtn = document.getElementById('new-chat');
    const ttsBtn = document.getElementById('toggle-tts');
    const keyEchoBtn = document.getElementById('toggle-key-echo');
    const imageInput = document.getElementById('image-input');
    const attachBtn = document.getElementById('attach-image');
    const imagePreview = document.getElementById('image-preview');

    const STORAGE_KEY = 'cropmind.history.v2';
    const LEGACY_STORAGE_KEY = 'cropmind.history.v1';
    const TTS_KEY = 'cropmind.tts.v1';
    const KEY_ECHO_KEY = 'cropmind.key-echo.v1';
    const VOICE_GENDER_KEY = 'cropmind.voice-gender.v1';

    // Conversation history sent to the backend (excludes the UI intro message).
    let history = [];
    let pendingImages = [];
    const MAX_IMAGE_BYTES = 4 * 1024 * 1024;
    const provider = (document.body && document.body.dataset.provider) || 'gemini';

    /* ---------- Persistence ---------- */

    function saveHistory() {
        try { localStorage.setItem(STORAGE_KEY, JSON.stringify(history)); } catch (e) { /* ignore */ }
    }

    function loadHistory() {
        try {
            let raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) {
                raw = localStorage.getItem(LEGACY_STORAGE_KEY);
            }
            const parsed = raw ? JSON.parse(raw) : null;
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) { return []; }
    }

    function restore() {
        history = loadHistory();
        if (!history.length) return;
        if (suggestions) suggestions.style.display = 'none';
        for (const m of history) {
            if (m.role === 'assistant') addMessage('assistant', renderMarkdown(m.content), true);
            else addMessage('user', m.content || '', false, m.images || []);
        }
    }

    function clearChat() {
        stopSpeaking();
        history = [];
        clearPendingImages();
        try { localStorage.removeItem(STORAGE_KEY); localStorage.removeItem(LEGACY_STORAGE_KEY); } catch (e) { /* ignore */ }
        chat.querySelectorAll('.msg:not(.intro)').forEach(el => el.remove());
        if (suggestions) suggestions.style.display = '';
        input.focus();
    }

    /* ---------- Helpers ---------- */

    function autoGrow() {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 160) + 'px';
    }

    function scrollDown() {
        chat.scrollTop = chat.scrollHeight;
    }

    function escapeHtml(s) {
        return s.replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    // Minimal, safe Markdown rendering for the assistant's replies.
    function renderMarkdown(text) {
        const lines = escapeHtml(text).split('\n');
        let html = '';
        let inList = null; // 'ul' | 'ol' | null

        const closeList = () => { if (inList) { html += `</${inList}>`; inList = null; } };

        for (let raw of lines) {
            let line = raw.trimEnd();

            const ul = line.match(/^\s*[-*•]\s+(.*)$/);
            const ol = line.match(/^\s*\d+[.)]\s+(.*)$/);

            if (ul) {
                if (inList !== 'ul') { closeList(); html += '<ul>'; inList = 'ul'; }
                html += '<li>' + inline(ul[1]) + '</li>';
                continue;
            }
            if (ol) {
                if (inList !== 'ol') { closeList(); html += '<ol>'; inList = 'ol'; }
                html += '<li>' + inline(ol[1]) + '</li>';
                continue;
            }

            closeList();
            if (line.trim() === '') continue;

            const h = line.match(/^\s*(#{1,3})\s+(.*)$/);
            if (h) { html += '<p><strong>' + inline(h[2]) + '</strong></p>'; continue; }

            html += '<p>' + inline(line) + '</p>';
        }
        closeList();
        return html;
    }

    function inline(s) {
        return s
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*])\*(?!\s)([^*]+?)\*/g, '$1<em>$2</em>')
            .replace(/`([^`]+?)`/g, '<code>$1</code>');
    }

    function addMessage(role, text, asHtml, images) {
        const wrap = document.createElement('div');
        wrap.className = 'msg ' + role;

        const avatar = document.createElement('div');
        avatar.className = 'avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = role === 'user' ? '🧑‍🌾' : '🌾';

        const bubble = document.createElement('div');
        bubble.className = 'bubble';

        const imgs = Array.isArray(images) ? images : [];
        if (imgs.length) {
            const gallery = document.createElement('div');
            gallery.className = 'msg-images';
            for (const src of imgs) {
                const img = document.createElement('img');
                img.src = src;
                img.alt = 'Attached photo';
                img.loading = 'lazy';
                gallery.appendChild(img);
            }
            bubble.appendChild(gallery);
        }

        if (text) {
            if (asHtml) bubble.insertAdjacentHTML('beforeend', text);
            else {
                const p = document.createElement('p');
                p.textContent = text;
                bubble.appendChild(p);
            }
        }

        wrap.appendChild(avatar);
        wrap.appendChild(bubble);
        chat.appendChild(wrap);
        scrollDown();
        return bubble;
    }

    function showTyping() {
        const wrap = document.createElement('div');
        wrap.className = 'msg assistant';
        wrap.id = 'typing-row';
        wrap.innerHTML = '<div class="avatar" aria-hidden="true">🌾</div>' +
            '<div class="bubble"><div class="typing"><span></span><span></span><span></span></div></div>';
        chat.appendChild(wrap);
        scrollDown();
    }

    function removeTyping() {
        const t = document.getElementById('typing-row');
        if (t) t.remove();
    }

    function setBusy(busy) {
        sendBtn.disabled = busy;
        input.disabled = busy;
        if (attachBtn) attachBtn.disabled = busy;
    }

    /* ---------- Photo attachment ---------- */

    function renderImagePreview() {
        if (!imagePreview) return;
        imagePreview.innerHTML = '';
        if (!pendingImages.length) {
            imagePreview.hidden = true;
            return;
        }

        imagePreview.hidden = false;
        for (let i = 0; i < pendingImages.length; i++) {
            const src = pendingImages[i];
            const item = document.createElement('div');
            item.className = 'preview-item';

            const img = document.createElement('img');
            img.src = src;
            img.alt = 'Photo ready to send';

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'preview-remove';
            remove.setAttribute('aria-label', 'Remove photo');
            remove.textContent = '×';
            remove.addEventListener('click', () => {
                pendingImages.splice(i, 1);
                renderImagePreview();
            });

            item.appendChild(img);
            item.appendChild(remove);
            imagePreview.appendChild(item);
        }
    }

    function clearPendingImages() {
        pendingImages = [];
        if (imageInput) imageInput.value = '';
        renderImagePreview();
    }

    function readImageFile(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(String(reader.result || ''));
            reader.onerror = () => reject(new Error('Could not read the image file.'));
            reader.readAsDataURL(file);
        });
    }

    async function handleImageFiles(fileList) {
        if (!fileList || !fileList.length) return;

        if (provider !== 'gemini') {
            alert('Photo analysis works with the Gemini provider. Open Settings (gear icon) and switch to Gemini, then try again.');
            if (imageInput) imageInput.value = '';
            return;
        }

        const file = fileList[0];
        const allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (!allowed.includes(file.type)) {
            alert('Please choose a JPEG, PNG, WebP, or GIF photo.');
            if (imageInput) imageInput.value = '';
            return;
        }
        if (file.size > MAX_IMAGE_BYTES) {
            alert('Photo is too large. Please use an image under 4 MB.');
            if (imageInput) imageInput.value = '';
            return;
        }

        try {
            const dataUrl = await readImageFile(file);
            pendingImages = [dataUrl];
            renderImagePreview();
            input.focus();
        } catch (err) {
            alert(err.message || 'Could not load the photo.');
            if (imageInput) imageInput.value = '';
        }
    }

    if (attachBtn && imageInput) {
        attachBtn.addEventListener('click', () => imageInput.click());
        imageInput.addEventListener('change', e => {
            handleImageFiles(e.target.files);
        });
    }

    /* ---------- Text-to-speech (automatic audio reader) ---------- */

    const synth = window.speechSynthesis;
    const ttsSupported = !!synth && typeof SpeechSynthesisUtterance !== 'undefined';
    let ttsEnabled = false;
    let voices = [];
    let echoVoice = null;

    function getVoiceGender() {
        try {
            const saved = localStorage.getItem(VOICE_GENDER_KEY);
            if (saved === 'male' || saved === 'female') return saved;
        } catch (e) { /* ignore */ }
        const fromPage = document.body && document.body.dataset.voiceGender;
        return fromPage === 'male' ? 'male' : 'female';
    }

    function setVoiceGenderPref(gender) {
        if (gender !== 'male' && gender !== 'female') return;
        try { localStorage.setItem(VOICE_GENDER_KEY, gender); } catch (e) { /* ignore */ }
        if (document.body) document.body.dataset.voiceGender = gender;
        loadVoices();
    }

    /** Best-effort guess whether a browser voice sounds female or male. */
    function voiceGenderHint(v) {
        const n = (v.name || '').toLowerCase();
        if (/female|woman|girl/.test(n)) return 'female';
        if (/male|man|boy/.test(n)) return 'male';
        if (/zira|aria|jenny|sonia|natasha|samantha|helen|karen|moira|tessa|veena|linda|susan|hazel|michelle|emma|olivia|sara|victoria|allison/.test(n)) {
            return 'female';
        }
        if (/david|mark|guy|daniel|james|rishi|george|ryan|tom|matt|paul|richard|aaron|fred|christopher|brian|steven/.test(n)) {
            return 'male';
        }
        return null;
    }

    function voiceGenderScore(v) {
        const want = getVoiceGender();
        const hint = voiceGenderHint(v);
        if (hint === want) return 55;
        if (hint && hint !== want) return -55;
        return 0;
    }

    function pickEchoVoice() {
        if (!voices.length) return null;
        const en = voices.filter(v => /^en/i.test(v.lang || ''));
        const pool = en.length ? en : voices;
        pool.sort((a, b) => {
            const latency = v => {
                const n = (v.name || '').toLowerCase();
                if (v.localService && /compact|samantha|zira|david|mark|helen/.test(n)) return 0;
                if (v.localService) return 10;
                if (/natural|neural|google|online|cloud|wavenet/.test(n)) return 100;
                return 50;
            };
            return (latency(a) + voiceGenderScore(a)) - (latency(b) + voiceGenderScore(b));
        });
        return pool[0];
    }

    function loadVoices() {
        if (ttsSupported) {
            voices = synth.getVoices() || [];
            echoVoice = pickEchoVoice();
        }
    }
    if (ttsSupported) {
        loadVoices();
        if (typeof synth.addEventListener === 'function') {
            synth.addEventListener('voiceschanged', loadVoices);
        }
    }

    // Rough heuristic: detect Tagalog/Filipino so we can pick a matching voice.
    function isTagalog(text) {
        const t = ' ' + text.toLowerCase() + ' ';
        const words = ['ang', 'ng', 'mga', 'po', 'ako', 'ikaw', 'iyong', 'iyo', 'sa',
            'na', 'ay', 'hindi', 'wala', 'meron', 'gawin', 'tanim', 'lupa', 'tubig',
            'ulan', 'abono', 'peste', 'sakit', 'magsasaka', 'palay', 'mais', 'kung',
            'kapag', 'dahon', 'kumusta', 'salamat', 'oo'];
        let hits = 0;
        for (const w of words) { if (t.indexOf(' ' + w + ' ') !== -1) hits++; }
        return hits >= 2;
    }

    // Higher score = better-sounding voice. Cloud / "natural" / "neural" voices
    // sound far more human than the default robotic local ones.
    function voiceQuality(v) {
        const name = (v.name || '').toLowerCase();
        let score = 0;
        if (/natural|neural/.test(name)) score += 60;        // MS Natural, etc.
        if (/google/.test(name)) score += 45;                // Google cloud voices
        if (/online|cloud|enhanced|premium|wavenet/.test(name)) score += 40;
        if (v.localService === false) score += 30;           // remote = usually nicer
        if (/microsoft/.test(name)) score += 12;
        if (/zira|aria|jenny|guy|sonia|natasha/.test(name)) score += 8;
        if (/compact|espeak|robot/.test(name)) score -= 40;  // low-quality engines
        if (v.default) score += 2;
        score += voiceGenderScore(v);
        return score;
    }

    function pickVoice(lang) {
        if (!voices.length) return null;
        const prefixes = lang === 'fil'
            ? ['fil', 'tl']
            : ['en-us', 'en-gb', 'en-au', 'en'];

        // Gather all voices whose language matches one of the preferred prefixes,
        // then choose the best-sounding one (instead of the first match).
        for (const p of prefixes) {
            const matches = voices.filter(v => (v.lang || '').toLowerCase().replace('_', '-').startsWith(p));
            if (matches.length) {
                matches.sort((a, b) => voiceQuality(b) - voiceQuality(a));
                return matches[0];
            }
        }
        return null;
    }

    /** Same language rules as pickVoice, but prefer fast local voices for fallback. */
    function pickFastVoice(lang) {
        if (!voices.length) return null;
        const prefixes = lang === 'fil'
            ? ['fil', 'tl']
            : ['en-us', 'en-gb', 'en-au', 'en'];
        let pool = [];
        for (const p of prefixes) {
            pool = voices.filter(v => (v.lang || '').toLowerCase().replace('_', '-').startsWith(p));
            if (pool.length) break;
        }
        if (!pool.length) return null;
        pool.sort((a, b) => {
            const latency = v => {
                const n = (v.name || '').toLowerCase();
                if (v.localService && /compact|samantha|zira|david|mark|helen/.test(n)) return 0;
                if (v.localService) return 10;
                if (/natural|neural|google|online|cloud|wavenet/.test(n)) return 100;
                return 50;
            };
            return (latency(a) + voiceGenderScore(a)) - (latency(b) + voiceGenderScore(b));
        });
        return pool[0];
    }

    function usesChunkedCloudTts() {
        const mode = document.body && document.body.dataset.ttsChunked;
        return mode !== '0';
    }

    // Strip markdown / emoji so the spoken text sounds natural.
    function cleanForSpeech(text) {
        return text
            .replace(/```[\s\S]*?```/g, ' ')
            .replace(/`([^`]+)`/g, '$1')
            .replace(/[*_#>~]/g, ' ')
            .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
            .replace(/[\u{1F000}-\u{1FAFF}\u{2600}-\u{27BF}\u{2190}-\u{21FF}\u{2B00}-\u{2BFF}]/gu, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    let currentAudio = null;
    let speakToken = 0;

    function stopSpeaking() {
        speakToken++;
        if (synth) synth.cancel();
        if (currentAudio) {
            currentAudio.pause();
            currentAudio.src = '';
            currentAudio = null;
        }
        if (ttsBtn) ttsBtn.classList.remove('speaking');
    }

    function setSpeaking(on) {
        if (ttsBtn) ttsBtn.classList.toggle('speaking', !!on);
    }

    // Break text into sentence-sized chunks. Long single utterances get cut off
    // by a long-standing Chrome bug, which sounds broken — chunking avoids it.
    function chunkText(text, max) {
        const parts = text.match(/[^.!?。！？\n]+[.!?。！？]*\s*/g) || [text];
        const chunks = [];
        let buf = '';
        for (const p of parts) {
            if ((buf + p).length > max && buf) { chunks.push(buf.trim()); buf = ''; }
            if (p.length > max) {
                if (buf) { chunks.push(buf.trim()); buf = ''; }
                for (let i = 0; i < p.length; i += max) chunks.push(p.slice(i, i + max).trim());
            } else {
                buf += p;
            }
        }
        if (buf.trim()) chunks.push(buf.trim());
        return chunks.filter(Boolean);
    }

    // Entry point: try the high-quality cloud voice first, fall back to the
    // browser's built-in voice if the server/key is unavailable.
    function speak(text) {
        if (!ttsEnabled) return;
        const clean = cleanForSpeech(text);
        if (!clean) return;
        stopSpeaking();

        const token = ++speakToken;
        speakCloud(clean, token).catch(() => {
            if (token === speakToken) speakBrowser(clean, token);
        });
    }

    async function fetchTtsBlob(text) {
        const res = await fetch('tts.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ text })
        });
        if (!res.ok) throw new Error('tts http ' + res.status);

        const ctype = res.headers.get('Content-Type') || '';
        if (!ctype.includes('audio')) throw new Error('tts not audio');

        return res.blob();
    }

    function playTtsBlob(blob, token) {
        return new Promise((resolve, reject) => {
            if (token !== speakToken) {
                resolve();
                return;
            }
            const url = URL.createObjectURL(blob);
            const audio = new Audio(url);
            currentAudio = audio;
            const cleanup = () => URL.revokeObjectURL(url);
            audio.onplaying = () => {
                if (token === speakToken) setSpeaking(true);
            };
            audio.onended = () => {
                cleanup();
                if (token === speakToken) currentAudio = null;
                resolve();
            };
            audio.onerror = () => {
                cleanup();
                if (token === speakToken) {
                    setSpeaking(false);
                    currentAudio = null;
                }
                reject(new Error('audio playback failed'));
            };
            audio.play().catch(err => {
                cleanup();
                reject(err);
            });
        });
    }

    // High-quality natural voice via tts.php. Free Google voice plays the first
    // sentence while the rest is prefetched; Gemini sends one full clip.
    async function speakCloud(text, token) {
        if (!usesChunkedCloudTts()) {
            const blob = await fetchTtsBlob(text);
            if (token !== speakToken) return;
            await playTtsBlob(blob, token);
            if (token === speakToken) setSpeaking(false);
            return;
        }

        const chunks = chunkText(text, 190);
        if (!chunks.length) return;

        let nextBlob = fetchTtsBlob(chunks[0]);
        for (let i = 0; i < chunks.length; i++) {
            if (token !== speakToken) return;
            const blob = await nextBlob;
            if (i + 1 < chunks.length) {
                nextBlob = fetchTtsBlob(chunks[i + 1]);
            }
            await playTtsBlob(blob, token);
        }
        if (token === speakToken) setSpeaking(false);
    }

    // Fallback: browser SpeechSynthesis. Chrome cuts off Google voices at ~15s,
    // so we keep each chunk short and split on sentences to avoid choppy gaps.
    function speakBrowser(text, token) {
        if (!ttsSupported) { setSpeaking(false); return; }
        const lang = isTagalog(text) ? 'fil' : 'en';
        const voice = pickFastVoice(lang);
        const chunks = chunkText(text, 160);
        setSpeaking(true);

        chunks.forEach((chunk, i) => {
            const utter = new SpeechSynthesisUtterance(chunk);
            if (voice) {
                utter.voice = voice;
                utter.lang = voice.lang;
            } else {
                utter.lang = lang === 'fil' ? 'fil-PH' : 'en-US';
            }
            utter.rate = 1;
            utter.pitch = 1;
            utter.volume = 1;
            if (i === chunks.length - 1) {
                utter.onend = () => { if (token === speakToken) setSpeaking(false); };
            }
            utter.onerror = () => { if (token === speakToken) setSpeaking(false); };
            synth.speak(utter);
        });
    }

    // Cloud TTS only needs fetch + Audio (available everywhere), so the reader
    // works even when the browser's built-in SpeechSynthesis is missing.
    const ttsCapable = (typeof Audio !== 'undefined' && typeof fetch !== 'undefined') || ttsSupported;

    function setTts(on) {
        ttsEnabled = on && ttsCapable;
        if (ttsBtn) {
            ttsBtn.classList.toggle('active', ttsEnabled);
            ttsBtn.setAttribute('aria-pressed', ttsEnabled ? 'true' : 'false');
        }
        try { localStorage.setItem(TTS_KEY, ttsEnabled ? '1' : '0'); } catch (e) { /* ignore */ }
        if (!ttsEnabled) stopSpeaking();
    }

    if (ttsBtn) {
        if (!ttsCapable) {
            ttsBtn.disabled = true;
            ttsBtn.title = 'Audio reading is not supported in this browser';
        } else {
            let saved = '0';
            try { saved = localStorage.getItem(TTS_KEY) || '0'; } catch (e) { /* ignore */ }
            setTts(saved === '1');
            ttsBtn.addEventListener('click', () => setTts(!ttsEnabled));
        }
    }

    /* ---------- Keyboard echo (speak each key for blind users) ---------- */

    let keyEchoEnabled = false;
    let echoPrimed = false;

    function echoTarget(el) {
        return el && el.matches('textarea, input[type="text"], input[type="password"], input:not([type])');
    }

    function navKeyLabel(key) {
        if (key === 'Enter') return 'enter';
        if (key === 'Tab') return 'tab';
        if (key === 'ArrowLeft') return 'left';
        if (key === 'ArrowRight') return 'right';
        if (key === 'ArrowUp') return 'up';
        if (key === 'ArrowDown') return 'down';
        return null;
    }

    function primeEcho() {
        if (echoPrimed || !ttsSupported) return;
        echoPrimed = true;
        loadVoices();
        synth.resume();
        const utter = new SpeechSynthesisUtterance('\u200b');
        utter.volume = 0.01;
        utter.rate = 10;
        if (echoVoice) utter.voice = echoVoice;
        synth.speak(utter);
    }

    function speakKey(label) {
        if (!ttsSupported || !label) return;
        primeEcho();
        synth.resume();
        if (synth.speaking || synth.pending) synth.cancel();
        const utter = new SpeechSynthesisUtterance(label);
        if (echoVoice) {
            utter.voice = echoVoice;
            utter.lang = echoVoice.lang;
        } else {
            utter.lang = 'en-US';
        }
        utter.rate = 3;
        utter.pitch = 1;
        utter.volume = 1;
        synth.speak(utter);
    }

    function handleBeforeInputEcho(e) {
        if (!keyEchoEnabled || !echoTarget(e.target)) return;

        if (e.inputType === 'insertText' && e.data) {
            speakKey(e.data === ' ' ? 'space' : e.data);
            return;
        }
        if (e.inputType === 'deleteContentBackward') {
            speakKey('backspace');
            return;
        }
        if (e.inputType === 'deleteContentForward') {
            speakKey('delete');
        }
    }

    function handleKeyEcho(e) {
        if (!keyEchoEnabled || !echoTarget(e.target)) return;
        if (e.ctrlKey || e.altKey || e.metaKey || e.repeat) return;

        const label = navKeyLabel(e.key);
        if (label) speakKey(label);
    }

    function setKeyEcho(on) {
        keyEchoEnabled = on && ttsSupported;
        if (keyEchoBtn) {
            keyEchoBtn.classList.toggle('active', keyEchoEnabled);
            keyEchoBtn.setAttribute('aria-pressed', keyEchoEnabled ? 'true' : 'false');
        }
        try { localStorage.setItem(KEY_ECHO_KEY, keyEchoEnabled ? '1' : '0'); } catch (err) { /* ignore */ }
    }

    if (keyEchoBtn) {
        if (!ttsSupported) {
            keyEchoBtn.disabled = true;
            keyEchoBtn.title = 'Key speaking is not supported in this browser';
        } else {
            let savedEcho = '0';
            try { savedEcho = localStorage.getItem(KEY_ECHO_KEY) || '0'; } catch (err) { /* ignore */ }
            setKeyEcho(savedEcho === '1');
            keyEchoBtn.addEventListener('click', () => setKeyEcho(!keyEchoEnabled));
            document.addEventListener('beforeinput', handleBeforeInputEcho);
            document.addEventListener('keydown', handleKeyEcho);
        }
    }

    /* ---------- Send flow ---------- */

    async function send(text, images) {
        text = text.trim();
        const imgs = Array.isArray(images) ? images.slice(0, 2) : [];
        if (!text && !imgs.length) return;

        stopSpeaking();
        addMessage('user', text, false, imgs);

        const entry = { role: 'user', content: text };
        if (imgs.length) entry.images = imgs;
        history.push(entry);
        saveHistory();

        input.value = '';
        clearPendingImages();
        autoGrow();
        setBusy(true);
        showTyping();
        if (suggestions) suggestions.style.display = 'none';

        try {
            const res = await fetch('api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ messages: history })
            });

            const data = await res.json().catch(() => ({}));
            removeTyping();

            if (!res.ok || data.error) {
                const msg = data.error || ('Request failed (HTTP ' + res.status + ').');
                const b = addMessage('assistant', '⚠️ ' + msg, false);
                b.classList.add('error');
                history.pop();
                saveHistory();
                return;
            }

            const reply = data.reply || '(walang sagot na natanggap)';
            addMessage('assistant', renderMarkdown(reply), true);
            if (data.notice) {
                const note = addMessage('assistant', 'ℹ️ ' + data.notice, false);
                note.classList.add('muted');
            }
            history.push({ role: 'assistant', content: reply });
            saveHistory();
            speak(reply);
        } catch (err) {
            removeTyping();
            const b = addMessage('assistant', '⚠️ Network error: ' + err.message, false);
            b.classList.add('error');
            history.pop();
            saveHistory();
        } finally {
            setBusy(false);
            input.focus();
        }
    }

    /* ---------- Events ---------- */

    form.addEventListener('submit', e => {
        e.preventDefault();
        send(input.value, pendingImages);
    });

    input.addEventListener('input', autoGrow);

    input.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            send(input.value, pendingImages);
        }
    });

    if (suggestions) {
        suggestions.addEventListener('click', e => {
            const chip = e.target.closest('.chip');
            if (!chip) return;
            const label = chip.textContent || '';
            if (/attach image/i.test(label)) {
                if (attachBtn) attachBtn.click();
                input.placeholder = 'Describe the plant or pet, then send the photo…';
                input.focus();
                return;
            }
            send(label);
        });
    }

    if (newChatBtn) {
        newChatBtn.addEventListener('click', () => {
            if (history.length && !confirm('Start a new chat? This clears the current conversation.')) return;
            clearChat();
        });
    }

    restore();
    input.focus();

    /* ---------- Setup / settings modal ---------- */

    const overlay = document.getElementById('setup-overlay');
    const setupForm = document.getElementById('setup-form');

    function openSettings() {
        if (!overlay) return;
        overlay.hidden = false;
        const k = document.getElementById('api-key');
        if (k) { k.value = ''; setTimeout(() => k.focus(), 50); }
    }
    function closeSettings() {
        if (overlay) overlay.hidden = true;
    }

    const openBtn = document.getElementById('open-settings');
    if (openBtn) openBtn.addEventListener('click', openSettings);

    if (overlay) {
        const closeBtn = document.getElementById('setup-close');
        if (closeBtn) closeBtn.addEventListener('click', closeSettings);
        overlay.addEventListener('click', e => { if (e.target === overlay) closeSettings(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSettings(); });
        // Auto-open on first load when no key is configured yet.
        if (overlay.dataset.needsKey === '1') openSettings();
    }

    if (setupForm) {
        const keyField = document.getElementById('api-key');
        const toggle = document.getElementById('toggle-key');
        const msg = document.getElementById('setup-msg');
        const saveBtn = document.getElementById('setup-save');

        // Show the relevant "get a key" step for the chosen provider.
        setupForm.addEventListener('change', e => {
            if (e.target.name !== 'provider') return;
            document.querySelectorAll('.setup-step').forEach(s => {
                s.hidden = s.getAttribute('data-for') !== e.target.value;
            });
        });

        toggle.addEventListener('click', () => {
            const show = keyField.type === 'password';
            keyField.type = show ? 'text' : 'password';
            toggle.textContent = show ? 'Hide' : 'Show';
        });

        setupForm.addEventListener('submit', async e => {
            e.preventDefault();
            const provider = setupForm.querySelector('input[name="provider"]:checked').value;
            const api_key = keyField.value.trim();
            const voice_gender = setupForm.querySelector('input[name="voice_gender"]:checked')?.value || 'female';
            msg.className = 'setup-msg';
            msg.textContent = 'Saving…';
            saveBtn.disabled = true;

            try {
                const res = await fetch('save_config.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ provider, api_key, voice_gender })
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || data.error) {
                    msg.className = 'setup-msg err';
                    msg.textContent = '⚠️ ' + (data.error || 'Could not save. Try again.');
                    saveBtn.disabled = false;
                    return;
                }
                setVoiceGenderPref(voice_gender);
                msg.className = 'setup-msg ok';
                msg.textContent = api_key
                    ? '✓ Saved! Starting BEE-CropToStock AI…'
                    : '✓ Settings saved.';
                setTimeout(() => window.location.reload(), api_key ? 700 : 400);
            } catch (err) {
                msg.className = 'setup-msg err';
                msg.textContent = '⚠️ Network error: ' + err.message;
                saveBtn.disabled = false;
            }
        });
    }
})();
