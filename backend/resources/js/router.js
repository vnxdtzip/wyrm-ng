import { createRouter, createWebHistory } from 'vue-router';
import { auth, canWrite, loadUser } from './lib/auth';
import { onUnauthorized } from './lib/api';
import { UPCOMING_MODULES } from './lib/modules';
import AppShell from './components/AppShell.vue';
import LoginPage from './pages/LoginPage.vue';

const routes = [
    { path: '/login', name: 'login', component: LoginPage, meta: { public: true, title: 'Sign in' } },
    {
        path: '/',
        component: AppShell,
        children: [
            { path: '', name: 'dashboard', component: () => import('./pages/DashboardPage.vue'), meta: { title: 'Dashboard' } },
            { path: 'devices', name: 'devices', component: () => import('./pages/DevicesPage.vue'), meta: { title: 'Devices' } },
            {
                path: 'devices/:id(\\d+)',
                name: 'device',
                component: () => import('./pages/DeviceDetailPage.vue'),
                props: true,
                meta: { title: 'Device' },
            },
            { path: 'map', name: 'map', component: () => import('./pages/MapPage.vue'), meta: { title: 'Map' } },
            { path: 'clients', name: 'clients', component: () => import('./pages/ClientsPage.vue'), meta: { title: 'Clients' } },
            { path: 'proxy-accounts', name: 'proxy-accounts', component: () => import('./pages/ProxyAccountsPage.vue'), meta: { title: 'Proxy accounts' } },
            {
                path: 'proxy-accounts/new',
                name: 'proxy-account-new',
                component: () => import('./pages/ProxyAccountFormPage.vue'),
                meta: { title: 'Generate proxy account', write: true },
            },
            {
                path: 'proxy-accounts/:id(\\d+)',
                name: 'proxy-account',
                component: () => import('./pages/ProxyAccountDetailPage.vue'),
                props: true,
                meta: { title: 'Proxy account' },
            },
            {
                path: 'proxy-accounts/:id(\\d+)/edit',
                name: 'proxy-account-edit',
                component: () => import('./pages/ProxyAccountFormPage.vue'),
                props: true,
                meta: { title: 'Edit proxy account', write: true },
            },
            { path: 'sessions', name: 'sessions', component: () => import('./pages/SessionsPage.vue'), meta: { title: 'Sessions' } },
            { path: 'usage', name: 'usage', component: () => import('./pages/TrafficUsagePage.vue'), meta: { title: 'Traffic usage' } },
            {
                path: 'coming-soon/:module',
                name: 'soon',
                component: () => import('./pages/ComingSoonPage.vue'),
                props: true,
                meta: { title: 'Coming soon' },
            },
        ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({
    history: createWebHistory('/admin/'),
    routes,
    scrollBehavior: () => ({ top: 0 }),
});

router.beforeEach(async (to) => {
    if (!auth.checked) await loadUser();
    if (!to.meta.public && !auth.user) {
        return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : {} };
    }
    if (to.name === 'login' && auth.user) return { name: 'dashboard' };
    if (to.meta.write && !canWrite()) return { name: 'dashboard' };
    return true;
});

router.afterEach((to) => {
    const title = to.name === 'soon' ? UPCOMING_MODULES[to.params.module]?.title : to.meta.title;
    document.title = `${title ? `${title} · ` : ''}Wyrm-ng`;
});

// Session expired or user deactivated: back to the login screen.
onUnauthorized(() => {
    auth.user = null;
    if (router.currentRoute.value.name !== 'login') {
        router.push({ name: 'login', query: { redirect: router.currentRoute.value.fullPath } });
    }
});
