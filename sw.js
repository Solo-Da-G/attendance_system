const CACHE_NAME = 'tds-attendance-v5';
const ASSETS = [
  '/',
  '/asset/css/style.css',
  '/asset/img/tds_logo.png',
  '/asset/img/icon-192.png',
  '/asset/img/icon-512.png',
  '/asset/img/icon-maskable-512.png',
  '/manifest.json'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS).catch(() => {});
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') return;

  // Never cache dynamic API endpoints
  const url = new URL(event.request.url);
  if (url.pathname.startsWith('/api/')) {
    return;
  }

  event.respondWith(
    fetch(event.request)
      .then((response) => {
        if (response && response.status === 200 && response.type === 'basic') {
          const responseToCache = response.clone();
          caches.open(CACHE_NAME).then((cache) => {
            cache.put(event.request, responseToCache);
          });
        }
        return response;
      })
      .catch(() => caches.match(event.request))
  );
});

// Helper: show persistent alarm-style OS notification
function showAlarmNotification(data) {
  const type = data.type === 'clock_out' ? 'clock_out' : 'clock_in';
  const title = data.title || (type === 'clock_out'
    ? '🚨 ALARM: You Have Not Clocked Out Today!'
    : '🚨 ALARM: You Have Not Clocked In Today!');
  const body = data.body || (type === 'clock_out'
    ? 'It is close of work! Tap now to clock out before 7:00 PM.'
    : 'You have not clocked in yet today. Tap now to verify your attendance!');
  const targetUrl = data.url || ('/api/dashboard.php?alarm_action=' + type);

  const options = {
    body: body,
    icon: data.icon || '/asset/img/icon-192.png',
    badge: data.badge || '/asset/img/icon-192.png',
    tag: 'tds-attendance-alarm-' + type,
    renotify: true,
    silent: false,
    requireInteraction: true,
    vibrate: [500, 200, 500, 200, 800, 200, 500, 200, 800],
    timestamp: (data.timestamp ? data.timestamp * 1000 : Date.now()),
    data: {
      url: targetUrl,
      type: type,
      slot: data.slot || 'push'
    },
    actions: [
      {
        action: 'clock_now',
        title: type === 'clock_out' ? '👆 Clock Out Now' : '👆 Clock In Now'
      },
      {
        action: 'snooze',
        title: '⏰ Snooze 10m'
      }
    ]
  };

  return self.registration.showNotification(title, options);
}

// ── Web Push Notifications Listener (Fires even when app/browser is CLOSED) ──
self.addEventListener('push', (event) => {
  let data = {
    type: 'clock_in',
    alarm: true,
    title: '🚨 ALARM: TDS Attendance Reminder',
    body: 'Please remember to clock in or out for today.',
    icon: '/asset/img/icon-192.png',
    badge: '/asset/img/icon-192.png',
    url: '/api/dashboard.php?alarm_action=clock_in'
  };

  if (event.data) {
    try {
      data = Object.assign(data, event.data.json());
    } catch (_) {
      data.body = event.data.text();
    }
  }

  event.waitUntil(
    Promise.all([
      showAlarmNotification(data),
      // Also wake up any open tabs so the loud in-app alarm rings immediately
      self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
        clientList.forEach((client) => {
          try {
            client.postMessage({ type: 'ATTENDANCE_ALARM_PUSH', payload: data });
          } catch (_) {}
        });
      })
    ])
  );
});

