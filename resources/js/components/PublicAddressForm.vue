<script setup lang="ts">
import { onMounted, ref } from 'vue';
import axios from 'axios';
import { api, errorMessage } from '../api';
import { extractCleanPhone, looksLikeFullAddress, parseAddressText, pasteCleanPhone, readClipboardText } from '../lib/parseAddress';

const props = defineProps<{ token: string }>();

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const storeName = ref('KeylaShop');
const customerName = ref('');
const savedAddress = ref('');
const done = ref(false);

const form = ref({
    line1: '',
    line2: '',
    city: '',
    state: '',
    postal_code: '',
    country: 'US',
    phone: '',
    email: '',
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const data = (await api.get(`/address-requests/${props.token}`)).data.data;
        storeName.value = data.store_name || 'KeylaShop';
        customerName.value = data.customer_name || '';
        if (data.address) {
            form.value = {
                line1: data.address.line1 || '',
                line2: data.address.line2 || '',
                city: data.address.city || '',
                state: data.address.state || '',
                postal_code: data.address.postal_code || '',
                country: data.address.country || 'US',
                phone: data.address.phone || '',
                email: data.address.email || '',
            };
        }
    } catch (e) {
        error.value = axios.isAxiosError(e) && e.response?.status === 404
            ? 'Este enlace ya venció o no es válido. Solicita uno nuevo a la tienda.'
            : errorMessage(e);
    } finally {
        loading.value = false;
    }
}

function applyParsedPublic(raw: string) {
    const p = parseAddressText(raw);
    if (p.line1) form.value.line1 = p.line1;
    if (p.line2) form.value.line2 = p.line2;
    if (p.city) form.value.city = p.city;
    if (p.state) form.value.state = p.state;
    if (p.postal_code) form.value.postal_code = p.postal_code;
    if (p.country) form.value.country = p.country;
    if (p.phone && !form.value.phone) form.value.phone = p.phone;
    if (p.email && !form.value.email) form.value.email = p.email;
}

async function pastePublicAddress() {
    const text = await readClipboardText();
    if (!text) return;
    applyParsedPublic(text);
}

async function pastePublicPhone() {
    const cleaned = await pasteCleanPhone('+1');
    if (cleaned) form.value.phone = cleaned;
}

function onPublicPhonePaste(event: ClipboardEvent) {
    const raw = event.clipboardData?.getData('text') || '';
    if (!raw.trim()) return;
    const cleaned = extractCleanPhone(raw, '+1');
    if (cleaned && cleaned !== raw.trim()) {
        event.preventDefault();
        form.value.phone = cleaned;
    }
}

function onPublicLine1Paste(event: ClipboardEvent) {
    const text = event.clipboardData?.getData('text') || '';
    if (looksLikeFullAddress(text)) {
        event.preventDefault();
        applyParsedPublic(text);
    }
}

