/**
 * Birthday Notification JavaScript
 * Shared across all dashboards
 */

var birthdayState = {
    currentIndex: 0,
    birthdays: [],
    dismissed: false,
    myBirthday: false,
    myWishes: []
};

var birthdayThemes = [
    { name: 'Rose',      bg: '#fdf2f8', grad: ['#ec4899','#f43f5e'], text: '#831843', accent: '#f472b6', light: '#fce7f3', emojis: ['\uD83C\uDF82','\uD83C\uDF81','\uD83D\uDC8D'], wish: 'Wishing you a day full of roses, sweet cakes and endless smiles.' },
    { name: 'Ocean',     bg: '#eff6ff', grad: ['#2563eb','#06b6d4'], text: '#1e3a5f', accent: '#60a5fa', light: '#dbeafe', emojis: ['\uD83C\uDF0A','\uD83D\uDC99','\u2600\uFE0F'], wish: 'May your day flow as smoothly and beautifully as the ocean waves.' },
    { name: 'Emerald',   bg: '#ecfdf5', grad: ['#059669','#10b981'], text: '#064e3b', accent: '#34d399', light: '#d1fae5', emojis: ['\uD83C\uDF3F','\uD83C\uDF1F','\uD83C\uDF3B'], wish: 'Wishing you a fresh, bright and flourishing new year of life.' },
    { name: 'Amber',     bg: '#fffbeb', grad: ['#d97706','#f59e0b'], text: '#78350f', accent: '#fbbf24', light: '#fef3c7', emojis: ['\uD83C\uDF89','\uD83C\uDF88','\u2B50'], wish: 'May this new age sparkle with golden moments and warm memories.' },
    { name: 'Violet',    bg: '#f5f3ff', grad: ['#7c3aed','#a855f7'], text: '#4c1d95', accent: '#c084fc', light: '#ede9fe', emojis: ['\uD83C\uDF80','\uD83D\uDCAB','\uD83E\uDDE9'], wish: 'Wishing you magic, wonder and dreams as colourful as you.' },
    { name: 'Coral',     bg: '#fff1f2', grad: ['#e11d48','#fb7185'], text: '#881337', accent: '#fb7185', light: '#ffe4e6', emojis: ['\uD83C\uDF38','\uD83D\uDC96','\uD83C\uDF39'], wish: 'Wishing you bright smiles, warm hugs and a heart full of joy.' },
    { name: 'Teal',      bg: '#f0fdfa', grad: ['#0d9488','#14b8a6'], text: '#134e4a', accent: '#2dd4bf', light: '#ccfbf1', emojis: ['\uD83C\uDF0D','\uD83C\uDF34','\uD83C\uDF3A'], wish: 'May your celebrations be as calm and refreshing as a tropical breeze.' },
    { name: 'Sunset',    bg: '#fff7ed', grad: ['#ea580c','#f97316'], text: '#7c2d12', accent: '#fb923c', light: '#ffedd5', emojis: ['\uD83C\uDF05','\uD83C\uDF07','\uD83C\uDF06'], wish: 'Wishing you a year of golden sunsets and glorious new beginnings.' },
    { name: 'Midnight',  bg: '#1e1b4b', grad: ['#6366f1','#818cf8'], text: '#e0e7ff', accent: '#a5b4fc', light: '#312e81', emojis: ['\uD83C\uDF19','\u2B50','\uD83D\uDCA2'], wish: 'Wishing you starry nights, shining hopes and dreams that light the sky.' },
    { name: 'Cherry',    bg: '#fef2f2', grad: ['#dc2626','#ef4444'], text: '#7f1d1d', accent: '#f87171', light: '#fee2e2', emojis: ['\uD83C\uDF52','\uD83C\uDF82','\uD83C\uDF81'], wish: 'Sweet wishes for the sweetest person - may your day be a treat!' },
    { name: 'Sky',       bg: '#f0f9ff', grad: ['#0284c7','#38bdf8'], text: '#0c4a6e', accent: '#7dd3fc', light: '#e0f2fe', emojis: ['\uD83C\uDF27\uFE0F','\uD83C\uDF28\uFE0F','\u2601\uFE0F'], wish: 'Wishing you clear skies, sunny days and endless possibilities.' },
    { name: 'Gold',      bg: '#fefce8', grad: ['#ca8a04','#eab308'], text: '#713f12', accent: '#facc15', light: '#fef9c3', emojis: ['\uD83D\uDCB0','\uD83C\uDFC6','\uD83D\uDD14'], wish: 'Wishing you all the riches of love, laughter and golden moments.' }
];

function getRandomTheme() {
    return birthdayThemes[Math.floor(Math.random() * birthdayThemes.length)];
}

/* ===================== BIRTHDAY CARD DESIGNS =====================
 * A design is a distinct card LAYOUT/template (how the elements are
 * arranged on the canvas), independent from the colour theme (which
 * just changes the palette). Users can pick any combination.
 */
var birthdayDesigns = [
    { name: 'Classic',      icon: '\uD83C\uDF82' },
    { name: 'Balloons',     icon: '\uD83C\uDF88' },
    { name: 'Confetti',     icon: '\uD83C\uDF89' },
    { name: 'Floral',       icon: '\uD83C\uDF38' },
    { name: 'Geometric',    icon: '\u25B3' },
    { name: 'Minimalist',   icon: '\u2726' },
    { name: 'Modern',       icon: '\u2728' },
    { name: 'Cupcake',      icon: '\uD83E\uDDC1' },
    { name: 'Starry Night', icon: '\uD83C\uDF19' },
    { name: 'Ribbon',       icon: '\uD83C\uDF8A' },
    { name: 'Champagne',    icon: '\uD83E\uDD42' },
    { name: 'Jubilee',      icon: '\u2B50' }
];

function initBirthday(birthdays, isMyBirthday, myWishes) {
    birthdayState.birthdays = birthdays || [];
    birthdayState.myBirthday = isMyBirthday || false;
    birthdayState.myWishes = myWishes || [];
    birthdayState.dismissed = sessionStorage.getItem('birthday_dismissed_' + new Date().toDateString()) === '1';

    if (birthdayState.birthdays.length > 0 && !birthdayState.dismissed) {
        setTimeout(showBirthdayModal, 1200);
    }
}

