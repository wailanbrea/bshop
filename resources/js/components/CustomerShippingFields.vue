<script setup lang="ts">
import type { ShippingAddress, SalesCustomer } from '../sales';
import { looksLikeFullAddress, parseAddressText, readClipboardText } from '../lib/parseAddress';

const address = defineModel<ShippingAddress>('address', { required: true });
const contact = defineModel<SalesCustomer['preferred_contact']>('contact', { required: true });

const fields = [
    ['line1', 'Calle y número', 'address-line1'],
    ['line2', 'Apartamento o unidad', 'address-line2'],
    ['city', 'Ciudad', 'address-level2'],
    ['state', 'Estado o provincia', 'address-level1'],
    ['postal_code', 'Código postal', 'postal-code'],
    ['country', 'País', 'country-name'],
] as const;

function applyParsedAddress(raw: string) {
    const parsed = parseAddressText(raw);
    address.value = {
        ...address.value,
        ...(parsed.line1 ? { line1: parsed.line1 } : {}),
        ...(parsed.line2 ? { line2: parsed.line2 } : {}),
        ...(parsed.city ? { city: parsed.city } : {}),
        ...(parsed.state ? { state: parsed.state } : {}),
        ...(parsed.postal_code ? { postal_code: parsed.postal_code } : {}),
        ...(parsed.country ? { country: parsed.country } : {}),
    };
}

async function pasteFullAddress() {
    const text = await readClipboardText();
    if (!text) return;
    applyParsedAddress(text);
}

function onFieldPaste(key: string, event: ClipboardEvent) {
    if (key !== 'line1') return;
    const text = event.clipboardData?.getData('text') || '';
    if (looksLikeFullAddress(text)) {
        event.preventDefault();
        applyParsedAddress(text);
    }
}
</script>

<template>
    <label>Canal de contacto preferido
        <select v-model="contact">
            <option :value="null">Sin preferencia</option>
            <option value="whatsapp">WhatsApp</option>
            <option value="email">Correo</option>
            <option value="sms">SMS</option>
        </select>
    </label>
    <div class="shipping-paste-bar">
        <span>Dirección de envío</span>
        <button type="button" class="text-button" @click="pasteFullAddress">📋 Pegar dirección completa</button>
    </div>
    <label v-for="[key, label, autocomplete] in fields" :key="key">{{ label }}
        <input
            :value="address[key] ?? ''"
            maxlength="120"
            :autocomplete="autocomplete"
            @paste="onFieldPaste(key, $event)"
            @input="address = { ...address, [key]: ($event.target as HTMLInputElement).value }"
        >
    </label>
</template>

<style scoped>
.shipping-paste-bar { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-top: 6px; font-size: 13px; font-weight: 600; color: #4a3d66; }
</style>
