self.addEventListener('push', function (e) {
  e.waitUntil(
    fetch('push.php?latest', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .catch(function () { return {}; })
      .then(function (p) {
        return self.registration.showNotification('BBSに新しい書き込み', {
          body: p.no ? p.no + ' ' + p.name + '：' + p.body : '新しい書き込みがあります',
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
