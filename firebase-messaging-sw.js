/* PulseFlow Firebase Cloud Messaging Service Worker (Web Push) */
importScripts('https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/10.14.1/firebase-messaging-compat.js');

firebase.initializeApp({
  apiKey: "AIzaSyBj7Xc-g1cTWU0O_V8Giq_wO-mDukgtLiU",
  authDomain: "pulse-72929.firebaseapp.com",
  projectId: "pulse-72929",
  storageBucket: "pulse-72929.firebasestorage.app",
  messagingSenderId: "569406537373",
  appId: "1:569406537373:web:c2a0fe2be64c7e14505e74",
  measurementId: "G-7WRZ8FEDZ0"
});

const messaging = firebase.messaging();

messaging.onBackgroundMessage((payload) => {
  const data = (payload && payload.data) ? payload.data : {};
  const notif = (payload && payload.notification) ? payload.notification : {};
  const title = data.title || notif.title || 'PulseFlow Notification';
  const body = data.body || notif.body || 'New update in your workspace.';
  const origin = self.location.origin || '';
  const icon = data.icon_url || notif.icon || (origin + '/assets/img/logo-pulseflow.png');
  const image = data.image_url || notif.image || undefined;
  const targetUrl = data.web_url || (origin + '/manager/');

  const options = {
    body,
    icon,
    badge: origin + '/assets/img/logo-pulseflow.png',
    tag: data.notification_id ? ('pf_notif_' + data.notification_id) : (data.event_type ? ('pf_' + data.event_type + '_' + (data.entity_id || '0')) : ('pf_' + Date.now())),
    renotify: true,
    requireInteraction: true,
    data: {
      url: targetUrl,
      event_type: data.event_type || '',
      entity_id: data.entity_id || ''
    }
  };
  if (image) {
    options.image = image;
  }

  return self.registration.showNotification(title, options);
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const targetUrl = (event.notification && event.notification.data && event.notification.data.url)
    ? event.notification.data.url
    : (self.location.origin + '/manager/');

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
      const wantsSession = targetUrl.includes('/session.php');
      for (const client of windowClients) {
        if (wantsSession && client.url && client.url === targetUrl && 'focus' in client) {
          return client.focus();
        }
      }
      for (const client of windowClients) {
        if (client.url && (client.url.includes('/session.php') || client.url.includes('/manager/') || client.url.includes('/admin/'))) {
          if ('focus' in client) return client.focus();
        }
      }
      if (clients.openWindow) {
        return clients.openWindow(targetUrl);
      }
      return null;
    })
  );
});
