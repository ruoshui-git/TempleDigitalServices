import { onBeforeUnmount, onMounted, shallowRef } from 'vue';
import type { Workstation } from '@/lib/desk';

interface BatteryManager extends EventTarget {
    readonly level: number;
    readonly charging: boolean;
    readonly chargingTime: number;
    readonly dischargingTime: number;
}

export function useKioskBattery() {
    const battery = shallowRef<Workstation['battery']>(null);
    const events = new AbortController();
    let ready: Promise<void> | undefined;

    onMounted(() => {
        const device = navigator as Navigator & {
            getBattery?: () => Promise<BatteryManager>;
        };
        const getBattery = device.getBattery;
        if (typeof getBattery !== 'function') return;

        const observe = async () => {
            const manager = await getBattery.call(device);
            if (events.signal.aborted) return;

            const update = () => {
                const noBattery =
                    manager.level === 1 &&
                    manager.charging &&
                    manager.chargingTime === 0 &&
                    manager.dischargingTime === Infinity;
                battery.value = noBattery
                    ? null
                    : {
                          level: Math.round(manager.level * 100),
                          charging: manager.charging,
                      };
            };

            for (const event of [
                'levelchange',
                'chargingchange',
                'chargingtimechange',
                'dischargingtimechange',
            ]) {
                manager.addEventListener(event, update, {
                    signal: events.signal,
                });
            }
            update();
        };

        // A slow or denied optional API must leave state polling available.
        let timer: ReturnType<typeof setTimeout>;
        ready = Promise.race([
            observe().catch(() => {}),
            new Promise<void>((resolve) => {
                timer = setTimeout(resolve, 1000);
            }),
        ]).finally(() => clearTimeout(timer));
    });

    onBeforeUnmount(() => events.abort());

    async function report() {
        await ready;
        const value = battery.value;
        return value
            ? `${value.level};${value.charging ? 'charging' : 'discharging'}`
            : undefined;
    }

    return { battery, report };
}
