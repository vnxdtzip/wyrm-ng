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

// Connection strings for the two proxy frontends sharing this account:
//  - a classic HTTP/HTTPS (CONNECT) forward proxy,
//  - a SOCKS5 proxy (with remote DNS).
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
</script>

<template>
    <Modal :title="title" width="max-w-md" @close="emit('close')">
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

        <template #footer>
            <button class="btn-primary" @click="emit('close')">Copied</button>
        </template>
    </Modal>
</template>
