<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { ArrowRight } from 'lucide-vue-next';
import LangToggle from '../components/LangToggle.vue';
import { t } from '../lib/i18n';
import GeoCanvas from '@/components/GeoCanvas.vue';

// Decorative only — no real traffic. The egress is residential and in Brazil,
// so every arc leaves from a Brazilian city out to destinations worldwide.
const HUBS = [
    [-46.63, -23.55], // São Paulo
    [-43.2, -22.9], // Rio de Janeiro
    [-47.93, -15.78], // Brasília
    [-38.5, -12.97], // Salvador
    [-51.23, -30.03], // Porto Alegre
    [-38.52, -3.73], // Fortaleza
    [-60.02, -3.1], // Manaus
    [-34.88, -8.05], // Recife
];
const CITIES = [
    [-0.13, 51.5], [139.69, 35.68], [151.21, -33.87], [-118.24, 34.05], [72.88, 19.08],
    [28.05, -26.2], [37.62, 55.75], [55.27, 25.2], [-79.38, 43.65], [-99.13, 19.43],
    [2.35, 48.86], [4.9, 52.37], [126.98, 37.57], [114.17, 22.32], [-58.38, -34.6],
    [3.38, 6.52], [31.24, 30.04], [28.98, 41.01], [100.5, 13.75], [106.85, -6.21],
    [-70.65, -33.45], [-3.7, 40.42], [-87.63, 41.88], [18.07, 59.33], [77.21, 28.61],
    [121.47, 31.23], [-122.42, 37.77], [13.4, 52.52], [-73.57, 45.5], [174.76, -36.85],
];
const COLORS = ['#f99c00', '#f99c00', '#f99c00', '#22d35e'];
const markers = HUBS.map((c, i) => ({ id: `hub${i}`, lon: c[0], lat: c[1], color: '#f99c00' }));

const geo = ref(null);
let timer = null;
let n = 0;

function tick() {
    const from = HUBS[Math.floor(Math.random() * HUBS.length)];
    const to = CITIES[Math.floor(Math.random() * CITIES.length)];
    geo.value?.spawn({
        id: `d${n++}`,
        from,
        to,
        color: COLORS[Math.floor(Math.random() * COLORS.length)],
    });
    timer = setTimeout(tick, 480 + Math.random() * 520);
}

onMounted(() => {
    timer = setTimeout(tick, 400);
});
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="flex min-h-screen flex-col bg-black">
        <!-- Top bar: brand + language -->
        <header class="border-b border-line">
            <div class="mx-auto flex max-w-6xl items-center px-6 py-4">
                <span class="text-lg font-bold tracking-[0.25em] text-slate-900">WYRM<span class="text-accent">-NG</span></span>
                <div class="ml-auto"><LangToggle /></div>
            </div>
        </header>

        <!-- Hero: actions on the left, rotating globe on the right. Centered at any size. -->
        <main class="flex flex-1 items-center justify-center px-6 py-10">
            <div class="grid w-full max-w-6xl items-center gap-12 lg:grid-cols-2">
                <!-- Left: the sign-in / key actions -->
                <div class="mx-auto w-full max-w-md text-center lg:mx-0 lg:text-left">
                    <p class="text-xs tracking-[0.35em] text-slate-500 uppercase">{{ t('Private Premium Residential Proxy') }}</p>
                    <h1 class="mt-4 text-6xl font-bold tracking-tight text-slate-950">WYRM<span class="text-accent">-NG</span></h1>
                    <p class="mt-4 text-sm leading-relaxed text-slate-500">{{ t('Your traffic leaves from real residential homes across Brazil. A key is all you need — no email, no name.') }}</p>

                    <div class="mt-10 flex flex-col gap-3 sm:flex-row lg:flex-col xl:flex-row">
                        <RouterLink :to="{ name: 'register' }" class="btn-primary flex-1 justify-center py-3 text-base">
                            {{ t('Take a key') }} <ArrowRight class="size-4" />
                        </RouterLink>
                        <RouterLink :to="{ name: 'login' }" class="btn-secondary flex-1 justify-center py-3 text-base">
                            {{ t('Sign in') }}
                        </RouterLink>
                    </div>
                </div>

                <!-- Right: decorative 3D globe -->
                <div class="order-first lg:order-none">
                    <div class="relative mx-auto aspect-square w-full max-w-md lg:max-w-lg">
                        <GeoCanvas ref="geo" mode="3d" :markers="markers" :rotate="[52, 10]" />
                    </div>
                </div>
            </div>
        </main>

        <!-- Minimal footer: terms/privacy only -->
        <footer class="border-t border-line">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-center gap-5 px-6 py-5 text-xs tracking-widest text-slate-500 uppercase">
                <RouterLink :to="{ name: 'terms' }" class="hover:text-slate-900">{{ t('Terms') }}</RouterLink>
                <RouterLink :to="{ name: 'privacy' }" class="hover:text-slate-900">{{ t('Privacy') }}</RouterLink>
            </div>
        </footer>
    </div>
</template>