function showBirthdayModal() {
    var overlay = document.getElementById('birthdayOverlay');
    if (!overlay || birthdayState.birthdays.length === 0) return;
    renderBirthdayCard();
    overlay.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeBirthdayModal() {
    var overlay = document.getElementById('birthdayOverlay');
    if (overlay) {
        overlay.classList.remove('active');
        document.body.style.overflow = '';
    }
    sessionStorage.setItem('birthday_dismissed_' + new Date().toDateString(), '1');
    birthdayState.dismissed = true;
}

function renderBirthdayCard() {
    var bp = birthdayState.birthdays[birthdayState.currentIndex];
    if (!bp) return;

    var fullName = (bp.first_name + ' ' + bp.last_name).trim();
    var theme = getRandomTheme();

    var overlay = document.getElementById('birthdayOverlay');
    if (overlay) overlay.style.background = 'rgba(0,0,0,0.55)';

    var modal = document.querySelector('#birthdayOverlay .birthday-modal');
    if (modal) modal.style.background = 'linear-gradient(135deg, ' + theme.light + ', ' + theme.bg + ', ' + theme.light + ')';

    var nameEl = document.getElementById('birthdayPersonName');
    var cakeEl = document.getElementById('birthdayCakeIcon');
    var dotsEl = document.getElementById('birthdayDots');
    var wishArea = document.getElementById('birthdayWishArea');
    var wishSent = document.getElementById('birthdayWishSent');
    var alreadyWished = document.getElementById('birthdayAlreadyWished');
    var textarea = document.getElementById('birthdayMessage');
    var anonToggle = document.getElementById('birthdayAnonToggle');
    var sendBtn = document.getElementById('birthdaySendBtn');
    var happyText = document.querySelector('#birthdayOverlay .birthday-happy-text');
    var subtitle = document.querySelector('#birthdayOverlay .birthday-subtitle');

    if (happyText) happyText.style.background = 'linear-gradient(135deg, ' + theme.grad[0] + ', ' + theme.accent + ', ' + theme.grad[1] + ')';
    if (happyText) happyText.style.webkitBackgroundClip = 'text';
    if (happyText) happyText.style.webkitTextFillColor = 'transparent';
    if (nameEl) nameEl.textContent = fullName;
    if (subtitle) subtitle.textContent = 'Wish them a wonderful day!';
    if (cakeEl) {
        cakeEl.style.background = 'linear-gradient(135deg, ' + theme.grad[0] + ', ' + theme.grad[1] + ')';
        cakeEl.style.boxShadow = '0 8px 30px ' + theme.grad[0] + '55';
        cakeEl.innerHTML = '<span style="font-size:36px;">' + theme.emojis[Math.floor(Math.random() * theme.emojis.length)] + '</span>';
    }

    if (dotsEl) {
        var dotsHtml = '';
        for (var i = 0; i < birthdayState.birthdays.length; i++) {
            dotsHtml += '<div class="birthday-dot' + (i === birthdayState.currentIndex ? ' active' : '') + '" onclick="goToBirthday(' + i + ')" style="' + (i === birthdayState.currentIndex ? 'background:' + theme.grad[0] : '') + '"></div>';
        }
        dotsEl.innerHTML = dotsHtml;
    }

    var alreadySent = false;
    if (typeof birthdayAlreadySent !== 'undefined' && birthdayAlreadySent[bp.user_id]) {
        alreadySent = true;
    }

    if (wishArea) wishArea.style.display = alreadySent ? 'none' : 'block';
    if (wishSent) wishSent.style.display = 'none';
    if (alreadyWished) alreadyWished.style.display = alreadySent ? 'block' : 'none';
    if (textarea) { textarea.value = ''; textarea.style.borderColor = ''; }
    if (anonToggle) anonToggle.checked = false;
    if (sendBtn) {
        sendBtn.disabled = false;
        sendBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Send Wishes';
        sendBtn.style.background = 'linear-gradient(135deg, ' + theme.grad[0] + ', ' + theme.grad[1] + ')';
        sendBtn.style.boxShadow = '0 4px 15px ' + theme.grad[0] + '44';
    }

    var skipBtn = document.getElementById('birthdaySkipBtn');
    if (skipBtn) {
        skipBtn.textContent = (birthdayState.birthdays.length > 1 && birthdayState.currentIndex < birthdayState.birthdays.length - 1) ? 'Next Birthday \u2192' : 'Close';
    }
}

function goToBirthday(index) {
    birthdayState.currentIndex = index;
    renderBirthdayCard();
}

function nextBirthday() {
    if (birthdayState.currentIndex < birthdayState.birthdays.length - 1) {
        birthdayState.currentIndex++;
        renderBirthdayCard();
    } else {
        closeBirthdayModal();
    }
}

function sendBirthdayWish() {
    var bp = birthdayState.birthdays[birthdayState.currentIndex];
    if (!bp) return;

    var textarea = document.getElementById('birthdayMessage');
    var anonToggle = document.getElementById('birthdayAnonToggle');
    var sendBtn = document.getElementById('birthdaySendBtn');
    var wishArea = document.getElementById('birthdayWishArea');
    var wishSent = document.getElementById('birthdayWishSent');

    var message = textarea ? textarea.value.trim() : '';
    var isAnonymous = anonToggle ? (anonToggle.checked ? 1 : 0) : 0;

    if (!message) {
        if (textarea) {
            textarea.style.borderColor = '#ef4444';
            textarea.focus();
            setTimeout(function() { textarea.style.borderColor = ''; }, 2000);
        }
        return;
    }

    sendBtn.disabled = true;
    sendBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '../apis/birthday_wish.php', true);
    xhr.setRequestHeader('Content-Type', 'application/json');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var resp = JSON.parse(xhr.responseText);
                if (resp.success) {
                    if (wishArea) wishArea.style.display = 'none';
                    if (wishSent) wishSent.style.display = 'block';
                    if (typeof birthdayAlreadySent === 'undefined') window.birthdayAlreadySent = {};
                    birthdayAlreadySent[bp.user_id] = true;
                    showBirthdayToast('Birthday wish sent!');
                    var btn = document.querySelector('.bdc-wish-btn[data-user-id="' + bp.user_id + '"]');
                    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-check"></i> Wished'; }
                } else {
                    sendBtn.disabled = false;
                    sendBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Send Wishes';
                    showBirthdayToast(resp.error || 'Failed to send wish', true);
                }
            } catch (e) {
                sendBtn.disabled = false;
                sendBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Send Wishes';
                showBirthdayToast('Error sending wish', true);
            }
        }
    };
    xhr.send(JSON.stringify({
        birthday_user_id: bp.user_id,
        message: message,
        is_anonymous: isAnonymous
    }));
}

function openWishModalFromCard(userId, fullName) {
    for (var i = 0; i < birthdayState.birthdays.length; i++) {
        if (birthdayState.birthdays[i].user_id === userId) {
            birthdayState.currentIndex = i;
            birthdayState.dismissed = false;
            sessionStorage.removeItem('birthday_dismissed_' + new Date().toDateString());
            showBirthdayModal();
            return;
        }
    }
    showInlineWishPrompt(userId, fullName);
}

