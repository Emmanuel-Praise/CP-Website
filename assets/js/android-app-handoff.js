(function () {
    var promptCountKey = 'catucAppPromptCount';
    var promptCount = parseInt(localStorage.getItem(promptCountKey) || '0', 10);
    if (!/Android/i.test(navigator.userAgent) || promptCount >= 5) {
        return;
    }

    localStorage.setItem(promptCountKey, String(promptCount + 1));

    var storeUrl = 'https://play.google.com/store/apps/details?id=com.catuc.cloud';
    var intentUrl = 'intent:#Intent;package=com.catuc.cloud;action=android.intent.action.MAIN;category=android.intent.category.LAUNCHER;S.browser_fallback_url='
        + encodeURIComponent(storeUrl) + ';end';
    var overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'studentAppPromptTitle');
    overlay.style.cssText = 'position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(15,23,42,.65)';

    var panel = document.createElement('div');
    panel.style.cssText = 'width:min(440px,100%);padding:28px;border-radius:16px;background:#fff;box-shadow:0 20px 60px rgba(0,0,0,.25);text-align:center;font-family:Arial,sans-serif';

    var title = document.createElement('h2');
    title.id = 'studentAppPromptTitle';
    title.textContent = 'Get more from CATUC Portal';
    title.style.cssText = 'margin:0 0 10px;color:#172554';

    var message = document.createElement('p');
    message.textContent = 'Open the app for quick access to your courses, results, and campus updates.';
    message.style.cssText = 'margin:0 0 20px;color:#475569;line-height:1.5';

    var openLink = document.createElement('a');
    openLink.href = intentUrl;
    openLink.textContent = 'Open CATUC Portal app';
    openLink.style.cssText = 'display:block;margin:0 0 12px;padding:12px 18px;border-radius:8px;background:#1d4ed8;color:#fff;text-decoration:none;font-weight:600';

    var installLink = document.createElement('a');
    installLink.href = storeUrl;
    installLink.textContent = 'Get it on Google Play';
    installLink.target = '_blank';
    installLink.rel = 'noopener';
    installLink.style.cssText = 'display:block;margin:0 0 16px;color:#1d4ed8;text-decoration:none;font-weight:600';

    var continueButton = document.createElement('button');
    continueButton.type = 'button';
    continueButton.textContent = 'Continue on the website';
    continueButton.style.cssText = 'display:block;width:100%;padding:11px 18px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#334155;cursor:pointer';
    continueButton.addEventListener('click', function () {
        overlay.remove();
    });

    panel.appendChild(title);
    panel.appendChild(message);
    panel.appendChild(openLink);
    panel.appendChild(installLink);
    panel.appendChild(continueButton);
    overlay.appendChild(panel);
    document.body.appendChild(overlay);
})();
