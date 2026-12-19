import { Head, Link } from '@inertiajs/react';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { useEffect, useRef, useState, type ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import { login } from '@/routes';
import {
    channel,
    event,
    manifest,
    routes,
    sample,
    worker,
} from '@/routes/distribution-spike';

type Point = { lat: number; lng: number; label: string };
type RouteResult = {
    distanceKm: number;
    durationSeconds: number;
    order: number[];
    polyline: string;
};
type Maps = {
    Map: new (element: HTMLElement, options: object) => object;
    Polyline: new (options: object) => object;
    marker: { AdvancedMarkerElement: new (options: object) => object };
    geometry: { encoding: { decodePath: (path: string) => unknown[] } };
};
type Props = {
    points: Point[];
    browserKey: string | null;
    liveRoutes: boolean;
    reverbKey: string | null;
    signedIn: boolean;
};

async function post<T>(
    url: string,
    body: object = {},
    signal?: AbortSignal,
): Promise<T> {
    const xsrf = document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
        ?.slice(11);
    const response = await fetch(url, {
        method: 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        redirect: 'error',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(xsrf ?? ''),
        },
        body: JSON.stringify(body),
        signal,
    });
    const data = await response.json();
    if (!response.ok) {
        throw new Error(
            typeof data.message === 'string'
                ? data.message
                : `Request failed (${response.status}).`,
        );
    }
    return data as T;
}

let mapsLoad: Promise<Maps> | undefined;
function loadMaps(key: string): Promise<Maps> {
    mapsLoad ??= new Promise<Maps>((resolve, reject) => {
        const script = document.createElement('script');
        const googleWindow = window as Window & {
            google?: { maps: Maps };
            gm_authFailure?: () => void;
        };
        const timer = window.setTimeout(
            () => reject(new Error('Google Maps load timed out.')),
            12000,
        );
        const fail = () => {
            window.clearTimeout(timer);
            reject(
                new Error(
                    'Google Maps could not load. Check browser key restrictions and API access.',
                ),
            );
        };
        googleWindow.gm_authFailure = fail;
        const query = new URLSearchParams({
            key,
            libraries: 'marker,geometry',
            v: 'quarterly',
        });
        script.src = `https://maps.googleapis.com/maps/api/js?${query}`;
        script.async = true;
        script.onerror = fail;
        script.onload = () => {
            window.clearTimeout(timer);
            if (
                googleWindow.google?.maps?.marker &&
                googleWindow.google.maps.geometry
            ) {
                resolve(googleWindow.google.maps);
            } else {
                fail();
            }
        };
        document.head.append(script);
    });
    return mapsLoad;
}

