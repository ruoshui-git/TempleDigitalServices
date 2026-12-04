import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue';

const retryDelays = [1_000, 2_000, 5_000, 10_000];

export function useKioskWakeLock(paired: Ref<boolean>) {
    let sentinel: WakeLockSentinel | undefined;
    let pending = false;
    let resync = false;
    let active = false;
    let retries = 0;
    let retryTimer: ReturnType<typeof setTimeout> | undefined;

    const wanted = () => active && paired.value && !document.hidden;

    function release() {
        const lock = sentinel;
        sentinel = undefined;
        void lock?.release().catch(() => {});
    }

    function scheduleRetry() {
        const delay = retryDelays[retries];
        if (!wanted() || retryTimer !== undefined || delay === undefined)
            return;

        retries++;
        retryTimer = setTimeout(() => {
            retryTimer = undefined;
            void sync(true);
        }, delay);
    }

    async function sync(retrying = false) {
        if (!wanted()) {
            release();
            return;
        }
        if (pending) {
            resync = true;
            return;
        }
        if ((sentinel && !sentinel.released) || !navigator.wakeLock) return;

        sentinel = undefined;
        pending = true;
        try {
            const lock = await navigator.wakeLock.request('screen');
            if (!wanted()) {
                await lock.release();
            } else if (lock.released) {
                if (!resync) scheduleRetry();
            } else {
                sentinel = lock;
                lock.addEventListener(
                    'release',
                    () => {
                        if (sentinel !== lock) return;
                        sentinel = undefined;
                        scheduleRetry();
                    },
                    { once: true },
                );
            }
        } catch {
            // Wake lock is optional and the browser may deny it.
            if (retrying && !resync) scheduleRetry();
        } finally {
            pending = false;
            if (resync) {
                resync = false;
                void sync();
            }
        }
    }

    function refresh() {
        clearTimeout(retryTimer);
        retryTimer = undefined;
        retries = 0;
        void sync();
    }

    function resume() {
        active = true;
        refresh();
    }

    function suspend() {
        active = false;
        refresh();
    }

    watch(paired, refresh);
    onMounted(() => {
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('pageshow', resume);
        window.addEventListener('pagehide', suspend);
        resume();
    });
    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', refresh);
        window.removeEventListener('pageshow', resume);
        window.removeEventListener('pagehide', suspend);
        suspend();
    });
}
