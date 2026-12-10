<script setup>
import { ref, watch, computed } from 'vue';
import { Plus, Search, Trash2, Users, KeyRound, ShieldAlert } from 'lucide-vue-next';
import { api } from '@/lib/api';
import { canWrite } from '@/lib/auth';
import { debounce, usePolling } from '@/lib/live';
import { date, number } from '@/lib/format';
import { CLIENT_STATUS } from '@/lib/status';
import { toast, toastError } from '@/lib/toast';
import StatusBadge from '@/components/StatusBadge.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';
import Modal from '@/components/Modal.vue';
import CopyButton from '@/components/CopyButton.vue';

const items = ref([]);
const meta = ref(null);
const page = ref(1);
const search = ref('');
const query = ref('');

const { loading, refresh } = usePolling(async () => {
    const r = await api('/clients', { query: { q: query.value, page: page.value, per_page: 25 } });
    items.value = r.data;
    meta.value = r.meta;
}, 15000);

watch(
    search,
    debounce((v) => {
        query.value = v.trim();
        page.value = 1;
        refresh();
    }, 300),
);

const label = (c) => c.public_ref || c.name || `#${c.id}`;
const gb = (b) => (b ? `${Math.round(b / 1073741824)} GB` : '—');
const modeLabel = (m) => (m === 'FIXED' ? 'fixed IP' : 'rotating');

// Approving a request = allocating a proxy, pre-filled from the request.
function approveQuery(c) {
    const r = c.pending_request;
    const q = { cliente: c.id, modo: (r?.exit_mode ?? c.exit_mode) === 'FIXED' ? 'FIXED' : 'RANDOM_POOL' };
    if (r?.gb) q.gb = r.gb;
    return q;
}
const allocateQuery = (c) => ({ cliente: c.id, modo: c.exit_mode === 'FIXED' ? 'FIXED' : 'RANDOM_POOL' });

// ---- Provision a new (UUID-only) client ------------------------------------
const provisioning = ref(false);
const provKey = ref(null);
const provBusy = ref(false);

function openProvision() {
    provKey.value = null;
    provisioning.value = true;
}
async function provision() {
    provBusy.value = true;
    try {
        const r = await api('/clients/provision', { method: 'POST' });
        provKey.value = r.data;
        refresh();
    } catch (e) {
        toastError(e);
    } finally {
        provBusy.value = false;
    }
}

// ---- Deny a pending proxy request ------------------------------------------
const denying = ref(null); // the client whose request we're denying
const denyReason = ref('');
const denyBusy = ref(false);

function openDeny(c) {
    denying.value = c;
    denyReason.value = '';
}
async function denyRequest() {
    denyBusy.value = true;
    try {
        await api(`/proxy-requests/${denying.value.pending_request.id}/deny`, { method: 'POST', body: { reason: denyReason.value.trim() || null } });
        toast.success('Request declined.');
        denying.value = null;
        refresh();
    } catch (e) {
        toastError(e);
    } finally {
        denyBusy.value = false;
    }
}

// ---- Edit an existing client -----------------------------------------------
const editing = ref(null);
const form = ref({});
const errors = ref({});
const saving = ref(false);
const confirmDelete = ref(false);

const isSelfService = computed(() => editing.value && editing.value.self_registered);

function open(client) {
    errors.value = {};
    confirmDelete.value = false;
    editing.value = client;
    form.value = {
        name: client.name ?? '',
        email: client.email ?? '',
        document: client.document ?? '',
        phone: client.phone ?? '',
        status: client.status ?? 'ACTIVE',
        notes: client.notes ?? '',
    };
}

function payload() {
    // Self-service clients carry no personal data — only status/notes are editable.
    if (isSelfService.value) {
        return { status: form.value.status, notes: form.value.notes?.trim() || null };
    }
    const body = {};
    for (const [key, value] of Object.entries(form.value)) body[key] = typeof value === 'string' && value.trim() === '' ? null : value;
    return body;
}

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        await api(`/clients/${editing.value.id}`, { method: 'PATCH', body: payload() });
        toast.success('Client updated.');
        editing.value = null;
        refresh();
    } catch (e) {
        errors.value = e.errors ?? {};
        toastError(e);
    } finally {
        saving.value = false;
    }
}

async function remove() {
    saving.value = true;
    try {
        await api(`/clients/${editing.value.id}`, { method: 'DELETE' });
        toast.success('Client deleted.');
        editing.value = null;
        refresh();
    } catch (e) {
        toastError(e, 'Could not delete the client.');
    } finally {
        saving.value = false;
    }
}