function RoutePanel({
    points,
    browserKey,
    liveRoutes,
}: Pick<Props, 'points' | 'browserKey' | 'liveRoutes'>) {
    const mapElement = useRef<HTMLDivElement>(null);
    const [result, setResult] = useState<RouteResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState(
        'Synthetic route sketch. The line and figures are illustrative.',
    );
    const mockOrder = [0, 2, 1, 3];
    const coordinates = (index: number) => [
        22 + (points[index].lng - 79.85) * 2480,
        23 + (6.96 - points[index].lat) * 2550,
    ];

    async function showLiveRoute() {
        if (!browserKey || !mapElement.current) return;
        setLoading(true);
        setMessage('Requesting Google Maps and a computed route…');
        try {
            const maps = await loadMaps(browserKey);
            const container = mapElement.current;
            if (!container) return;
            container.hidden = false;
            const map = new maps.Map(container, {
                center: points[0],
                zoom: 12,
                mapId: 'DEMO_MAP_ID',
            });
            const computed = await post<RouteResult>(routes.url());
            [0, ...computed.order, 3].forEach((index, position) => {
                const badge = document.createElement('span');
                badge.className =
                    'grid size-7 place-items-center rounded-full bg-brand-blue text-sm text-white';
                badge.textContent = String(position + 1);
                new maps.marker.AdvancedMarkerElement({
                    map,
                    position: points[index],
                    title: points[index].label,
                    content: badge,
                });
            });
            new maps.Polyline({
                map,
                path: maps.geometry.encoding.decodePath(computed.polyline),
                strokeColor: '#102340',
                strokeWeight: 5,
            });
            setResult(computed);
            setMessage(
                'Google route computed. Suggested stop order requires Supervisor approval.',
            );
        } catch (error) {
            if (mapElement.current) mapElement.current.hidden = true;
            setMessage(
                error instanceof Error
                    ? error.message
                    : 'The live lookup failed.',
            );
        } finally {
            setLoading(false);
        }
    }

    return (
        <section className="grid gap-4 rounded-xl bg-white p-5 shadow-sm">
            <h2 className="text-lg font-semibold text-brand-blue">
                Route planning
            </h2>
            <p role="status">{message}</p>
            {!result && (
                <svg
                    viewBox="0 0 320 225"
                    className="w-full rounded-lg bg-brand-blue-light"
                    role="img"
                    aria-label="Synthetic Sri Lankan route with four numbered points"
                >
                    <polyline
                        points={mockOrder
                            .map((index) => coordinates(index).join(','))
                            .join(' ')}
                        fill="none"
                        stroke="#102340"
                        strokeWidth="4"
                    />
                    {mockOrder.map((index, position) => {
                        const [x, y] = coordinates(index);
                        return (
                            <g key={index}>
                                <circle cx={x} cy={y} r="12" fill="#102340" />
                                <text
                                    x={x}
                                    y={y + 4}
                                    textAnchor="middle"
                                    fill="white"
                                    fontSize="12"
                                >
                                    {position + 1}
                                </text>
                            </g>
                        );
                    })}
                </svg>
            )}
            <div
                ref={mapElement}
                hidden
                className="h-72 rounded-lg"
                aria-label="Google Maps route"
            />
            <p>
                {(result ? [0, ...result.order, 3] : mockOrder)
                    .map((index) => points[index].label)
                    .join(' → ')}
            </p>
            <p>
                Planned estimate:{' '}
                {result
                    ? `${result.distanceKm.toFixed(2)} km · ${Math.ceil(result.durationSeconds / 60)} min`
                    : '23.40 km · 48 min (mock)'}
                . Estimated actual and payable distance are unset.
            </p>
            {liveRoutes && (
                <SpikeButton
                    disabled={loading || !!result}
                    onClick={() => void showLiveRoute()}
                >
                    Compute Google route
                </SpikeButton>
            )}
        </section>
    );
}

function ReverbPanel({
    reverbKey,
    signedIn,
}: Pick<Props, 'reverbKey' | 'signedIn'>) {
    const [status, setStatus] = useState('Disconnected');
    const [connected, setConnected] = useState(false);
    const [message, setMessage] = useState('');
    const connection = useRef<Echo<'reverb'> | null>(null);
    useEffect(() => () => connection.current?.disconnect(), []);

    function connect() {
        if (!reverbKey) return;
        setStatus('Connecting…');
        setMessage('');
        const echo = new Echo({
            broadcaster: 'reverb',
            Pusher,
            key: reverbKey,
            wsHost: '127.0.0.1',
            wsPort: 8086,
            forceTLS: false,
            enabledTransports: ['ws'],
            channelAuthorization: {
                endpoint: channel.url(),
                transport: 'ajax',
                customHandler: (
                    {
                        socketId,
                        channelName,
                    }: { socketId: string; channelName: string },
                    callback: (
                        error: Error | null,
                        data: { auth: string } | null,
                    ) => void,
                ) => {
                    void post<{ auth: string }>(channel.url(), {
                        socket_id: socketId,
                        channel_name: channelName,
                    }).then(
                        (data) => callback(null, data),
                        (error: unknown) =>
                            callback(
                                error instanceof Error
                                    ? error
                                    : new Error('Subscription denied.'),
                                null,
                            ),
                    );
                },
            },
        });
        connection.current = echo;
        setConnected(true);
        echo.connector.pusher.connection.bind(
            'state_change',
            ({ current }: { current: string }) =>
                setStatus(
                    current === 'connected'
                        ? 'Socket connected. Checking subscription…'
                        : `Socket: ${current}`,
                ),
        );
        echo.private('spike.synthetic-journey')
            .subscribed(() => setStatus('Private channel subscribed'))
            .error(() =>
                setStatus('Private subscription denied or unavailable'),
            )
            .listen(
                '.spike.location',
                (sample: { lat: number; lng: number; sentAt: number }) => {
                    requestAnimationFrame(() =>
                        setMessage(
                            `Synthetic point ${sample.lat}, ${sample.lng} · ${Date.now() - sample.sentAt} ms to display update (same clock)`,
                        ),
                    );
                },
            );
    }

    return (
        <section className="grid gap-4 rounded-xl bg-white p-5 shadow-sm">
            <h2 className="text-lg font-semibold text-brand-blue">
                Private location channel
            </h2>
            <p role="status">
                {reverbKey ? status : 'Local Reverb credentials are unset.'}
            </p>
            {message && <p aria-live="polite">{message}</p>}
            {!signedIn && (
                <Link className="underline" href={login()}>
                    Sign in to use an assigned synthetic account
                </Link>
            )}
            {reverbKey && (
                <div className="flex flex-wrap gap-2">
                    <SpikeButton
                        onClick={() => {
                            if (!connected) {
                                connect();
                                return;
                            }
                            connection.current?.disconnect();
                            connection.current = null;
                            setConnected(false);
                            setStatus('Disconnected');
                        }}
                    >
                        {connected ? 'Disconnect' : 'Connect'}
                    </SpikeButton>
                    <SpikeButton
                        variant="outline"
                        disabled={!connected}
                        onClick={() =>
                            void post(event.url()).catch(() =>
                                setMessage(
                                    'Publish denied or Reverb unavailable.',
                                ),
                            )
                        }
                    >
                        Send synthetic point
                    </SpikeButton>
                </div>
            )}
        </section>
    );
}