function showInlineWishPrompt(userId, fullName) {
    var existing = document.getElementById('inlineWishPrompt');
    if (existing) existing.remove();

    var theme = getRandomTheme();
    var prompt = document.createElement('div');
    prompt.id = 'inlineWishPrompt';
    prompt.className = 'birthday-overlay active';
    prompt.innerHTML = '<div class="birthday-modal" style="max-width:380px; background:linear-gradient(135deg,' + theme.light + ',' + theme.bg + ',' + theme.light + ')">' +
        '<div class="birthday-modal-content">' +
        '<button class="birthday-close" onclick="document.getElementById(\'inlineWishPrompt\').remove(); document.body.style.overflow=\'\';">&times;</button>' +
        '<div class="birthday-cake-icon" style="background:linear-gradient(135deg,' + theme.grad[0] + ',' + theme.grad[1] + ')"><span style="font-size:36px;">' + theme.emojis[Math.floor(Math.random() * theme.emojis.length)] + '</span></div>' +
        '<div class="birthday-happy-text" style="background:linear-gradient(135deg,' + theme.grad[0] + ',' + theme.accent + ',' + theme.grad[1] + ');-webkit-background-clip:text;-webkit-text-fill-color:transparent;">Happy Birthday!</div>' +
        '<div class="birthday-person-name">' + fullName + '!</div>' +
        '<div class="birthday-wish-area">' +
        '<textarea id="inlineWishMsg" placeholder="Write your birthday wish..."></textarea>' +
        '<div class="birthday-anon-toggle"><label><span class="birthday-toggle-switch"><input type="checkbox" id="inlineAnonToggle"><span class="birthday-toggle-slider"></span></span> Send anonymously</label></div>' +
        '</div>' +
        '<div class="birthday-actions">' +
        '<button class="birthday-btn-wish birthday-btn-send" style="background:linear-gradient(135deg,' + theme.grad[0] + ',' + theme.grad[1] + ')" onclick="sendInlineWish(\'' + userId + '\')"><i class="fas fa-paper-plane"></i> Send</button>' +
        '<button class="birthday-btn-wish birthday-btn-whatsapp" onclick="openShareCard(\'' + userId + '\', \'' + fullName.replace(/'/g, "\\'") + '\')"><i class="fab fa-whatsapp"></i></button>' +
        '</div></div></div>';
    document.body.appendChild(prompt);
    document.body.style.overflow = 'hidden';
}

function sendInlineWish(userId) {
    var msg = document.getElementById('inlineWishMsg');
    var anon = document.getElementById('inlineAnonToggle');
    var message = msg ? msg.value.trim() : '';
    if (!message) { if(msg) { msg.style.borderColor='#ef4444'; setTimeout(function(){msg.style.borderColor='';},2000); } return; }

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '../apis/birthday_wish.php', true);
    xhr.setRequestHeader('Content-Type', 'application/json');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var resp = JSON.parse(xhr.responseText);
                if (resp.success) {
                    var el = document.getElementById('inlineWishPrompt');
                    if (el) el.remove();
                    document.body.style.overflow = '';
                    showBirthdayToast('Birthday wish sent!');
                    var btn = document.querySelector('.bdc-wish-btn[data-user-id="' + userId + '"]');
                    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-check"></i> Wished'; }
                } else {
                    showBirthdayToast(resp.error || 'Failed to send', true);
                }
            } catch(e) { showBirthdayToast('Error', true); }
        }
    };
    xhr.send(JSON.stringify({
        birthday_user_id: userId,
        message: message,
        is_anonymous: anon ? (anon.checked ? 1 : 0) : 0
    }));
}

/* ===================== BIRTHDAY CARD IMAGE GENERATOR ===================== */

