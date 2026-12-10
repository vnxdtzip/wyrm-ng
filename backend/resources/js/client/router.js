import { createRouter, createWebHistory } from 'vue-router';
import { clientAuth, loadMe } from './lib/clientAuth';
import { onUnauthorized } from './lib/clientApi';
import ClientShell from './components/ClientShell.vue';

const routes = [
    { path: '/', name: 'landing', component: () => import('./pages/LandingPage.vue'), meta: { title: null } },
    { path: '/terms', name: 'terms', component: () => import('./pages/TermsPage.vue'), meta: { title: 'Terms of Use' } },
    { path: '/privacy', name: 'privacy', component: () => import('./pages/PrivacyPage.vue'), meta: { title: 'Privacy Policy' } },
    { path: '/app/register', name: 'register', component: () => import('./pages/RegisterPage.vue'), meta: { title: 'Create account', guest: true } },
    { path: '/app/login', name: 'login', component: () => import('./pages/LoginPage.vue'), meta: { title: 'Sign in', guest: true } },
    {
        path: '/app',
        component: ClientShell,
        meta: { requiresAuth: true },
        children: [
            { path: '', name: 'dashboard', component: () => import('./pages/DashboardPage.vue'), meta: { title: 'Dashboard' } },
            { path: 'sessions', name: 'sessions', component: () => import('./pages/SessionsPage.vue'), meta: { title: 'Sessions' } },
            { path: 'usage', name: 'usage', component: () => import('./pages/UsagePage.vue'), meta: { title: 'Traffic' } },
            { path: 'api', name: 'api', component: () => import('./pages/ApiGuidePage.vue'), meta: { title: 'API guide' } },
        ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({
    history: createWebHistory('/'),
    routes,
    scrollBehavior: (to) => (to.hash ? { el: to.hash, behavior: 'smooth' } : { top: 0 }),
});

router.beforeEach(async (to) => {
    if (!clientAuth.checked) await loadMe();
    const authed = !!clientAuth.uuid && !!clientAuth.me;
    if (to.meta.requiresAuth && !authed) {
        return { name: 'login', query: to.fullPath !== '/app' ? { redirect: to.fullPath } : {} };
    }
    if (to.meta.guest && authed) return { name: 'dashboard' };
    return true;
});

router.afterEach((to) => {
    document.title = `${to.meta.title ? `${to.meta.title} · ` : ''}Wyrm-ng`;
});

onUnauthorized(() => {
    if (router.currentRoute.value.meta.requiresAuth) {
        router.push({ name: 'login' });
    }
});
