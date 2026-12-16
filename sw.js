const CACHE_NAME = 'tds-attendance-v7';
// Dedicated permanent cache for large AI Face Models (~7MB) — NEVER deleted on app updates!
const MODEL_CACHE = 'tds-face-models-v1';

const ASSETS = [
  '/',
  '/asset/css/style.css',
  '/asset/img/tds_logo.png',
  '/asset/img/icon-192.png',
  '/asset/img/icon-512.png',
  '/asset/img/icon-maskable-512.png',
  '/asset/img/notif-badge-96.png',
  '/asset/img/alarm-banner-in.png',
  '/asset/img/alarm-banner-out.png',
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
          // Keep current app cache AND permanent AI face-model cache intact!
          if (key !== CACHE_NAME && key !== MODEL_CACHE) {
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

  const url = new URL(event.request.url);

  // Never cache dynamic PHP API endpoints
  if (url.pathname.startsWith('/api/')) {
    return;
  }

  // CACHE-FIRST for immutable AI Face Models & face-api.min.js (~7MB) — loads in ~50ms on mobile!
  if (
    url.pathname.startsWith('/asset/models/') ||
    url.pathname.indexOf('/asset/js/face-api') === 0
  ) {
    event.respondWith(
      caches.open(MODEL_CACHE).then((cache) => {
        return cache.match(event.request).then((cached) => {
          if (cached) return cached;
          return fetch(event.request).then((response) => {
            if (response && response.status === 200) {
              cache.put(event.request, response.clone()).catch(() => {});
            }
            return response;
          });
        });
      })
    );
    return;
  }

  // Network-first with cache fallback for HTML & versioned JS/CSS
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

// Helper: close stale attendance alarm notifications so the notification tray never stacks old duplicates
async function clearExistingAlarmNotifications(filterType = null) {
  try {
    const existing = await self.registration.getNotifications();
    let closedCount = 0;
    for (const notif of existing) {
      const tag = String(notif.tag || '');
      const nType = notif.data && notif.data.type ? notif.data.type : null;
      const isAlarm = tag.startsWith('tds-alarm-') || tag.startsWith('tds-attendance-alarm-');
      if (isAlarm && (!filterType || nType === filterType || tag.includes(filterType))) {
        notif.close();
        closedCount++;
      }
    }
    return closedCount;
  } catch (_) {
    return 0;
  }
}

// Helper: show rich, high-visibility alarm OS notification (clears old duplicates first so Android ALWAYS alerts fresh)
async function showAlarmNotification(data) {
  const type = data.type === 'clock_out' ? 'clock_out' : 'clock_in';
  const slotId = String(data.slot || Date.now()).replace(/[^a-zA-Z0-9_-]/g, '');
  const title = data.title || (type === 'clock_out'
    ? '🚨 ALARM: You Have Not Clocked Out Today!'
    : '🚨 ALARM: You Have Not Clocked In Today!');
  const body = data.body || (type === 'clock_out'
    ? 'It is close of work! Tap now to clock out before 7:00 PM.'
    : 'You have not clocked in yet today. Tap now to verify your attendance!');
  const targetUrl = data.url || ('/api/dashboard.php?alarm_action=' + type);
  const bannerImage = data.image || (type === 'clock_out'
    ? '/asset/img/alarm-banner-out.png'
    : '/asset/img/alarm-banner-in.png');

  // Clear previous stale alarm notifications first so Android triggers a brand-new heads-up alert & sound
  const cleared = await clearExistingAlarmNotifications();
  if (cleared > 0) {
    await new Promise((r) => setTimeout(r, 120));
  }

  const options = {
    body: body,
    icon: data.icon || '/asset/img/icon-192.png',
    // Proper transparent monochrome silhouette so Android status bar & notification circle show a crisp bell (never a gray square)
    badge: data.badge || '/asset/img/notif-badge-96.png',
    // Bold visual alarm card banner on Android Chrome & Windows notifications
    image: bannerImage,
    // Unique tag per delivery after clearing prior alerts guarantees fresh sound, vibration & heads-up pop-up
    tag: 'tds-alarm-' + type + '-' + slotId + '-' + (Date.now() % 100000),
    renotify: true,
    silent: false,
    requireInteraction: true,
    vibrate: [700, 180, 700, 180, 1000, 220, 700, 180, 700, 180, 1000],
    timestamp: (data.timestamp ? data.timestamp * 1000 : Date.now()),
    data: {
      url: targetUrl,
      type: type,
      slot: slotId,
      sentAt: Date.now()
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
    badge: '/asset/img/notif-badge-96.png',
    url: '/api/dashboard.php?alarm_action=clock_in'
  };

  if (event.data) {
    try {
      data = Object.assign(data, event.data.json());
    } catch (_) {
      data.body = event.data.text();
    }
  }
  data.sentAt = Date.now();

  event.waitUntil(
    Promise.all([
      showAlarmNotification(data),
      // Only trigger loud in-app Web Audio modal on currently VISIBLE/FOCUSED tabs so background tabs don't queue frozen audio
      self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
        clientList.forEach((client) => {
          const isVisible = client.visibilityState === 'visible' || client.focused === true;
          if (isVisible) {
            try {
              client.postMessage({ type: 'ATTENDANCE_ALARM_PUSH', payload: data });
            } catch (_) {}
          }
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
    event.waitUntil(
      Promise.all([
        // Persist snooze on the server so a real background push fires ~10 mins later even if the app is CLOSED
        fetch('/api/push_subscribe.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'include',
          body: JSON.stringify({ action: 'snooze', type: type, minutes: 10 })
        }).catch(() => {}),
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
          clientList.forEach((c) => {
            try { c.postMessage({ type: 'ATTENDANCE_ALARM_SNOOZE', alarmType: type, minutes: 10 }); } catch (_) {}
          });
        })
      ])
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

// ── Messages from Dashboard/App (clear stale alarms on clock-in/out or activate update) ──
self.addEventListener('message', (event) => {
  const msg = event.data || {};
  if (msg.type === 'CLEAR_ATTENDANCE_ALARMS') {
    event.waitUntil(clearExistingAlarmNotifications(msg.alarmType || null));
  } else if (msg.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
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

        if (info.clocked_out) {
          return clearExistingAlarmNotifications();
        }
        if (info.clocked_in) {
          clearExistingAlarmNotifications('clock_in');
        }

        if (!info.clocked_in && nowMin >= firstInMin && nowMin <= 690) {
          return showAlarmNotification({
            type: 'clock_in',
            slot: 'ps_' + sched.server_time.replace(':', ''),
            title: '🚨 ALARM: You Have Not Clocked In Today!',
            body: 'It is ' + sched.server_time + '. You have not clocked in yet today — tap to punch attendance now!',
            url: '/api/dashboard.php?alarm_action=clock_in'
          });
        }

        if (info.clocked_in && !info.clocked_out && nowMin >= firstOutMin && nowMin < 1140) {
          return showAlarmNotification({
            type: 'clock_out',
            slot: 'ps_' + sched.server_time.replace(':', ''),
            title: '🚨 ALARM: You Have Not Clocked Out Today!',
            body: 'It is ' + sched.server_time + '. Please remember to clock out before the 7:00 PM cutoff!',
            url: '/api/dashboard.php?alarm_action=clock_out'
          });
        }
      })
      .catch(() => {})
  );
});
