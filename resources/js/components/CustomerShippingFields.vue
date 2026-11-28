<script setup lang="ts">
import type { ShippingAddress, SalesCustomer } from '../sales';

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
    <label v-for="[key, label, autocomplete] in fields" :key="key">{{ label }}
        <input :value="address[key] ?? ''" maxlength="120" :autocomplete="autocomplete"
            @input="address = { ...address, [key]: ($event.target as HTMLInputElement).value }">
    </label>
</template>