const err = (field) => errors.value[field]?.[0];
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full sm:w-72">
                <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                <input v-model="search" class="input pl-9" type="search" placeholder="Search reference or notes" aria-label="Search" />
            </div>
            <button v-if="canWrite()" class="btn-primary ml-auto" @click="openProvision"><Plus class="size-4" /> New client</button>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Plan</th>
                            <th class="text-right">Proxy accounts</th>
                            <th class="text-right">Active</th>
                            <th>Since</th>
                            <th>Status</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in items" :key="c.id" :class="canWrite() ? 'clickable' : ''" @click="canWrite() && open(c)">
                            <td class="font-medium text-slate-900">
                                <span class="font-mono">{{ label(c) }}</span>
                                <span v-if="c.self_registered" class="ml-2 rounded border border-line px-1.5 py-0.5 text-[10px] tracking-wide text-slate-500 uppercase">self-service</span>
                            </td>
                            <td class="text-slate-600">
                                <template v-if="c.pending_request">
                                    <span class="inline-flex items-center gap-1.5">
                                        <span class="size-1.5 rounded-full bg-st-provisioning"></span>
                                        <span class="text-slate-900">{{ c.pending_request.gb }} GB · {{ modeLabel(c.pending_request.exit_mode) }}</span>
                                        <span class="rounded border border-line px-1.5 py-0.5 text-[10px] tracking-wide text-st-provisioning uppercase">requested</span>
                                    </span>
                                </template>
                                <template v-else-if="c.desired_bytes || c.exit_mode">{{ gb(c.desired_bytes) }}<span v-if="c.exit_mode" class="text-slate-500"> · {{ modeLabel(c.exit_mode) }}</span></template>
                                <template v-else>—</template>
                            </td>
                            <td class="num text-right">{{ number(c.proxy_accounts_count) }}</td>
                            <td class="num text-right">{{ number(c.active_proxy_accounts_count) }}</td>
                            <td>{{ date(c.created_at) }}</td>
                            <td><StatusBadge :value="c.status" :map="CLIENT_STATUS" /></td>
                            <td class="text-right whitespace-nowrap">
                                <template v-if="canWrite() && c.pending_request">
                                    <RouterLink :to="{ name: 'proxy-account-new', query: approveQuery(c) }" class="text-sm text-brand-600 hover:underline" @click.stop>Approve</RouterLink>
                                    <button type="button" class="ml-3 text-sm text-red-600 hover:underline" @click.stop="openDeny(c)">Deny</button>
                                </template>
                                <template v-else>
                                    <RouterLink v-if="canWrite() && !c.active_proxy_accounts_count" :to="{ name: 'proxy-account-new', query: allocateQuery(c) }" class="text-sm text-brand-600 hover:underline" @click.stop>Allocate</RouterLink>
                                    <RouterLink :to="{ name: 'proxy-accounts', query: { client_id: c.id } }" class="ml-3 text-sm text-slate-500 hover:underline" @click.stop>Accounts</RouterLink>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-if="!loading && !items.length"
                :icon="Users"
                :title="query ? 'No clients found' : 'No clients yet'"
                :text="query ? '' : 'Clients self-register on the portal, or provision one here to hand over an access key.'"
            />
            <Pagination :meta="meta" @page="(p) => ((page = p), refresh())" />
        </div>

        <!-- Provision (UUID-only) -->
        <Modal v-if="provisioning" title="New client" width="max-w-lg" @close="provisioning = false">
            <div v-if="provKey">
                <p class="mb-3 text-sm text-slate-600">Give this access key to the customer. It is shown only once and stored only as a hash — it cannot be recovered.</p>
                <code class="block break-all rounded border border-line-strong bg-black px-3 py-2 text-sm text-slate-900 select-all">{{ provKey.uuid }}</code>
                <div class="mt-3 flex items-center gap-2"><CopyButton :text="provKey.uuid" label="Copy key" /> <span class="font-mono text-xs text-slate-500">{{ provKey.client.public_ref }}</span></div>
                <p class="mt-3 flex items-start gap-1.5 text-xs text-slate-500"><ShieldAlert class="mt-0.5 size-3.5 shrink-0 text-st-offline" /> The customer signs in with this key at <span class="font-mono">/app/login</span>.</p>
            </div>
            <div v-else class="space-y-3">
                <p class="text-sm text-slate-500">Mints an access key for a client with no personal data and no plan. Hand the key to the customer; they sign in and request a proxy, which you approve here.</p>
            </div>
            <template #footer>
                <button v-if="provKey" class="btn-primary" @click="provisioning = false">Done</button>
                <template v-else>
                    <button class="btn-secondary" @click="provisioning = false">Cancel</button>
                    <button class="btn-primary" type="button" :disabled="provBusy" @click="provision"><KeyRound class="size-4" /> Generate key</button>
                </template>
            </template>
        </Modal>

        <!-- Deny a pending proxy request -->
        <Modal v-if="denying" title="Decline proxy request" width="max-w-md" @close="denying = null">
            <p class="text-sm text-slate-600">
                Decline <span class="font-mono text-slate-900">{{ label(denying) }}</span>'s request for
                <span class="text-slate-900">{{ denying.pending_request.gb }} GB · {{ modeLabel(denying.pending_request.exit_mode) }}</span>?
            </p>
            <div class="mt-3">
                <label class="label" for="deny-reason">Reason (optional, shown to the client)</label>
                <textarea id="deny-reason" v-model="denyReason" class="input" rows="3" maxlength="500" />
            </div>
            <template #footer>
                <button class="btn-secondary" @click="denying = null">Cancel</button>
                <button class="btn-danger" type="button" :disabled="denyBusy" @click="denyRequest">Decline request</button>
            </template>
        </Modal>

        <!-- Edit -->
        <Modal v-if="editing" :title="label(editing)" width="max-w-xl" @close="editing = null">
            <!-- Self-service: no personal fields -->
            <form v-if="isSelfService" id="client-form" class="space-y-4" @submit.prevent="save">
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="label">Reference</dt><dd class="font-mono text-slate-900">{{ editing.public_ref }}</dd></div>
                    <div><dt class="label">Requested plan</dt><dd class="text-slate-900">{{ gb(editing.desired_bytes) }}<span v-if="editing.exit_mode"> · {{ editing.exit_mode === 'FIXED' ? 'fixed IP' : 'rotating' }}</span></dd></div>
                </dl>
                <div>
                    <label class="label" for="c-status">Status</label>
                    <select id="c-status" v-model="form.status" class="input">
                        <option value="PENDING">Pending</option>
                        <option value="ACTIVE">Active</option>
                        <option value="INACTIVE">Inactive</option>
                    </select>
                </div>
                <div>
                    <label class="label" for="c-notes">Operator notes</label>
                    <textarea id="c-notes" v-model="form.notes" class="input" rows="3" />
                </div>
            </form>

            <!-- Legacy client with personal data -->
            <form v-else id="client-form" class="grid grid-cols-1 gap-4 sm:grid-cols-2" @submit.prevent="save">
                <div class="sm:col-span-2">
                    <label class="label" for="c-name">Name or company name</label>
                    <input id="c-name" v-model="form.name" class="input" maxlength="255" />
                    <p v-if="err('name')" class="field-error">{{ err('name') }}</p>
                </div>
                <div><label class="label" for="c-email">Email</label><input id="c-email" v-model="form.email" class="input" type="email" maxlength="255" /><p v-if="err('email')" class="field-error">{{ err('email') }}</p></div>
                <div><label class="label" for="c-phone">Phone</label><input id="c-phone" v-model="form.phone" class="input" maxlength="32" /></div>
                <div><label class="label" for="c-doc">CPF / CNPJ</label><input id="c-doc" v-model="form.document" class="input" maxlength="32" /></div>
                <div>
                    <label class="label" for="c-status2">Status</label>
                    <select id="c-status2" v-model="form.status" class="input"><option value="ACTIVE">Active</option><option value="INACTIVE">Inactive</option></select>
                </div>
                <div class="sm:col-span-2"><label class="label" for="c-notes2">Notes</label><textarea id="c-notes2" v-model="form.notes" class="input" rows="3" /></div>
            </form>

            <div v-if="confirmDelete" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                Delete this client? Only possible after revoking their proxy accounts.
                <div class="mt-2 flex gap-2">
                    <button class="btn-danger btn-sm" :disabled="saving" @click="remove">Delete</button>
                    <button class="btn-secondary btn-sm" @click="confirmDelete = false">Back</button>
                </div>
            </div>

            <template #footer>
                <button v-if="!confirmDelete" class="btn-ghost mr-auto text-red-600 hover:bg-red-50" @click="confirmDelete = true"><Trash2 class="size-4" /> Delete</button>
                <RouterLink v-if="!editing.active_proxy_accounts_count" class="btn-secondary" :to="{ name: 'proxy-account-new', query: allocateQuery(editing) }">Allocate proxy</RouterLink>
                <button class="btn-secondary" @click="editing = null">Cancel</button>
                <button class="btn-primary" form="client-form" type="submit" :disabled="saving">Save</button>
            </template>
        </Modal>
    </div>
</template>
