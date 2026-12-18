<script setup lang="ts">
import axios from 'axios';
import { computed, nextTick, onActivated, onMounted, onUnmounted, ref, useId, watch } from 'vue';
import { api, errorMessage } from '../api';
import { downloadPrivatePdf } from '../lib/downloadPdf';
import type { Business, Store, Warehouse } from '../types';
import type { SalesCustomer, SalesProduct, SalesVariant, SavedOrder } from '../sales';
import { decimal, units } from '../sales';
import { fromOrder, editable, type BasketCardData, type BasketDraft, type BasketQuote } from '../baskets';
import { readPending, savePending, clearPending } from '../lib/pendingRequests';
import { extractCleanPhone, pasteCleanPhone } from '../lib/parseAddress';
import BasketGrid from './BasketGrid.vue';
import BasketDetailPanel from './BasketDetailPanel.vue';
import BasketWeeklyDashboard, { type BasketPeriodFilter } from './BasketWeeklyDashboard.vue';
import BasketWhatsAppDispatch from './BasketWhatsAppDispatch.vue';
import PaymentMethodPicker from './PaymentMethodPicker.vue';
import SalesCustomers from './SalesCustomers.vue';
import AppDialog from './AppDialog.vue';

const props = defineProps<{
    business: Business;
    store?: Store;
    warehouses: Warehouse[];
    permissions: string[];
    actorId: number;
    active: boolean;
}>();
const emit = defineEmits<{ contextLocked: [boolean] }>();
const root = computed(() => `/business/stores/${props.store?.id}`);
const query = ref('');
const filter = ref('all');
const dashboardTick = ref(0);
const periodFilter = ref<BasketPeriodFilter>({ enabled: true, mode: 'week', week: 'current' });
function onPeriodChange(next: BasketPeriodFilter) {
    const prev = periodFilter.value;
    const isInitialCurrentSync = prev.enabled && next.enabled && prev.mode === 'week' && prev.week === 'current' && next.mode === 'week' && Boolean(next.week);
    periodFilter.value = next;
    if (!isInitialCurrentSync) {
        load(1);
    }
}
type GridView = 2 | 4 | 6;
const gridPreferenceKey = `bshop:basket-grid:${props.actorId}`;
function initialGridView(): GridView {
    try { const saved = Number(localStorage.getItem(gridPreferenceKey)); if (saved === 2 || saved === 4 || saved === 6) return saved; }
    catch { /* The layout remains usable when browser storage is unavailable. */ }
    return 4;
}
const gridView = ref<GridView>(initialGridView());
const gridHelpId = `${useId()}-grid-help`;
const cards = ref<BasketCardData[]>([]);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const loading = ref(false);
const selecting = ref(false);
const busy = ref(false);
const selectedId = ref<number | null>(null);
const selected = ref<SavedOrder | null>(null);
const draft = ref<BasketDraft | null>(null);
const quote = ref<BasketQuote | null>(null);
const previewing = ref(false);
const error = ref('');
const notice = ref('');
const base = ref('');
const detail = ref<HTMLElement>();
const drafts = new Map<number, BasketDraft>();
const whatsapp = ref({ enabled: false, ready: false, reason: 'WhatsApp está desactivado; es opcional.' });
const pending = ref<Record<string, any> | null>(null);
const journal = `bshop:pending-basket:${props.actorId}:${props.store?.id}`;
const clientOpen = ref(false);
const existingBasket = ref<{ id: number; number: string } | null>(null);
const whatsappOpen = ref(false);
const whatsappOpener = ref<HTMLElement | null>(null);
const newCustomer = ref<SalesCustomer | null>(null);
const warehouse = ref<number | ''>('');
type PendingDepositItem = {
    id: number;
    customer_id: number;
    customer_name: string;
    customer_phone: string | null;
    product_name: string;
    variant_sku: string;
    variant_label: string;
    unit_price: string;
    required_deposit: string;
    available_stock: string | null;
    in_stock: boolean;
    created_at: string | null;
};
const pendingDepositRequests = ref<PendingDepositItem[]>([]);
const depositBannerOpen = ref(false);
const depositBusyId = ref<number | null>(null);
const depositAmountById = ref<Record<number, string>>({});
const depositTrustById = ref<Record<number, boolean>>({});
const modal = ref('');
const opener = ref<HTMLElement | null>(null);
const formId = `${useId()}-basket-action`;
const number = ref('');
const amount = ref('');
const paymentMethod = ref('cash');
const deliverNow = ref(false);
const reopenReason = ref('');
const bulkMode = ref(false);
const bulkItems = ref<Record<number, BasketCardData>>({});
const bulkAction = ref('');
const bulkProgress = ref('');
const bulkResults = ref<{ id: number; message: string }[]>([]);
const bulkSelection = computed(() => Object.values(bulkItems.value));
const canBulkSendInvoices = computed(() => props.permissions.includes('sales.create') && props.permissions.includes('invoices.view'));
const bulkActions = computed(() => [
    ...(canBulkSendInvoices.value ? [
        { value: 'send_invoice', label: 'Enviar facturas por WhatsApp' },
    ] : []),
    ...(props.permissions.includes('sales.create') ? [
        { value: 'pay_full', label: 'Marcar como pagado' },
        { value: 'invoice', label: 'Facturar' },
        { value: 'deliver', label: 'Registrar entrega física' },
        { value: 'dispatch', label: 'Marcar enviado' },
        { value: 'reopen', label: 'Reabrir apartado' },
        { value: 'move_current_week', label: 'Mover a semana actual' },
    ] : []),
    ...(props.permissions.includes('sales.cancel') ? [{ value: 'cancel', label: 'Cancelar apartado' }] : []),
]);

function toggleBulk(id: number) {
    if (bulkItems.value[id]) {
        delete bulkItems.value[id];
        return;
    }
    const card = cards.value.find(item => item.id === id);
    if (card) bulkItems.value[id] = card;
}

function openBulk(event: Event, presetAction = '') {
    opener.value = event.currentTarget as HTMLElement;
    bulkAction.value = presetAction;
    bulkProgress.value = '';
    bulkResults.value = [];
    error.value = '';
    modal.value = 'bulk';
}

