<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { RouterLink } from 'vue-router';
import { KeyRound, RefreshCw, Loader2, ShieldAlert, ArrowRight, Send, Clock, XCircle } from 'lucide-vue-next';
import UsageMeter from '@/components/UsageMeter.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import Modal from '@/components/Modal.vue';
import CopyButton from '@/components/CopyButton.vue';
import { bytes as fmtBytes, DASH } from '@/lib/format';
import { PROXY_STATUS, SESSION_STATUS } from '@/lib/status';
import { clientAuth, refreshMe } from '../lib/clientAuth';
import { api, ClientApiError } from '../lib/clientApi';
import { t, localizeMap } from '../lib/i18n';

const me = computed(() => clientAuth.me ?? {});
const account = computed(() => me.value.account);
const request = computed(() => me.value.request ?? {});
const sessions = ref([]);

const proxyMap = computed(() => localizeMap(PROXY_STATUS));
const sessionMap = computed(() => localizeMap(SESSION_STATUS));

const showCred = ref(false);
const cred = ref(null);
const rotating = ref(false);
const credError = ref('');

const exitLabel = computed(() => (me.value.client?.exit_mode === 'FIXED' ? t('Fixed IP') : t('Rotating pool')));

// ---- Request a proxy -------------------------------------------------------
const presets = [10, 25, 50, 100, 250, 500];
const reqForm = reactive({ gb: 50, exit_mode: 'ROTATING' });
const requesting = ref(false);
const reqError = ref('');

const bounds = computed(() => ({ min: request.value.min_gb ?? 5, max: request.value.max_gb ?? 2000 }));

async function submitRequest() {
    requesting.value = true;
    reqError.value = '';
    try {
        await api('/proxy-request', { method: 'POST', body: { gb: Number(reqForm.gb), exit_mode: reqForm.exit_mode } });
        await refreshMe().catch(() => {});
    } catch (e) {
        reqError.value = e instanceof ClientApiError ? (e.field('gb') ?? e.message) : String(e);
    } finally {
        requesting.value = false;
    }
}

onMounted(async () => {
    await refreshMe().catch(() => {});
    if (bounds.value.min > reqForm.gb) reqForm.gb = bounds.value.min;
    if (account.value) {
        try {
            sessions.value = (await api('/sessions')).data.slice(0, 5);
        } catch {
            /* ignore */
        }
    }
});

