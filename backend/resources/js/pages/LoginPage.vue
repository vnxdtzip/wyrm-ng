<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { LogIn } from 'lucide-vue-next';
import { login } from '@/lib/auth';

const router = useRouter();
const route = useRoute();
const email = ref('');
const password = ref('');
const error = ref('');
const busy = ref(false);

// ANSI-shadow "WYRM" wordmark.
const banner = [
    '██╗    ██╗██╗   ██╗██████╗ ███╗   ███╗',
    '██║    ██║╚██╗ ██╔╝██╔══██╗████╗ ████║',
    '██║ █╗ ██║ ╚████╔╝ ██████╔╝██╔████╔██║',
    '██║███╗██║  ╚██╔╝  ██╔══██╗██║╚██╔╝██║',
    '╚███╔███╔╝   ██║   ██║  ██║██║ ╚═╝ ██║',
    ' ╚══╝╚══╝    ╚═╝   ╚═╝  ╚═╝╚═╝     ╚═╝',
].join('\n');

async function submit() {
    error.value = '';
    busy.value = true;
    try {
        await login(email.value.trim(), password.value);
        const redirect = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/';
        router.replace(redirect);
    } catch (e) {
        if (e.status === 429) error.value = 'Too many attempts. Wait a minute and try again.';
        else if (e.status === 422) error.value = 'Incorrect email or password.';
        else error.value = e.message || 'Could not sign in.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="flex min-h-full items-center justify-center px-4 py-12">
        <div class="w-full max-w-md">
            <div class="mb-8 flex flex-col items-center gap-4 text-center">
                <pre class="figlet text-[9px] leading-none sm:text-[11px]">{{ banner }}</pre>
                <div>
                    <h1 class="text-lg font-semibold tracking-widest text-slate-900">WYRM-NG</h1>
                    <p class="text-sm text-slate-500">
                        // admin panel <span class="ml-0.5 animate-pulse text-accent">█</span>
                    </p>
                </div>
            </div>

            <form class="card space-y-4 p-6" @submit.prevent="submit">
                <div>
                    <label class="label" for="email">E-mail</label>
                    <input id="email" v-model="email" class="input" type="email" autocomplete="username" required autofocus />
                </div>
                <div>
                    <label class="label" for="password">Senha</label>
                    <input id="password" v-model="password" class="input" type="password" autocomplete="current-password" required />
                </div>
                <p v-if="error" class="rounded-md border border-red-600/40 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</p>
                <button class="btn-primary w-full" type="submit" :disabled="busy">
                    <LogIn class="size-4" />
                    {{ busy ? 'Signing in…' : 'Sign in' }}
                </button>
            </form>
        </div>
    </div>
</template>