function generateBirthdayCardCanvas(fullName, theme, wishText, design) {
    var W = 800;
    var designKey = (design && design.name) ? design.name : 'Classic';

    // Per-design sizing config. wishSize sets the base wish font; the card and
    // canvas grow automatically so the whole wish ALWAYS fits (never truncated).
    var configs = {
        'Classic':      { emojiSize: 50, titleSize: 40, nameSize: 30, wishSize: 18, pad: 30, sp: { emoji: 6, afterTitle: 6, afterName: 6 }, topZone: 60, bottomZone: 70, radius: 20, mode: 'classic' },
        'Balloons':     { emojiSize: 46, titleSize: 38, nameSize: 28, wishSize: 17, pad: 30, sp: { emoji: 5, afterTitle: 5, afterName: 5 }, topZone: 150, bottomZone: 40, radius: 22, mode: 'balloons' },
        'Confetti':     { emojiSize: 42, titleSize: 36, nameSize: 27, wishSize: 16, pad: 28, sp: { emoji: 4, afterTitle: 4, afterName: 4 }, topZone: 90, bottomZone: 50, radius: 20, mode: 'confetti' },
        'Floral':       { emojiSize: 46, titleSize: 38, nameSize: 28, wishSize: 17, pad: 30, sp: { emoji: 5, afterTitle: 5, afterName: 5 }, topZone: 90, bottomZone: 70, radius: 24, mode: 'floral' },
        'Geometric':    { emojiSize: 42, titleSize: 36, nameSize: 27, wishSize: 16, pad: 28, sp: { emoji: 4, afterTitle: 4, afterName: 4 }, topZone: 90, bottomZone: 70, radius: 16, mode: 'geometric' },
        'Minimalist':   { emojiSize: 44, titleSize: 38, nameSize: 29, wishSize: 17, pad: 34, sp: { emoji: 6, afterTitle: 6, afterName: 6 }, topZone: 60, bottomZone: 60, radius: 0, mode: 'minimalist' },
        'Modern':       { emojiSize: 46, titleSize: 36, nameSize: 28, wishSize: 16, pad: 30, sp: { emoji: 5, afterTitle: 5, afterName: 5 }, topZone: 130, bottomZone: 50, radius: 20, mode: 'modern' },
        'Cupcake':      { emojiSize: 46, titleSize: 38, nameSize: 28, wishSize: 17, pad: 30, sp: { emoji: 5, afterTitle: 5, afterName: 5 }, topZone: 90, bottomZone: 100, radius: 22, mode: 'cupcake' },
        'Starry Night': { emojiSize: 42, titleSize: 36, nameSize: 27, wishSize: 16, pad: 30, sp: { emoji: 4, afterTitle: 4, afterName: 4 }, topZone: 120, bottomZone: 50, radius: 20, mode: 'starry', dark: true },
        'Ribbon':       { emojiSize: 42, titleSize: 36, nameSize: 27, wishSize: 16, pad: 28, sp: { emoji: 4, afterTitle: 4, afterName: 4 }, topZone: 100, bottomZone: 50, radius: 20, mode: 'ribbon' },
        'Champagne':    { emojiSize: 40, titleSize: 34, nameSize: 26, wishSize: 16, pad: 28, sp: { emoji: 4, afterTitle: 4, afterName: 4 }, topZone: 90, bottomZone: 110, radius: 18, mode: 'champagne' },
        'Jubilee':      { emojiSize: 0, titleSize: 38, nameSize: 28, wishSize: 16, pad: 28, sp: { emoji: 0, afterTitle: 8, afterName: 5 }, topZone: 120, bottomZone: 60, radius: 20, mode: 'jubilee' }
    };
    var cfg = configs[designKey] || configs['Classic'];

    // ---- Shared helpers (ctx-based, defined once) ----
    function gradient(x0, y0, x1, y1) {
        var g = ctx.createLinearGradient(x0, y0, x1, y1);
        g.addColorStop(0, theme.grad[0]);
        g.addColorStop(0.5, theme.accent);
        g.addColorStop(1, theme.grad[1]);
        return g;
    }
    function titleGradient() { return gradient(W * 0.2, 0, W * 0.8, 0); }

    // content geometry --------------------------------------------------
    var cardX = 80, cardW = W - 160;
    var wishMaxW = cardW - 60;                 // generous wrapping width
    var defaultWish = 'Wishing you a year filled with joy, laughter, and all your heart desires!';
    var wishBase = wishText ? ('\u201C' + wishText + '\u201D') : defaultWish;

    // Provisional canvas so we can measure the real wrapped wish with wrapText.
    var canvas = document.createElement('canvas');
    canvas.width = W; canvas.height = 500;
    var ctx = canvas.getContext('2d');
    ctx.font = 'italic ' + cfg.wishSize + 'px Inter, Arial, sans-serif';
    var wishLines = wrapText(ctx, wishBase, wishMaxW, cfg.wishSize);

    var emojiH = cfg.emojiSize;
    var titleH = Math.round(cfg.titleSize * 1.25);
    var nameH = Math.round(cfg.nameSize * 1.25);
    var wishH = Math.round(wishLines.length * cfg.wishSize * 1.45);
    var stackH = emojiH + cfg.sp.emoji + titleH + cfg.sp.afterTitle + nameH + cfg.sp.afterName + wishH;
    var cardH = stackH + cfg.pad * 2;
    var cardTop = cfg.topZone;
    var H = cardTop + cardH + cfg.bottomZone;
    var contentTop = cardTop + cfg.pad;
    var contentBottom = contentTop + stackH;
    var brandingY = H - 34;
    var bottomAnchor = H - cfg.bottomZone;      // for bottom decorations

    // Finalize canvas size (resets context state, which we rebuild below).
    canvas.width = W; canvas.height = H;
    ctx = canvas.getContext('2d');

    // ---- base drawing ----
    var bgGrad = ctx.createLinearGradient(0, 0, W, H);
    bgGrad.addColorStop(0, theme.light);
    bgGrad.addColorStop(0.3, theme.bg);
    bgGrad.addColorStop(0.7, theme.light);
    bgGrad.addColorStop(1, theme.bg);
    ctx.fillStyle = bgGrad;
    ctx.fillRect(0, 0, W, H);

    function drawCard(radius, fill, stroke) {
        roundRect(ctx, cardX, cardTop, cardW, cardH, radius);
        ctx.fillStyle = fill || 'rgba(255,255,255,0.9)';
        ctx.fill();
        if (stroke) { ctx.strokeStyle = stroke; ctx.lineWidth = 2; ctx.stroke(); }
    }

    // ---- content stack (sized exactly to content, centred in the card) ----
    function drawContentStack() {
        var y = contentTop;
        if (cfg.emojiSize > 0) {
            var e = theme.emojis[Math.floor(Math.random() * theme.emojis.length)];
            ctx.font = cfg.emojiSize + 'px serif';
            ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
            ctx.fillText(e, W / 2, y + emojiH / 2);
            ctx.textBaseline = 'alphabetic';
            y += emojiH + cfg.sp.emoji;
        }
        // Title
        ctx.fillStyle = titleGradient();
        ctx.font = 'bold ' + cfg.titleSize + 'px Inter, Arial, sans-serif';
        ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.fillText('Happy Birthday!', W / 2, y + titleH / 2);
        ctx.textBaseline = 'alphabetic';
        y += titleH + cfg.sp.afterTitle;
        // Name
        ctx.fillStyle = theme.text;
        ctx.font = 'bold ' + cfg.nameSize + 'px Inter, Arial, sans-serif';
        ctx.textAlign = 'center';
        var disp = fullName;
        while (ctx.measureText(disp).width > wishMaxW && disp.length > 5) disp = disp.substring(0, disp.length - 5).trim() + '...';
        ctx.fillText(disp, W / 2, y + nameH / 2);
        y += nameH + cfg.sp.afterName;
        // Wish (full, wrapped, fits exactly)
        ctx.font = 'italic ' + cfg.wishSize + 'px Inter, Arial, sans-serif';
        ctx.textAlign = 'center';
        ctx.globalAlpha = wishText ? 0.92 : 0.6;
        ctx.fillStyle = theme.text;
        var lineH = cfg.wishSize * 1.45;
        var startY = y + wishH - lineH + (lineH - cfg.wishSize * 0.75);
        for (var t = 0; t < wishLines.length; t++) {
            ctx.fillText(wishLines[t], W / 2, startY + t * lineH);
        }
        ctx.globalAlpha = 1;
    }

    ctx.textAlign = 'center'; ctx.textBaseline = 'alphabetic';

    // ===================== MODE DECORATIONS =====================

    if (cfg.mode === 'balloons') {
        ctx.globalAlpha = 0.05;
        for (var bb1 = 0; bb1 < 5; bb1++) {
            ctx.beginPath(); ctx.arc(120 + bb1 * 150, 50 + bb1 * 25, 70, 0, Math.PI * 2);
            ctx.fillStyle = theme.grad[bb1 % 2]; ctx.fill();
        }
        ctx.globalAlpha = 1;
        var trios = [
            [{ x: 110, y: 90, r: 42 }, { x: 175, y: 132, r: 34 }, { x: 235, y: 84, r: 30 }],
            [{ x: 690, y: 90, r: 40 }, { x: 640, y: 136, r: 32 }, { x: 585, y: 88, r: 28 }]
        ];
        for (var tg = 0; tg < trios.length; tg++) {
            trios[tg].forEach(function (bal, idx) {
                ctx.strokeStyle = theme.accent; ctx.globalAlpha = 0.5; ctx.lineWidth = 2;
                ctx.beginPath(); ctx.moveTo(bal.x, bal.y + bal.r * 1.1); ctx.lineTo(bal.x, bal.y + bal.r * 1.1 + 50 + idx * 14); ctx.stroke();
                ctx.globalAlpha = 1;
                var bg3 = ctx.createLinearGradient(bal.x - bal.r, bal.y - bal.r, bal.x + bal.r, bal.y + bal.r);
                bg3.addColorStop(0, theme.grad[idx % 2]); bg3.addColorStop(1, theme.accent);
                ctx.fillStyle = bg3;
                ctx.beginPath(); ctx.ellipse(bal.x, bal.y, bal.r, bal.r * 1.25, 0, 0, Math.PI * 2); ctx.fill();
                ctx.beginPath(); ctx.moveTo(bal.x, bal.y + bal.r * 1.25); ctx.lineTo(bal.x - 6, bal.y + bal.r * 1.25 + 12); ctx.lineTo(bal.x + 6, bal.y + bal.r * 1.25 + 12); ctx.closePath(); ctx.fillStyle = theme.grad[idx % 2]; ctx.fill();
                ctx.globalAlpha = 0.35; ctx.fillStyle = '#fff';
                ctx.beginPath(); ctx.ellipse(bal.x - bal.r * 0.35, bal.y - bal.r * 0.4, bal.r * 0.22, bal.r * 0.3, -0.5, 0, Math.PI * 2); ctx.fill();
                ctx.globalAlpha = 1;
            });
        }

    } else if (cfg.mode === 'confetti') {
        var nc2 = 24;
        for (var r2 = 0; r2 < nc2; r2++) {
            ctx.save(); ctx.translate(W / 2, 200); ctx.rotate((r2 / nc2) * Math.PI * 2);
            ctx.globalAlpha = 0.07; ctx.fillStyle = theme.grad[r2 % 2];
            ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(150, -14); ctx.lineTo(150, 14); ctx.closePath(); ctx.fill();
            ctx.restore();
        }
        ctx.globalAlpha = 1;
        var cpool = [theme.grad[0], theme.grad[1], theme.accent, '#34d399', '#60a5fa', '#fbbf24'];
        for (var ci = 0; ci < 46; ci++) {
            ctx.save(); ctx.globalAlpha = 0.3 + Math.random() * 0.5; ctx.translate(Math.random() * W, Math.random() * H);
            ctx.rotate(Math.random() * Math.PI); ctx.fillStyle = cpool[Math.floor(Math.random() * cpool.length)];
            ctx.fillRect(-4, -9, 8, 18); ctx.restore();
        }
        ctx.globalAlpha = 1;

    } else if (cfg.mode === 'floral') {
        function petal(cx, cy, rad, rot) {
            ctx.save(); ctx.translate(cx, cy); ctx.rotate(rot || 0);
            ctx.globalAlpha = 0.85; ctx.fillStyle = theme.accent;
            for (var p = 0; p < 5; p++) { var a = (p / 5) * Math.PI * 2; ctx.beginPath(); ctx.arc(Math.cos(a) * rad * 0.75, Math.sin(a) * rad * 0.75, rad * 0.5, 0, Math.PI * 2); ctx.fill(); }
            ctx.globalAlpha = 0.9; ctx.fillStyle = '#fff'; ctx.beginPath(); ctx.arc(0, 0, rad * 0.5, 0, Math.PI * 2); ctx.fill(); ctx.restore();
        }
        function leafBranch(cx, cy) {
            ctx.strokeStyle = theme.grad[0]; ctx.globalAlpha = 0.5; ctx.lineWidth = 3;
            ctx.beginPath(); ctx.moveTo(cx, cy); ctx.quadraticCurveTo(cx - 70, cy + 40, cx - 130, cy + 120); ctx.stroke();
            ctx.globalAlpha = 0.6; ctx.fillStyle = '#34d399';
            [[cx - 55, cy + 40], [cx - 95, cy + 70]].forEach(function (lp) { ctx.beginPath(); ctx.ellipse(lp[0], lp[1], 12, 5, 0.6, 0, Math.PI * 2); ctx.fill(); });
            ctx.globalAlpha = 1;
        }
        petal(105, 110, 22, 0); petal(150, 72, 16, 0.7); petal(160, 128, 13, 0.3);
        petal(695, 110, 22, 0); petal(650, 72, 16, 0.6); petal(640, 130, 13, 0.3);
        leafBranch(130, 95); leafBranch(665, 95);
        petal(110, bottomAnchor + 20, 18, 0.2); petal(690, bottomAnchor + 20, 18, 0.2);
        ctx.globalAlpha = 0.05;
        for (var fb = 0; fb < 5; fb++) { ctx.beginPath(); ctx.arc(130 + fb * 140, 90 + (fb % 3) * 120, 80, 0, Math.PI * 2); ctx.fillStyle = theme.grad[fb % 2]; ctx.fill(); }
        ctx.globalAlpha = 1;

    } else if (cfg.mode === 'geometric') {
        ctx.save(); ctx.globalAlpha = 0.14;
        ctx.fillStyle = theme.grad[0]; ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(220, 0); ctx.lineTo(0, 220); ctx.closePath(); ctx.fill();
        ctx.fillStyle = theme.grad[1]; ctx.beginPath(); ctx.moveTo(W, H); ctx.lineTo(W - 220, H); ctx.lineTo(W, H - 220); ctx.closePath(); ctx.fill();
        ctx.fillStyle = theme.accent; ctx.beginPath(); ctx.moveTo(0, H); ctx.lineTo(150, H); ctx.lineTo(0, H - 150); ctx.closePath(); ctx.fill();
        ctx.restore(); ctx.globalAlpha = 1;
        ctx.fillStyle = theme.accent; ctx.globalAlpha = 0.5;
        ctx.beginPath(); ctx.moveTo(W / 2 - 90, 60); ctx.lineTo(W / 2 + 90, 60); ctx.lineTo(W / 2, 14); ctx.closePath(); ctx.fill();
        ctx.globalAlpha = 0.25;
        ctx.beginPath(); ctx.moveTo(W / 2 - 60, 60); ctx.lineTo(W / 2 + 60, 60); ctx.lineTo(W / 2, 26); ctx.closePath(); ctx.fill();
        ctx.globalAlpha = 1;
        ctx.strokeStyle = theme.accent; ctx.globalAlpha = 0.35; ctx.lineWidth = 3;
        drawDiamond(ctx, 120, 150, 34); ctx.stroke();
        drawDiamond(ctx, W - 120, 150, 34); ctx.stroke();
        ctx.globalAlpha = 1;

    } else if (cfg.mode === 'minimalist') {
        ctx.strokeStyle = theme.accent; ctx.globalAlpha = 0.5; ctx.lineWidth = 2;
        ctx.strokeRect(50, 40, W - 100, H - 80);
        ctx.globalAlpha = 0.22; ctx.strokeRect(64, 54, W - 128, H - 108);
        ctx.globalAlpha = 1;

    } else if (cfg.mode === 'modern') {
        ctx.fillStyle = titleGradient();
        ctx.fillRect(0, 0, W, 96);
        ctx.globalAlpha = 0.2; ctx.fillStyle = '#fff';
        ctx.beginPath(); ctx.arc(W - 60, 20, 55, 0, Math.PI * 2); ctx.fill();
        ctx.beginPath(); ctx.arc(40, 90, 40, 0, Math.PI * 2); ctx.fill();
        ctx.globalAlpha = 1;
        ctx.fillStyle = '#fff'; ctx.font = 'bold 34px Inter, Arial, sans-serif';
        ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.fillText('HAPPY BIRTHDAY', W / 2, 55);
        ctx.textBaseline = 'alphabetic';

    } else if (cfg.mode === 'cupcake') {
        ctx.globalAlpha = 0.06;
        for (var cd = 0; cd < 5; cd++) { ctx.beginPath(); ctx.arc(140 + cd * 140, 80 + (cd % 2) * 80, 60, 0, Math.PI * 2); ctx.fillStyle = theme.grad[cd % 2]; ctx.fill(); }
        ctx.globalAlpha = 1;
        function cupcake(cx, baseY, s) {
            ctx.fillStyle = theme.accent; ctx.globalAlpha = 0.55;
            ctx.beginPath(); ctx.moveTo(cx - 20 * s, baseY); ctx.lineTo(cx + 20 * s, baseY); ctx.lineTo(cx + 12 * s, baseY + 26 * s); ctx.lineTo(cx - 12 * s, baseY + 26 * s); ctx.closePath(); ctx.fill();
            ctx.fillStyle = 'rgba(255,255,255,0.95)';
            ctx.beginPath(); ctx.moveTo(cx - 22 * s, baseY + 2); ctx.quadraticCurveTo(cx, baseY - 16 * s, cx + 22 * s, baseY + 2); ctx.closePath(); ctx.fill();
            ctx.fillStyle = theme.grad[0]; ctx.beginPath(); ctx.arc(cx, baseY - 14 * s, 5 * s, 0, Math.PI * 2); ctx.fill();
            ctx.globalAlpha = 1;
        }
        var cupBase = H - 66;
        cupcake(W / 2 - 260, cupBase, 1); cupcake(W / 2, cupBase, 1.15); cupcake(W / 2 + 260, cupBase, 1);

    } else if (cfg.mode === 'starry') {
        var sng = ctx.createLinearGradient(0, 0, 0, H);
        sng.addColorStop(0, '#1e1b4b'); sng.addColorStop(1, '#4c1d95');
        ctx.fillStyle = sng; ctx.fillRect(0, 0, W, H);
        for (var st = 0; st < 110; st++) {
            ctx.globalAlpha = 0.3 + Math.random() * 0.7; ctx.fillStyle = Math.random() < 0.5 ? '#fff' : '#fbbf24';
            var sx = Math.random() * W, sy = Math.random() * H, sr = Math.random() * 2.2;
            ctx.beginPath(); ctx.arc(sx, sy, sr, 0, Math.PI * 2); ctx.fill();
        }
        ctx.globalAlpha = 1;
        ctx.fillStyle = '#fde68a'; ctx.beginPath(); ctx.arc(W - 90, 80, 40, 0, Math.PI * 2); ctx.fill();
        ctx.fillStyle = sng; ctx.beginPath(); ctx.arc(W - 104, 70, 34, 0, Math.PI * 2); ctx.fill();

    } else if (cfg.mode === 'ribbon') {
        ctx.globalAlpha = 0.06;
        for (var rb = 0; rb < 5; rb++) { ctx.beginPath(); ctx.arc(140 + rb * 130, 80 + (rb % 2) * 70, 60, 0, Math.PI * 2); ctx.fillStyle = theme.grad[rb % 2]; ctx.fill(); }
        ctx.globalAlpha = 1;
        var gx = W - 150, gy = cardTop + 6, gs = 44;
        if (gy - 16 > 12) {
            ctx.fillStyle = theme.accent; roundRect(ctx, gx - gs, gy - 16, gs * 2, gs * 2, 8); ctx.fill();
            ctx.fillStyle = 'rgba(255,255,255,0.9)'; roundRect(ctx, gx - 10, gy - 34, 20, gs * 2 + 18, 6); ctx.fill();
            ctx.fillStyle = theme.grad[0]; ctx.beginPath(); ctx.arc(gx - 12, gy - 34, 9, 0, Math.PI * 2); ctx.fill();
            ctx.beginPath(); ctx.arc(gx + 12, gy - 34, 9, 0, Math.PI * 2); ctx.fill();
        }
        ctx.fillStyle = titleGradient(); roundRect(ctx, 0, 0, W, 14, 0); ctx.fill();
        roundRect(ctx, 0, H - 14, W, 14, 0); ctx.fill();

    } else if (cfg.mode === 'champagne') {
        var sg = ctx.createLinearGradient(0, 0, W, H);
        sg.addColorStop(0, theme.light); sg.addColorStop(1, theme.bg);
        ctx.fillStyle = sg; ctx.fillRect(0, 0, W, H);
        ctx.save(); ctx.globalAlpha = 0.12; ctx.fillStyle = theme.grad[0];
        ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(W, H - 140); ctx.lineTo(W, H); ctx.lineTo(0, H); ctx.closePath(); ctx.fill();
        ctx.restore(); ctx.globalAlpha = 1;
        function glass(cx, baseY, s) {
            ctx.strokeStyle = theme.accent; ctx.globalAlpha = 0.7; ctx.lineWidth = 3;
            ctx.beginPath(); ctx.moveTo(cx - 22 * s, baseY); ctx.lineTo(cx - 14 * s, baseY - 46 * s); ctx.quadraticCurveTo(cx - 14 * s, baseY - 60 * s, cx, baseY - 60 * s); ctx.quadraticCurveTo(cx + 14 * s, baseY - 60 * s, cx + 14 * s, baseY - 46 * s); ctx.lineTo(cx + 22 * s, baseY); ctx.closePath(); ctx.stroke();
            ctx.beginPath(); ctx.moveTo(cx - 15 * s, baseY); ctx.lineTo(cx - 15 * s, baseY + 40 * s); ctx.moveTo(cx + 15 * s, baseY); ctx.lineTo(cx + 15 * s, baseY + 40 * s); ctx.moveTo(cx - 15 * s, baseY + 40 * s); ctx.lineTo(cx + 15 * s, baseY + 40 * s); ctx.stroke();
            ctx.globalAlpha = 1; ctx.fillStyle = theme.accent; ctx.globalAlpha = 0.6;
            for (var bu = 0; bu < 4; bu++) { ctx.beginPath(); ctx.arc(cx - 6 * s + bu * 4 * s, baseY - 14 * s - bu * 8 * s, 2, 0, Math.PI * 2); ctx.fill(); }
            ctx.globalAlpha = 1;
        }
        var glBase = H - 96;
        glass(W / 2 - 260, glBase, 0.9); glass(W / 2 + 260, glBase, 0.9); glass(W / 2, glBase + 8, 1.0);

    } else if (cfg.mode === 'jubilee') {
        ctx.globalAlpha = 0.06;
        for (var jb = 0; jb < 6; jb++) { ctx.beginPath(); ctx.arc(120 + jb * 130, 90 + (jb % 2) * 100, 70, 0, Math.PI * 2); ctx.fillStyle = theme.grad[jb % 2]; ctx.fill(); }
        ctx.globalAlpha = 1;
        function star(cx, cy, r) {
            ctx.save(); ctx.translate(cx, cy); ctx.fillStyle = theme.accent; ctx.globalAlpha = 0.7; ctx.beginPath();
            for (var s2 = 0; s2 < 5; s2++) { var oA = s2 * Math.PI / 2.5 - Math.PI / 2; var iA = oA + Math.PI / 5; ctx.lineTo(Math.cos(oA) * r, Math.sin(oA) * r); ctx.lineTo(Math.cos(iA) * r * 0.45, Math.sin(iA) * r * 0.45); }
            ctx.closePath(); ctx.fill(); ctx.restore(); ctx.globalAlpha = 1;
        }
        star(130, 120, 24); star(W - 130, 120, 24);
        star(W / 2, 96, 18);
        ctx.fillStyle = titleGradient(); ctx.beginPath(); ctx.arc(W / 2, 168, 40, 0, Math.PI * 2); ctx.fill();
        ctx.fillStyle = '#fff'; ctx.font = '30px serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.fillText('\u2B50', W / 2, 170); ctx.textBaseline = 'alphabetic';
    }

    // ---- the content card (grows with the wish) ----
    var cardFill = cfg.mode === 'starry' ? 'rgba(255,255,255,0.92)' : 'rgba(255,255,255,0.9)';
    drawCard(cfg.radius, cardFill, theme.accent + '55');

    var tmpText = theme.text;
    if (cfg.dark) theme.text = '#312e81';
    drawContentStack();
    theme.text = tmpText;

    // ---- top/bottom bar accents (drawn over background, under card is fine) ----
    ctx.fillStyle = titleGradient();
    ctx.fillRect(0, 0, W, 8);
    ctx.fillRect(0, H - 8, W, 8);

    // ---- branding ----
    ctx.globalAlpha = 0.35;
    ctx.fillStyle = cfg.dark ? '#c7d2fe' : theme.text;
    ctx.font = '13px Inter, Arial, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('CATUC University  \u2022  Celebrating You  \uD83C\uDF89', W / 2, brandingY);
    ctx.globalAlpha = 1;

    return canvas;
}

