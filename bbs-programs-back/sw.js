self.addEventListener('push', function (e) {
  e.waitUntil(
    fetch('push.php?latest', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .catch(function () { return {}; })
      .then(function (p) {
        var en = p.lang === 'en';
        return self.registration.showNotification(en ? 'New post on the BBS' : 'BBSに新しい書き込み', {
          body: p.no ? p.no + ' ' + p.name + (en ? ': ' : '：') + p.body : (en ? 'There is a new post.' : '新しい書き込みがあります'),
          tag: 'bbs',
          renotify: true,
          data: 'index.php' + (p.no ? '#p' + p.no : '')
        });
      })
  );
});
self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  e.waitUntil(clients.openWindow(e.notification.data));
});
