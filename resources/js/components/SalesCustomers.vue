<script setup lang="ts">
import axios from 'axios';
import { onMounted, onUnmounted, ref, watch, useId } from 'vue';
import { api, errorMessage } from '../api';
import type { SalesCustomer, CustomerSummary } from '../sales';
import { amount } from '../catalog';
import CustomerShippingFields from './CustomerShippingFields.vue';
import type { ShippingAddress } from '../sales';
import AppDialog from './AppDialog.vue';
import CustomerContactImportModal from './CustomerContactImportModal.vue';
import { readPending, savePending, clearPending } from '../lib/pendingRequests';
import { extractCleanPhone, parseAddressText, pasteCleanPhone, readClipboardText } from '../lib/parseAddress';

const shippingAddress = ref<ShippingAddress>({});
const preferredContact = ref<SalesCustomer['preferred_contact']>(null);
const props = withDefaults(defineProps<{ root: string; selected: SalesCustomer | null; manage: boolean; currency: string; actorId: number; refresh?: number; canSummary?: boolean; allowArchived?: boolean }>(), { canSummary: true });
const emit = defineEmits<{ select: [SalesCustomer]; openOrder: [number]; summary:[number,CustomerSummary|null] }>();
const componentId = useId(); const searchId = `${componentId}-customer-search`; const formId = `${componentId}-customer-form`;
const journalKey = `bshop:pending-customer:${props.actorId}:${props.root}`;
const filter = ref('active');
const purchaseMode = ref<'purchases_first' | 'with_purchases' | 'without_purchases' | 'name'>('purchases_first');
const query = ref(''); const customers = ref<SalesCustomer[]>([]); const loading = ref(false); const error = ref('');
const page = ref(1); const lastPage = ref(1); const total = ref(0); const registeredTotal = ref<number | null>(null); const activeTotal = ref<number | null>(null); const archivedTotal = ref<number | null>(null); const summary = ref<CustomerSummary | null>(null);
const listError = ref(''); const requestedPage = ref(1);
const open = ref(false); const importOpen = ref(false); const importOpener = ref<HTMLElement | null>(null); const busy = ref(false); const fullName = ref(''); const phone = ref(''); const email = ref(''); const address = ref(''); const notes = ref(''); const opener = ref<HTMLElement | null>(null); const pending = ref<Record<string, unknown> | null>(null);
let token = 0; let summaryToken = 0; let controller: AbortController | undefined; let timer: ReturnType<typeof setTimeout> | undefined;
async function load(target = 1) {
    clearTimeout(timer); requestedPage.value = target;
    const version = ++token; controller?.abort(); controller = new AbortController(); loading.value = true; listError.value = '';
    const purchaseParams = props.allowArchived ? {
        status: filter.value,
        purchases: purchaseMode.value === 'with_purchases' ? 'with_purchases' : purchaseMode.value === 'without_purchases' ? 'without_purchases' : 'all',
        sort: purchaseMode.value === 'name' || purchaseMode.value === 'without_purchases' ? 'name' : 'purchases_first',
    } : {};
    try { const result = await api.get(`${props.root}/customers`, { signal: controller.signal, params: { q: query.value, page: target, ...purchaseParams } }); if (version === token) { if (result.data.meta.current_page > result.data.meta.last_page) { await load(Math.max(1,result.data.meta.last_page)); return; } customers.value = result.data.data; total.value = result.data.meta.total; registeredTotal.value = typeof result.data.meta.registered_total === 'number' ? result.data.meta.registered_total : result.data.meta.total; activeTotal.value = typeof result.data.meta.active_total === 'number' ? result.data.meta.active_total : null; archivedTotal.value = typeof result.data.meta.archived_total === 'number' ? result.data.meta.archived_total : null; page.value = result.data.meta.current_page; lastPage.value = result.data.meta.last_page; } }
    catch (e) { if (version === token && !axios.isCancel(e)) listError.value = errorMessage(e); }
    finally { if (version === token) loading.value = false; }
}
watch([filter, purchaseMode], () => load());
watch(() => props.refresh, () => load(page.value));
watch(query, () => { ++token; controller?.abort(); loading.value = true; listError.value = ''; requestedPage.value = 1; clearTimeout(timer); timer = setTimeout(() => load(), 200); });
watch(() => props.root, () => load(), { immediate: true });
watch(() => [props.selected?.id, props.refresh] as const, async ([id]) => {
    const version = ++summaryToken; summary.value = null; if (id) emit('summary',id,null); if (!id || !props.canSummary) return;
    try { const result = await api.get(`${props.root}/customers/${id}/summary`); if (version === summaryToken) { summary.value = result.data.data; emit('summary',id,summary.value); } }
    catch (e) { if (version === summaryToken) error.value = errorMessage(e); }
}, { immediate: true });
async function pasteNewCustomerData() {
    const text = await readClipboardText();
    if (!text) return;
    const p = parseAddressText(text);
    if (p.name) fullName.value = p.name;
    if (p.phone) phone.value = extractCleanPhone(p.phone, '+1');
    if (p.email) email.value = p.email;
    if (p.formatted) address.value = p.formatted;
    shippingAddress.value = {
        ...shippingAddress.value,
        ...(p.line1 ? { line1: p.line1 } : {}),
        ...(p.line2 ? { line2: p.line2 } : {}),
        ...(p.city ? { city: p.city } : {}),
        ...(p.state ? { state: p.state } : {}),
        ...(p.postal_code ? { postal_code: p.postal_code } : {}),
        ...(p.country ? { country: p.country } : {}),
    };
}
async function pasteNewCustomerPhone() {
    const cleaned = await pasteCleanPhone('+1');
    if (cleaned) phone.value = cleaned;
}
function onNewCustomerPhonePaste(event: ClipboardEvent) {
    const raw = event.clipboardData?.getData('text') || '';
    if (!raw.trim()) return;
    const cleaned = extractCleanPhone(raw, '+1');
    if (cleaned && cleaned !== raw.trim()) {
        event.preventDefault();
        phone.value = cleaned;
    }
}
function newCustomer(event: Event) { shippingAddress.value = {}; preferredContact.value = null; opener.value = event.currentTarget as HTMLElement; open.value = true; fullName.value = ''; phone.value = ''; email.value = ''; address.value = ''; notes.value = ''; pending.value = null; error.value = ''; }
async function create() {
    if (busy.value) return; busy.value = true; error.value = '';
    pending.value ??= { request_key: crypto.randomUUID(), full_name: fullName.value, shipping_address: shippingAddress.value, preferred_contact: preferredContact.value, phone: phone.value || null, email: email.value || null, address: address.value || null, notes: notes.value || null };
    try { savePending(journalKey, pending.value); } catch { pending.value = null; busy.value = false; error.value = 'No se pudo conservar la recuperación. No se envió el alta.'; return; }
    try { const result = await api.post(`${props.root}/customers`, pending.value); emit('select', result.data.data.customer); pending.value = null; clearPending(journalKey); open.value = false; await load(); }
    catch (e) { error.value = errorMessage(e); if (axios.isAxiosError(e) && e.response && [409, 422].includes(e.response.status)) { pending.value = null; clearPending(journalKey); } }
    finally { busy.value = false; }
}
function customerChanged() { if (!props.allowArchived) load(page.value); }
onMounted(async () => {
    window.addEventListener('bshop:customer-changed',customerChanged);
    const recovery = readPending(journalKey); if (!recovery || typeof recovery.request_key !== 'string') return;
    pending.value = recovery; busy.value = true;
    try { const result = (await api.get(`${props.root}/customers/requests/${recovery.request_key}`)).data.data; pending.value = null; clearPending(journalKey); emit('select', result.customer); }
    catch (e) {
        if (axios.isAxiosError(e) && e.response?.status === 404) { fullName.value = String(recovery.full_name || ''); phone.value = String(recovery.phone || ''); email.value = String(recovery.email || ''); address.value = String(recovery.address || ''); notes.value = String(recovery.notes || ''); open.value = true; error.value = 'Hay un alta sin confirmación. Reintenta el mismo registro.'; }
        else error.value = errorMessage(e);
    } finally { busy.value = false; }
});
onUnmounted(() => { window.removeEventListener('bshop:customer-changed',customerChanged); ++token; ++summaryToken; controller?.abort(); clearTimeout(timer); });
</script>
<template>
    <section class="sales-customers sales-surface" :class="{'customer-directory':allowArchived}" aria-label="Seleccionar cliente">
        <div class="directory-heading">
            <div class="directory-title-group">
                <h2>{{ allowArchived ? 'Directorio' : 'Seleccionar cliente' }}</h2>
                <span v-if="allowArchived" class="directory-count">{{ registeredTotal ?? total }} registrados</span>
                <span v-if="allowArchived && archivedTotal && archivedTotal > 0" class="directory-subcount">{{ activeTotal }} activos · {{ archivedTotal }} archivados</span>
                <span v-if="allowArchived && query.trim()" class="directory-subcount">{{ total }} encontrados</span>
            </div>
            <div v-if="manage && allowArchived" class="directory-actions">
                <button type="button" class="button primary" :disabled="busy || !!pending" @click="newCustomer">+ Nuevo cliente</button>
                <button type="button" class="button secondary" :disabled="busy || !!pending" @click="(e) => { importOpener = e.currentTarget as HTMLElement; importOpen = true; }">Importar WhatsApp</button>
            </div>
        </div>
        <div v-if="allowArchived" class="directory-filters">
            <div class="directory-search-field">
                <label class="sr-only" :for="searchId">Buscar cliente</label>
                <input :id="searchId" v-model="query" type="search" maxlength="120" placeholder="Nombre, teléfono o correo…" autocomplete="off">
            </div>
            <label class="directory-status-filter">Historial de compras
                <select v-model="purchaseMode">
                    <option value="purchases_first">Con compras primero</option>
                    <option value="with_purchases">Solo con compras</option>
                    <option value="without_purchases">Sin compras</option>
                    <option value="name">Nombre (A–Z)</option>
                </select>
            </label>
            <label class="directory-status-filter">Estado de clientes<select v-model="filter"><option value="active">Activos</option><option value="archived">Archivados</option><option value="all">Todos</option></select></label>
        </div>
        <template v-else>
            <label class="sr-only" :for="searchId">Buscar cliente</label>
            <input :id="searchId" v-model="query" type="search" maxlength="120" placeholder="Nombre o teléfono…" autocomplete="off">
            <div v-if="manage" class="customer-action-stack">
                <button type="button" class="button primary full" :disabled="busy || !!pending" @click="newCustomer">+ Nuevo cliente</button>
                <button type="button" class="button secondary full" :disabled="busy || !!pending" @click="(e) => { importOpener = e.currentTarget as HTMLElement; importOpen = true; }">Importar WhatsApp</button>
            </div>
        </template>
        <p v-if="error && !open" class="notice error" role="alert">{{ error }}</p><p v-if="loading" class="muted" role="status">Buscando clientes…</p>
        <div v-if="listError" class="notice error" role="alert"><p>{{ listError }}</p><button type="button" class="button secondary" :disabled="loading" @click="load(requestedPage)">Reintentar búsqueda de clientes</button></div>
        <div v-if="allowArchived && customers.length" class="directory-table" :aria-busy="loading">
            <table>
                <thead><tr><th scope="col">Cliente</th><th scope="col">Teléfono</th><th scope="col">Correo</th><th scope="col">Envío</th><th scope="col">Estado</th></tr></thead>
                <tbody>
                    <tr v-for="customer in customers" :key="customer.id"
                        @click="!busy && !pending && !loading && !listError && emit('select', customer)">
                        <td>
                            <div class="directory-name-row">
                                <button type="button" class="directory-name" :disabled="busy || !!pending || loading || !!listError"
                                    @click.stop="emit('select', customer)">{{ customer.full_name }}</button>
                                <span v-if="(customer.purchase_count ?? 0) > 0" class="directory-purchase-badge">{{ customer.purchase_count }} {{ customer.purchase_count === 1 ? 'compra' : 'compras' }}</span>
                            </div>
                            <small class="directory-mobile">{{ customer.phone || 'Sin teléfono' }} · {{ customer.shipping_address?.line1 || customer.address || 'Falta dirección' }}</small>
                        </td>
                        <td class="directory-phone">{{ customer.phone || '—' }}</td>
                        <td>{{ customer.email || '—' }}</td>
                        <td>{{ customer.shipping_address?.line1 || customer.address || 'Falta dirección' }}</td>
                        <td class="directory-status-cell"><span class="directory-status" :class="{'is-archived': customer.status === 'archived'}">{{ customer.status === 'archived' ? 'Archivado' : 'Activo' }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="!allowArchived" class="sales-customer-list" :aria-busy="loading"><button v-for="customer in customers" :key="customer.id" type="button" class="sales-customer" :class="{ selected: selected?.id === customer.id }" :aria-pressed="selected?.id === customer.id" :disabled="busy || !!pending || loading || !!listError" @click="emit('select', customer)"><span class="customer-initials">{{ customer.full_name.split(' ').slice(0,2).map(v => v[0]).join('') }}</span><span><strong>{{ customer.full_name }}</strong><small>{{ customer.phone || 'Sin teléfono' }}</small><small v-if="customer.status === 'archived'">Archivado</small></span><span v-if="selected?.id === customer.id" class="selected-check">✓</span></button></div>
        <p v-if="!loading && !listError && !customers.length" class="muted">No hay clientes con esa búsqueda.</p>
        <div v-if="lastPage > 1" class="catalog-pagination"><button type="button" class="button secondary" :disabled="page <= 1 || loading || !!listError" @click="load(page - 1)">Anterior</button><span>{{ page }}/{{ lastPage }}</span><button type="button" class="button secondary" :disabled="page >= lastPage || loading || !!listError" @click="load(page + 1)">Siguiente</button></div>
        <article v-if="selected && !allowArchived" class="customer-summary"><h3>{{ selected.full_name }}</h3><p>{{ selected.phone || 'Sin teléfono' }}</p><template v-if="summary"><dl><dt>Compras</dt><dd>{{ summary.purchase_count }}</dd><dt>Saldo pendiente en esta sucursal</dt><dd>{{ amount(summary.pending_total, currency) }}</dd></dl><div v-if="summary.open_baskets.length"><h4>Apartados abiertos</h4><button v-for="basket in summary.open_baskets" :key="basket.id" type="button" class="text-button" @click="emit('openOrder', basket.id)">Abrir #{{ basket.id }} · {{ amount(basket.total, currency) }}</button></div></template><p v-if="summary?.customer?.notes || selected.notes" class="customer-notes">{{ summary?.customer?.notes || selected.notes }}</p></article>
    </section>
    <CustomerContactImportModal :open="importOpen" :root="root" :opener="importOpener" @close="importOpen = false" @imported="() => load(1)" />
    <AppDialog :open="open" title="Nuevo cliente" :busy="busy || !!pending" :return-focus="opener" @close="open = false">
        <p v-if="error" class="notice error" role="alert">{{ error }}</p><form :id="formId" @submit.prevent="create"><fieldset class="form-fields" :disabled="busy || !!pending"><button type="button" class="button secondary full" @click="pasteNewCustomerData">📋 Pegar datos / dirección del portapapeles</button><label>Nombre completo<input v-model="fullName" required maxlength="180" autocomplete="name"></label><label>Teléfono<div class="inline-phone-field"><input v-model="phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+1..." @paste="onNewCustomerPhonePaste"><button type="button" class="button secondary phone-paste-btn" @click="pasteNewCustomerPhone">📋 Pegar</button></div></label><label>Correo electrónico<input v-model="email" type="email" maxlength="190" autocomplete="email"></label><label>Dirección<input v-model="address" maxlength="255" autocomplete="street-address"></label><CustomerShippingFields v-model:address="shippingAddress" v-model:contact="preferredContact" /><label>Notas del cliente<textarea v-model="notes" rows="3" maxlength="4000"></textarea></label></fieldset></form>
        <template #footer><button class="button secondary" :disabled="busy || !!pending" @click="open = false">Cancelar</button><button class="button primary" type="submit" :form="formId" :disabled="busy">{{ pending ? 'Reintentar alta' : 'Crear y seleccionar' }}</button></template>
    </AppDialog>
</template>

<style scoped>
.customer-directory { background:white; border:1px solid #e7e3f1; border-radius:20px; padding:20px; box-shadow:0 6px 24px #29204604; min-width:0; }
.directory-heading { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:16px; }
.directory-title-group { display:flex; align-items:center; flex-wrap:wrap; gap:8px 10px; min-width:0; }
.customer-directory .directory-heading h2 { font-size:18px; margin:0; font-weight:700; color:#3d3253; }
.directory-count { display:inline-flex; align-items:center; justify-content:center; min-height:28px; padding:0 10px; color:#5734a8; background:#f0eafc; border:1px solid #dfd3f7; border-radius:999px; font-size:12.5px; font-weight:700; white-space:nowrap; }
.directory-subcount { display:inline-flex; align-items:center; min-height:26px; padding:0 9px; color:#6d6380; background:#f7f5fb; border-radius:999px; font-size:12px; font-weight:550; white-space:nowrap; }
.directory-actions { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
.directory-actions .button { min-height:44px; padding:10px 16px; font-size:14px; white-space:nowrap; }
.customer-action-stack { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; margin:10px 0 12px; }
.customer-action-stack .button { min-height:44px; padding:10px 12px; font-size:14px; }
.directory-filters { display:grid; grid-template-columns:minmax(0,1fr) minmax(190px,220px) minmax(150px,180px); align-items:end; gap:12px; margin-bottom:14px; }
.directory-search-field { min-width:0; }
.directory-search-field input { background:#faf9fd; border-color:#e6e0ef; border-radius:12px; min-height:46px; }
.directory-status-filter { display:grid; gap:6px; margin:0; font-size:12px; color:#796b87; font-weight:550; min-width:0; }
.directory-status-filter select { border-color:#e6e0ef; border-radius:12px; color:#5d4e72; min-height:46px; padding:10px 14px; }

.directory-table { overflow-x:auto; margin:12px 0 16px; }
.directory-table table { width:100%; border-collapse:collapse; text-align:left; }
.directory-table th, .directory-table td { padding:12px 10px; border-bottom:1px solid #e7e3f1; overflow-wrap:anywhere; vertical-align:middle; }
.directory-table th { background:#f7f4fb; font-size:13px; color:#4f4365; white-space:nowrap; }
.directory-table tbody tr { cursor:pointer; }
.directory-table tbody tr:hover, .directory-table tbody tr:focus-within { background:#faf7ff; }
.directory-name-row { display:flex; align-items:center; flex-wrap:wrap; gap:6px 8px; }
.directory-name { min-height:36px; border:0; background:transparent; color:#45219c; font:inherit; font-weight:650; text-align:left; padding:0; }
.directory-purchase-badge { display:inline-flex; align-items:center; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:650; background:#f2eefb; border:1px solid #dfd5f6; color:#5b3da8; white-space:nowrap; }
.directory-phone { white-space:nowrap; }
.inline-phone-field { display:flex; gap:8px; align-items:center; }
.inline-phone-field input { flex:1; min-width:0; }
.phone-paste-btn { min-height:36px; padding:4px 10px; font-size:12px; white-space:nowrap; flex-shrink:0; }
.directory-status-cell { white-space:nowrap; }
.directory-status { display:inline-flex; align-items:center; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:600; background:#f0faf5; border:1px solid #cfebdf; color:#27734e; white-space:nowrap; }
.directory-status.is-archived { background:#f5f1f3; border-color:#e6dde2; color:#7b6570; }
.directory-mobile { display:none; color:#746985; font-size:12px; line-height:1.35; margin-top:2px; }

@media (max-width: 960px) {
    .customer-directory { padding:16px; }
    .directory-filters { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .directory-search-field { grid-column:1 / -1; }
    .directory-table :is(th,td):nth-child(3) { display:none; }
}
@media (max-width: 650px) {
    .customer-directory { padding:14px; border-radius:16px; }
    .directory-heading { flex-direction:column; align-items:stretch; gap:10px; }
    .directory-actions { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); width:100%; }
    .directory-actions .button { width:100%; justify-content:center; padding:10px 10px; font-size:13.5px; }
    .directory-filters { grid-template-columns:minmax(0,1fr); gap:10px; }
    .directory-table :is(th,td):nth-child(n+2):nth-child(-n+4) { display:none; }
    .directory-table th, .directory-table td { padding:10px 8px; }
    .directory-mobile { display:block; }
    .customer-action-stack { grid-template-columns:minmax(0,1fr); }
}
@media (max-width: 380px) {
    .directory-actions { grid-template-columns:minmax(0,1fr); }
}
</style>
