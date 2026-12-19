// Service Worker — Espace Apprenant CAP Devoirs
// Cache offline (PWA-04), background sync dépôts (PER-03), push (PWA-07)

const CACHE_VERSION = 'apprenant-v1'
const SHELL = [
  '/espace-apprenant/',
  '/espace-apprenant/mes-devoirs',
  '/apprenant.manifest.json',
]

// ── Installation ─────────────────────────────────────────────────────────
self.addEventListener('install', e => {
  e.waitUntil(
    caches.open(CACHE_VERSION).then(c => c.addAll(SHELL)).then(() => self.skipWaiting())
  )
})

// ── Activation ────────────────────────────────────────────────────────────
self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_VERSION).map(k => caches.delete(k)))
    ).then(() => self.clients.claim())
  )
})

// ── Fetch ─────────────────────────────────────────────────────────────────
self.addEventListener('fetch', e => {
  const url = new URL(e.request.url)

  // API /api/devoirs/* : Network First, fallback cache (PWA-04)
  if (url.pathname.startsWith('/api/devoirs')) {
    e.respondWith(
      fetch(e.request.clone())
        .then(res => {
          const clone = res.clone()
          caches.open(CACHE_VERSION).then(c => c.put(e.request, clone))
          return res
        })
        .catch(() => caches.match(e.request))
    )
    return
  }

  // Shell HTML/JS/CSS : Cache First
  e.respondWith(
    caches.match(e.request).then(cached => cached ?? fetch(e.request))
  )
})

// ── Background Sync : rejeu dépôts hors ligne (PER-03) ───────────────────
self.addEventListener('sync', e => {
  if (e.tag === 'depot-sync') {
    e.waitUntil(rejouerDepots())
  }
})

async function rejouerDepots() {
  // Les dépôts en attente sont dans IndexedDB (clé 'cap-depots-queue')
  // Simplifié : on notifie le client de relancer
  const clients = await self.clients.matchAll({ type: 'window' })
  clients.forEach(c => c.postMessage({ type: 'SYNC_DEPOTS' }))
}

// ── Push notifications (PWA-07) ───────────────────────────────────────────
self.addEventListener('push', e => {
  if (!e.data) return
  let data
  try { data = e.data.json() } catch { data = { title: 'CAP Devoirs', body: e.data.text() } }

  e.waitUntil(
    self.registration.showNotification(data.title ?? 'CAP Devoirs', {
      body: data.body ?? '',
      icon: '/assets/img/logo.png',
      badge: '/assets/img/logo.png',
      data: data.url ? { url: data.url } : undefined,
      requireInteraction: data.urgent === true,
    })
  )
})

self.addEventListener('notificationclick', e => {
  e.notification.close()
  const url = e.notification.data?.url ?? '/espace-apprenant/mes-devoirs'
  e.waitUntil(
    self.clients.matchAll({ type: 'window' }).then(clients => {
      const existing = clients.find(c => c.url.includes('/espace-apprenant'))
      if (existing) return existing.focus()
      return self.clients.openWindow(url)
    })
  )
})
