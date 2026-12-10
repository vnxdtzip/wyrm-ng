<script setup>
import { ref, reactive } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { KeyRound, ShieldAlert, Loader2, ArrowRight } from 'lucide-vue-next';
import CopyButton from '@/components/CopyButton.vue';
import { api, ClientApiError } from '../lib/clientApi';
import { signIn } from '../lib/clientAuth';
import { t } from '../lib/i18n';
import LangToggle from '../components/LangToggle.vue';

const router = useRouter();

const errors = reactive({});
const submitting = ref(false);

// After a successful registration we hold the one-time UUID here.
const created = ref(null);
const savedConfirmed = ref(false);
const continuing = ref(false);

async function submit() {
    Object.keys(errors).forEach((k) => delete errors[k]);
    submitting.value = true;
    try {
        const res = await api('/register', { method: 'POST', auth: false });
        created.value = res.data;
    } catch (e) {
        errors.form = e instanceof ClientApiError ? e.message : String(e);
    } finally {
        submitting.value = false;
    }
}

async function continueToApp() {
    continuing.value = true;
    try {
        await signIn(created.value.uuid);
        router.push({ name: 'dashboard' });
    } catch (e) {
        errors.form = e.message;
        continuing.value = false;
    }
}
</script>

<template>
    <div class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
        <div class="mb-6 flex items-center justify-between">
            <RouterLink :to="{ name: 'landing' }" class="text-accent"><span class="text-xl font-bold tracking-widest">WYRM<span class="text-slate-500">-NG</span></span></RouterLink>
            <LangToggle />
        </div>

        <!-- Step 2: the one-time key -->
        <div v-if="created" class="card p-6">
            <h1 class="term-title mb-4"><span>▸</span> {{ t('Your access key') }}</h1>
            <div class="rounded-md border border-brand-100 bg-accent-dim/40 p-4">
                <div class="mb-2 flex items-center gap-2 text-accent-strong"><KeyRound class="size-4" /> <span class="text-sm font-semibold">{{ t('Save this key now') }}</span></div>
                <code class="block break-all rounded border border-line-strong bg-black px-3 py-2 text-sm text-slate-900 select-all">{{ created.uuid }}</code>
                <div class="mt-3"><CopyButton :text="created.uuid" :label="t('Copy key')" /></div>
            </div>
            <div class="mt-4 flex items-start gap-2 text-sm text-slate-600">
                <ShieldAlert class="mt-0.5 size-4 shrink-0 text-st-offline" />
                <p>{{ t('This key is the') }} <strong class="text-slate-900">{{ t('only') }}</strong> {{ t('way to sign in. We store only a hash of it, so if you lose it we cannot recover it or your account. Keep it in a password manager.') }}</p>
            </div>
            <label class="mt-4 flex items-center gap-2 text-sm text-slate-700">
                <input v-model="savedConfirmed" type="checkbox" class="size-4 accent-[var(--color-accent)]" />
                {{ t('I have saved my access key somewhere safe.') }}
            </label>
            <p class="mt-2 text-xs text-slate-500">{{ t('Reference:') }} <span class="font-mono text-slate-700">{{ created.public_ref }}</span></p>
            <p v-if="errors.form" class="field-error">{{ errors.form }}</p>
            <button type="button" class="btn-primary mt-5 w-full" :disabled="!savedConfirmed || continuing" @click="continueToApp">
                <Loader2 v-if="continuing" class="size-4 animate-spin" /> {{ t('Continue to dashboard') }} <ArrowRight v-if="!continuing" class="size-4" />
            </button>
        </div>

        <!-- Step 1: mint a key -->
        <div v-else class="card p-6">
            <h1 class="term-title mb-1"><span>▸</span> {{ t('New account') }}</h1>
            <p class="mb-5 text-sm text-slate-500">{{ t('No name, no email, no payment. We generate one access key — that key is the whole account. Save it: it is shown once and cannot be recovered.') }}</p>

            <p v-if="errors.form" class="field-error">{{ errors.form }}</p>
            <button type="button" class="btn-primary w-full" :disabled="submitting" @click="submit">
                <Loader2 v-if="submitting" class="size-4 animate-spin" /> {{ t('Generate access key') }}
            </button>
            <p class="mt-4 text-center text-sm text-slate-500">{{ t('Already have a key?') }} <RouterLink :to="{ name: 'login' }" class="text-accent">{{ t('Sign in') }}</RouterLink></p>
        </div>
    </div>
</template>
