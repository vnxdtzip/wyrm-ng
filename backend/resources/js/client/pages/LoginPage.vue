<script setup>
import { ref } from 'vue';
import { RouterLink, useRouter, useRoute } from 'vue-router';
import { KeyRound, Loader2 } from 'lucide-vue-next';
import { signIn } from '../lib/clientAuth';
import { t } from '../lib/i18n';
import LangToggle from '../components/LangToggle.vue';

const router = useRouter();
const route = useRoute();

const uuid = ref('');
const error = ref('');
const busy = ref(false);

async function submit() {
    error.value = '';
    busy.value = true;
    try {
        await signIn(uuid.value);
        const target = typeof route.query.redirect === 'string' ? route.query.redirect : null;
        router.push(target || { name: 'dashboard' });
    } catch (e) {
        error.value = e.status === 401 ? t('That access key is not valid.') : e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
        <div class="mb-6 flex items-center justify-between">
            <RouterLink :to="{ name: 'landing' }" class="text-accent"><span class="text-xl font-bold tracking-widest">WYRM<span class="text-slate-500">-NG</span></span></RouterLink>
            <LangToggle />
        </div>
        <div class="card p-6">
            <h1 class="term-title mb-1"><span>▸</span> {{ t('Sign in') }}</h1>
            <p class="mb-5 text-sm text-slate-500">{{ t('Paste the access key you saved when you created your account.') }}</p>
            <form @submit.prevent="submit" class="space-y-4">
                <div>
                    <label class="label">{{ t('Access key') }}</label>
                    <div class="relative">
                        <KeyRound class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-500" />
                        <input v-model="uuid" type="text" autocomplete="off" spellcheck="false" placeholder="xxxxxxxx-xxxx-…" class="input pl-9" />
                    </div>
                    <p v-if="error" class="field-error">{{ error }}</p>
                </div>
                <button type="submit" class="btn-primary w-full" :disabled="busy || !uuid.trim()">
                    <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ t('Sign in') }}
                </button>
            </form>
            <p class="mt-5 text-center text-sm text-slate-500">{{ t('No key yet?') }} <RouterLink :to="{ name: 'register' }" class="text-accent">{{ t('Create an account') }}</RouterLink></p>
        </div>
        <p class="mt-4 text-center text-xs text-slate-500">{{ t("Lost your key? It can't be recovered — you'll need a new account.") }}</p>
    </div>
</template>
