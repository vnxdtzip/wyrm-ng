<script setup>
// Self-hosted world map — no tile API. Countries come from a bundled TopoJSON
// and are drawn with d3-geo onto a <canvas>. Two modes: a flat 2D map
// (Natural Earth projection) and a rotating 3D globe (orthographic). It also
// animates "threat-map" arcs: a glowing comet travels a great circle from an
// origin to a destination, leaving a fading trail and a ripple on arrival.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { geoGraticule10, geoInterpolate, geoNaturalEarth1, geoOrthographic, geoPath } from 'd3-geo';
import { feature } from 'topojson-client';
import world from 'world-atlas/countries-110m.json';

const props = defineProps({
    mode: { type: String, default: '2d' }, // '2d' | '3d'
    markers: { type: Array, default: () => [] }, // [{ id, lat, lon, color, label }]
    rotate: { type: Array, default: () => [20, -12] }, // initial [lambda, phi] for the 3D globe
});
const emit = defineEmits(['select']);

const land = feature(world, world.objects.countries);
const graticule = geoGraticule10();
const sphere = { type: 'Sphere' };

const COLORS = {
    ocean: '#0a0a0d',
    sphere: '#101014',
    country: '#1b1b21',
    border: '#2e2e37',
    graticule: 'rgba(255,255,255,0.035)',
    edge: 'rgba(249,156,0,0.25)',
};
const ARC_MS = 2200; // travel time
const FADE_MS = 900; // ripple/trail fade after arrival
const DUR = ARC_MS + FADE_MS;

const host = ref(null);
const canvas = ref(null);
let ctx = null;
let path = null;
let projection = null;
let raf = 0;
let ro = null;
let width = 0;
let height = 0;
const dpr = Math.min(window.devicePixelRatio || 1, 2);

// Rotation state (3D)
let lambda = props.rotate[0]; // spin
let phi = props.rotate[1]; // tilt
let dragging = false;
let lastX = 0;
let lastY = 0;
let lastInteract = 0;
let lastT = 0;

const arcs = new Map(); // id -> { from, to, color, t0 }

function buildProjection() {
    const pad = 8;
    if (props.mode === '3d') {
        projection = geoOrthographic().rotate([lambda, phi]).clipAngle(90);
    } else {
        projection = geoNaturalEarth1();
    }
    projection.fitExtent(
        [
            [pad, pad],
            [width - pad, height - pad],
        ],
        sphere,
    );
    path = geoPath(projection, ctx);
}

function resize() {
    if (!host.value || !canvas.value) return;
    width = host.value.clientWidth;
    height = host.value.clientHeight;
    canvas.value.width = Math.max(1, Math.round(width * dpr));
    canvas.value.height = Math.max(1, Math.round(height * dpr));
    canvas.value.style.width = width + 'px';
    canvas.value.style.height = height + 'px';
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    buildProjection();
}

// Front hemisphere test for the globe (d3 clips paths, but we place dots/labels manually).
function center() {
    return [-lambda, -phi];
}
function visible([lon, lat]) {
    if (props.mode !== '3d') return true;
    const [clon, clat] = center();
    const dLon = ((lon - clon + 540) % 360) - 180;
    const cos =
        Math.sin((lat * Math.PI) / 180) * Math.sin((clat * Math.PI) / 180) +
        Math.cos((lat * Math.PI) / 180) * Math.cos((clat * Math.PI) / 180) * Math.cos((dLon * Math.PI) / 180);
    return cos > 0;
}

function drawArcSegment(from, to, tA, tB, color, alpha, lineWidth, glow) {
    const interp = geoInterpolate(from, to);
    const n = 28;
    const coords = [];
    for (let i = 0; i <= n; i++) {
        coords.push(interp(tA + ((tB - tA) * i) / n));
    }
    ctx.beginPath();
    path({ type: 'LineString', coordinates: coords });
    ctx.globalAlpha = alpha;
    ctx.strokeStyle = color;
    ctx.lineWidth = lineWidth;
    ctx.lineCap = 'round';
    if (glow) {
        ctx.shadowColor = color;
        ctx.shadowBlur = 10;
    }
    ctx.stroke();
    ctx.shadowBlur = 0;
    ctx.globalAlpha = 1;
}

function dot([lon, lat], r, fill, glow) {
    if (!visible([lon, lat])) return;
    const p = projection([lon, lat]);
    if (!p) return;
    ctx.beginPath();
    ctx.arc(p[0], p[1], r, 0, Math.PI * 2);
    ctx.fillStyle = fill;
    if (glow) {
        ctx.shadowColor = fill;
        ctx.shadowBlur = glow;
    }
    ctx.fill();
    ctx.shadowBlur = 0;
}

function ripple([lon, lat], progress, color) {
    if (!visible([lon, lat])) return;
    const p = projection([lon, lat]);
    if (!p) return;
    const r = 3 + progress * 16;
    ctx.beginPath();
    ctx.arc(p[0], p[1], r, 0, Math.PI * 2);
    ctx.globalAlpha = (1 - progress) * 0.8;
    ctx.strokeStyle = color;
    ctx.lineWidth = 1.5;
    ctx.stroke();
    ctx.globalAlpha = 1;
}