function drawDiamond(ctx, cx, cy, r) {
    ctx.beginPath();
    ctx.moveTo(cx, cy - r);
    ctx.lineTo(cx + r, cy);
    ctx.lineTo(cx, cy + r);
    ctx.lineTo(cx - r, cy);
    ctx.closePath();
}

function wrapText(ctx, text, maxWidth) {
    var words = text.split(' ');
    var lines = [];
    var currentLine = words[0];
    for (var i = 1; i < words.length; i++) {
        var testLine = currentLine + ' ' + words[i];
        if (ctx.measureText(testLine).width > maxWidth) {
            lines.push(currentLine);
            currentLine = words[i];
        } else {
            currentLine = testLine;
        }
    }
    lines.push(currentLine);
    return lines;
}

function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.lineTo(x + w - r, y);
    ctx.quadraticCurveTo(x + w, y, x + w, y + r);
    ctx.lineTo(x + w, y + h - r);
    ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
    ctx.lineTo(x + r, y + h);
    ctx.quadraticCurveTo(x, y + h, x, y + h - r);
    ctx.lineTo(x, y + r);
    ctx.quadraticCurveTo(x, y, x + r, y);
    ctx.closePath();
}

/* ===================== SHARE CARD MODAL ===================== */

function openShareCard(userId, fullName) {
    var existing = document.getElementById('shareCardModal');
    if (existing) existing.remove();

    var themeIndex = Math.floor(Math.random() * birthdayThemes.length);
    var theme = birthdayThemes[themeIndex];
    var designIndex = Math.floor(Math.random() * birthdayDesigns.length);
    var design = birthdayDesigns[designIndex];
    var canvas = generateBirthdayCardCanvas(fullName, theme, null, design);

    var swatchHtml = '';
    for (var s = 0; s < birthdayThemes.length; s++) {
        swatchHtml += '<div class="share-theme-swatch' + (s === themeIndex ? ' active' : '') + '" style="background:linear-gradient(135deg,' + birthdayThemes[s].grad[0] + ',' + birthdayThemes[s].grad[1] + ');border-color:' + (s === themeIndex ? birthdayThemes[s].grad[0] : 'transparent') + ';" title="' + birthdayThemes[s].name + '" onclick="selectShareTheme(' + s + ')"></div>';
    }

    var designHtml = '';
    for (var d = 0; d < birthdayDesigns.length; d++) {
        designHtml += '<div class="share-design-option' + (d === designIndex ? ' active' : '') + '" title="' + birthdayDesigns[d].name + '" onclick="selectShareDesign(' + d + ')"><span class="share-design-icon">' + birthdayDesigns[d].icon + '</span><span class="share-design-name">' + birthdayDesigns[d].name + '</span></div>';
    }

    var overlay = document.createElement('div');
    overlay.id = 'shareCardModal';
    overlay.className = 'birthday-overlay active';
    overlay.style.zIndex = '10001';
    overlay.innerHTML =
        '<div class="share-card-modal" style="background:#fff;border-radius:20px;max-width:500px;width:92%;overflow:hidden;box-shadow:0 25px 80px rgba(0,0,0,0.25);position:relative;">' +
        '<div id="shareCardHeader" style="background:linear-gradient(135deg,' + theme.grad[0] + ',' + theme.grad[1] + ');padding:16px 20px;display:flex;align-items:center;justify-content:space-between;">' +
        '<span style="color:white;font-weight:700;font-size:15px;"><i class="fas fa-share-alt"></i> Share Birthday Card</span>' +
        '<button onclick="document.getElementById(\'shareCardModal\').remove();" style="background:rgba(255,255,255,0.2);border:none;color:white;width:30px;height:30px;border-radius:50%;cursor:pointer;font-size:16px;">&times;</button>' +
        '</div>' +
        '<div style="padding:20px;text-align:center;">' +
        '<div id="shareCardPreview" style="margin-bottom:16px;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;"></div>' +
        '<div style="margin-bottom:14px;">' +
        '<label style="font-size:12px;font-weight:600;color:#64748b;display:block;margin-bottom:6px;">Add your personal message (optional) - it appears on the card and in WhatsApp:</label>' +
        '<textarea id="shareCardWish" rows="2" style="width:100%;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;font-family:Inter,sans-serif;font-size:13px;resize:none;outline:none;" placeholder="e.g. Wishing you all the best!"></textarea>' +
        '</div>' +
        '<div class="share-theme-label">Choose a theme:</div>' +
        '<div id="shareThemeSwatches" class="share-theme-swatches">' + swatchHtml + '</div>' +
        '<div style="height:16px;"></div>' +
        '<div class="share-theme-label">Choose a design:</div>' +
        '<div id="shareDesignOptions" class="share-design-options">' + designHtml + '</div>' +
        '<div style="height:16px;"></div>' +
        '<div id="shareCardButtons" style="display:flex;gap:10px;">' +
        '<button onclick="downloadShareCard()" style="flex:1;padding:12px;border:none;border-radius:12px;background:#f1f5f9;color:#475569;font-weight:700;font-family:Inter,sans-serif;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;font-size:14px;">' +
        '<i class="fas fa-download"></i> Save Card</button>' +
        '<button onclick="shareCardToWhatsApp()" style="flex:1;padding:12px;border:none;border-radius:12px;background:#25d366;color:white;font-weight:700;font-family:Inter,sans-serif;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;font-size:14px;">' +
        '<i class="fab fa-whatsapp"></i> Share Image</button>' +
        '</div>' +
        '</div></div>';

    document.body.appendChild(overlay);
    overlay.addEventListener('click', function(e) { if (e.target === overlay) overlay.remove(); });

    var preview = document.getElementById('shareCardPreview');
    canvas.style.width = '100%';
    canvas.style.height = 'auto';
    preview.appendChild(canvas);

    var wishEl = document.getElementById('shareCardWish');
    if (wishEl) {
        wishEl.value = theme.wish || '';
        wishEl.addEventListener('input', refreshShareCard, false);
    }

    window._shareCardCanvas = canvas;
    window._shareCardFullName = fullName;
    window._shareCardTheme = theme;
    window._shareCardThemeIndex = themeIndex;
    window._shareCardDesign = design;
    window._shareCardDesignIndex = designIndex;
    window._shareCardUserId = userId;
}

