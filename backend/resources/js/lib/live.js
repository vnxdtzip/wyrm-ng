import { onMounted, onUnmounted, reactive, ref } from 'vue';

// Shared clock for relative times ("12 s ago"), ticking once per second.
export const now = ref(Date.now());
setInterval(() => {
    now.value = Date.now();
}, 1000);

// Freshness shown in the top bar.
export const live = reactive({ lastUpdated: null, failing: false });

/**
 * Calls `load` now and then every `intervalMs` while the component is mounted
 * (skipped while the tab is hidden). Returns `refresh()` for an immediate reload.
 *
 * Real-time push (WebSocket) is planned; polling keeps the panel current until then.
 */
export function usePolling(load, intervalMs = 5000) {
    const loading = ref(true);
    const error = ref(null);
    let timer = null;
    let generation = 0;
    let stopped = false;

    async function run(myGeneration, force) {
        if (stopped) return;
        if (force || !document.hidden) {
            try {
                await load();
                error.value = null;
                live.lastUpdated = Date.now();
                live.failing = false;
            } catch (e) {
                error.value = e;
                live.failing = true;
            } finally {
                loading.value = false;
            }
        }
        if (!stopped && myGeneration === generation) {
            timer = setTimeout(() => run(myGeneration, false), intervalMs);
        }
    }

    function refresh() {
        generation += 1;
        clearTimeout(timer);
        return run(generation, true);
    }

    onMounted(refresh);
    onUnmounted(() => {
        stopped = true;
        clearTimeout(timer);
    });

    return { loading, error, refresh };
}

/** Debounced callback (search boxes). */
export function debounce(fn, ms = 300) {
    let t = null;
    return (...args) => {
        clearTimeout(t);
        t = setTimeout(() => fn(...args), ms);
    };
}
