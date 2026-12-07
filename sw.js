/* CATUC portal push service worker — shows notifications even with the tab closed. */
self.addEventListener('install', function (event) {
  self.skipWaiting();
});

self.addEventListener('activate', function (event) {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('push', function (event) {
  var data = {};
  try {
    if (event.data) {
      try { data = event.data.json(); }
      catch (e) { data = { body: event.data.text() }; }
    }
  } catch (e) { data = {}; }
  var title = data.title || 'CATUC Portal';
  var options = {
    body: data.body || 'You have a new alert — tap to open the portal.',
    icon: new URL('assets/images/CATUC_LOGO.png', self.registration.scope).href,
    badge: new URL('assets/images/CATUC_LOGO.png', self.registration.scope).href,
    tag: data.tag || ('catuc-' + Date.now()),
    renotify: true,
    requireInteraction: false,
    data: { url: data.url || 'dashboard.php' }
  };
  event.waitUntil(
    self.registration.showNotification(title, options).catch(function () {
      return self.registration.showNotification('CATUC Portal', { body: 'You have a new alert — tap to open.', data: { url: 'dashboard.php' } });
    }).then(function () {
      // Foreground fallback: also poke open tabs so the page can show an in-page popup
      // (covers PCs with Windows toasts / Focus Assist silencing system notifications).
      return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
        list.forEach(function (c) {
          try { c.postMessage({ type: 'catuc-push', title: title, body: options.body, url: options.data.url, tag: options.tag }); } catch (e) {}
        });
      });
    })
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || 'dashboard.php';
  var target;
  try { target = new URL(url, self.registration.scope).href; }
  catch (e) { target = new URL('dashboard.php', self.registration.scope).href; }
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      for (var i = 0; i < list.length; i++) {
        var c = list[i];
        try {
          if (new URL(c.url).origin === new URL(target).origin && 'focus' in c) {
            if ('navigate' in c) return c.navigate(target).then(function (client) { return client ? client.focus() : undefined; });
            return c.focus();
          }
        } catch (e) {}
      }
      if (self.clients.openWindow) return self.clients.openWindow(target);
    })
  );
});