function SpikeButton({ variant, ...props }: ComponentProps<typeof Button>) {
    return (
        <Button
            {...props}
            variant={variant}
            className={`${
                variant === 'outline'
                    ? 'border-brand-blue bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue'
                    : 'bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover'
            } disabled:bg-ash-100 disabled:text-brand-blue disabled:opacity-100`}
        />
    );
}

function workerMessage(registration: ServiceWorkerRegistration | null) {
    if (
        registration?.installing ||
        registration?.waiting ||
        registration?.active?.state === 'activating'
    ) {
        return 'Service worker installing or updating.';
    }
    if (registration?.active?.state === 'activated') {
        return 'Service worker activated for this demo.';
    }
    return 'Service worker not registered.';
}

function useSpikeWorker() {
    const [registration, setRegistration] =
        useState<ServiceWorkerRegistration | null>(null);
    const [status, setStatus] = useState(
        'Checking service worker registration…',
    );
    const [busy, setBusy] = useState(true);

    useEffect(() => {
        if (!window.isSecureContext || !('serviceWorker' in navigator)) {
            setStatus('Service worker unavailable on this origin or browser.');
            setBusy(false);
            return;
        }
        const scope = new URL('./', new URL(worker.url(), window.location.href))
            .href;
        let mounted = true;
        void navigator.serviceWorker
            .getRegistration(scope)
            .then((found) => {
                if (!mounted) return;
                const scoped = found?.scope === scope ? found : null;
                setRegistration(scoped);
                setStatus(workerMessage(scoped));
            })
            .catch(() => {
                if (mounted)
                    setStatus(
                        'Could not check the service worker registration.',
                    );
            })
            .finally(() => {
                if (mounted) setBusy(false);
            });
        return () => {
            mounted = false;
        };
    }, []);

    useEffect(() => {
        if (!registration) return;
        let installing: ServiceWorker | null = null;
        const refresh = () => setStatus(workerMessage(registration));
        const observe = () => {
            installing?.removeEventListener('statechange', refresh);
            installing =
                registration.installing ??
                registration.waiting ??
                registration.active;
            installing?.addEventListener('statechange', refresh);
            refresh();
        };
        registration.addEventListener('updatefound', observe);
        observe();
        return () => {
            registration.removeEventListener('updatefound', observe);
            installing?.removeEventListener('statechange', refresh);
        };
    }, [registration]);

    async function registerOrUpdate() {
        if (!window.isSecureContext || !('serviceWorker' in navigator)) return;
        setBusy(true);
        try {
            if (registration) {
                await registration.update();
                setStatus(workerMessage(registration));
            } else {
                setStatus('Service worker installing or updating.');
                const installed = await navigator.serviceWorker.register(
                    worker.url(),
                );
                setRegistration(installed);
                setStatus(workerMessage(installed));
            }
        } catch {
            setStatus('Service worker registration or update failed.');
        } finally {
            setBusy(false);
        }
    }

    return { status, busy, registerOrUpdate };
}

