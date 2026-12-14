<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue';
import type { SavedOrder } from '../sales';
import { amount } from '../catalog';
import { api, errorMessage } from '../api';
import AppDialog from './AppDialog.vue';
import { shippingState, trackingNames, type BasketHistory } from '../basketShipping';

const props = defineProps<{ order: SavedOrder; info: BasketHistory; timezone?: string; root: string }>();
const feedback = ref('');
const emit = defineEmits<{printed: [id: number, at: string]}>();
const review = ref<{id: number; reprint: boolean}>();
const saving = ref(false);
const problem = ref('');
function openLabel() {
    problem.value = '';
    if (props.info.id) review.value = {id: props.info.id, reprint: !!props.info.printed_at};
}
async function confirmPrint() {
    if (!review.value || saving.value) return;
    const {id, reprint} = review.value;
    saving.value = true;
    try {
        const result = await api.post(`${props.root}/shipping/shipments/${id}/mark-printed`, {reprint});
        emit('printed', id, result.data.data.printed_at);
        review.value = undefined;
    } catch (error) {
        problem.value = errorMessage(error);
    } finally {
        saving.value = false;
    }
}
let timeout: number;
onUnmounted(() => clearTimeout(timeout));
function safeLink(value: string | null) {
    return value && /^https:\/\//i.test(value) ? value : undefined;
}
const tracker = computed(() => safeLink(props.info.tracker_public_url) ||
    (props.info.carrier?.toUpperCase() === 'USPS' && props.info.tracking_code
        ? `https://tools.usps.com/go/TrackConfirmAction?tLabels=${encodeURIComponent(props.info.tracking_code)}` : undefined));
const whatsapp = computed(() => {
    const phone = (props.order.customer_live?.phone || props.order.customer_snapshot.phone || '').replace(/\D/g, '');
    const recipient = phone.length === 10 ? `1${phone}` : phone;
    const message = `Guía de tu pedido #${props.order.basket_number || props.order.id}: ${props.info.tracking_code}` +
        (tracker.value ? `\nSeguimiento: ${tracker.value}` : '');
    return `https://wa.me/${recipient}?text=${encodeURIComponent(message)}`;
});
async function copyCode() {
    if (!props.info.tracking_code) return;
    clearTimeout(timeout);
    try {
        await navigator.clipboard.writeText(props.info.tracking_code);
        feedback.value = 'Rastreo copiado';
    } catch {
        feedback.value = 'No se pudo copiar. Mantén pulsado el número para copiarlo.';
    }
    timeout = window.setTimeout(() => { feedback.value = ''; }, 4000);
}
const timeline = computed(() => {
    const {order, info} = props;
    const rows: {label: string; at?: string | null}[] = [{label: 'Apartado creado', at: order.created_at}];
    if (order.invoice) rows.push({label: `Factura generada · ${order.invoice.invoice_number}`, at: info.issued_at});
    if (info.sent) rows.push({label: 'Factura enviada por WhatsApp', at: info.sent_at});
    if (info.paid) rows.push({label: `Pagado · ${amount(order.paid_total, order.currency)}`, at: info.paid_at});
    if (info.id) rows.push({label: 'Etiqueta creada', at: info.purchased_at});
    if (info.printed_at) rows.push({label: 'Impresión confirmada', at: info.printed_at});
    if (info.source) rows.push({label: info.source === 'manual' ? 'Despacho confirmado manualmente' : 'Despacho confirmado por transportista',
        at: info.source === 'manual' ? order.shipped_at : info.events.find(e => ['in_transit','out_for_delivery','available_for_pickup','delivered','return_to_sender'].includes(e.status))?.at});
    for (const event of info.events) {
        if (trackingNames[event.status]) rows.push({label: trackingNames[event.status], at: event.at});
    }
    return rows.sort((a,b) => (a.at ? Date.parse(a.at) : Infinity) - (b.at ? Date.parse(b.at) : Infinity));
});
function date(iso: string) {
    return new Date(iso).toLocaleString('es', {dateStyle: 'medium', timeStyle: 'short', timeZone: props.timezone});
}
</script>
<template>
    <section class="parcel" aria-label="Historial del pedido">
        <h3>Historial del pedido</h3>
        <div class="summary">
            <span>{{ order.invoice ? `Factura ${order.invoice.invoice_number}` : 'Sin factura' }}</span>
            <span v-if="order.invoice">{{ info.sent ? 'Factura enviada' : 'Envío de factura sin confirmar' }}</span>
            <span v-if="order.status === 'cancelled'">Cancelado</span>
            <span v-else>{{ info.paid ? 'Pagado' : `Saldo: ${amount(order.pending_total, order.currency)}` }}</span>
        </div>
        <strong v-if="info.id || info.source || info.unverified || info.paid">{{ shippingState(info) }} · {{ info.carrier || 'Envío' }} {{ info.service }}</strong>
        <div v-if="info.tracking_code" class="code">Rastreo: <b>{{ info.tracking_code }}</b></div>
        <div v-if="info.id" class="tools">
            <button v-if="info.tracking_code" type="button" class="button secondary" @click="copyCode">Copiar rastreo</button>
            <a v-if="tracker" class="button secondary" :href="tracker" target="_blank" rel="noopener noreferrer">Ver seguimiento</a>
            <a v-if="info.tracking_code" class="button secondary" :href="whatsapp" target="_blank" rel="noopener noreferrer">Compartir por WhatsApp</a>
            <a v-if="safeLink(info.label_url)" class="button secondary" :href="safeLink(info.label_url)" target="_blank" rel="noopener noreferrer" @click="openLabel">{{ info.printed_at ? 'Reimprimir etiqueta' : 'Abrir etiqueta' }}</a>
        </div>
        <span role="status">{{ feedback }}</span>
        <AppDialog :open="!!review" title="¿Se imprimió correctamente la etiqueta?" :busy="saving" @close="review = undefined">
            <p>Pedido #{{ order.basket_number || order.id }}. Esto no confirma el despacho.</p>
            <p v-if="problem" role="alert">{{ problem }}</p>
            <template #footer>
                <button type="button" class="button secondary" :disabled="saving" @click="review = undefined">No se imprimió</button>
                <button type="button" class="button primary" :disabled="saving" @click="confirmPrint">Confirmar impresión</button>
            </template>
        </AppDialog>
        <details :open="!!info.id || !!info.paid || !!info.source">
            <summary>Movimientos del pedido ({{ timeline.length }})</summary>
            <ol>
                <li v-for="(event, index) in timeline" :key="index">
                    {{ event.label }}
                    <time v-if="event.at" :datetime="event.at">{{ date(event.at) }}</time>
                    <small v-else>Sin fecha registrada</small>
                </li>
            </ol>
        </details>
    </section>
</template>
<style scoped>
.parcel { grid-column: 1 / -1; min-width: 0; padding: 14px; background: #f7f6ff; border: 1px solid #e3def8; border-radius: 14px; overflow-wrap: anywhere; }
h3 { margin: 0; }
.summary,.tools { display: flex; gap: 8px; flex-wrap: wrap; margin: 10px 0; }
.summary span { background: white; padding: 6px 9px; border-radius: 8px; }
.code { margin-top: 8px; user-select: text; }
.tools .button,summary { min-height: 48px; white-space: normal; }
summary { cursor: pointer; padding: 14px 0; font-weight: 600; }
ol { margin: 0; padding-left: 20px; }
li { padding: 5px; }
li::marker { color: #6435ed; }
time,small { display: block; color: #52536c; font-size: 13px; }
</style>
