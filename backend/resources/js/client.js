import { createApp } from 'vue';
import ClientApp from './ClientApp.vue';
import { router } from './client/router';

createApp(ClientApp).use(router).mount('#app');