function selectShareTheme(index) {
    if (!birthdayThemes[index]) return;
    var theme = birthdayThemes[index];
    window._shareCardTheme = theme;
    window._shareCardThemeIndex = index;

    var header = document.getElementById('shareCardHeader');
    if (header) header.style.background = 'linear-gradient(135deg,' + theme.grad[0] + ',' + theme.grad[1] + ')';

    var wishEl = document.getElementById('shareCardWish');
    if (wishEl && !wishEl.value.trim()) wishEl.value = theme.wish || '';

    var swatches = document.querySelectorAll('#shareThemeSwatches .share-theme-swatch');
    for (var i = 0; i < swatches.length; i++) {
        swatches[i].classList.toggle('active', i === index);
        swatches[i].style.borderColor = (i === index) ? birthdayThemes[i].grad[0] : 'transparent';
    }

    refreshShareCard();
}

function selectShareDesign(index) {
    if (!birthdayDesigns[index]) return;
    var design = birthdayDesigns[index];
    window._shareCardDesign = design;
    window._shareCardDesignIndex = index;

    var options = document.querySelectorAll('#shareDesignOptions .share-design-option');
    for (var i = 0; i < options.length; i++) {
        options[i].classList.toggle('active', i === index);
    }

    refreshShareCard();
}

