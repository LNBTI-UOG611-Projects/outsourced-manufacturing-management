import { router } from '@inertiajs/react';
import { dashboard } from '@/routes/driver';
import { index as driverRoutes } from '@/routes/driver/routes';
import { status } from '@/routes/session';

export function initializeAuthenticationHistory(): void {
    const key = 'iomdms-auth-session-change';
    let identity: string | null | undefined;
    let restoringHistory = false;
    let checking = false;
    let refreshing = false;
    const refresh = () => {
        if (refreshing) {
            return;
        }
        refreshing = true;
        if (window.isSecureContext) {
            router.clearHistory();
        }
        document.documentElement.style.visibility = 'hidden';
        window.location.reload();
    };
    const revalidate = async () => {
        if (
            checking ||
            refreshing ||
            identity === undefined ||
            document.visibilityState !== 'visible'
        ) {
            return;
        }
        checking = true;
        const expected = identity;
        try {
            const response = await fetch(status.url(), {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            if (response.ok) {
                const result: { identity: string | null } =
                    await response.json();
                if (identity === expected && result.identity !== identity) {
                    refresh();
                }
            }
        } catch {
            /* Offline tabs retry when focused or navigated again; server guards remain authoritative. */
        } finally {
            checking = false;
        }
    };
    const isDriverWorkspace = () => {
        const path = window.location.pathname;
        const routes = driverRoutes.url();
        return (
            path === dashboard.url() ||
            path === routes ||
            path.startsWith(routes + '/')
        );
    };
    window.addEventListener(
        'popstate',
        () => {
            if (isDriverWorkspace()) {
                refresh();
                return;
            }
            restoringHistory = true;
        },
        true,
    );
    router.on('before', () => {
        restoringHistory = false;
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && isDriverWorkspace()) {
            refresh();
        } else if (event.persisted) {
            void revalidate();
        }
    });
    window.addEventListener('focus', () => {
        void revalidate();
    });
    document.addEventListener('visibilitychange', () => {
        void revalidate();
    });
    window.addEventListener('storage', (event) => {
        if (event.key === key && event.newValue) {
            refresh();
        }
    });
    router.on('navigate', (event) => {
        const user = event.detail.page.props.auth?.user;
        const current = user ? `${user.user_id}:${user.role}` : null;
        if (restoringHistory) {
            restoringHistory = false;
            if (identity !== undefined && identity !== current) {
                refresh();
                return;
            }
            void revalidate();
            return;
        }
        if (identity !== undefined && identity !== current) {
            try {
                localStorage.setItem(key, `${Date.now()}-${Math.random()}`);
            } catch {
                /* Storage may be disabled by browser privacy settings. */
            }
        }
        identity = current;
    });
}
