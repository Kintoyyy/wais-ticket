// Shows alerts on the computer or phone, even when Wais Ticket isn't open. It stores nothing.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

    // The page they are looking at shows its own pop-up. (Safari insists on an alert for every push.)
    if (windows.some((w) => w.focused) && ! /Version\/[\d.]+.*Safari/.test(self.navigator.userAgent)) {
        return;
    }

    let alert = null;

    try {
        const response = await fetch('/alerts/latest', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        alert = response.ok ? await response.json() : null;
    } catch {
        // Offline or signed out: still say that something happened.
    }

    await self.registration.showNotification(alert?.title || 'Wais Ticket', {
        body: alert?.title ? (alert.body || '') : 'There is new activity.',
        icon: '/icons/icon-192.png',
        tag: alert?.id || 'activity',
        data: { url: alert?.url || windows[0]?.url || '/' },
    });
})()));

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    event.waitUntil((async () => {
        const target = new URL(event.notification.data?.url || '/', self.location.origin);
        const url = target.origin === self.location.origin ? target.href : self.location.origin;
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = windows.find((w) => w.url === url);

        return open ? open.focus() : self.clients.openWindow(url);
    })());
});
