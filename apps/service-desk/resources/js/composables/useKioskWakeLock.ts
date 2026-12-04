import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue';

const retryDelays = [1_000, 2_000, 5_000, 10_000];
const stableHoldMs = 30_000;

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
            void sync();
        }, delay);
    }

    async function sync() {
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
                const acquiredAt = performance.now();
                sentinel = lock;
                lock.addEventListener(
                    'release',
                    () => {
                        if (sentinel !== lock) return;
                        sentinel = undefined;
                        if (performance.now() - acquiredAt >= stableHoldMs)
                            retries = 0;
                        scheduleRetry();
                    },
                    { once: true },
                );
            }
        } catch (error) {
            // Wake lock is optional. A denial waits for the next visibility,
            // page show or pairing change; other failures use the bounded retry.
            if (
                !resync &&
                !(
                    error instanceof DOMException &&
                    error.name === 'NotAllowedError'
                )
            ) {
                scheduleRetry();
            }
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