// ── Notification Click / Action Buttons ──
self.addEventListener('notificationclick', (event) => {
  const notifData = (event.notification && event.notification.data) || {};
  const targetUrl = notifData.url || '/api/dashboard.php';
  const type = notifData.type || 'clock_in';
  event.notification.close();

  if (event.action === 'snooze') {
    // Tell any open client to snooze 10 min
    event.waitUntil(
      self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
        clientList.forEach((c) => {
          try { c.postMessage({ type: 'ATTENDANCE_ALARM_SNOOZE', alarmType: type, minutes: 10 }); } catch (_) {}
        });
      })
    );
    return;
  }

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url.includes('dashboard') && 'focus' in client) {
          client.focus();
          try {
            client.postMessage({ type: 'ATTENDANCE_ALARM_FOCUS_CLOCK', alarmType: type });
          } catch (_) {}
          return;
        }
      }
      if (self.clients.openWindow) {
        return self.clients.openWindow(targetUrl);
      }
    })
  );
});

// ── Automatic Background Re-Subscription when FCM/Apple rotates push tokens ──
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil(
    (async () => {
      try {
        const keyRes = await fetch('/api/push_subscribe.php?action=vapid_public_key', { credentials: 'include' });
        if (!keyRes.ok) return;
        const keyData = await keyRes.json();
        if (!keyData || keyData.status !== 'success' || !keyData.public_key) return;

        const padding = '='.repeat((4 - (keyData.public_key.length % 4)) % 4);
        const b64 = (keyData.public_key + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = atob(b64);
        const appServerKey = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) appServerKey[i] = raw.charCodeAt(i);

        const newSub = await self.registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: appServerKey
        });
        if (!newSub) return;

        const oldEndpoint = event.oldSubscription ? event.oldSubscription.endpoint : '';
        await fetch('/api/push_subscribe.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'include',
          body: JSON.stringify({
            action: 'subscribe',
            old_endpoint: oldEndpoint,
            subscription: newSub.toJSON ? newSub.toJSON() : newSub
          })
        });
      } catch (_) {}
    })()
  );
});

// ── Periodic Background Sync (extra Android/Chrome PWA background alarm safety net) ──
self.addEventListener('periodicsync', (event) => {
  if (event.tag !== 'tds-attendance-alarm-check') return;

  event.waitUntil(
    fetch('/api/push_subscribe.php?action=check_status', { credentials: 'include' })
      .then((res) => (res.ok ? res.json() : null))
      .then((info) => {
        if (!info || info.status !== 'success' || !info.is_staff || !info.schedule || !info.schedule.enabled) {
          return;
        }
        const sched = info.schedule;
        if (sched.weekdays_only && sched.day_of_week >= 6) return;

        const nowParts = (sched.server_time || '00:00').split(':').map(Number);
        const nowMin = nowParts[0] * 60 + nowParts[1];

        const firstIn = (sched.clock_in_times && sched.clock_in_times[0]) ? sched.clock_in_times[0].split(':').map(Number) : [8, 0];
        const firstInMin = firstIn[0] * 60 + firstIn[1];
        const firstOut = (sched.clock_out_times && sched.clock_out_times[0]) ? sched.clock_out_times[0].split(':').map(Number) : [17, 5];
        const firstOutMin = firstOut[0] * 60 + firstOut[1];

        // Morning missed clock-in (between first scheduled time and 11:30 AM)
        if (!info.clocked_in && nowMin >= firstInMin && nowMin <= 690) {
          return showAlarmNotification({
            type: 'clock_in',
            title: '🚨 ALARM: You Have Not Clocked In Today!',
            body: 'It is ' + sched.server_time + '. You have not clocked in yet today — tap to punch attendance now!',
            url: '/api/dashboard.php?alarm_action=clock_in'
          });
        }

        // Evening missed clock-out (between first scheduled clock-out time and 7:00 PM)
        if (info.clocked_in && !info.clocked_out && nowMin >= firstOutMin && nowMin < 1140) {
          return showAlarmNotification({
            type: 'clock_out',
            title: '🚨 ALARM: You Have Not Clocked Out Today!',
            body: 'It is ' + sched.server_time + '. Please remember to clock out before the 7:00 PM cutoff!',
            url: '/api/dashboard.php?alarm_action=clock_out'
          });
        }
      })
      .catch(() => {})
  );
});