async function pasteContactPhone() {
    const cleaned = await pasteCleanPhone('+1');
    if (cleaned) contact.value.phone = cleaned;
}

function onContactPhonePaste(event: ClipboardEvent) {
    const raw = event.clipboardData?.getData('text') || '';
    if (!raw.trim()) return;
    const cleaned = extractCleanPhone(raw, '+1');
    if (cleaned && cleaned !== raw.trim()) {
        event.preventDefault();
        contact.value.phone = cleaned;
    }
}

async function applyBulk() {
    if (locked.value || dirty.value || !bulkActions.value.some(action => action.value === bulkAction.value)) return;
    const action = bulkAction.value;
    const items = bulkSelection.value;
    const storeRoot = root.value;
    busy.value = true;
    bulkProgress.value = '';
    bulkResults.value = [];
    let applied = 0;
    try {
        for (let idx = 0; idx < items.length; idx++) {
            const item = items[idx];
            if (action === 'send_invoice') {
                bulkProgress.value = `Procesando ${idx + 1} de ${items.length}: #${item.number} (${item.customer_name})…`;
                try {
                    let invoiceId = item.invoice_id ?? null;
                    if (!invoiceId) {
                        const invRes = await api.post(`${storeRoot}/sales/orders/${item.id}/invoice`, {
                            request_key: crypto.randomUUID(),
                            version: item.version,
                        });
                        invoiceId = invRes.data?.data?.order?.invoice?.id ?? invRes.data?.data?.invoice?.id ?? null;
                    }
                    if (!invoiceId) {
                        throw new Error('No se pudo obtener el identificador de la factura.');
                    }
                    await api.post(
                        `${storeRoot}/invoices/${invoiceId}/whatsapp`,
                        { request_key: crypto.randomUUID() },
                        { timeout: 90000 }
                    );
                    delete bulkItems.value[item.id];
                    applied++;
                } catch (failure) {
                    const message = axios.isAxiosError(failure) && typeof failure.response?.data?.message === 'string'
                        ? failure.response.data.message : errorMessage(failure);
                    bulkResults.value.push({ id: item.id, message: `#${item.number} (${item.customer_name}): ${message}` });
                }
                continue;
            }
            if (action === 'pay_full') {
                const pendingNum = Number(item.pending || 0);
                if (item.paid || pendingNum <= 0) {
                    bulkResults.value.push({ id: item.id, message: `#${item.number} (${item.customer_name}): Ya estaba pagado.` });
                    delete bulkItems.value[item.id];
                    continue;
                }
                bulkProgress.value = `Registrando pago ${idx + 1} de ${items.length}: #${item.number} (${item.customer_name})…`;
                try {
                    await api.post(`${storeRoot}/sales/orders/${item.id}/payment`, {
                        request_key: crypto.randomUUID(),
                        version: item.version,
                        amount: pendingNum.toFixed(2),
                        payment_method: paymentMethod.value,
                    });
                    delete bulkItems.value[item.id];
                    applied++;
                } catch (failure) {
                    const message = axios.isAxiosError(failure) && typeof failure.response?.data?.message === 'string'
                        ? failure.response.data.message : errorMessage(failure);
                    bulkResults.value.push({ id: item.id, message: `#${item.number} (${item.customer_name}): ${message}` });
                }
                continue;
            }
            const path = action === 'dispatch'
                ? `baskets/${item.id}/dispatch`
                : action === 'move_current_week'
                  ? `baskets/${item.id}/move-current-week`
                  : `sales/orders/${item.id}/${action}`;
            try {
                await api.post(`${storeRoot}/${path}`, { request_key: crypto.randomUUID(), version: item.version });
                delete bulkItems.value[item.id];
                applied++;
            } catch (failure) {
                const message = axios.isAxiosError(failure) && typeof failure.response?.data?.message === 'string'
                    ? failure.response.data.message : errorMessage(failure);
                bulkResults.value.push({ id: item.id, message: `#${item.number}: ${message}` });
            }
        }
        if (applied) {
            notice.value = action === 'send_invoice'
                ? `${applied} de ${items.length} facturas enviadas por WhatsApp.`
                : action === 'pay_full'
                    ? `${applied} de ${items.length} apartados marcados como pagados.`
                    : `${applied} de ${items.length} apartados actualizados.`;
        }
        if (bulkResults.value.length === 0) modal.value = '';
        if (selectedId.value && items.some(item => item.id === selectedId.value)) {
            selectedId.value = null;
            selected.value = null;
            draft.value = null;
        }
        await load(page.value);
        dashboardTick.value++;
    } finally {
        bulkProgress.value = '';
        busy.value = false;
    }
}
const contact = ref({ full_name: '', phone: '', email: '', address: '', notes: '', version: 0 });
const filters = [
    ['all', 'Todos'],
    ['open', 'Abierto'],
    ['without_deposit', 'Sin depósito'],
    ['invoiced', 'Facturado'],
    ['invoice_sent', 'Factura enviada'],
    ['paid', 'Pagado'],
    ['no_label', 'Pagados · listos para etiqueta'],
    ['waiting_address', 'Pagados · esperando dirección'],
    ['label', 'Etiqueta creada · sin imprimir'],
    ['dispatch_pending', 'Pendientes de despacho'],
    ['shipped', 'Enviado'],
    ['transit', 'En tránsito'],
    ['delivered', 'Entregados'],
    ['incident', 'Con incidencias'],
    ['cancelled', 'Cancelados'],
];
let listSequence = 0;
let selectSequence = 0;
let previewSequence = 0;
let listController: AbortController | undefined;
let selectController: AbortController | undefined;
let previewController: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
let previewTimer: ReturnType<typeof setTimeout> | undefined;
const payload = computed(() =>
    draft.value
        ? {
              version: draft.value.version,
              lines: draft.value.lines.map((l) => ({
                  ...(l.id ? { id: l.id } : {}),
                  variant_id: l.variant_id,
                  quantity: l.quantity,
              })),
              shipping: draft.value.shipping,
              discount: draft.value.discount,
          }
        : null,
);
const dirty = computed(() => !!selected.value && JSON.stringify(payload.value) !== base.value);
const locked = computed(() => busy.value || selecting.value || !!pending.value);
watch(locked, (v) => {
    if (props.active) emit('contextLocked', v);
}, { immediate:true });
watch(
    () => props.warehouses,
    (list) => {
        if (!list.some((w) => w.id === warehouse.value))
            warehouse.value =
                list.find((w) => w.is_active && w.is_default)?.id || list.find((w) => w.is_active)?.id || '';
    },
    { immediate: true },
);
async function load(target = 1) {
    if (!props.store) return;
    const token = ++listSequence;
    listController?.abort();
    listController = new AbortController();
    loading.value = true;
    try {
        const isSearching = query.value.trim() !== '';
        const periodParams = !isSearching && periodFilter.value.enabled
            ? (periodFilter.value.mode === 'custom'
                ? { from: periodFilter.value.from, to: periodFilter.value.to }
                : (periodFilter.value.week ? { week: periodFilter.value.week } : {}))
            : {};
        const r = await api.get(`${root.value}/baskets`, {
            signal: listController.signal,
            params: { q: query.value, filter: filter.value, page: target, per_page: gridView.value * gridView.value, ...periodParams },
        });
        if (token !== listSequence) return;
        cards.value = r.data.data;
        page.value = r.data.meta.current_page;
        lastPage.value = r.data.meta.last_page;
        total.value = r.data.meta.total;
    } catch (e) {
        if (token === listSequence && !axios.isCancel(e)) error.value = errorMessage(e);
    } finally {
        if (token === listSequence) loading.value = false;
    }
}
watch([query, filter], () => {
    clearTimeout(timer);
    timer = setTimeout(() => load(), 200);
});
watch(gridView, () => {
    try { localStorage.setItem(gridPreferenceKey, String(gridView.value)); } catch { /* Preference only; no business data depends on storage. */ }
    clearTimeout(timer);
    load(1);
});
function apply(order: SavedOrder) {
    selected.value = order;
    if (order.shipping) {
        const card = cards.value.find(item => item.id === order.id);
        if (card) {
            card.shipping = order.shipping;
            card.shipped = !!order.shipping.source;
        }
    }
    selectedId.value = order.id;
    draft.value = fromOrder(order);
    base.value = JSON.stringify({
        version: draft.value.version,
        lines: draft.value.lines.map((l) => ({ id: l.id, variant_id: l.variant_id, quantity: l.quantity })),
        shipping: draft.value.shipping,
        discount: draft.value.discount,
    });
    quote.value = null;
    drafts.delete(order.id);
}
async function select(id: number, discard = false) {
    if (busy.value || pending.value) return;
    if (!discard && selected.value && draft.value && dirty.value)
        drafts.set(selected.value.id, structuredClone(JSON.parse(JSON.stringify(draft.value))));
    if(discard)drafts.delete(id);
    const token = ++selectSequence;
    selectController?.abort();
    selectController = new AbortController();
    selecting.value = true;
    error.value = '';
    selectedId.value = id;
    try {
        const r = await api.get(`${root.value}/sales/orders/${id}`, { signal: selectController.signal });
        if (token !== selectSequence) return;
        const cached = drafts.get(id);
        apply(r.data.data);
        if (cached) {
            draft.value = cached;
            if (cached.version !== r.data.data.lock_version)
                error.value =
                    'Tu borrador se conserva, pero el apartado fue modificado. Actualiza antes de guardar.';
        }
        await nextTick();
        detail.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) {
        if (token === selectSequence && !axios.isCancel(e)) error.value = errorMessage(e);
    } finally {
        if (token === selectSequence) selecting.value = false;
    }
}
defineExpose({ select });
async function loadPendingDepositRequests() {
    if (!props.store) return;
    try {
        const rows: PendingDepositItem[] = (await api.get(`${root.value}/whatsapp/inbox/reservation-requests`)).data.data || [];
        pendingDepositRequests.value = rows;
        for (const r of rows) {
            if (depositAmountById.value[r.id] === undefined) {
                depositAmountById.value[r.id] = r.required_deposit;
            }
        }
    } catch {
        // Non-blocking
    }
}
async function confirmDepositItem(req: PendingDepositItem) {
    if (!props.store || depositBusyId.value !== null) return;
    depositBusyId.value = req.id;
    error.value = '';
    notice.value = '';
    try {
        const rawAmt = (depositAmountById.value[req.id] ?? '').trim();
        const res = (
            await api.post(`${root.value}/whatsapp/inbox/reservation-requests/${req.id}/confirm`, {
                deposit_amount: rawAmt !== '' ? rawAmt : null,
                payment_method: 'zelle',
                mark_trusted: Boolean(depositTrustById.value[req.id]),
            })
        ).data.data;
        pendingDepositRequests.value = pendingDepositRequests.value.filter((x) => x.id !== req.id);
        notice.value = `Depósito confirmado: se creó el Apartado #${res.order_id} para ${req.customer_name}.`;
        await load(1);
        if (res.order_id) await select(res.order_id, true);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        depositBusyId.value = null;
    }
}
async function cancelDepositItem(req: PendingDepositItem) {
    if (!props.store || depositBusyId.value !== null) return;
    depositBusyId.value = req.id;
    error.value = '';
    notice.value = '';
    try {
        await api.post(`${root.value}/whatsapp/inbox/reservation-requests/${req.id}/cancel`);
        pendingDepositRequests.value = pendingDepositRequests.value.filter((x) => x.id !== req.id);
        notice.value = `Solicitud de ${req.customer_name} descartada.`;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        depositBusyId.value = null;
    }
}
async function refreshStates(){await Promise.all([load(page.value), loadPendingDepositRequests()]);try{whatsapp.value=(await api.get('/business/integrations/whatsapp/status')).data.data;}catch{}if(selected.value&&!dirty.value)await select(selected.value.id,true);}
async function activityChanged(order:SavedOrder){if(selected.value?.id===order.id){if(dirty.value){selected.value=order;quote.value=null;error.value='El pedido se actualizó. Tu borrador se conserva; actualiza antes de guardarlo.';}else apply(order);}await load(page.value);}
watch(
    payload,
    () => {
        clearTimeout(previewTimer);
        previewController?.abort();
        ++previewSequence;
        quote.value = null;
        previewing.value = false;
        if (!dirty.value || !selected.value || !editable(selected.value) || pending.value) return;
        previewing.value = true;
        previewTimer = setTimeout(async () => {
            const token = ++previewSequence;
            previewController = new AbortController();
            try {
                const r = await api.post(`${root.value}/baskets/${selected.value!.id}/preview`, payload.value, {
                    signal: previewController.signal,
                });
                if (token === previewSequence) {
                    quote.value = r.data.data;
                    error.value = '';
                }
            } catch (e) {
                if (token === previewSequence && !axios.isCancel(e)) error.value = errorMessage(e);
            } finally {
                if (token === previewSequence) previewing.value = false;
            }
        }, 200);
    },
    { deep: true },
);
function add(product: SalesProduct, variant: SalesVariant) {
    if (!draft.value || locked.value) return;
    const existing = draft.value.lines.find((l) => l.variant_id === variant.id);
    if (existing) existing.quantity = decimal((units(existing.quantity) || 0n) + 10000n);
    else
        draft.value.lines.push({
            variant_id: variant.id,
            product_id: product.id,
            name: product.name,
            sku: variant.sku,
            quantity: '1.0000',
            price: variant.price,
            available: variant.available,
            attributes: variant.attributes,
            image: variant.thumb_url || product.image?.renditions.thumb.url || null,
        });
}
async function commit(record: Record<string, any>) {
    if (busy.value) return false;
    busy.value = true;
    error.value = '';
    pending.value = record;
    try {
        savePending(journal, record);
        const r = await api.request({
            url: record.path,
            method: record.method || 'post',
            data: record.payload,
            timeout: 90000,
        });
        if (r.data.data.order) apply(r.data.data.order);
        else if (record.target) apply((await api.get(`${root.value}/sales/orders/${record.target}`)).data.data);
        pending.value = null;
        clearPending(journal);
        modal.value = '';
        clientOpen.value = false;
        newCustomer.value = null;
        notice.value =
            record.operation === 'cancel'
                ? 'Apartado cancelado. Los artículos volvieron al inventario disponible.'
                : 'Apartado actualizado correctamente.';
        await load(page.value);
        return true;
    } catch (e) {
        error.value = errorMessage(e);
        if (axios.isAxiosError(e) && e.response && [409, 422].includes(e.response.status)) {
            pending.value = null;
            clearPending(journal);
            const existing = e.response.data?.existing_basket;
            if (record.namespace === 'baskets' && record.operation === 'create' && Number.isInteger(existing?.id) && typeof existing.number === 'string') {
                existingBasket.value = existing;
                error.value = e.response.data.message;
            }
        }
        return false;
    } finally {
        busy.value = false;
    }
}
async function save() {
    if (!selected.value || !payload.value || !quote.value || previewing.value) return false;
    return commit({
        path: `${root.value}/baskets/${selected.value.id}`,
        method: 'patch',
        target: selected.value.id,
        namespace: 'baskets',
        operation: 'save',
        payload: { ...payload.value, quote_hash: quote.value.quote_hash, request_key: crypto.randomUUID() },
    });
}
function dialog(kind: string) {
    if (!selected.value || locked.value) return;
    opener.value = document.activeElement as HTMLElement;
    const isFullPay = kind === 'pay_full';
    modal.value = isFullPay ? 'payment' : kind;
    number.value = selected.value.basket_number || String(selected.value.id);
    if (isFullPay) {
        const pendingNum = Number(selected.value.pending_total || 0);
        amount.value = pendingNum > 0 ? pendingNum.toFixed(2) : '';
    } else {
        amount.value = '';
    }
    deliverNow.value = false;
    reopenReason.value = '';
    const c = selected.value.customer_live || selected.value.customer_snapshot;
    contact.value = {
        full_name: c.full_name,
        phone: c.phone || '',
        email: c.email || '',
        address: c.address || '',
        notes: c.notes || '',
        version: selected.value.customer_live?.lock_version || 0,
    };
}
async function perform(kind: string) {
    if (!selected.value) return;
    if (kind === 'pdf') {
        busy.value = true;
        try {
            const r = await api.post(`${root.value}/invoices/${selected.value.invoice!.id}/document`);
            await downloadPrivatePdf(r.data.data.url, `${selected.value.invoice!.invoice_number}.pdf`);
        } catch (e) {
            error.value = errorMessage(e);
        } finally {
            busy.value = false;
        }
        return;
    }
    if (kind === 'whatsapp') {
        await send();
        return;
    }
    dialog(kind);
}
async function send() {
    if (!selected.value?.invoice || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const r = await api.post(
            `${root.value}/invoices/${selected.value.invoice.id}/whatsapp`,
            { request_key: crypto.randomUUID() },
            { timeout: 90000 },
        );
        notice.value =
            r.data.data.status === 'accepted'
                ? 'WhatsApp aceptó el mensaje; se espera confirmación de envío/entrega.'
                : r.data.data.status === 'failed'
                  ? 'El envío falló. La factura se conserva.'
                  : 'Estado del envío actualizado.';
        apply((await api.get(`${root.value}/sales/orders/${selected.value.id}`)).data.data);
        await load(page.value);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
async function confirm() {
    if (!selected.value) return;
    const kind = modal.value;
    if (kind === 'close' && dirty.value) {
        if (!(await save())) return;
    }
    if (!selected.value) return;
    const id = selected.value.id;
    const key = crypto.randomUUID();
    if (kind === 'number') {
        await commit({
            path: `${root.value}/baskets/${id}/number`,
            namespace: 'baskets',
            operation: 'number',
            target: id,
            payload: { request_key: key, version: selected.value.lock_version, number: number.value },
        });
        return;
    }
    if (kind === 'customer') {
        await commit({
            path: `${root.value}/customers/${selected.value.customer_id}`,
            method: 'patch',
            namespace: 'customers',
            operation: 'update',
            target: id,
            payload: { ...contact.value, request_key: key },
        });
        return;
    }
        if (kind === 'move_current_week') {
            const ok = await commit({
                path: `${root.value}/baskets/${id}/move-current-week`,
                namespace: 'baskets',
                operation: 'move_current_week',
                target: id,
                payload: { request_key: key, version: selected.value.lock_version },
            });
            if (ok) {
                notice.value = 'Apartado movido a la semana actual con su nuevo número.';
            }
            return;
        }
        const action = kind === 'close' ? 'invoice' : kind;
    const path =
        kind === 'dispatch' ? `${root.value}/baskets/${id}/dispatch` : `${root.value}/sales/orders/${id}/${action}`;
    const data = {
        request_key: key,
        version: selected.value.lock_version,
        ...(kind === 'payment' ? { amount: amount.value, payment_method: paymentMethod.value } : {}),
        ...(kind === 'close' ? { deliver_now: deliverNow.value } : {}),
        ...(kind === 'reopen' && reopenReason.value.trim() ? { reason: reopenReason.value.trim() } : {}),
    };
    const ok = await commit({
        path,
        target: id,
        namespace: kind === 'dispatch' ? 'baskets' : 'sales',
        operation: action,
        payload: data,
    });
    if (ok && kind === 'close' && whatsapp.value.ready) await send();
    if (ok && kind === 'reopen') {
        filter.value = 'open';
        notice.value = 'Pedido devuelto a apartados. Ya puedes agregar más artículos y volver a facturar.';
    }
}
async function create() {
    if (!newCustomer.value || !warehouse.value || existingBasket.value) return;
    await commit({
        path: `${root.value}/baskets`,
        namespace: 'baskets',
        operation: 'create',
        payload: { request_key: crypto.randomUUID(), customer_id: newCustomer.value.id, warehouse_id: warehouse.value },
    });
}
async function openExistingBasket() {
    if (!existingBasket.value || locked.value) return;
    const id = existingBasket.value.id;
    existingBasket.value = null;
    newCustomer.value = null;
    clientOpen.value = false;
    bulkMode.value = false;
    bulkItems.value = {};
    await select(id);
}
function printed(id: number, at: string) {
    if (selected.value?.shipping?.id === id) selected.value.shipping.printed_at = at;
    const card = cards.value.find(item => item.shipping?.id === id);
    if (card?.shipping) card.shipping.printed_at = at;
    void load(page.value);
}
let refreshTimer: number;
async function refreshShipping() {
    const current = selected.value;
    if (!props.active || document.hidden || locked.value || loading.value || dirty.value) return;
    await load(page.value);
    if (!current || current !== selected.value || locked.value || dirty.value) return;
    try {
        const response = await api.get(`${root.value}/sales/orders/${current.id}`);
        if (current !== selected.value || locked.value || dirty.value) return;
        const fresh: SavedOrder = response.data.data;
        if (fresh.lock_version === current.lock_version) {
            current.shipping = fresh.shipping;
            current.whatsapp_delivery = fresh.whatsapp_delivery;
        } else if (!modal.value) apply(fresh);
    } catch {
        // Keep the last successful detail until the next refresh.
    }
}
watch(() => props.active, active => { if (active) void refreshShipping(); });
watch(selected, async order => {
    if (!order || order.shipping) return;
    try {
        const response = await api.get(`${root.value}/sales/orders/${order.id}`);
        if (selected.value === order && order.lock_version === response.data.data.lock_version) {
            order.shipping = response.data.data.shipping;
        }
    } catch {
        // A history refresh must never turn a successful write into a failed one.
    }
});
onMounted(async () => {
    refreshTimer = window.setInterval(refreshShipping, 60000);
    await Promise.all([load(), loadPendingDepositRequests()]);
    try {
        whatsapp.value = (await api.get('/business/integrations/whatsapp/status')).data.data;
    } catch {
        /* Optional integration remains unavailable. */
    }
    const recovery = readPending(journal);
    if (!recovery) return;
    pending.value = recovery;
    busy.value = true;
    try {
        const key = (recovery.payload as any).request_key;
        const url =
            recovery.namespace === 'baskets'
                ? `${root.value}/baskets/requests/${key}?operation=${recovery.operation}`
                : recovery.namespace === 'customers'
                  ? `${root.value}/customers/requests/${key}?action=update`
                  : `${root.value}/sales/requests/${key}?action=${recovery.operation}`;
        const r = await api.get(url);
        apply(r.data.data.order || (await api.get(`${root.value}/sales/orders/${recovery.target}`)).data.data);
        pending.value = null;
        clearPending(journal);
        notice.value = 'Operación recuperada sin duplicados.';
        await load();
    } catch (e) {
        error.value =
            axios.isAxiosError(e) && e.response?.status === 404
                ? 'Operación sin confirmación. Reintenta la misma petición.'
                : errorMessage(e);
    } finally {
        busy.value = false;
    }
});
onActivated(() => {
    if (props.active) emit('contextLocked', locked.value);
});
onUnmounted(() => {
    window.clearInterval(refreshTimer);
    ++listSequence;
    ++selectSequence;
    ++previewSequence;
    listController?.abort();
    selectController?.abort();
    previewController?.abort();
    clearTimeout(timer);
    clearTimeout(previewTimer);
});
</script>
<template>
    <div class="basket-board">
        <header class="basket-board-header">
            <div>
                <span class="eyebrow">{{ store?.name || business.name }}</span>
                <h1>Tablero de Apartados</h1>
                <p class="muted">Selecciona una tarjeta para trabajar su detalle aquí mismo.</p>
            </div>
            <div class="actions" style="flex-wrap: wrap;">
                <button
                    type="button"
                    class="button secondary"
                    :disabled="locked || !store"
                    @click="
                        whatsappOpener = $event.currentTarget as HTMLElement;
                        whatsappOpen = true;
                    "
                >
                    WhatsApp masivo
                </button>
                <button
                    type="button"
                    class="button primary basket-add-client-btn"
                    :disabled="locked || !warehouse || !permissions.includes('sales.create')"
                    @click="
                        opener = $event.currentTarget as HTMLElement;
                        existingBasket = null;
                        error = '';
                        clientOpen = true;
                    "
                >
                    + Cliente
                </button>
            </div>
        </header>
        <BasketWhatsAppDispatch
            :open="whatsappOpen"
            :store="store"
            :can-manage="permissions.includes('sales.create')"
            :opener="whatsappOpener"
            @close="whatsappOpen = false"
        />
        <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
        <section v-if="pendingDepositRequests.length" class="pending-deposit-banner" aria-label="Solicitudes pendientes de depósito">
            <div class="pending-deposit-top">
                <div>
                    <strong>⏳ {{ pendingDepositRequests.length }} {{ pendingDepositRequests.length === 1 ? 'solicitud pendiente de depósito' : 'solicitudes pendientes de depósito' }}</strong>
                    <p class="muted">Estas solicitudes de clientas nuevas NO retienen stock hasta que confirmes el pago.</p>
                </div>
                <button type="button" class="button secondary" @click="depositBannerOpen = !depositBannerOpen">
                    {{ depositBannerOpen ? 'Ocultar solicitudes' : 'Revisar y confirmar' }}
                </button>
            </div>
            <div v-if="depositBannerOpen" class="pending-deposit-list">
                <article v-for="req in pendingDepositRequests" :key="req.id" class="pending-deposit-row">
                    <div class="pending-deposit-info">
                        <strong>{{ req.customer_name }} <span v-if="req.customer_phone" class="muted">({{ req.customer_phone }})</span></strong>
                        <span>{{ req.product_name }} <template v-if="req.variant_label">· {{ req.variant_label }}</template> · SKU {{ req.variant_sku }}</span>
                        <div class="pending-deposit-meta">
                            <span style="white-space:nowrap;">Precio: US$ {{ req.unit_price }}</span>
                            <span style="white-space:nowrap;">Depósito: <strong>US$ {{ req.required_deposit }}</strong></span>
                            <span :style="{ color: req.in_stock ? '#15803d' : '#b91c1c', fontWeight: 700, whiteSpace: 'nowrap' }">
                                {{ req.in_stock ? (req.available_stock !== null ? `Stock libre: ${req.available_stock}` : 'Disponible') : 'Sin stock ahora' }}
                            </span>
                        </div>
                    </div>
                    <div v-if="permissions.includes('sales.create')" class="pending-deposit-actions">
                        <label class="pending-deposit-input">
                            <span>Depósito (US$)</span>
                            <input v-model="depositAmountById[req.id]" type="number" min="0" step="0.01" inputmode="decimal" :disabled="depositBusyId === req.id" />
                        </label>
                        <label class="pending-deposit-trust">
                            <input v-model="depositTrustById[req.id]" type="checkbox" :disabled="depositBusyId === req.id" />
                            <span>Clienta de confianza</span>
                        </label>
                        <button type="button" class="button primary" :disabled="depositBusyId === req.id || !req.in_stock" @click="confirmDepositItem(req)">
                            {{ depositBusyId === req.id ? 'Confirmando…' : '✓ Confirmar y apartar' }}
                        </button>
                        <button type="button" class="button secondary" :disabled="depositBusyId === req.id" @click="cancelDepositItem(req)">
                            Descartar
                        </button>
                    </div>
                </article>
            </div>
        </section>
        <p v-if="pending && !busy" class="notice error" role="alert">
            Hay una operación sin confirmación.
            <button type="button" class="button secondary" @click="commit(pending!)">Reintentar operación</button>
        </p>
        <BasketWeeklyDashboard v-if="store" :root="root" :refresh-tick="dashboardTick" @period-change="onPeriodChange" />
        <section class="basket-toolbar">
            <label
                >Buscar apartado o cliente<input
                    v-model="query"
                    type="search"
                    placeholder="Nombre, teléfono, pedido o rastreo…"
                    maxlength="120"
                    :disabled="locked"
            /></label>
            <label>Estado de apartados
                <select v-model="filter" aria-label="Estado de apartados" :disabled="locked">
                    <option v-for="[value, label] in filters" :key="value" :value="value">{{ label }}</option>
                </select>
            </label>
            <button type="button" class="button secondary" :disabled="locked || loading" @click="refreshStates">Actualizar estados</button>
        </section>
        <div class="basket-grid-controls">
            <label>Vista de cuadrícula
                <select v-model.number="gridView" aria-label="Vista de cuadrícula" :aria-describedby="gridHelpId" :disabled="locked">
                    <option :value="2">2×2 · 4 apartados</option>
                    <option :value="4">4×4 · 16 apartados</option>
                    <option :value="6">6×6 · 36 apartados</option>
                </select>
            </label>
            <p :id="gridHelpId" class="muted">Hasta {{ gridView * gridView }} tarjetas por página. Las columnas se adaptan al espacio para mantenerlas legibles.</p>
        </div>
        <p v-if="loading" role="status">Consultando apartados…</p>
        <p class="muted">{{ total }} apartados · {{ page }}/{{ lastPage }}</p>
        <div v-if="bulkActions.length" class="actions">
            <button type="button" class="button secondary" :disabled="locked || dirty" :aria-pressed="bulkMode" @click="bulkMode = !bulkMode; bulkItems = {}">
                {{ bulkMode ? 'Salir de selección' : 'Seleccionar varios' }}
            </button>
            <template v-if="bulkMode">
                <button type="button" class="button secondary" :disabled="locked || !cards.length" @click="cards.forEach(card => bulkItems[card.id] = card)">Seleccionar esta página</button>
                <button type="button" class="button primary" :disabled="locked || dirty || !bulkSelection.length" @click="openBulk($event)">Cambiar estado ({{ bulkSelection.length }})</button>
            </template>
        </div>
        <BasketGrid :baskets="cards" :selected-id="selectedId" :busy="locked" :columns="gridView" :multiple="bulkMode" :checked-ids="bulkSelection.map(item => item.id)" @select="bulkMode ? toggleBulk($event) : select($event)" />
        <p v-if="!loading && !cards.length" class="panel empty">No hay apartados con estos filtros.</p>
        <div v-if="lastPage > 1" class="catalog-pagination">
            <button class="button secondary" :disabled="page <= 1 || loading || locked" @click="load(page - 1)">
                Anterior</button
            ><span>Página {{ page }} de {{ lastPage }}</span
            ><button class="button secondary" :disabled="page >= lastPage || loading || locked" @click="load(page + 1)">
                Siguiente
            </button>
        </div>
        <p v-if="selecting" role="status">Cargando el apartado seleccionado…</p>
        <div ref="detail" class="basket-detail-anchor">
            <BasketDetailPanel
                v-if="selected && draft"
                :order="selected" :timezone="business.timezone"
                @printed="printed"
                :draft="draft"
                :quote="quote"
                :dirty="dirty"
                :busy="locked"
                :previewing="previewing"
                :error="error"
                :root="root"
                :permissions="permissions"
                :whatsapp="whatsapp"
                @quantity="
                    (id, q) => {
                        const line = draft!.lines.find((l) => l.variant_id === id);
                        if (line) line.quantity = q;
                    }
                "
                @remove="
                    (id) => {
                        draft!.lines = draft!.lines.filter((l) => l.variant_id !== id);
                    }
                "
                @shipping="draft!.shipping = $event"
                @discount="draft!.discount = $event"
                @add="add"
                @save="save"
            @action="perform"
            @refresh="selected && select(selected.id,true)"
            :actor-id="actorId"
            @payment-changed="activityChanged"
            @return-received="activityChanged"
            @credit-applied="activityChanged"
            />
            <p v-else-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-else class="panel empty">Toca un apartado de la cuadrícula o usa «+ Cliente» para comenzar.</p>
        </div>
    </div>
    <AppDialog
        :open="clientOpen"
        title="Cliente del nuevo apartado"
        :return-focus="opener"
        :busy="busy || !!pending"
        @close="clientOpen = false"
    >
        <p v-if="error" class="notice error" role="alert">{{ error }}</p>
        <SalesCustomers
            v-if="clientOpen && !newCustomer"
            :root="root"
            :actor-id="actorId"
            :selected="null"
            :manage="permissions.includes('customers.manage')"
            :currency="business.default_currency"
            :can-summary="false"
            @select="newCustomer = $event"
        /><template v-if="newCustomer"
            ><p class="notice">{{ newCustomer.full_name }}</p>
            <label
                >Almacén del apartado<select v-model="warehouse" aria-label="Almacén del apartado">
                    <option v-for="w in warehouses.filter((w) => w.is_active)" :key="w.id" :value="w.id">
                        {{ w.name }}
                    </option>
                </select></label
            >
            <p class="muted">Se crea un apartado abierto sin reservar artículos hasta guardarlos.</p></template
        ><template #footer
            ><button
                class="button secondary"
                :disabled="busy || !!pending"
                @click="
                    clientOpen = false;
                    newCustomer = null;
                "
            >
                Cancelar</button
             ><button v-if="existingBasket" type="button" class="button primary" :disabled="locked" @click="openExistingBasket">
                 Ir al apartado #{{ existingBasket.number }}
             </button><button
                 v-else-if="newCustomer"
                class="button primary"
                :disabled="busy || !!pending || !warehouse"
                @click="create"
            >
                Abrir apartado de este cliente
            </button></template
        ></AppDialog
    >
    <AppDialog
        :open="!!modal"
        :title="
            (
                {
                    customer: 'Editar cliente',
                    number: 'Cambiar número de apartado',
                    payment: 'Registrar depósito',
                    close: 'Cerrar pedido y generar factura',
                    reopen: 'Devolver pedido a apartados',
                    cancel: 'Cancelar apartado',
                    deliver: 'Registrar entrega',
                    dispatch: 'Marcar mercancía enviada',
                    move_current_week: 'Mover apartado a semana actual',
                    bulk: 'Cambiar estado de apartados',
                } as Record<string, string>
            )[modal] || 'Confirmar'
        "
        :return-focus="opener"
        :busy="busy || !!pending"
        @close="modal = ''"
        ><form :id="formId" class="form-stack" @submit.prevent="modal === 'bulk' ? applyBulk() : confirm()">
            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <template v-if="modal === 'bulk'">
                <p>{{ bulkSelection.length }} apartados seleccionados. Cada apartado se valida por separado.</p>
                <ul v-if="bulkResults.length" class="notice error" role="alert">
                    <li v-for="result in bulkResults" :key="result.id">{{ result.message }}</li>
                </ul>
                <label>Acción
                    <select v-model="bulkAction" required :disabled="busy">
                        <option value="" disabled>Selecciona una acción</option>
                        <option v-for="action in bulkActions" :key="action.value" :value="action.value">{{ action.label }}</option>
                    </select>
                </label>
                <p v-if="bulkProgress" class="notice" role="status">{{ bulkProgress }}</p>
                <template v-if="bulkAction === 'pay_full'">
                    <PaymentMethodPicker v-model="paymentMethod" label="Método de pago" />
                    <p>Se registrará el saldo pendiente completo de cada apartado seleccionado usando este método de pago.</p>
                </template>
                <p v-if="bulkAction === 'send_invoice'">Se enviarán por WhatsApp las facturas de los apartados seleccionados. Si algún apartado aún no tiene factura, se facturará automáticamente antes de enviarla.</p>
                <p v-if="bulkAction === 'dispatch'">Confirma que los paquetes seleccionados ya fueron despachados.</p>
                <p v-if="bulkAction === 'cancel'">Se liberará el inventario de los apartados que se puedan cancelar.</p>
                <p v-if="bulkAction === 'invoice'">Se generarán las facturas sin enviarlas por WhatsApp.</p>
                <p v-if="bulkAction === 'move_current_week'">Los apartados seleccionados pasarán a la <strong>semana actual</strong> con el siguiente número libre, conservando todos sus productos y abonos registrados.</p>
            </template>
            <fieldset class="form-fields" :disabled="busy || !!pending">
                <template v-if="modal === 'customer'"
                    ><label>Nombre del cliente<input v-model="contact.full_name" required maxlength="180" /></label
                    ><label>Teléfono del cliente<span class="basket-phone-paste"><input v-model="contact.phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+1..." @paste="onContactPhonePaste" /><button type="button" class="button secondary" @click="pasteContactPhone">📋 Pegar</button></span></label
                    ><label>Correo del cliente<input v-model="contact.email" type="email" maxlength="190" /></label
                    ><label>Dirección del cliente<input v-model="contact.address" maxlength="255" /></label
                    ><label
                        >Notas del cliente<textarea
                            v-model="contact.notes"
                            maxlength="4000"
                        ></textarea></label></template
                ><label v-if="modal === 'number'"
                    >Número visible<input
                        v-model="number"
                        required
                        maxlength="24"
                        pattern="[A-Za-z0-9][A-Za-z0-9\-]{0,23}" /></label
                ><template v-if="modal === 'payment'"
                    ><label
                        >Importe del pago USD<input
                            v-model="amount"
                            required
                            inputmode="decimal"
                            @input="amount = amount.replace(',', '.')" /></label
                    ><PaymentMethodPicker v-model="paymentMethod" label="Método de pago" /></template
                ><template v-if="modal === 'close'"
                    ><p>Se cerrarán los artículos con sus importes guardados y se generará una sola factura.</p>
                    <label class="check-label"
                        ><input v-model="deliverNow" type="checkbox" /> Entregar artículos ahora</label
                    >
                    <p class="muted">
                        {{
                            whatsapp.ready
                                ? 'Después se enviará el PDF por WhatsApp desde la aplicación.'
                                : 'WhatsApp está desactivado o incompleto; la factura estará disponible para descargar.'
                        }}
                    </p></template
                >
                <p v-if="modal === 'cancel'">
                    Al cancelar este apartado, todos los artículos reservados volverán automáticamente al inventario disponible y se conservará el historial.
                </p>
                <p v-if="modal === 'deliver'">Se entregará todo lo reservado pendiente, sin descontarlo dos veces.</p>
                <p v-if="modal === 'dispatch'">Confirma que la mercancía ya fue enviada o entregada a la clienta.</p>
                <p v-if="modal === 'move_current_week'">Este apartado pasará a la <strong>semana actual</strong> con el siguiente número libre, conservando sus productos y los abonos que ya registró la clienta.</p>
                <template v-if="modal === 'reopen'">
                    <p>
                        Este pedido saldrá de <strong>Facturados</strong> y volverá a <strong>Apartados</strong> para
                        que puedas agregar o ajustar artículos y volver a facturar.
                    </p>
                    <p class="muted">
                        Todos los abonos y reservas de inventario se conservan intactos. Quedará registrado en la
                        auditoría del pedido.
                    </p>
                    <label>
                        Motivo de reapertura (opcional)
                        <input
                            v-model="reopenReason"
                            type="text"
                            maxlength="255"
                            placeholder="Ej. Clienta solicitó agregar más artículos"
                        />
                    </label>
                </template>
            </fieldset>
        </form>
        <template #footer
            ><button class="button secondary" :disabled="busy || !!pending" @click="modal = ''">Cancelar</button
            ><button class="button primary" type="submit" :form="formId" :disabled="busy || !!pending || (modal === 'bulk' && (!bulkAction || !bulkSelection.length))">
                {{ modal === 'bulk' ? 'Aplicar a seleccionados' : 'Confirmar operación' }}
            </button></template
        ></AppDialog
    >
</template>

<style scoped>
.basket-add-client-btn {
    white-space: nowrap;
    flex-shrink: 0;
}
@media (max-width: 640px) {
    .basket-board-header {
        align-items: center;
        gap: 10px;
    }
    .basket-board-header .eyebrow,
    .basket-board-header > div > p,
    .basket-grid-controls > p {
        display: none;
    }
    .basket-board-header h1 {
        font-size: 1.35rem;
        margin: 0;
    }
    .basket-filter-buttons {
        display: flex;
        flex-wrap: nowrap;
        overflow-x: auto;
        gap: 6px;
        padding-bottom: 2px;
    }
    .basket-filter-buttons .button {
        flex: 0 0 auto;
        min-height: 38px;
        padding: 6px 12px;
        font-size: 0.84rem;
        white-space: nowrap;
    }
}
.pending-deposit-banner {
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-radius: 14px;
    padding: 14px 16px;
    display: grid;
    gap: 12px;
}
.pending-deposit-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.pending-deposit-top strong { color: #92400e; }
.pending-deposit-top p { margin: 2px 0 0; font-size: 0.84rem; }
.pending-deposit-list {
    display: grid;
    gap: 10px;
}
.pending-deposit-row {
    background: #fff;
    border: 1px solid #f3e4b2;
    border-radius: 12px;
    padding: 12px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.pending-deposit-info {
    display: grid;
    gap: 4px;
    font-size: 0.88rem;
}
.pending-deposit-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 14px;
    font-size: 0.8rem;
    color: #5b556e;
}
.pending-deposit-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 8px 10px;
}
.pending-deposit-input {
    display: grid;
    gap: 3px;
    font-size: 0.75rem;
    color: #6b7280;
}
.pending-deposit-input input {
    width: 110px;
    padding: 6px 8px;
    border: 1px solid #d1d5db;
    border-radius: 8px;
    font-size: 0.86rem;
}
.pending-deposit-trust {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 0.8rem;
    min-height: 36px;
    cursor: pointer;
}
.basket-phone-paste {
    display: flex;
    gap: 8px;
    align-items: center;
}
.basket-phone-paste input {
    flex: 1;
    min-width: 0;
}
.basket-phone-paste button {
    white-space: nowrap;
    flex-shrink: 0;
}
</style>