function PwaPanel() {
    const { status: workerState, busy, registerOrUpdate } = useSpikeWorker();
    const [locationState, setLocationState] = useState(
        'Location sharing stopped',
    );
    const [delivery, setDelivery] = useState('No attempts yet');
    const [online, setOnline] = useState(
        () => typeof navigator === 'undefined' || navigator.onLine,
    );
    const [sharing, setSharing] = useState(false);
    const stopSharing = useRef<(() => void) | null>(null);

    useEffect(() => {
        const refresh = () => setOnline(navigator.onLine);
        window.addEventListener('online', refresh);
        window.addEventListener('offline', refresh);
        return () => {
            window.removeEventListener('online', refresh);
            window.removeEventListener('offline', refresh);
            stopSharing.current?.();
        };
    }, []);

    function startSharing() {
        if (!window.isSecureContext || !navigator.geolocation) {
            setLocationState(
                'Geolocation unavailable on this origin or browser.',
            );
            return;
        }
        setSharing(true);
        setLocationState('Waiting for location permission and a position…');
        let hasFix = false;
        let attempt: AbortController | null = null;
        let watcher: number | null = null;
        const pauseWatch = () => {
            if (watcher !== null) navigator.geolocation.clearWatch(watcher);
            watcher = null;
            hasFix = false;
        };
        const watch = () => {
            watcher = navigator.geolocation.watchPosition(
                () => {
                    if (document.hidden || watcher === null) return;
                    hasFix = true;
                    setLocationState(
                        'Permission granted. Foreground position received locally.',
                    );
                },
                (error) => {
                    hasFix = false;
                    setLocationState(
                        error.code === 1
                            ? 'Location permission denied.'
                            : 'Location unavailable or timed out.',
                    );
                    if (error.code === 1) stopSharing.current?.();
                },
                { timeout: 8000, maximumAge: 10000 },
            );
        };
        const timer = window.setInterval(() => {
            if (document.hidden || attempt || !hasFix) return;
            if (!navigator.onLine) {
                setDelivery('Offline. No sample queued.');
                return;
            }
            attempt = new AbortController();
            const signal = attempt.signal;
            void post(sample.url(), {}, signal)
                .then(() => {
                    if (!signal.aborted)
                        setDelivery('Synthetic sample accepted.');
                })
                .catch(() => {
                    if (!signal.aborted)
                        setDelivery(
                            'Sample failed. The next interval can retry with a new sample.',
                        );
                })
                .finally(() => {
                    attempt = null;
                });
        }, 30000);
        const visibilityChanged = () => {
            if (document.hidden) {
                pauseWatch();
                attempt?.abort();
            } else if (watcher === null) {
                watch();
            }
        };
        document.addEventListener('visibilitychange', visibilityChanged);
        stopSharing.current = () => {
            pauseWatch();
            window.clearInterval(timer);
            attempt?.abort();
            document.removeEventListener('visibilitychange', visibilityChanged);
            setSharing(false);
            stopSharing.current = null;
        };
        visibilityChanged();
    }

    return (
        <section className="grid gap-4 rounded-xl bg-white p-5 shadow-sm">
            <h2 className="text-lg font-semibold text-brand-blue">
                Mobile location and install
            </h2>
            <p>
                Keep the page visible for 30-second sample attempts. Device
                coordinates stay on the device.
            </p>
            <p aria-live="polite">
                {online ? 'Online' : 'Offline'} · {locationState} · {delivery}
            </p>
            <p aria-live="polite">{workerState}</p>
            <div className="flex flex-wrap gap-2">
                <SpikeButton
                    onClick={() => {
                        if (!sharing) {
                            startSharing();
                            return;
                        }
                        stopSharing.current?.();
                        setLocationState('Location sharing stopped');
                    }}
                >
                    {sharing
                        ? 'Stop location sharing'
                        : 'Start location sharing'}
                </SpikeButton>
                <SpikeButton
                    variant="outline"
                    disabled={busy}
                    onClick={() => void registerOrUpdate()}
                >
                    Register or check worker
                </SpikeButton>
            </div>
        </section>
    );
}

export default function DistributionSpike(props: Props) {
    return (
        <main className="min-h-screen bg-ash-100 px-4 py-8 text-soft-black">
            <Head title="Distribution feasibility">
                <link rel="manifest" href={manifest.url()} />
                <meta name="theme-color" content="#102340" />
            </Head>
            <div className="mx-auto grid max-w-4xl gap-5">
                <header>
                    <h1 className="text-2xl font-semibold text-brand-blue sm:text-3xl">
                        Distribution feasibility
                    </h1>
                    <p className="mt-2 text-sm">
                        Local SCRUM-73 demo with synthetic journeys. Location
                        samples are never stored or queued.
                    </p>
                </header>
                <RoutePanel {...props} />
                <ReverbPanel {...props} />
                <PwaPanel />
            </div>
        </main>
    );
}
