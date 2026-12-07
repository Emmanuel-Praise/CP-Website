/* CATUC portal browser-push opt-in + service worker registration. */
(function () {
  'use strict';

  function base() {
    // Pages live one level down (/student/, /staff/, /admin/ …), APIs + sw.js live at site root.
    // '/student/dashboard.php' -> '/', '/portal/student/dashboard.php' -> '/portal/'
    var parts = window.location.pathname.split('/').filter(Boolean);
    parts.pop(); // page file
    parts.pop(); // current directory
    return '/' + parts.join('/') + (parts.length ? '/' : '');
  }
  var ROOT = base();

  function withTimeout(promise, ms, msg) {
    var t;
    var timeout = new Promise(function (_, reject) {
      t = setTimeout(function () { reject(new Error(msg || 'Timed out. Check your connection.')); }, ms);
    });
    return Promise.race([promise, timeout]).then(function (v) { clearTimeout(t); return v; }, function (e) { clearTimeout(t); throw e; });
  }

  function url64ToU8(base64String) {
    var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    var raw = window.atob(base64);
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }

  function api(path, body) {
    return fetch(ROOT + 'apis/' + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body || {})
    }).then(function (r) { return r.json().catch(function () { return {}; }); });
  }

  function saveSubscription(sub) {
    var raw = sub && sub.toJSON ? sub.toJSON() : null;
    if (!raw || !raw.endpoint || !raw.keys) return Promise.reject(new Error('This browser returned an invalid notification subscription.'));
    return withTimeout(
      api('push_subscribe.php', { endpoint: raw.endpoint, keys: raw.keys }),
      15000, 'Save request timed out.'
    ).then(function (j) {
      if (!j.ok) throw new Error((j && j.message) || 'Server refused to save.');
      return true;
    });
  }

  function supported() {
    return ('serviceWorker' in navigator) && ('PushManager' in window) && ('Notification' in window);
  }

  function ensureBanner() {
    if (window.__pushModalShown) return;
    if (document.getElementById('pushOptBanner')) return;
    if (!supported() || Notification.permission === 'granted' || Notification.permission === 'denied') return;
    if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') return;
    var bar = document.createElement('div');
    bar.id = 'pushOptBanner';
    bar.setAttribute('style', 'position:fixed;left:12px;right:12px;bottom:12px;z-index:9999;display:flex;gap:10px;align-items:center;background:#1e293b;color:#fff;padding:12px 16px;border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.3);font-size:14px;');
    bar.innerHTML = '<span style="flex:1">🔔 Get class reminders, timetable updates & birthday alerts on this device — even when the portal is closed.</span>';
    var btn = document.createElement('button');
    btn.textContent = 'Enable';
    btn.setAttribute('style', 'background:#2563eb;color:#fff;border:none;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer;white-space:nowrap;');
    btn.onclick = function () {
      btn.disabled = true; btn.textContent = 'Wait…';
      enablePush(true).catch(function (e) {
        btn.disabled = false; btn.textContent = 'Enable';
        btn.title = pushErrorText(e);
      });
    };
    var x = document.createElement('button');
    x.textContent = '✕';
    x.setAttribute('aria-label', 'Dismiss');
    x.setAttribute('style', 'background:transparent;color:#94a3b8;border:none;font-size:16px;cursor:pointer;');
    x.onclick = function () { bar.remove(); try { sessionStorage.setItem('pushBannerOff', '1'); } catch (e) {} };
    bar.appendChild(btn);
    bar.appendChild(x);
    try { if (sessionStorage.getItem('pushBannerOff') === '1') return; } catch (e) {}
    document.body.appendChild(bar);
  }

  function swReg() {
    // Explicit register (idempotent) — never rely on serviceWorker.ready alone,
    // which hangs forever when registration failed (e.g. sw.js missing).
    return withTimeout(
      navigator.serviceWorker.register(ROOT + 'sw.js', { scope: ROOT }),
      15000,
      'Service worker failed — is sw.js uploaded at the site root?'
    );
  }

  function swReady() {
    // subscribe() with a still-installing worker throws
    // "Registration failed - push service error" — wait for activation.
    // ready only hangs when NO registration exists; we just registered, so a timeout is safe.
    return withTimeout(
      navigator.serviceWorker.ready,
      20000,
      'Worker did not activate — reload the page and retry.'
    );
  }

  function doSubscribe(reg, keyB64) {
    var attempt = function () {
      return withTimeout(
        reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: url64ToU8(keyB64) }),
        25000, 'Subscription timed out.'
      );
    };
    return attempt().catch(function (e) {
      var m = (e && e.message) || '';
      // Transient push-service hiccups: one retry after a short pause.
      if (/push service/i.test(m)) {
        return new Promise(function (res) { setTimeout(res, 2500); }).then(attempt);
      }
      throw e;
    });
  }

  function enablePush(fromBanner) {
    if (!supported()) return Promise.resolve(false);
    return withTimeout(Notification.requestPermission(), 30000, 'Permission prompt timed out.').then(function (perm) {
      if (perm !== 'granted') throw new Error(perm === 'denied' ? 'Permission blocked in browser settings.' : 'Permission not granted.');
      return swReg();
    }).then(function () {
      return swReady();
    }).then(function (reg) {
      return withTimeout(
        fetch(ROOT + 'apis/push_vapid_key.php').then(function (r) {
          if (!r.ok) throw new Error('Key endpoint HTTP ' + r.status + ' — is apis/ uploaded?');
          return r.json();
        }),
        15000, 'Key request timed out.'
      ).then(function (j) {
        if (!j.publicKey) throw new Error('Server did not return a key.');
        return doSubscribe(reg, j.publicKey);
      });
    }).then(function (sub) {
      return saveSubscription(sub).then(function () {
        var b = document.getElementById('pushOptBanner');
        if (b) b.remove();
        return true;
      });
    });
  }

  function pushErrorText(e) {
    var m = (e && e.message) ? e.message : String(e);
    if (/failed to fetch|networkerror|load failed/i.test(m)) return 'Network error — check connection and that the portal files are uploaded.';
    if (/push service/i.test(m)) return 'Browser could not reach its push service (FCM). Check internet/VPN/firewall, reload, and retry. Not a portal bug — Chrome, Edge and Firefox each need to reach their own push servers.';
    return m;
  }

  // Expose a global toggle for profile/settings pages: window.CatucPush.toggle()
  window.CatucPush = {
    enable: function () { return enablePush(false); },    disable: function () {
      if (!supported()) return Promise.resolve(false);
      return swReg().then(function (reg) {
        return reg.pushManager.getSubscription();
      }).then(function (sub) {
        var ep = sub ? sub.endpoint : '';
        var done = sub ? sub.unsubscribe() : Promise.resolve(true);
        return Promise.resolve(done).then(function () {
          return api('push_unsubscribe.php', { endpoint: ep });
        }).then(function () { return true; });
      }).catch(function () { return false; });
    },
    status: function () {
      if (!supported()) return Promise.resolve('unsupported');
      if (Notification.permission === 'denied') return Promise.resolve('blocked');
      return swReg().then(function (reg) {
        return reg.pushManager.getSubscription();
      }).then(function (sub) { return sub ? 'on' : Notification.permission; })
        .catch(function () { return Notification.permission; });
    },
    diag: function () {
      var info = {
        supported: supported(),
        permission: ('Notification' in window) ? Notification.permission : 'no-api',
        controller: !!navigator.serviceWorker.controller,
        href: location.href
      };
      if (!supported()) return Promise.resolve(info);
      return swReg().then(function (reg) {
        info.swScope = reg.scope;
        info.swActive = !!(reg.active && reg.active.state === 'activated');
        info.swState = reg.active ? reg.active.state : (reg.installing ? reg.installing.state : 'none');
        return reg.pushManager.getSubscription();
      }).then(function (sub) {
        info.subscribed = !!sub;
        if (sub) {
          try { info.endpointHost = new URL(sub.endpoint).host; } catch (e) { info.endpointHost = '?'; }
        }
        console.log('[push diag]', JSON.stringify(info));
        return info;
      }).catch(function (e) {
        info.error = (e && e.message) || String(e);
        console.log('[push diag]', JSON.stringify(info));
        return info;
      });
    }
  };

  /* ---------- In-page popup fallback (when tab is open) ---------- */
  function ensureToastCss() {
    if (document.getElementById('pushToastCss')) return;
    var st = document.createElement('style');
    st.id = 'pushToastCss';
    st.type = 'text/css';
    st.appendChild(document.createTextNode(
      '.push-toast{position:fixed;top:16px;right:16px;z-index:10001;width:min(340px,calc(100vw - 32px));background:#fff;border:1px solid #e2e8f0;border-left:5px solid #2563eb;border-radius:14px;box-shadow:0 16px 40px rgba(0,0,0,.22);padding:14px 16px;cursor:pointer;transform:translateX(120%);transition:transform .35s ease;}' +
      '.push-toast.in{transform:translateX(0);}' +
      '.push-toast h4{margin:0 0 4px;font-size:14px;color:#0f172a;}' +
      '.push-toast p{margin:0;font-size:13px;color:#64748b;line-height:1.5;}' +
      '@media (max-width:600px){.push-toast{top:auto;bottom:16px;right:12px;}}'
    ));
    document.head.appendChild(st);
  }

  function showInPageToast(title, body, url) {
    ensureToastCss();
    var t = document.createElement('div');
    t.className = 'push-toast';
    t.innerHTML = '<h4>' + title.replace(/</g, '&lt;') + '</h4><p>' + String(body || '').replace(/</g, '&lt;') + '</p>';
    t.onclick = function () { t.remove(); if (url) window.location.href = url; };
    document.body.appendChild(t);
    requestAnimationFrame(function () { requestAnimationFrame(function () { t.classList.add('in'); }); });
    setTimeout(function () {
      t.classList.remove('in');
      setTimeout(function () { t.remove(); }, 400);
    }, 8000);
  }

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function (event) {
      var d = event.data || {};
      if (d && d.type === 'catuc-push') showInPageToast(d.title || 'CATUC Portal', d.body || '', d.url || '');
    });
  }
  function ensureTopbarCss() {
    if (document.getElementById('pushTopCss')) return;
    var st = document.createElement('style');
    st.id = 'pushTopCss';
    st.type = 'text/css';
    st.appendChild(document.createTextNode(
      '.push-topbtn{position:relative;display:inline-flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:50%;border:1px solid #e2e8f0;background:#fff;color:#475569;cursor:pointer;font-size:17px;}' +
      '.push-topbtn:hover{background:#f1f5f9;}' +
      '.push-topbtn.on{color:#2563eb;border-color:#bfdbfe;background:#eff6ff;}' +
      '.push-topbtn .dot{position:absolute;top:7px;right:8px;width:9px;height:9px;border-radius:50%;background:#f59e0b;border:2px solid #fff;}' +
      '.push-topbtn.on .dot{background:#22c55e;}' +
      '.push-panel{position:absolute;top:46px;right:0;width:270px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 16px 40px rgba(0,0,0,.18);padding:16px;z-index:9998;text-align:left;}' +
      '.push-panel h4{margin:0 0 4px;font-size:15px;color:#0f172a;}' +
      '.push-panel p{margin:0 0 12px;font-size:13px;color:#64748b;line-height:1.5;}' +
      '.push-panel .row{display:flex;gap:8px;}' +
      '.push-panel button{flex:1;border:none;border-radius:9px;padding:10px;font-size:13px;font-weight:700;cursor:pointer;}' +
      '.push-panel .go{background:#2563eb;color:#fff;}' +
      '.push-panel .off{background:#fee2e2;color:#b91c1c;}' +
      '.push-panel button:disabled{opacity:.6;cursor:wait;}' +
      '.push-count{position:absolute;top:2px;right:2px;min-width:18px;height:18px;border-radius:9px;background:#ef4444;color:#fff;font-size:11px;font-weight:800;display:flex;align-items:center;justify-content:center;padding:0 4px;border:2px solid #fff;box-sizing:border-box;}' +
      '.push-ann{display:flex;align-items:center;justify-content:space-between;gap:8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:9px 12px;margin:0 0 12px;font-size:13px;font-weight:600;color:#334155;text-decoration:none;}' +
      '@media (max-width:600px){.push-panel{position:fixed;left:12px;right:12px;top:64px;width:auto;max-height:70vh;overflow-y:auto;}.push-topbtn{width:34px;height:34px;font-size:15px;}}'
    ));
    document.head.appendChild(st);
  }

  function refreshTopBtn(btn) {
    window.CatucPush.status().then(function (st) {
      btn.classList.toggle('on', st === 'on');
      var bell = (st === 'on' ? '🔔' : '🔕');
      var extra = '';
      var ub = btn.getAttribute('data-unread');
      if (ub) extra = '<span class="push-count">' + ub + '</span>';
      else extra = '<span class="dot"></span>';
      btn.innerHTML = bell + extra;
      btn.title = st === 'on' ? 'Live notifications: ON (this device)' :
        st === 'blocked' ? 'Notifications blocked — click for help' :
        st === 'unsupported' ? 'Notifications not supported here' : 'Enable live notifications';
      btn.setAttribute('data-st', st);
    });
  }

  function mountTopbarButton() {
    if (!supported() || document.getElementById('pushTopBtn')) return;
    if (document.querySelector('[data-no-push-bell]')) return;
    var host = document.querySelector('.top-bar .user-actions') || document.querySelector('.top-bar');
    if (!host) return;
    ensureTopbarCss();
    // ONE bell only: if the page already has an announcements bell, fold it into
    // our unified bell (keeps its unread count + link) instead of adding a second.
    var annBell = host.querySelector('a.notification-bell[href*="announcements"]');
    var annLink = null, annUnread = '';
    if (annBell) {
      annLink = annBell.getAttribute('href');
      var b = annBell.querySelector('.badge');
      if (b) annUnread = b.textContent.trim();
      annBell.style.display = 'none';
      annBell.setAttribute('data-merged', '1');
    }
    var wrap = document.createElement('div');
    wrap.setAttribute('style', 'position:relative;display:inline-flex;');
    var btn = document.createElement('button');
    btn.id = 'pushTopBtn';
    btn.className = 'push-topbtn';
    btn.setAttribute('type', 'button');
    if (annUnread) btn.setAttribute('data-unread', annUnread);
    btn.innerHTML = '🔕<span class="dot"></span>';
    wrap.appendChild(btn);
    // Take the announcement bell's place so there is exactly ONE bell.
    if (annBell && annBell.parentNode === host) host.insertBefore(wrap, annBell);
    else host.insertBefore(wrap, host.firstChild);
    refreshTopBtn(btn);

    var panel = null;
    function closePanel() { if (panel) { panel.remove(); panel = null; } }
    document.addEventListener('click', function (e) {
      if (panel && !panel.contains(e.target) && e.target !== btn && !btn.contains(e.target)) closePanel();
    });

    btn.onclick = function () {
      if (panel) { closePanel(); return; }
      var st = btn.getAttribute('data-st') || 'default';
      panel = document.createElement('div');
      panel.className = 'push-panel';
      var desc = st === 'on' ? 'This device receives class reminders, timetable updates & birthdays.' :
        st === 'blocked' ? 'Blocked in browser settings. Allow via the lock icon → Site settings.' :
        'Get class reminders 1hr before, ongoing alerts & birthdays — for your own courses, on this device.';
      panel.innerHTML = '<h4>🔔 Live notifications</h4><p>' + desc + '</p><div class="row"></div>';
      if (annLink) {
        var a = document.createElement('a');
        a.href = annLink;
        a.className = 'push-ann';
        a.innerHTML = '<span>📢 Announcements' + (annUnread ? ' (' + annUnread + ' new)' : '') + '</span><span>→</span>';
        panel.insertBefore(a, panel.querySelector('.row'));
      }
      var row = panel.querySelector('.row');
      var main = document.createElement('button');
      if (st === 'on') {
        main.textContent = 'Turn off';
        main.className = 'off';
        main.onclick = function () {
          main.disabled = true;
          window.CatucPush.disable().then(function () { closePanel(); refreshTopBtn(btn); });
        };
      } else if (st === 'blocked' || st === 'unsupported') {
        main.textContent = 'OK';
        main.className = 'go';
        main.onclick = closePanel;
      } else {
        main.textContent = 'Enable on this device';
        main.className = 'go';
        main.onclick = function () {
          main.disabled = true;
          main.textContent = 'Wait…';
          enablePush(true).then(function (ok) {
            closePanel(); refreshTopBtn(btn);
          }).catch(function (e) {
            main.disabled = false;
            main.textContent = 'Enable on this device';
            main.title = pushErrorText(e);
            alert('Could not enable:\n' + pushErrorText(e));
          });
        };
      }
      row.appendChild(main);
      wrap.appendChild(panel);
    };
  }

  // Birthday-card style for the login popup (self-contained, no CSS dependency).
  function ensureModalCss() {
    if (document.getElementById('pushModalCss')) return;
    var css = '.push-ov{position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.6);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);z-index:10000;display:flex;align-items:center;justify-content:center;overflow-y:auto;padding:20px;box-sizing:border-box;opacity:0;visibility:hidden;transition:opacity .4s ease,visibility .4s ease;}' +
      '.push-ov.show{opacity:1;visibility:visible;}' +
      '.push-card{background:linear-gradient(135deg,#eff6ff,#dbeafe,#c7d2fe);border-radius:24px;padding:0;max-width:420px;width:90%;margin:auto;flex-shrink:0;box-shadow:0 25px 80px rgba(37,99,235,.35),0 0 0 1px rgba(37,99,235,.12);position:relative;overflow:hidden;transform:scale(.8) translateY(30px);transition:transform .5s cubic-bezier(.34,1.56,.64,1);text-align:center;}' +
      '.push-ov.show .push-card{transform:scale(1) translateY(0);}' +
      '.push-card::before{content:"";position:absolute;width:100%;height:100%;top:0;left:0;pointer-events:none;z-index:0;background:radial-gradient(circle at 10% 20%,#fbbf24 2px,transparent 2px),radial-gradient(circle at 90% 10%,#2563eb 3px,transparent 3px),radial-gradient(circle at 20% 80%,#8b5cf6 2px,transparent 2px),radial-gradient(circle at 80% 70%,#06b6d4 2px,transparent 2px),radial-gradient(circle at 50% 50%,#f97316 2px,transparent 2px),radial-gradient(circle at 30% 40%,#10b981 2px,transparent 2px),radial-gradient(circle at 70% 30%,#ef4444 2px,transparent 2px),radial-gradient(circle at 15% 60%,#3b82f6 2px,transparent 2px);opacity:.5;animation:pushConfetti 6s ease-in-out infinite;}' +
      '@keyframes pushConfetti{0%,100%{transform:translateY(0) rotate(0deg);}25%{transform:translateY(-8px) rotate(2deg);}50%{transform:translateY(4px) rotate(-1deg);}75%{transform:translateY(-4px) rotate(1deg);}}' +
      '.push-body{position:relative;z-index:1;padding:36px 28px 28px;}' +
      '.push-x{position:absolute;top:12px;right:14px;width:32px;height:32px;border-radius:50%;border:none;background:rgba(0,0,0,.08);color:#64748b;font-size:16px;cursor:pointer;display:flex;align-items:center;justify-content:center;z-index:5;}' +
      '.push-icon{width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#2563eb,#1d4ed8);margin:0 auto 16px;display:flex;align-items:center;justify-content:center;font-size:36px;box-shadow:0 10px 25px rgba(37,99,235,.4);}' +
      '.push-title{margin:0 0 8px;font-size:22px;font-weight:800;color:#1e293b;}' +
      '.push-text{color:#475569;font-size:14px;line-height:1.6;margin:0 0 20px;}' +
      '.push-btn{display:block;width:100%;border:none;border-radius:12px;padding:13px;font-size:15px;font-weight:700;cursor:pointer;}' +
      '.push-btn.primary{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;box-shadow:0 8px 20px rgba(37,99,235,.35);margin-bottom:10px;}' +
      '.push-btn.ghost{background:rgba(255,255,255,.7);color:#475569;}' +
      '.push-btn:disabled{opacity:.6;cursor:wait;}';
    var st = document.createElement('style');
    st.id = 'pushModalCss';
    st.type = 'text/css';
    st.appendChild(document.createTextNode(css));
    document.head.appendChild(st);
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (!supported()) { console.log('[push] unsupported browser'); return; }
    console.log('[push] login prompt flag:', !!window.CATUC_PUSH_PROMPT, '| permission:', Notification.permission);
    mountTopbarButton();
    // Register the service worker in parallel — the popup does NOT wait for it.
    swReg().then(function (reg) {
      if (!window.CATUC_PUSH_PROMPT && Notification.permission === 'granted') {
        reg.pushManager.getSubscription().then(function (sub) {
          if (sub) return saveSubscription(sub);
          return enablePush(false);
        }).catch(function () {});
      }
    }).catch(function (e) { console.log('[push] sw register failed:', e && e.message); });
    // Login popup shows immediately after login, independent of SW registration.
    if (window.CATUC_PUSH_PROMPT) {
      window.CATUC_PUSH_PROMPT = false;
      setTimeout(maybeLoginPopup, 600);
      return;
    }
    if (Notification.permission !== 'granted') setTimeout(ensureBanner, 2500);
  });

  function secureContext() {
    return window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
  }

  function maybeLoginPopup() {
    if (window.__pushModalShown || !secureContext()) return;
    if (Notification.permission === 'granted') {
      // Already on — make sure a subscription exists, no popup needed.
      swReg().then(function (reg) {
        return reg.pushManager.getSubscription();
      }).then(function (sub) {
        if (sub) return saveSubscription(sub);
        return enablePush(false);
      }).catch(function () {});
      return;
    }
    showLoginModal(Notification.permission === 'denied');
  }

  function showLoginModal(blocked) {
    window.__pushModalShown = true;
    ensureModalCss();
    var ov = document.createElement('div');
    ov.id = 'pushLoginModal';
    ov.className = 'push-ov';
    var box = document.createElement('div');
    box.className = 'push-card';
    var inner = '<button class="push-x" id="pushModalX" aria-label="Close">✕</button><div class="push-body">' +
      '<div class="push-icon">🔔</div>' +
      '<h2 class="push-title">Stay updated on CATUC</h2>';
    if (blocked) {
      inner += '<p class="push-text">Notifications are <b>blocked</b> for this site in your browser. To get class reminders, timetable updates and birthday alerts:<br><br>Tap the <b>🔒 lock icon</b> in the address bar → <b>Site settings</b> → <b>Notifications</b> → <b>Allow</b>, then reload this page.</p>' +
        '<button id="pushModalClose" class="push-btn primary">Got it</button>';
    } else {
      inner += '<p class="push-text">Get <b>class reminders 1 hour before</b>, <b>ongoing class alerts</b>, timetable updates and birthday wishes — right on your phone, even when the portal is closed.<br><br>Only for <b>your own courses</b>.</p>' +
        '<button id="pushModalAllow" class="push-btn primary">Enable Notifications</button>' +
        '<button id="pushModalClose" class="push-btn ghost">Not now</button>';
    }
    inner += '</div>';
    box.innerHTML = inner;
    ov.appendChild(box);
    document.body.appendChild(ov);
    // Animate in (birthday-card style)
    requestAnimationFrame(function () { requestAnimationFrame(function () { ov.classList.add('show'); }); });
    function close() { ov.classList.remove('show'); setTimeout(function () { ov.remove(); }, 400); }
    document.getElementById('pushModalClose').onclick = close;
    document.getElementById('pushModalX').onclick = close;
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    var allow = document.getElementById('pushModalAllow');
    if (allow) {
      allow.onclick = function () {
        allow.disabled = true;
        allow.textContent = 'Please wait…';
        enablePush(true).then(function (ok) {
          if (ok) {
            box.querySelector('.push-body').innerHTML = '<div class="push-icon">✅</div><h2 class="push-title">You\'re all set!</h2><p class="push-text">You\'ll now receive alerts for your own classes.</p>';
            var tb = document.getElementById('pushTopBtn');
            if (tb) refreshTopBtn(tb);
            setTimeout(close, 2200);
          }
        }).catch(function (e) {
          allow.disabled = false;
          allow.textContent = 'Enable Notifications';
          var err = box.querySelector('.push-err');
          var msg = pushErrorText(e);
          if (!err) {
            err = document.createElement('p');
            err.className = 'push-err';
            err.setAttribute('style', 'color:#b91c1c;font-size:13px;margin:10px 0 0;');
            box.querySelector('.push-body').appendChild(err);
          }
          err.textContent = '⚠ ' + msg;
        });
      };
    }
  }
})();
