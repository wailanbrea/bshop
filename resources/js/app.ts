import { createApp } from 'vue';
import App from './App.vue';
import '../css/keylashop-theme.css';
import '../css/sales.css';
import '../css/baskets.css';

const publicAddress = location.pathname.match(/^\/s\/address\/([a-f0-9]{64})\/?$/);
const publicOrder = location.pathname.match(/^\/s\/([a-f0-9]{64})\/?$/);
if (publicAddress) {
    import('./components/PublicAddressForm.vue').then(({ default: PublicAddressForm }) => createApp(PublicAddressForm, { token: publicAddress[1] }).mount('#app'));
} else if (publicOrder) {
    import('./components/PublicOrderRequest.vue').then(({ default: PublicOrderRequest }) => createApp(PublicOrderRequest, { token: publicOrder[1] }).mount('#app'));
} else {
    createApp(App).mount('#app');
    if (window.isSecureContext && 'serviceWorker' in navigator) {
        navigator.serviceWorker.register('/pwa-worker.js', { scope: '/' }).catch(() => {
            // A failed registration must not interrupt normal online operation.
        });
    }
}