function refreshShareCard() {
    var wishText = document.getElementById('shareCardWish') ? document.getElementById('shareCardWish').value.trim() : '';
    var canvas = generateBirthdayCardCanvas(window._shareCardFullName, window._shareCardTheme, wishText || null, window._shareCardDesign);
    var preview = document.getElementById('shareCardPreview');
    if (preview) {
        preview.innerHTML = '';
        canvas.style.width = '100%';
        canvas.style.height = 'auto';
        preview.appendChild(canvas);
    }
    window._shareCardCanvas = canvas;
}

function downloadShareCard() {
    refreshShareCard();
    var link = document.createElement('a');
    link.download = 'birthday-' + window._shareCardFullName.replace(/\s+/g, '-').toLowerCase() + '.png';
    link.href = window._shareCardCanvas.toDataURL('image/png');
    link.click();
    showBirthdayToast('Card saved to your device!');
}

function shareCardToWhatsApp() {
    refreshShareCard();

    window._shareCardCanvas.toBlob(function(blob) {
        var fileName = 'birthday-' + window._shareCardFullName.replace(/\s+/g, '-').toLowerCase() + '.png';
        var file = new File([blob], fileName, { type: 'image/png' });

        // Try Web Share API (works on mobile - shares the image directly to WhatsApp)
        if (navigator.share && navigator.canShare && navigator.canShare({ files: [file] })) {
            navigator.share({
                files: [file],
                title: 'Happy Birthday ' + window._shareCardFullName + '!'
            }).then(function() {
                showBirthdayToast('Card shared!');
            }).catch(function(err) {
                if (err.name !== 'AbortError') {
                    fallbackDownloadAndOpen(blob, fileName);
                }
            });
        } else {
            // Fallback: download the image and open WhatsApp
            fallbackDownloadAndOpen(blob, fileName);
        }
    }, 'image/png');
}

