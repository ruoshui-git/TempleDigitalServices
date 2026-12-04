import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue';

export function useKioskWakeLock(paired: Ref<boolean>) {
    let sentinel: WakeLockSentinel | undefined;
    let pending = false;
    let active = false;

    const wanted = () => active && paired.value && !document.hidden;

    function release() {
        const lock = sentinel;
        sentinel = undefined;
        void lock?.release().catch(() => {});
    }

    async function sync() {
        if (!wanted()) {
            release();
            return;
        }
        if (pending || (sentinel && !sentinel.released) || !navigator.wakeLock)
            return;

        pending = true;
        try {
            const lock = await navigator.wakeLock.request('screen');
            if (wanted()) sentinel = lock;
            else await lock.release();
        } catch {
            // Wake lock is optional and the browser may deny it.
        } finally {
            pending = false;
        }
    }

    function resume() {
        active = true;
        void sync();
    }

    function suspend() {
        active = false;
        release();
    }

    watch(paired, sync);
    onMounted(() => {
        document.addEventListener('visibilitychange', sync);
        window.addEventListener('pageshow', resume);
        window.addEventListener('pagehide', suspend);
        resume();
    });
    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', sync);
        window.removeEventListener('pageshow', resume);
        window.removeEventListener('pagehide', suspend);
        suspend();
    });
}
