<script setup>
import { computed } from 'vue';
import { AlertTriangle } from 'lucide-vue-next';
import Modal from './Modal.vue';
import CopyButton from './CopyButton.vue';

// Shows a proxy credential right after creation or rotation. The password is
// not stored in plaintext anywhere, so this is the only time it is visible.
const props = defineProps({
    credentials: { type: Object, required: true }, // { username, password }
    account: { type: Object, required: true },
    gateway: { type: Object, default: null }, // { host, fetch_url, http_port, socks_port }
    title: { type: String, default: 'Credential generated' },
});
const emit = defineEmits(['close']);

const creds = computed(() => `${props.credentials.username}:${props.credentials.password}`);

// The gateway offers three client frontends sharing one account:
//  - a classic HTTP/HTTPS (CONNECT) forward proxy,
//  - a SOCKS5 proxy,
//  - the request-forwarding API (POST /v1/fetch), which can sit behind a CDN.
const proxyHost = computed(() => props.gateway?.host || null);
const httpProxy = computed(() =>
    proxyHost.value && props.gateway?.http_port
        ? `curl -x 'http://${creds.value}@${proxyHost.value}:${props.gateway.http_port}' https://api.ipify.org`
        : null,
);
const socksProxy = computed(() =>
    proxyHost.value && props.gateway?.socks_port
        ? `curl -x 'socks5h://${creds.value}@${proxyHost.value}:${props.gateway.socks_port}' https://api.ipify.org`
        : null,
);

const fetchBase = computed(() => props.gateway?.fetch_url || null);
const fetchGet = computed(() =>
    fetchBase.value
        ? `curl -u '${creds.value}' ${fetchBase.value}/v1/fetch \\\n  -H 'Content-Type: application/json' \\\n  -d '{"method":"GET","url":"https://api.ipify.org?format=json"}'`
        : null,
);
const fetchPost = computed(() =>
    fetchBase.value
        ? `curl -u '${creds.value}' ${fetchBase.value}/v1/fetch \\\n  -H 'Content-Type: application/json' \\\n  -d '{"method":"POST","url":"https://httpbin.org/post","headers":{"X-Token":"abc123"},"body":"{\\"hello\\":\\"world\\"}"}'`
        : null,
);
</script>

<template>
    <Modal :title="title" width="max-w-xl" @close="emit('close')">
        <div class="flex gap-3 rounded-md border border-accent/40 bg-accent-dim p-3 text-sm text-slate-800">
            <AlertTriangle class="mt-0.5 size-4 shrink-0" style="color: #fcbb00" />
            <p>Copy the password now. It is stored only as a hash and <strong>will not be shown again</strong>. If you lose it, generate new credentials.</p>
        </div>

        <dl class="mt-4 space-y-3">
            <div>
                <dt class="label">Username</dt>
                <dd class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 font-mono text-sm text-slate-900">
                    <span class="flex-1 break-all">{{ credentials.username }}</span>
                    <CopyButton :text="credentials.username" label="username" />
                </dd>
            </div>
            <div>
                <dt class="label">Password</dt>
                <dd class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 font-mono text-sm text-slate-900">
                    <span class="flex-1 break-all">{{ credentials.password }}</span>
                    <CopyButton :text="credentials.password" label="password" />
                </dd>
            </div>
        </dl>

        <div v-if="httpProxy || socksProxy" class="mt-5 space-y-2 text-sm">
            <p class="font-medium text-slate-900">HTTP / SOCKS5 proxy</p>
            <p class="text-xs text-slate-500">
                Point any HTTP(S) client or SOCKS5-aware tool at the gateway with these credentials.
            </p>
            <div v-if="httpProxy">
                <p class="mt-2 mb-1 text-xs text-slate-500">HTTP / HTTPS (CONNECT)</p>
                <div class="flex items-start gap-2 rounded-md border border-line bg-black px-3 py-2 font-mono text-xs text-slate-700">
                    <span class="flex-1 whitespace-pre-wrap break-all"><span class="text-accent">$</span> {{ httpProxy }}</span>
                    <CopyButton :text="httpProxy" label="HTTP proxy example" class="shrink-0" />
                </div>
            </div>
            <div v-if="socksProxy">
                <p class="mt-2 mb-1 text-xs text-slate-500">SOCKS5 (with remote DNS)</p>
                <div class="flex items-start gap-2 rounded-md border border-line bg-black px-3 py-2 font-mono text-xs text-slate-700">
                    <span class="flex-1 whitespace-pre-wrap break-all"><span class="text-accent">$</span> {{ socksProxy }}</span>
                    <CopyButton :text="socksProxy" label="SOCKS5 example" class="shrink-0" />
                </div>
            </div>
        </div>

        <div v-if="fetchBase" class="mt-5 space-y-2 text-sm">
            <p class="font-medium text-slate-900">Request API (GET / POST)</p>
            <p class="text-xs text-slate-500">
                Access is API-only: describe the request as JSON and get the response back from one endpoint,
                <span class="font-mono text-slate-700">{{ fetchBase }}/v1/fetch</span>.
            </p>
            <div>
                <p class="mt-2 mb-1 text-xs text-slate-500">GET</p>
                <div class="flex items-start gap-2 rounded-md border border-line bg-black px-3 py-2 font-mono text-xs text-slate-700">
                    <span class="flex-1 whitespace-pre-wrap break-all"><span class="text-accent">$</span> {{ fetchGet }}</span>
                    <CopyButton :text="fetchGet" label="GET example" class="shrink-0" />
                </div>
            </div>
            <div>
                <p class="mt-2 mb-1 text-xs text-slate-500">POST with custom headers + body</p>
                <div class="flex items-start gap-2 rounded-md border border-line bg-black px-3 py-2 font-mono text-xs text-slate-700">
                    <span class="flex-1 whitespace-pre-wrap break-all"><span class="text-accent">$</span> {{ fetchPost }}</span>
                    <CopyButton :text="fetchPost" label="POST example" class="shrink-0" />
                </div>
            </div>
            <p class="text-xs text-slate-500">
                The reply is JSON: <span class="font-mono">status</span>, <span class="font-mono">headers</span> and the body as base64
                (<span class="font-mono">body</span> with <span class="font-mono">body_base64: true</span>). Credentials may also go in an
                <span class="font-mono">Authorization: Basic</span> header instead of the <span class="font-mono">-u</span> flag.
            </p>
        </div>

        <template #footer>
            <button class="btn-primary" @click="emit('close')">Copied</button>
        </template>
    </Modal>
</template>