function frame(t) {
    raf = requestAnimationFrame(frame);
    if (!ctx) return;
    const dt = lastT ? (t - lastT) / 1000 : 0;
    lastT = t;

    // Auto-spin the globe when idle.
    if (props.mode === '3d' && !dragging && t - lastInteract > 2500) {
        lambda = (lambda + dt * 7) % 360;
        projection.rotate([lambda, phi]);
    }

    ctx.clearRect(0, 0, width, height);

    // Base
    if (props.mode === '3d') {
        ctx.beginPath();
        path(sphere);
        ctx.fillStyle = COLORS.sphere;
        ctx.fill();
    } else {
        ctx.fillStyle = COLORS.ocean;
        ctx.fillRect(0, 0, width, height);
    }

    ctx.beginPath();
    path(graticule);
    ctx.strokeStyle = COLORS.graticule;
    ctx.lineWidth = 0.5;
    ctx.stroke();

    ctx.beginPath();
    path(land);
    ctx.fillStyle = COLORS.country;
    ctx.fill();
    ctx.strokeStyle = COLORS.border;
    ctx.lineWidth = 0.5;
    ctx.stroke();

    if (props.mode === '3d') {
        ctx.beginPath();
        path(sphere);
        ctx.strokeStyle = COLORS.edge;
        ctx.lineWidth = 1;
        ctx.stroke();
    }

    // Live arcs
    for (const [id, a] of arcs) {
        const age = t - a.t0;
        if (age > DUR) {
            arcs.delete(id);
            continue;
        }
        const travel = Math.min(age / ARC_MS, 1);
        // faint full guide arc
        drawArcSegment(a.from, a.to, 0, 1, a.color, 0.14, 0.8, false);
        if (travel < 1) {
            const tail = Math.max(0, travel - 0.22);
            drawArcSegment(a.from, a.to, tail, travel, a.color, 0.95, 1.6, true);
            dot(geoInterpolate(a.from, a.to)(travel), 2.6, a.color, 10);
        } else {
            const fade = (age - ARC_MS) / FADE_MS;
            drawArcSegment(a.from, a.to, 0, 1, a.color, 0.35 * (1 - fade), 1.2, true);
            ripple(a.to, fade, a.color);
        }
        dot(a.from, 2, a.color, 6);
    }

    // Device markers
    for (const m of props.markers) {
        if (m.lat == null || m.lon == null) continue;
        const color = m.color || '#22d35e';
        dot([m.lon, m.lat], 7, 'rgba(0,0,0,0.6)', 0); // halo backing
        dot([m.lon, m.lat], 5, color, 8);
        if (visible([m.lon, m.lat])) {
            const p = projection([m.lon, m.lat]);
            if (p) {
                ctx.beginPath();
                ctx.arc(p[0], p[1], 5, 0, Math.PI * 2);
                ctx.strokeStyle = 'rgba(255,255,255,0.85)';
                ctx.lineWidth = 1.5;
                ctx.stroke();
            }
        }
    }
}

// Public API: start an arc animation.
function spawn(arc) {
    if (!arc || !arc.from || !arc.to) return;
    const id = arc.id || `${arc.from.join()}>${arc.to.join()}:${Date.now()}`;
    if (arcs.has(id)) return;
    arcs.set(id, { from: arc.from, to: arc.to, color: arc.color || '#f99c00', t0: performance.now() });
}
defineExpose({ spawn });

// Pointer interaction (3D drag; click-to-select on both)
function onDown(e) {
    dragging = true;
    lastX = e.clientX;
    lastY = e.clientY;
    lastInteract = performance.now();
    canvas.value.setPointerCapture?.(e.pointerId);
}
function onMove(e) {
    if (!dragging || props.mode !== '3d') return;
    lambda = (lambda + (e.clientX - lastX) * 0.3) % 360;
    phi = Math.max(-89, Math.min(89, phi - (e.clientY - lastY) * 0.3));
    lastX = e.clientX;
    lastY = e.clientY;
    lastInteract = performance.now();
    projection.rotate([lambda, phi]);
}
function onUp(e) {
    dragging = false;
    lastInteract = performance.now();
    canvas.value?.releasePointerCapture?.(e.pointerId);
}
function onClick(e) {
    const rect = canvas.value.getBoundingClientRect();
    const mx = e.clientX - rect.left;
    const my = e.clientY - rect.top;
    let best = null;
    let bestD = 12 * 12;
    for (const m of props.markers) {
        if (m.lat == null || m.lon == null || !visible([m.lon, m.lat])) continue;
        const p = projection([m.lon, m.lat]);
        if (!p) continue;
        const d = (p[0] - mx) ** 2 + (p[1] - my) ** 2;
        if (d < bestD) {
            bestD = d;
            best = m;
        }
    }
    if (best) emit('select', best.id);
}

watch(
    () => props.mode,
    () => {
        lastInteract = performance.now();
        buildProjection();
    },
);

onMounted(() => {
    ctx = canvas.value.getContext('2d');
    resize();
    ro = new ResizeObserver(resize);
    ro.observe(host.value);
    raf = requestAnimationFrame(frame);
});
onBeforeUnmount(() => {
    cancelAnimationFrame(raf);
    ro?.disconnect();
});
</script>

<template>
    <div ref="host" class="relative size-full">
        <canvas
            ref="canvas"
            class="size-full"
            :class="mode === '3d' ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer'"
            @pointerdown="onDown"
            @pointermove="onMove"
            @pointerup="onUp"
            @pointerleave="onUp"
            @click="onClick"
        />
    </div>
</template>