async function generatePassword() {
    rotating.value = true;
    credError.value = '';
    try {
        cred.value = (await api('/credentials', { method: 'POST' })).data;
        showCred.value = true;
        await refreshMe().catch(() => {});
    } catch (e) {
        credError.value = e.message;
    } finally {
        rotating.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <!-- Header -->
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold text-slate-900">{{ t('Dashboard') }}</h1>
                <p class="text-sm text-slate-500">{{ me.client?.public_ref }}<span v-if="account"> · {{ exitLabel }}</span></p>
            </div>
            <StatusBadge v-if="account" :value="account.status" :map="proxyMap" size="lg" />
        </div>

        <!-- Request was denied -->
        <div v-if="request.denied" class="card flex items-start gap-3 border-st-offline/40 p-4 text-sm">
            <XCircle class="mt-0.5 size-4 shrink-0 text-st-offline" />
            <div>
                <p class="font-medium text-slate-900">{{ t('Your proxy request was declined.') }}</p>
                <p v-if="request.denied.reason" class="text-slate-500">{{ request.denied.reason }}</p>
                <p v-else class="text-slate-500">{{ t('You can submit a new request below.') }}</p>
            </div>
        </div>

        <!-- Request pending a decision -->
        <div v-if="request.pending" class="card flex items-start gap-3 p-5">
            <Clock class="mt-0.5 size-5 shrink-0 text-st-provisioning" />
            <div>
                <h2 class="font-semibold text-slate-900">{{ t('Request awaiting approval') }}</h2>
                <p class="mt-1 text-sm text-slate-500">
                    {{ t('An operator is reviewing your request for') }}
                    <span class="text-slate-800">{{ request.pending.gb }} GB · {{ request.pending.exit_mode === 'FIXED' ? t('Fixed IP') : t('Rotating pool') }}</span>.
                    {{ t('Your credentials and usage appear here once it is approved.') }}
                </p>
            </div>
        </div>

        <!-- Request a proxy (no usable proxy and nothing pending) -->
        <div v-if="request.can_request" class="card p-5">
            <h2 class="term-title mb-1"><span>▸</span> {{ account ? t('Request a new proxy') : t('Request a proxy') }}</h2>
            <p class="mb-5 text-sm text-slate-500">{{ t('Choose how much data you need and how the traffic should exit. An operator approves it before the proxy goes live.') }}</p>

            <div class="space-y-5">
                <div>
                    <span class="label">{{ t('Data allowance') }}</span>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="p in presets" :key="p" type="button"
                            class="rounded-md border px-3 py-1.5 text-sm"
                            :class="Number(reqForm.gb) === p ? 'border-accent text-accent' : 'border-line-strong text-slate-600 hover:border-slate-300'"
                            @click="reqForm.gb = p"
                        >{{ p }} GB</button>
                    </div>
                    <div class="mt-3 flex items-center gap-2">
                        <input v-model.number="reqForm.gb" type="number" :min="bounds.min" :max="bounds.max" class="input w-32" />
                        <span class="text-sm text-slate-500">GB ({{ bounds.min }}–{{ bounds.max }})</span>
                    </div>
                </div>

                <div>
                    <span class="label">{{ t('Exit mode') }}</span>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="flex cursor-pointer items-start gap-2 rounded-md border p-3" :class="reqForm.exit_mode === 'ROTATING' ? 'border-accent' : 'border-line-strong'">
                            <input v-model="reqForm.exit_mode" type="radio" value="ROTATING" class="mt-1 accent-[var(--color-accent)]" />
                            <span><span class="block text-sm text-slate-900">{{ t('Rotating') }}</span><span class="block text-xs text-slate-500">{{ t('Spread across the whole residential pool.') }}</span></span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-2 rounded-md border p-3" :class="reqForm.exit_mode === 'FIXED' ? 'border-accent' : 'border-line-strong'">
                            <input v-model="reqForm.exit_mode" type="radio" value="FIXED" class="mt-1 accent-[var(--color-accent)]" />
                            <span><span class="block text-sm text-slate-900">{{ t('Fixed IP') }}</span><span class="block text-xs text-slate-500">{{ t('Pin traffic to a single exit.') }}</span></span>
                        </label>
                    </div>
                </div>

                <p v-if="reqError" class="field-error">{{ reqError }}</p>
                <button type="button" class="btn-primary" :disabled="requesting" @click="submitRequest">
                    <component :is="requesting ? Loader2 : Send" class="size-4" :class="requesting ? 'animate-spin' : ''" /> {{ t('Submit request') }}
                </button>
            </div>
        </div>

        <!-- Allocated account -->
        <template v-if="account">
            <div class="card p-5">
                <h2 class="term-title mb-3"><span>▸</span> {{ t('Data allowance') }}</h2>
                <UsageMeter :label="t('Used this allowance')" :used="account.used_bytes" :limit="account.max_total_bytes" :format="fmtBytes" />
                <div class="mt-4 grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
                    <div><p class="text-slate-500">{{ t('Remaining') }}</p><p class="num text-lg text-slate-900">{{ fmtBytes(account.remaining_bytes) }}</p></div>
                    <div><p class="text-slate-500">{{ t('Download') }}</p><p class="num text-lg text-slate-900">{{ fmtBytes(account.download_bytes) }}</p></div>
                    <div><p class="text-slate-500">{{ t('Upload') }}</p><p class="num text-lg text-slate-900">{{ fmtBytes(account.upload_bytes) }}</p></div>
                </div>
            </div>

            <!-- Credentials + quick start -->
            <div class="grid gap-6 lg:grid-cols-2">
                <div class="card p-5">
                    <h2 class="term-title mb-3"><span>▸</span> {{ t('API credentials') }}</h2>
                    <dl class="space-y-2 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-slate-500">{{ t('Endpoint') }}</dt>
                            <dd class="num text-slate-800">{{ me.fetch_url || DASH }}/v1/fetch</dd>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-slate-500">{{ t('Username') }}</dt>
                            <dd class="num text-slate-900">{{ account.username }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-slate-500">{{ t('Password') }}</dt>
                            <dd class="text-slate-500">{{ account.has_password ? t('•••••••• (hidden)') : t('not set') }}</dd>
                        </div>
                    </dl>
                    <p v-if="credError" class="field-error">{{ credError }}</p>
                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <button type="button" class="btn-secondary btn-sm" :disabled="rotating" @click="generatePassword">
                            <component :is="rotating ? Loader2 : (account.has_password ? RefreshCw : KeyRound)" class="size-3.5" :class="rotating ? 'animate-spin' : ''" />
                            {{ account.has_password ? t('Regenerate password') : t('Generate password') }}
                        </button>
                        <RouterLink :to="{ name: 'api' }" class="text-sm text-accent">{{ t('API guide') }} <ArrowRight class="inline size-3.5" /></RouterLink>
                    </div>
                    <p v-if="account.has_password" class="mt-2 flex items-start gap-1.5 text-xs text-slate-500">
                        <ShieldAlert class="mt-0.5 size-3.5 shrink-0" /> {{ t('Regenerating replaces the current password immediately.') }}
                    </p>
                </div>

                <!-- Recent sessions -->
                <div class="card p-5">
                    <div class="mb-3 flex items-center justify-between">
                        <h2 class="term-title"><span>▸</span> {{ t('Recent sessions') }}</h2>
                        <RouterLink :to="{ name: 'sessions' }" class="text-xs text-accent">{{ t('All') }}</RouterLink>
                    </div>
                    <ul v-if="sessions.length" class="divide-y divide-line text-sm">
                        <li v-for="s in sessions" :key="s.id" class="flex items-center justify-between gap-2 py-2">
                            <span class="truncate text-slate-800">{{ s.destination_host || DASH }}</span>
                            <span class="flex shrink-0 items-center gap-3">
                                <span class="num text-slate-500">{{ fmtBytes(s.total_bytes) }}</span>
                                <StatusBadge :value="s.status" :map="sessionMap" />
                            </span>
                        </li>
                    </ul>
                    <p v-else class="py-6 text-center text-sm text-slate-500">{{ t('No sessions yet. Send your first request from the') }} <RouterLink :to="{ name: 'api' }" class="text-accent">{{ t('API guide') }}</RouterLink>.</p>
                </div>
            </div>
        </template>

        <Modal v-if="showCred" :title="t('API password')" @close="showCred = false">
            <p class="mb-3 text-sm text-slate-600">{{ t('Copy this now — it is shown only once. Use it with your username for HTTP Basic auth on the fetch API.') }}</p>
            <dl class="space-y-2 text-sm">
                <div><dt class="label">{{ t('Username') }}</dt><dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900">{{ cred.username }} <CopyButton :text="cred.username" /></dd></div>
                <div><dt class="label">{{ t('Password') }}</dt><dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900 select-all">{{ cred.password }} <CopyButton :text="cred.password" /></dd></div>
            </dl>
            <template #footer><button type="button" class="btn-primary btn-sm" @click="showCred = false">{{ t('Done') }}</button></template>
        </Modal>
    </div>
</template>