async function submit() {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = (await api.post(`/address-requests/${props.token}`, form.value)).data.data;
        savedAddress.value = res.address || `${form.value.line1}, ${form.value.city}, ${form.value.state} ${form.value.postal_code}`;
        done.value = true;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

onMounted(load);
</script>

<template>
    <main class="pub-addr-shell">
        <section class="panel pub-addr-card">
            <header class="pub-addr-head">
                <span class="eyebrow">{{ storeName }} · Dirección de envío</span>
                <h1>{{ done ? '¡Dirección guardada!' : 'Confirma tu dirección de envío' }}</h1>
                <p v-if="customerName && !done" class="muted">Hola <strong>{{ customerName }}</strong>, completa o verifica tus datos para preparar tu paquete.</p>
            </header>

            <p v-if="loading" class="muted" role="status">Cargando formulario…</p>
            <p v-else-if="error && !customerName" class="notice error" role="alert">{{ error }}</p>

            <div v-else-if="done" class="pub-addr-done">
                <p class="notice success">Tu dirección fue actualizada automáticamente en {{ storeName }}.</p>
                <p class="pub-addr-summary"><strong>{{ customerName }}</strong><br />{{ savedAddress }}</p>
                <p class="muted">Ya puedes cerrar esta ventana y volver a WhatsApp.</p>
            </div>

            <form v-else class="pub-addr-form" @submit.prevent="submit">
                <p v-if="error" class="notice error" role="alert">{{ error }}</p>
                <button type="button" class="button secondary full" @click="pastePublicAddress">📋 Pegar mi dirección completa</button>
                <label>
                    Calle y número (Street 1) *
                    <input v-model="form.line1" required maxlength="120" autocomplete="address-line1" placeholder="Ej. 1124 Warren St" @paste="onPublicLine1Paste" />
                </label>
                <label>
                    Apartamento, suite o unidad (opcional)
                    <input v-model="form.line2" maxlength="120" autocomplete="address-line2" placeholder="Ej. Apt 2B" />
                </label>
                <div class="pub-addr-row">
                    <label>
                        Ciudad *
                        <input v-model="form.city" required maxlength="120" autocomplete="address-level2" placeholder="Ej. Bronx" />
                    </label>
                    <label>
                        Estado *
                        <input v-model="form.state" required maxlength="60" autocomplete="address-level1" placeholder="Ej. NY, NJ, FL" />
                    </label>
                </div>
                <div class="pub-addr-row">
                    <label>
                        Código postal (ZIP) *
                        <input v-model="form.postal_code" required maxlength="30" autocomplete="postal-code" placeholder="Ej. 10457" />
                    </label>
                    <label>
                        País *
                        <input v-model="form.country" required maxlength="10" autocomplete="country" placeholder="US" />
                    </label>
                </div>
                <div class="pub-addr-row">
                    <label>
                        Teléfono (opcional)
                        <div class="pub-phone-row">
                            <input v-model="form.phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+1..." @paste="onPublicPhonePaste" />
                            <button type="button" class="pub-paste-mini" @click="pastePublicPhone">📋 Pegar</button>
                        </div>
                    </label>
                    <label>
                        Correo electrónico (opcional)
                        <input v-model="form.email" type="email" maxlength="190" autocomplete="email" placeholder="tu@correo.com" />
                    </label>
                </div>
                <button type="submit" class="button primary full" :disabled="busy">
                    {{ busy ? 'Guardando dirección…' : 'Guardar mi dirección' }}
                </button>
            </form>
        </section>
    </main>
</template>

<style scoped>
.pub-addr-shell { min-height: 100dvh; display: grid; place-items: center; padding: 20px 14px; background: #f6f4fb; }
.pub-addr-card { width: min(100%, 540px); display: grid; gap: 16px; padding: 24px; border-radius: 18px; background: #fff; border: 1px solid #e6dff5; }
.pub-addr-head { display: grid; gap: 6px; }
.pub-addr-head h1, .pub-addr-head p { margin: 0; }
.pub-addr-head h1 { font-size: 24px; color: #2f2544; }
.pub-addr-form { display: grid; gap: 12px; }
.pub-addr-form label { display: grid; gap: 5px; margin: 0; font-size: 13.5px; color: #463a61; }
.pub-addr-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.pub-phone-row { display: flex; gap: 6px; align-items: center; }
.pub-phone-row input { flex: 1; min-width: 0; }
.pub-paste-mini { padding: 8px 10px; border-radius: 10px; border: 1px solid #d7c7fb; background: #faf8ff; color: #4a2da8; font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; white-space: nowrap; flex-shrink: 0; }
.pub-addr-done { display: grid; gap: 12px; }
.pub-addr-summary { padding: 14px; border-radius: 12px; background: #faf8ff; border: 1px solid #e4dbf7; margin: 0; line-height: 1.5; }
@media (max-width: 520px) {
    .pub-addr-card { padding: 18px; }
    .pub-addr-row { grid-template-columns: minmax(0, 1fr); }
}
</style>
