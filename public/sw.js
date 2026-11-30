'use strict';


const CACHE_VERSION =
    'agenda-static-v3';


const NAVIGATION_TIMEOUT_MS = 8000;


const CORE_ASSETS = [
    '/offline.html',
    '/manifest.webmanifest',
    '/assets/img/zygy-logo-definitivo-r49.webp',
    '/assets/img/r48-saturno-realista.webp',
    '/assets/icons/agil-hola-taskbar-192.png',
    '/assets/icons/agil-hola-taskbar-512.png',
    '/assets/icons/zygy-maskable-r52-512.png',
];


self.addEventListener(
    'install',
    (event) => {

        event.waitUntil(
            caches
                .open(
                    CACHE_VERSION
                )
                .then(
                    (cache) =>
                        cache.addAll(
                            CORE_ASSETS.map((path) => new Request(path, { cache: 'reload' }))
                        )
                )
                .then(
                    () =>
                        self.skipWaiting()
                )
        );
    }
);


self.addEventListener(
    'activate',
    (event) => {

        event.waitUntil(
            caches
                .keys()
                .then(
                    (keys) =>
                        Promise.all(
                            keys
                                .filter(
                                    (key) =>
                                        key.startsWith(
                                            'agenda-static-'
                                        )
                                        && key
                                            !== CACHE_VERSION
                                )
                                .map(
                                    (key) =>
                                        caches.delete(
                                            key
                                        )
                                )
                        )
                )
                .then(
                    () =>
                        self.clients.claim()
                )
        );
    }
);


async function staticCacheFirst(
    request
) {

    const cache = await caches.open(CACHE_VERSION);
    const cached = await cache.match(request);


    if (cached) {
        return cached;
    }


    const response =
        await fetch(
            request
        );


    if (
        response
        && response.ok
        && response.type === 'basic'
        && !response.redirected
        && !/\b(?:private|no-store|no-cache)\b/i.test(
            response.headers.get('Cache-Control') || ''
        )
        && !/\b(?:cookie|authorization)\b|\*/i.test(
            response.headers.get('Vary') || ''
        )
    ) {
        // A cache write failure must not prevent delivery of a network response.
        try {
            await cache.put(request, response.clone());
        } catch (_) {
            // The static resource remains available from the network.
        }
    }


    return response;
}


async function navigationNetworkFirst(request) {
    let timeout;

    try {
        // Older browsers retain the original network-first navigation.
        if (typeof AbortController !== 'function'
            || typeof AbortSignal === 'undefined'
            || typeof AbortSignal.any !== 'function') {
            return await fetch(request);
        }

        const controller = new AbortController();
        const signal = AbortSignal.any([request.signal, controller.signal]);
        timeout = setTimeout(() => controller.abort(), NAVIGATION_TIMEOUT_MS);

        // Bound the wait for response headers; do not abort a response body
        // that is already being delivered to the browser.
        return await fetch(request, { signal });
    } catch (_) {
        const cache = await caches.open(CACHE_VERSION);
        return (await cache.match('/offline.html')) || Response.error();
    } finally {
        if (timeout !== undefined) clearTimeout(timeout);
    }
}


self.addEventListener(
    'fetch',
    (event) => {

        const request =
            event.request;


        /*
         * Nunca interceptar mutaciones.
         */
        if (
            request.method
            !== 'GET'
        ) {
            return;
        }


        const url =
            new URL(
                request.url
            );


        /*
         * Nunca interceptar otros orígenes.
         */
        if (
            url.origin
            !== self.location.origin
        ) {
            return;
        }


        /*
         * APIs siempre network-only.
         */
        if (
            url.pathname.startsWith(
                '/api/'
            )
        ) {
            return;
        }


        /*
         * Navegaciones PHP/HTML:
         *
         * - nunca quedan persistidas en Cache Storage;
         * - se consulta siempre al servidor;
         * - offline sólo devuelve una página estática
         *   sin datos del usuario.
         */
        if (
            request.mode
            === 'navigate'
        ) {

            event.respondWith(navigationNetworkFirst(request));

            return;
        }


        /*
         * Actualizar el manifiesto sin depender de la caché HTTP.
         * El manifiesto público precargado permite el fallback offline.
         */
        if (url.pathname === '/manifest.webmanifest') {
            event.respondWith(
                fetch(request, { cache: 'no-cache' })
                    .catch(async () => {
                        const cache = await caches.open(CACHE_VERSION);
                        return (await cache.match('/manifest.webmanifest')) || Response.error();
                    })
            );
            return;
        }


        /* Las capturas del instalador se descargan bajo demanda. */
        if (url.pathname.startsWith('/assets/screenshots/')) {
            return;
        }


        /*
         * Sólo recursos estáticos públicos.
         */
        if (
            url.pathname.startsWith(
                '/assets/'
            )
            || url.pathname
                === '/offline.html'
        ) {

            event.respondWith(
                staticCacheFirst(
                    request
                )
            );
        }

    }
);