function getWhatsAppText() {
    var name = window._shareCardFullName || 'you';
    var theme = window._shareCardTheme || birthdayThemes[0];
    var wishEl = document.getElementById('shareCardWish');
    var wish = wishEl ? wishEl.value.trim() : '';

    var text = '\uD83C\uDF82 Happy Birthday to ' + name + '! \uD83C\uDF89';
    if (wish) {
        text += '\n\n\u201C' + wish + '\u201D';
    }
    text += '\n\n\uD83C\uDF81 Wishing you a wonderful year ahead!';
    return text;
}

function fallbackDownloadAndOpen(blob, fileName) {
    // Download the image for user to attach manually
    var url = URL.createObjectURL(blob);
    var link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);

    setTimeout(function() { URL.revokeObjectURL(url); }, 5000);

    // Open WhatsApp with the wish text
    var text = getWhatsAppText();
    var url2 = 'https://wa.me/?text=' + encodeURIComponent(text);
    window.open(url2, '_blank');

    showBirthdayToast('Image saved! Attach it in WhatsApp.');
}

function shareCardDirect(userId, fullName) {
    openShareCard(userId, fullName);
}

function shareOnWhatsApp(fullName, wish) {
    var text = '\uD83C\uDF82 Happy Birthday to ' + fullName + '! \uD83C\uDF89';
    if (wish) text += '\n\n\u201C' + wish + '\u201D';
    text += '\n\n\uD83C\uDF81 Wishing you a wonderful year ahead!';
    window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank');
}

/* ===================== UTILITIES ===================== */

function showBirthdayToast(message, isError) {
    var existing = document.querySelector('.birthday-toast');
    if (existing) existing.remove();

    var toast = document.createElement('div');
    toast.className = 'birthday-toast';
    toast.innerHTML = '<i class="fas ' + (isError ? 'fa-exclamation-circle' : 'fa-check-circle') + '" style="color:' + (isError ? '#ef4444' : '#10b981') + '"></i> ' + message;
    document.body.appendChild(toast);

    setTimeout(function() { toast.classList.add('show'); }, 50);
    setTimeout(function() {
        toast.classList.remove('show');
        setTimeout(function() { toast.remove(); }, 400);
    }, 3000);
}

function toggleWishesViewer() {
    var viewer = document.getElementById('birthdayWishesViewer');
    if (viewer) viewer.style.display = viewer.style.display === 'none' ? 'block' : 'none';
}
