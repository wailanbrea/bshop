<script setup lang="ts">
import { ref } from 'vue';
import AppDialog from './AppDialog.vue';
import SalesCustomers from './SalesCustomers.vue';
import CustomerManagement from './CustomerManagement.vue';
import ProductBuyersModal from './ProductBuyersModal.vue';
import type { SalesCustomer, CustomerSummary } from '../sales';
import type { Business, Store } from '../types';
defineProps<{ business: Business; store?: Store; permissions: string[]; actorId: number }>();
const emit = defineEmits<{ openOrder: [number] }>();
const selected = ref<SalesCustomer | null>(null);
const refresh = ref(0);
const summary = ref<CustomerSummary|null>(null);
const buyersOpen = ref(false);
function selectCustomer(customer:SalesCustomer) { summary.value = null; selected.value = customer; }
function updateSummary(id:number, value:CustomerSummary|null) { if (selected.value?.id === id) summary.value = value; }
function changed(customer:SalesCustomer) { selectCustomer(customer); refresh.value++; }
</script>
<template>
    <div v-if="store" class="customers-page-wrap">
        <div v-if="permissions.includes('sales.view')" class="customers-top-bar">
            <button type="button" class="button secondary" @click="buyersOpen = true">
                Buscar clientes por producto
            </button>
        </div>
        <div class="customers-workspace">
            <SalesCustomers :root="`/business/stores/${store.id}`" :actor-id="actorId" :selected="selected" :refresh="refresh" :allow-archived="true" :manage="permissions.includes('customers.manage')" :can-summary="permissions.includes('sales.view')" :currency="business.default_currency" @select="selectCustomer" @summary="updateSummary" @open-order="emit('openOrder', $event)" />
            <AppDialog :open="!!selected" title="Ficha del cliente" drawer @close="selected = null">
            <CustomerManagement v-if="selected" :root="`/business/stores/${store.id}`" :actor-id="actorId" :customer="selected" :summary="summary" :can-summary="permissions.includes('sales.view')" :can-request-order="permissions.includes('sales.create') && permissions.includes('sales.view')" :currency="business.default_currency" :store-name="store.name" @open-order="emit('openOrder',$event)" :manage="permissions.includes('customers.manage')" @changed="changed" />
            </AppDialog>
        </div>
        <ProductBuyersModal
            :open="buyersOpen"
            :store-id="store.id"
            :currency="business.default_currency"
            :allow-open-order="permissions.includes('sales.view')"
            @close="buyersOpen = false"
            @open-order="emit('openOrder', $event)"
        />
    </div>
    <p v-else class="notice">No hay una sucursal autorizada para consultar clientes.</p>
</template>
<style scoped>
.customers-page-wrap { display: grid; gap: 14px; min-width: 0; }
.customers-top-bar { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 8px; }
.customers-workspace { min-width: 0; }
@media (max-width: 650px) {
    .customers-top-bar { justify-content: stretch; }
    .customers-top-bar .button { width: 100%; justify-content: center; }
}
</style>
