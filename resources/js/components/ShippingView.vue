<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import axios from 'axios';
import { api, errorMessage } from '../api';
import { amount } from '../catalog';
import { extractCleanPhone, looksLikeFullAddress, parseAddressText, pasteCleanPhone, readClipboardText } from '../lib/parseAddress';
import type { Business, Store } from '../types';
import ShippingScanFormsPanel from './ShippingScanFormsPanel.vue';
import AppDialog from './AppDialog.vue';

type ShippingAddressForm = {
    name: string;
    company?: string;
    street1: string;
    street2: string;
    city: string;
    state: string;
    zip: string;
    country: string;
    phone: string;
    email: string;
};

type PackagePreset = {
    id: string;
    name: string;
    length: number;
    width: number;
    height: number;
    weight_oz: number;
};

type ShippingSettingsData = {
    store_id: number;
    provider: string;
    mode: 'test' | 'production';
    has_test_api_key: boolean;
    has_production_api_key: boolean;
    has_webhook_secret: boolean;
    active_key_configured: boolean;
    label_format: 'PDF' | 'PNG' | 'ZPL';
    label_size: '4x6';
    default_from_address: ShippingAddressForm;
    package_presets: PackagePreset[];
    webhook_url: string;
};

type PendingOrder = {
    address_ready: boolean;
    id: number;
    number: string;
    order_kind: string;
    status: string;
    closed: boolean;
    invoice_generated: boolean;
    invoice_sent: boolean;
    paid: boolean;
    paid_total: string;
    pending_total: string;
    shipping_stage?: 'without_label' | 'with_label' | 'shipped';
    dispatch_source?: 'carrier' | 'manual' | 'unverified' | null;
    grand_total: string;
    shipping_total: string;
    currency: string;
    created_at: string | null;
    shipped_at?: string | null;
    latest_shipment?: {
        id: number;
        mode: 'test' | 'production';
        status: 'quoted' | 'purchased' | 'voided';
        carrier: string | null;
        service: string | null;
        rate_amount: string | null;
        currency: string;
        tracking_code: string | null;
        tracking_status: string | null;
        tracker_public_url: string | null;
        label_url: string | null;
        label_format: string;
        to_address?: ShippingAddressForm | null;
        purchased_at: string | null;
        printed_at?: string | null;
    } | null;
    customer: {
        id: number;
        full_name: string;
        phone: string | null;
        email: string | null;
        address: string | null;
        shipping_address: ShippingAddressForm;
    } | null;
};

function customerInitials(name?: string | null): string {
    return (name || '').trim().split(/\s+/u).filter(Boolean).slice(0, 2).map(part => Array.from(part)[0]?.toLocaleUpperCase() || '').join('') || '—';
}

type RateOption = {
    id: string;
    carrier: string;
    service: string;
    rate: string;
    currency: string;
    delivery_days: number | null;
    delivery_date: string | null;
};

type ShipmentEventItem = {
    id: number;
    event_id: string;
    event_type: string;
    tracking_code: string | null;
    status: string | null;
    payload: Record<string, any> | null;
    received_at: string | null;
};

type ShipmentRecord = {
    id: number;
    order_id: number | null;
    customer_id: number | null;
    mode: 'test' | 'production';
    status: 'quoted' | 'purchasing' | 'purchased' | 'voided';
    rate_id?: string | null;
    carrier: string | null;
    service: string | null;
    rate_amount: string | null;
    currency: string;
    tracking_code: string | null;
    tracking_status: string | null;
    tracker_public_url: string | null;
    label_url: string | null;
    label_format: string;
    refund_status: string | null;
    to_address: ShippingAddressForm | null;
    purchased_at: string | null;
    printed_at?: string | null;
    manual_dispatch?: number | null;
    print_count?: number;
    created_at: string | null;
    customer?: { id: number; full_name: string; phone: string | null } | null;
    order?: { id: number; basket_number: string | null; grand_total: string; currency: string; created_at?: string | null } | null;
    events?: ShipmentEventItem[];
};

const props = defineProps<{
    business: Business;
    store?: Store;
    permissions: string[];
}>();

const storeRoot = computed(() => (props.store ? `/business/stores/${props.store.id}` : ''));
const root = computed(() => (props.store ? `/business/stores/${props.store.id}/shipping` : ''));
const canManageSettings = computed(() => props.permissions.includes('business.manage'));
const canCreate = computed(() => props.permissions.includes('sales.create'));

const activeTab = ref<'create' | 'history' | 'batches' | 'settings'>('create');
const mobileShowForm = ref(false);
const showOrderPayFilter = ref(false);
const showHistoryFilters = ref(false);
const editingAddress = ref(false);
const showAdvancedDims = ref(false);
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');

// Settings state
const settings = ref<ShippingSettingsData | null>(null);
const settingsForm = ref({
    mode: 'test' as 'test' | 'production',
    test_api_key: '',
    production_api_key: '',
    webhook_secret: '',
    label_format: 'PDF' as 'PDF' | 'PNG' | 'ZPL',
    label_size: '4x6' as '4x6',
    default_from_address: {
        name: 'Jk fashion Keylashop',
        company: 'KeylaShop',
        street1: '63 TOLLAND ST',
        street2: '',
        city: 'EAST HARTFORD',
        state: 'CT',
        zip: '06108-3438',
        country: 'US',
        phone: '',
        email: '',
    } as ShippingAddressForm,
});
const testingConnection = ref(false);

// Pending orders & quote state
const pendingOrders = ref<PendingOrder[]>([]);
const orderList = ref<HTMLElement>();
const orderPage = ref(1);
const orderLastPage = ref(1);
const ordersBusy = ref(false);
const queueCounts = ref<Record<string, number>>({});
const addressQueue = ref('all');
const labelQueue = ref('unprinted');
const queue = computed(() => orderFilter.value === 'with_label' ? labelQueue.value
    : orderFilter.value === 'without_label' ? addressQueue.value : 'all');
const queueOptions = computed(() => orderFilter.value === 'with_label'
    ? [['unprinted', 'Pendientes'], ['printed', 'Impresas'], ['all', 'Todas']]
    : [['ready', 'Dirección completa'], ['waiting', 'Esperando dirección'], ['all', 'Todas']]);
const pageLabels = computed(() => pendingOrders.value.flatMap(({latest_shipment: label}) =>
    label?.label_url && !label.printed_at ? [label.id] : []));
const orderFilter = ref<'without_label' | 'with_label' | 'shipped' | 'all'>('without_label');
const paymentFilter = ref<'all' | 'paid' | 'pending'>('all');
let pendingOrdersRequest = 0;
const orderCounts = ref({ without_label: 0, with_label: 0, shipped: 0, all: 0 });
const orderSearch = ref('');
const selectedOrderId = ref<number | null>(null);
const selectedCustomerId = ref<number | null>(null);
const customerQuery = ref('');
const customerResults = ref<any[]>([]);
const searchingCustomers = ref(false);
let customerSearchTimer: ReturnType<typeof setTimeout> | undefined;
const addressLinkResult = ref<{ url: string; whatsapp_url: string; customer_name: string } | null>(null);
const generatingAddressLink = ref(false);
const oneTimeAddress = ref(false);
const originalAddress = ref<ShippingAddressForm | null>(null);
const toAddress = ref<ShippingAddressForm>({
    name: '',
    street1: '',
    street2: '',
    city: '',
    state: '',
    zip: '',
    country: 'US',
    phone: '',
    email: '',
});
const addressVerified = ref<boolean | null>(null);
const addressWarnings = ref<string[]>([]);
const selectedPresetId = ref('');
const parcel = ref({ length: 9, width: 9, height: 1, weight_lb: 2, weight_oz_extra: 0 });
const totalParcelOz = computed(() => {
    const lb = Number(parcel.value.weight_lb) || 0;
    const oz = Number(parcel.value.weight_oz_extra) || 0;
    return Math.max(0.1, Number((lb * 16 + oz).toFixed(2)));
});
const hasCompleteAddress = computed(() => Boolean(
    toAddress.value.name.trim()
    && toAddress.value.street1.trim()
    && toAddress.value.city.trim()
    && toAddress.value.state.trim()
    && toAddress.value.zip.trim()
));
const activeHistoryFilterCount = computed(() => {
    let count = 0;
    if (historyStatus.value && historyStatus.value !== 'purchased') count++;
    if (historyTracking.value) count++;
    if (historyCarrier.value) count++;
    if (historyMode.value && historyMode.value !== (settings.value?.mode || '')) count++;
    return count;
});
function stepWeightLb(delta: number) {
    const next = Math.max(0.1, Number(((Number(parcel.value.weight_lb) || 0) + delta).toFixed(1)));
    parcel.value.weight_lb = next;
}
const editablePresets = ref<(PackagePreset & { weight_lb: number })[]>([]);
const quotedShipment = ref<ShipmentRecord | null>(null);
const selectedExistingLabel = computed(() => purchasedShipment.value?.order_id === selectedOrderId.value && purchasedShipment.value?.mode === 'production'
    ? purchasedShipment.value
    : pendingOrders.value.find(order => order.id === selectedOrderId.value)?.latest_shipment);
const selectedOrder = ref<PendingOrder>();
const quotedRates = ref<RateOption[]>([]);
const purchasedShipment = ref<ShipmentRecord | null>(null);

// History state
const shipments = ref<ShipmentRecord[]>([]);
const selectedHistoryId = ref<number | null>(null);
const selectedLabelIds = ref<number[]>([]);
const printingBatch = ref(false);
const batchPdfUrl = ref<string | null>(null);
const batchPdfBlob = ref<Blob | null>(null);
const batchPdfCount = ref(0);
type PrintItem = {id: number; description: string; reprint: boolean};
const batchItems = ref<PrintItem[]>([]);
const reviewing = ref<PrintItem[]>([]);
const printedSelection = ref<number[]>([]);
function reviewPrint(items: PrintItem[]) {
    reviewing.value = items;
    printedSelection.value = items.map(item => item.id);
}
function reviewSingle(label: ShipmentRecord) {
    reviewPrint([{id: label.id, description: `${shipmentReference(label)} · ${label.customer?.full_name || label.tracking_code || ''}`, reprint: !!label.printed_at}]);
}
const confirmingBatch = ref(false);
const batchPdfFilename = ref('etiquetas-4x6.pdf');
const historyDetail = ref<HTMLElement | null>(null);
const historyStatus = ref('purchased');
const historyPrintStatus = ref<'unprinted' | 'printed' | 'shipped' | 'all'>('unprinted');
const historyMode = ref('');
const historyTracking = ref('');
const historyCarrier = ref('');
const historySearch = ref('');
const historyPage = ref(1);
const historyLastPage = ref(1);

function isShipmentPrinted(shipment: ShipmentRecord): boolean {
    return Boolean(shipment.printed_at);
}

function dispatchLabel(shipment: ShipmentRecord): string {
    if (['in_transit', 'out_for_delivery', 'delivered', 'available_for_pickup', 'return_to_sender'].includes(shipment.tracking_status || '')) return 'confirmado por transportista';
    return shipment.manual_dispatch ? 'confirmado manualmente' : 'sin confirmación';
}

const selectedHistoryShipment = computed(() => shipments.value.find(shipment => shipment.id === selectedHistoryId.value));
const printableShipments = computed(() => shipments.value.filter(s => s.status === 'purchased' && Boolean(s.label_url) && !isShipmentPrinted(s)));
const selectableShipments = computed(() => shipments.value.filter(s => s.status === 'purchased' && Boolean(s.label_url)));
const hasSelectedPrinted = computed(() => selectedLabelIds.value.some(id => {
    const found = shipments.value.find(s => s.id === id);
    return found ? isShipmentPrinted(found) : historyPrintStatus.value === 'all';
}));

function toggleLabelSelection(id: number) {
    const idx = selectedLabelIds.value.indexOf(id);
    if (idx >= 0) {
        selectedLabelIds.value.splice(idx, 1);
    } else {
        selectedLabelIds.value.push(id);
    }
}

function selectAllSelectableLabels() {
    const ids = selectableShipments.value.map(s => s.id);
    const merged = new Set([...selectedLabelIds.value, ...ids]);
    selectedLabelIds.value = Array.from(merged);
}

function clearLabelSelection() {
    selectedLabelIds.value = [];
}

function clearBatchPdf() {
    batchItems.value = [];
    if (batchPdfUrl.value) {
        URL.revokeObjectURL(batchPdfUrl.value);
        batchPdfUrl.value = null;
        batchPdfBlob.value = null;
        batchPdfCount.value = 0;
    }
}

function downloadBatchPdf() {
    if (!batchPdfUrl.value) return;
    const link = document.createElement('a');
    link.href = batchPdfUrl.value;
    link.download = batchPdfFilename.value;
    document.body.appendChild(link);
    link.click();
    link.remove();
}

async function openBatchPdf() {
    if (!batchPdfUrl.value || !batchPdfBlob.value) return;
    // On iPhone/iPad (Safari & PWA), native Share Sheet lets the user tap "Print" or thermal printer app directly
    const isTouchApple = typeof navigator !== 'undefined' && (/iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));
    if (isTouchApple && typeof navigator.share === 'function' && typeof File !== 'undefined') {
        try {
            const file = new File([batchPdfBlob.value], batchPdfFilename.value, { type: 'application/pdf' });
            if (typeof navigator.canShare !== 'function' || navigator.canShare({ files: [file] })) {
                await navigator.share({ files: [file], title: batchPdfFilename.value });
                return;
            }
        } catch (err: any) {
            if (err?.name === 'AbortError') return;
            // Fall through to window.open / download
        }
    }
    // IMPORTANT: Never pass noopener/noreferrer for blob: URLs (WebKit/Chromium block blob reads in isolated processes)
    const opened = window.open(batchPdfUrl.value, '_blank');
    if (!opened) {
        downloadBatchPdf();
    }
}

function base64ToBytes(b64: string): Uint8Array {
    const binary = atob(b64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
}

async function printLabelIds(shipmentIds: number[], allowReprint = false) {
    if (!root.value || !shipmentIds.length || printingBatch.value) return;
    error.value = '';
    notice.value = '';
    clearBatchPdf();
    printingBatch.value = true;
    try {
        const res = await api.post(
            `${root.value}/batch-labels`,
            { shipment_ids: shipmentIds, allow_reprint: allowReprint },
            { timeout: 120000 }
        );
        const labels = (res.data?.data?.labels || []) as Array<{
            id: number;
            order_number: string | null;
            printed_at: string | null;
            customer_name: string | null;
            tracking_code: string | null;
            content_type: string | null;
            file_base64: string | null;
            label_url: string | null;
        }>;
        if (!labels.length) {
            error.value = allowReprint
                ? 'No se encontró la etiqueta para reimprimir.'
                : 'No hay etiquetas sin imprimir en la selección.';
            return;
        }

        const { PDFDocument } = await import('pdf-lib');
        const mergedDoc = await PDFDocument.create();
        let addedCount = 0;
        const includedIds: number[] = [];
        const failedRefs: string[] = [];

        for (const lbl of labels) {
            if (!lbl.file_base64 || !lbl.content_type) {
                failedRefs.push(lbl.order_number ? `#${lbl.order_number}` : `Etiqueta #${lbl.id}`);
                continue;
            }
            try {
                const bytes = base64ToBytes(lbl.file_base64);
                if (lbl.content_type === 'application/pdf') {
                    const srcDoc = await PDFDocument.load(bytes);
                    const pages = await mergedDoc.copyPages(srcDoc, srcDoc.getPageIndices());
                    for (const page of pages) {
                        mergedDoc.addPage(page);
                    }
                    addedCount++;
                    includedIds.push(lbl.id);
                } else if (lbl.content_type === 'image/png' || lbl.content_type === 'image/jpeg') {
                    const img = lbl.content_type === 'image/png'
                        ? await mergedDoc.embedPng(bytes)
                        : await mergedDoc.embedJpg(bytes);
                    const pageW = 288; // 4 in
                    const pageH = 432; // 6 in
                    const page = mergedDoc.addPage([pageW, pageH]);
                    const scale = Math.min(pageW / img.width, pageH / img.height);
                    const drawW = img.width * scale;
                    const drawH = img.height * scale;
                    page.drawImage(img, {
                        x: (pageW - drawW) / 2,
                        y: (pageH - drawH) / 2,
                        width: drawW,
                        height: drawH,
                    });
                    addedCount++;
                    includedIds.push(lbl.id);
                } else {
                    failedRefs.push(lbl.order_number ? `#${lbl.order_number}` : `Etiqueta #${lbl.id}`);
                }
            } catch {
                failedRefs.push(lbl.order_number ? `#${lbl.order_number}` : `Etiqueta #${lbl.id}`);
            }
        }

        if (addedCount === 0) {
            error.value = 'No se pudieron descargar los archivos de las etiquetas desde EasyPost.';
            return;
        }

        const mergedBytes = await mergedDoc.save();
        const blob = new Blob([new Uint8Array(mergedBytes)], { type: 'application/pdf' });
        const objectUrl = URL.createObjectURL(blob);
        const stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
        batchPdfBlob.value = blob;
        batchPdfUrl.value = objectUrl;
        batchPdfCount.value = addedCount;
        batchItems.value = labels.filter(label => includedIds.includes(label.id)).map(label => ({
            id: label.id, reprint: !!label.printed_at,
            description: `#${label.order_number || label.id} · ${label.customer_name || label.tracking_code || 'Envío manual'}`,
        }));
        batchPdfFilename.value = `etiquetas-4x6-${stamp}.pdf`;

        selectedLabelIds.value = [];
        notice.value = failedRefs.length
            ? `PDF 4×6 listo con ${addedCount} etiqueta(s). No se pudieron incluir: ${failedRefs.join(', ')}.`
            : allowReprint
                ? `PDF 4×6 listo con ${addedCount} etiqueta(s) para reimprimir.`
                : `PDF 4×6 listo con ${addedCount} etiqueta(s). Toca «Abrir / Imprimir PDF 4×6».`;
        await loadHistory(historyPage.value);

        const opened = window.open(objectUrl, '_blank');
        if (opened) reviewPrint(batchItems.value);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        printingBatch.value = false;
    }
}

async function printSelectedLabels() {
    await printLabelIds(selectedLabelIds.value, hasSelectedPrinted.value);
}

async function confirmBatchPrinted() {
    if (!root.value || !printedSelection.value.length || confirmingBatch.value) return;
    const endpoint = root.value;
    confirmingBatch.value = true;
    const failed: number[] = [];
    let confirmed = 0;
    for (const {id, reprint} of reviewing.value.filter(item => printedSelection.value.includes(item.id))) {
        try {
            const res = await api.post(`${endpoint}/shipments/${id}/mark-printed`, {reprint});
            if (root.value !== endpoint) break;
            if (purchasedShipment.value?.id === id) Object.assign(purchasedShipment.value, res.data.data);
            if (selectedOrder.value?.latest_shipment?.id === id) selectedOrder.value.latest_shipment.printed_at = res.data.data.printed_at;
            selectedLabelIds.value = selectedLabelIds.value.filter(value => value !== id);
            batchItems.value = batchItems.value.filter(item => item.id !== id);
            confirmed++;
        } catch {
            failed.push(id);
        }
    }
    reviewing.value = [];
    if (batchItems.value.length !== batchPdfCount.value) clearBatchPdf();
    notice.value = `${confirmed} etiqueta(s) confirmada(s) como impresas. Esto no confirma el despacho.`;
    error.value = failed.length ? `No se pudieron confirmar ${failed.length} etiqueta(s). Puedes volver a intentar.` : '';
    await Promise.all([loadHistory(1), loadPendingOrders()]);
    confirmingBatch.value = false;
}

async function reprintShipment(shipment: ShipmentRecord) {
    await printLabelIds([shipment.id], true);
}


async function pastePhoneInto(target: ShippingAddressForm) {
    const cleaned = await pasteCleanPhone('+1');
    if (cleaned) {
        target.phone = cleaned;
        notice.value = `Teléfono pegado: ${cleaned}`;
    }
}

function onPhonePaste(event: ClipboardEvent, target: ShippingAddressForm) {
    const raw = event.clipboardData?.getData('text') || '';
    if (!raw.trim()) return;
    const cleaned = extractCleanPhone(raw, '+1');
    if (cleaned && cleaned !== raw.trim()) {
        event.preventDefault();
        target.phone = cleaned;
    }
}

async function selectHistoryShipment(shipmentId: number) {
    selectedHistoryId.value = shipmentId;
    await nextTick();
    historyDetail.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    historyDetail.value?.focus({ preventScroll: true });
}

function shipmentReference(shipment: ShipmentRecord): string {
    if (shipment.order) return `Pedido #${shipment.order.basket_number || shipment.order.id}`;
    if (shipment.order_id) return `Pedido #${shipment.order_id}`;
    return `Envío manual #${shipment.id}`;
}

function shipmentStatus(shipment: ShipmentRecord): string {
    if (shipment.refund_status === 'submitted') return 'Reembolso pendiente';
    if (shipment.status === 'purchased') return trackingLabels[shipment.tracking_status || ''] || shipment.tracking_status || 'Etiqueta comprada';
    if (shipment.status === 'purchasing') return 'Compra por confirmar';
    if (shipment.status === 'voided') return 'Anulado';
    return 'Cotizado';
}

function eventSummary(ev: ShipmentEventItem): { message: string; location: string } {
    const detail = ev.payload?.detail || (Array.isArray(ev.payload?.result?.tracking_details) ? ev.payload.result.tracking_details.at(-1) : null);
    const message = detail?.message || (ev.event_type === 'tracker.created' ? 'Rastreador creado en EasyPost' : ev.event_type === 'tracker.updated' ? 'Actualización de rastreo recibida' : ev.event_type);
    const loc = detail?.tracking_location;
    const location = loc ? [loc.city, loc.state, loc.zip].filter(Boolean).join(', ') : '';
    return { message: String(message), location };
}

function formatDateTime(iso: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString('es', {timeZone: props.business?.timezone});
}

function labelDay(order?: PendingOrder) {
    const iso = order?.latest_shipment?.purchased_at;
    if (!iso) return 'Sin fecha';
    const zone = props.business?.timezone;
    const day = (date: Date) => date.toLocaleDateString('sv-SE', {timeZone: zone});
    const today = day(new Date());
    const yesterday = new Date(`${today}T00:00:00Z`);
    yesterday.setUTCDate(yesterday.getUTCDate() - 1);
    const date = new Date(iso);
    if (day(date) === today) return 'Hoy';
    if (day(date) === yesterday.toISOString().slice(0, 10)) return 'Ayer';
    return date.toLocaleDateString('es', {dateStyle: 'long', timeZone: zone});
}

const trackingLabels: Record<string, string> = {
    unknown: 'Pendiente',
    pre_transit: 'Etiqueta creada',
    in_transit: 'En tránsito',
    out_for_delivery: 'En reparto',
    delivered: 'Entregado',
    available_for_pickup: 'Listo para retiro',
    return_to_sender: 'Devuelto',
    failure: 'Incidencia',
    cancelled: 'Cancelado',
    error: 'Error',
};

function formatWeightLb(weightOz: number): string {
    const lb = Number((weightOz / 16).toFixed(2));
    return `${lb} lb`;
}

function applyPreset(presetId: string) {
    selectedPresetId.value = presetId;
    const found = settings.value?.package_presets.find(p => p.id === presetId);
    if (found) {
        const totalOz = Number(found.weight_oz) || 16;
        const wholeLb = Math.floor(totalOz / 16);
        const remOz = Number((totalOz - wholeLb * 16).toFixed(2));
        parcel.value = {
            length: Number(found.length),
            width: Number(found.width),
            height: Number(found.height),
            weight_lb: wholeLb > 0 || remOz === 0 ? wholeLb : 0,
            weight_oz_extra: remOz,
        };
    }
}

function addEditablePreset() {
    editablePresets.value.push({
        id: `pkg-${Date.now()}`,
        name: 'Nuevo paquete',
        length: 9,
        width: 9,
        height: 1,
        weight_oz: 16,
        weight_lb: 1,
    });
}

function removeEditablePreset(index: number) {
    editablePresets.value.splice(index, 1);
}

function loadKeylaPresets() {
    const keylaDefaults: PackagePreset[] = [
        { id: 'poly-9x9-2lb', name: 'Poly Bag 9×9 (2 lb)', length: 9, width: 9, height: 1, weight_oz: 32 },
        { id: 'poly-9x8-2lb', name: 'Poly Bag 9×8 (2 lb)', length: 9, width: 8, height: 1, weight_oz: 32 },
        { id: 'poly-9x8-1lb', name: 'Poly Bag 9×8 (1 lb)', length: 9, width: 8, height: 1, weight_oz: 16 },
        { id: 'poly-8x8-1lb', name: 'Poly Bag 8×8 (1 lb)', length: 8, width: 8, height: 1, weight_oz: 16 },
        { id: 'poly-7x7-1lb', name: 'Poly Bag 7×7 (1 lb)', length: 7, width: 7, height: 1, weight_oz: 16 },
        { id: 'poly-9x9-3lb', name: 'Poly Bag 9×9 (3 lb)', length: 9, width: 9, height: 1, weight_oz: 48 },
        { id: 'default-box', name: 'Caja estándar (6.5×10.5×1.5)', length: 6.5, width: 10.5, height: 1.5, weight_oz: 16 },
        { id: 'box-medium', name: 'Caja mediana (12×10×4)', length: 12, width: 10, height: 4, weight_oz: 32 },
    ];
    editablePresets.value = keylaDefaults.map(p => ({
        ...p,
        weight_lb: Number((p.weight_oz / 16).toFixed(2)),
    }));
    notice.value = 'Paquetes frecuentes de KeylaShop cargados. Pulsa «Guardar configuración» para aplicarlos.';
}

function applyCustomerToAddress(customer: any) {
    const s = customer?.shipping_address || {};
    const fallbackLine1 = s.line1 || s.street1 || customer?.address || '';
    toAddress.value = {
        name: customer?.full_name || s.name || '',
        street1: fallbackLine1,
        street2: s.line2 || s.street2 || '',
        city: s.city || '',
        state: s.state || '',
        zip: s.postal_code || s.zip || '',
        country: s.country || 'US',
        phone: customer?.phone || s.phone || '',
        email: customer?.email || s.email || '',
    };
}

async function searchCustomersForShipping() {
    if (!storeRoot.value) return;
    const q = customerQuery.value.trim();
    if (q.length < 2) {
        customerResults.value = [];
        return;
    }
    searchingCustomers.value = true;
    try {
        const res = await api.get(`${storeRoot.value}/customers`, { params: { q, status: 'active' } });
        customerResults.value = Array.isArray(res.data?.data) ? res.data.data.slice(0, 8) : [];
    } catch {
        customerResults.value = [];
    } finally {
        searchingCustomers.value = false;
    }
}

function onCustomerQueryInput() {
    clearTimeout(customerSearchTimer);
    customerSearchTimer = setTimeout(searchCustomersForShipping, 220);
}

function pickCustomerForShipping(customer: any) {
    oneTimeAddress.value = false;
    originalAddress.value = null;
    selectedCustomerId.value = customer.id;
    customerQuery.value = customer.full_name || '';
    customerResults.value = [];
    addressVerified.value = null;
    addressWarnings.value = [];
    addressLinkResult.value = null;
    applyCustomerToAddress(customer);
    notice.value = toAddress.value.street1
        ? `Datos de ${customer.full_name} autocompletados.`
        : `Cliente ${customer.full_name} seleccionado (sin dirección guardada; puedes escribirla o pedirla por WhatsApp).`;
}

async function reloadSelectedCustomer() {
    if (!storeRoot.value || !selectedCustomerId.value) return;
    busy.value = true;
    error.value = '';
    try {
        const fresh = (await api.get(`${storeRoot.value}/customers/${selectedCustomerId.value}`)).data.data;
        applyCustomerToAddress(fresh);
        notice.value = `Datos actualizados de ${fresh.full_name}.`;
        await loadPendingOrders();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function requestAddressByWhatsApp() {
    if (!storeRoot.value || !selectedCustomerId.value || generatingAddressLink.value) return;
    generatingAddressLink.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = (await api.post(`${storeRoot.value}/customers/${selectedCustomerId.value}/address-link`)).data.data;
        addressLinkResult.value = {
            url: res.url,
            whatsapp_url: res.whatsapp_url,
            customer_name: res.customer_name,
        };
        if (res.sent_via_api) {
            notice.value = `Enlace enviado por WhatsApp API a ${res.customer_name} y registrado en Mensajes WhatsApp.`;
        } else {
            window.open(res.whatsapp_url, '_blank', 'noopener,noreferrer');
            const extra = res.api_error ? ` (${res.api_error})` : '';
            notice.value = `No se pudo enviar directo por API${extra}; se abrió WhatsApp manual para ${res.customer_name}.`;
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        generatingAddressLink.value = false;
    }
}

function selectPendingOrder(order: PendingOrder) {
    selectedOrder.value = order;
    oneTimeAddress.value = false;
    originalAddress.value = null;
    selectedOrderId.value = order.id;
    selectedCustomerId.value = order.customer?.id ?? null;
    customerQuery.value = order.customer?.full_name || '';
    customerResults.value = [];
    addressLinkResult.value = null;
    addressVerified.value = null;
    addressWarnings.value = [];
    quotedShipment.value = null;
    quotedRates.value = [];
    purchasedShipment.value = order.latest_shipment
        ? {
            id: order.latest_shipment.id,
            order_id: order.id,
            customer_id: order.customer?.id ?? null,
            mode: order.latest_shipment.mode,
            status: order.latest_shipment.status,
            carrier: order.latest_shipment.carrier,
            service: order.latest_shipment.service,
            rate_amount: order.latest_shipment.rate_amount,
            currency: order.latest_shipment.currency,
            tracking_code: order.latest_shipment.tracking_code,
            tracking_status: order.latest_shipment.tracking_status,
            tracker_public_url: order.latest_shipment.tracker_public_url,
            label_url: order.latest_shipment.label_url,
            label_format: order.latest_shipment.label_format,
            refund_status: null,
            to_address: order.latest_shipment.to_address ?? order.customer?.shipping_address ?? null,
            purchased_at: order.latest_shipment.purchased_at,
            printed_at: order.latest_shipment.printed_at,
            created_at: order.latest_shipment.purchased_at,
            customer: order.customer ? { id: order.customer.id, full_name: order.customer.full_name, phone: order.customer.phone } : null,
        }
        : null;
    error.value = '';
    notice.value = '';
    if (order.latest_shipment?.to_address) {
        toAddress.value = { ...order.latest_shipment.to_address };
    } else if (order.customer) {
        applyCustomerToAddress(order.customer);
    } else {
        toAddress.value = {
            name: '',
            street1: '',
            street2: '',
            city: '',
            state: '',
            zip: '',
            country: 'US',
            phone: '',
            email: '',
        };
    }
    editingAddress.value = !hasCompleteAddress.value;
    mobileShowForm.value = true;
}

function startManualShipment() {
    selectedOrder.value = undefined;
    oneTimeAddress.value = false;
    originalAddress.value = null;
    selectedOrderId.value = null;
    selectedCustomerId.value = null;
    editingAddress.value = true;
    mobileShowForm.value = true;
    addressVerified.value = null;
    addressWarnings.value = [];
    quotedShipment.value = null;
    quotedRates.value = [];
    purchasedShipment.value = null;
    toAddress.value = {
        name: '',
        street1: '',
        street2: '',
        city: '',
        state: '',
        zip: '',
        country: 'US',
        phone: '',
        email: '',
    };
}

async function loadSettings(autoSwitchTab = false) {
    if (!root.value) return;
    try {
        const res = (await api.get(`${root.value}/settings`)).data.data as ShippingSettingsData;
        settings.value = res;
        if (autoSwitchTab && res.mode === 'production' && historyMode.value === '') {
            historyMode.value = 'production';
        }
        settingsForm.value = {
            mode: res.mode,
            test_api_key: '',
            production_api_key: '',
            webhook_secret: '',
            label_format: res.label_format,
            label_size: res.label_size,
            default_from_address: {
                name: res.default_from_address?.name || '',
                company: res.default_from_address?.company || '',
                street1: res.default_from_address?.street1 || '',
                street2: res.default_from_address?.street2 || '',
                city: res.default_from_address?.city || '',
                state: res.default_from_address?.state || '',
                zip: res.default_from_address?.zip || '',
                country: res.default_from_address?.country || 'US',
                phone: res.default_from_address?.phone || '',
                email: res.default_from_address?.email || '',
            },
        };
        editablePresets.value = (res.package_presets || []).map(p => ({
            ...p,
            weight_lb: Number(((Number(p.weight_oz) || 16) / 16).toFixed(2)),
        }));
        if (res.package_presets?.length && !selectedPresetId.value) {
            applyPreset(res.package_presets[0].id);
        }
        if (autoSwitchTab && !res.active_key_configured && canManageSettings.value) {
            activeTab.value = 'settings';
        }
    } catch (e) {
        error.value = errorMessage(e);
    }
}

async function loadPendingOrders(page = 1) {
    if (!root.value) return;
    const request = ++pendingOrdersRequest;
    ordersBusy.value = true;
    try {
        const res = await api.get(`${root.value}/pending-orders`, {
            params: {
                filter: orderFilter.value,
                queue: queue.value, page,
                payment: paymentFilter.value,
                q: orderSearch.value.trim() || undefined,
            },
        });
        if (request !== pendingOrdersRequest) return;
        pendingOrders.value = Array.isArray(res.data?.data) ? res.data.data : [];
        const current = pendingOrders.value.find(order => order.id === selectedOrderId.value);
        if (current) {
            selectedOrder.value = current;
            if (current.latest_shipment && purchasedShipment.value?.id === current.latest_shipment.id) {
                purchasedShipment.value.printed_at = current.latest_shipment.printed_at;
            }
        }
        orderPage.value = res.data?.meta?.current_page ?? 1;
        orderLastPage.value = res.data?.meta?.last_page ?? 1;
        queueCounts.value = res.data?.queue_counts ?? {};
        orderList.value?.scrollTo(0, 0);
        if (res.data?.counts) {
            orderCounts.value = res.data.counts;
        }
    } catch (e) {
        if (request === pendingOrdersRequest) error.value = errorMessage(e);
    } finally {
        if (request === pendingOrdersRequest) ordersBusy.value = false;
    }
}

async function loadHistory(targetPage = 1) {
    if (!root.value) return;
    loading.value = true;
    try {
        const res = await api.get(`${root.value}/shipments`, {
            params: {
                status: historyStatus.value || undefined,
                print_status: historyPrintStatus.value === 'shipped' ? 'all' : historyPrintStatus.value,
                dispatch_status: historyPrintStatus.value === 'shipped' ? 'shipped' : undefined,
                mode: historyMode.value || undefined,
                tracking_status: historyTracking.value || undefined,
                carrier: historyCarrier.value || undefined,
                q: historySearch.value.trim() || undefined,
                page: targetPage,
            },
        });
        shipments.value = Array.isArray(res.data?.data) ? res.data.data : [];
        historyPage.value = Number(res.data?.meta?.current_page || targetPage);
        historyLastPage.value = Math.max(1, Number(res.data?.meta?.last_page || 1));
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function saveSettings() {
    if (!root.value || busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            mode: settingsForm.value.mode,
            test_api_key: settingsForm.value.test_api_key.trim() || null,
            production_api_key: settingsForm.value.production_api_key.trim() || null,
            webhook_secret: settingsForm.value.webhook_secret.trim() || null,
            label_format: settingsForm.value.label_format,
            label_size: settingsForm.value.label_size,
            default_from_address: settingsForm.value.default_from_address,
            package_presets: editablePresets.value
                .filter(p => p.name.trim() !== '')
                .map(p => ({
                    id: p.id || `pkg-${Date.now()}`,
                    name: p.name.trim(),
                    length: Math.max(0.1, Number(p.length) || 1),
                    width: Math.max(0.1, Number(p.width) || 1),
                    height: Math.max(0.1, Number(p.height) || 1),
                    weight_oz: Math.max(0.1, Number(((Number(p.weight_lb) || 1) * 16).toFixed(2))),
                })),
        };
        const res = (await api.patch(`${root.value}/settings`, payload)).data.data as ShippingSettingsData;
        settings.value = res;
        editablePresets.value = (res.package_presets || []).map(p => ({
            ...p,
            weight_lb: Number(((Number(p.weight_oz) || 16) / 16).toFixed(2)),
        }));
        if (res.package_presets?.length) {
            applyPreset(res.package_presets[0].id);
        }
        settingsForm.value.test_api_key = '';
        settingsForm.value.production_api_key = '';
        settingsForm.value.webhook_secret = '';
        notice.value = 'Configuración de EasyPost guardada correctamente.';
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function testConnection() {
    if (!root.value || testingConnection.value) return;
    testingConnection.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = (await api.post(`${root.value}/test-connection`)).data.data;
        notice.value = res.message || 'Conexión verificada con EasyPost.';
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        testingConnection.value = false;
    }
}

async function verifyRecipientAddress() {
    if (!root.value || busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    addressWarnings.value = [];
    try {
        const res = (await api.post(`${root.value}/verify-address`, toAddress.value)).data.data;
        addressVerified.value = Boolean(res.verified);
        if (res.address) {
            toAddress.value = { ...toAddress.value, ...res.address };
        }
        if (Array.isArray(res.errors) && res.errors.length) {
            addressWarnings.value = res.errors.map((err: any) => err.message || String(err));
        }
        notice.value = res.verified
            ? 'Dirección verificada y normalizada por EasyPost.'
            : 'EasyPost devolvió observaciones sobre esta dirección. Revísala antes de comprar.';
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

function toggleOneTimeAddress() {
    if (oneTimeAddress.value) {
        originalAddress.value = { ...toAddress.value };
        toAddress.value = { ...toAddress.value, street1: '', street2: '', city: '', state: '', zip: '' };
        addressLinkResult.value = null;
    } else if (originalAddress.value) {
        toAddress.value = originalAddress.value;
        originalAddress.value = null;
    }
    addressVerified.value = null;
    addressWarnings.value = [];
}

watch(toAddress, () => {
    quotedShipment.value = null;
    quotedRates.value = [];
}, { deep: true, flush: 'sync' });

async function quoteRates() {
    if (!root.value || busy.value || (settings.value?.mode === 'production' && selectedExistingLabel.value)) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    quotedShipment.value = null;
    quotedRates.value = [];
    purchasedShipment.value = null;
    try {
        const destination = { ...toAddress.value };
        const orderId = selectedOrderId.value;
        const customerId = selectedCustomerId.value;
        const onlyThisOrder = oneTimeAddress.value;
        const res = (await api.post(`${root.value}/quote`, {
            order_id: orderId,
            customer_id: customerId,
            one_time_address: onlyThisOrder,
            to_address: destination,
            parcel: {
                length: parcel.value.length,
                width: parcel.value.width,
                height: parcel.value.height,
                weight: totalParcelOz.value,
            },
        })).data.data;
        if (selectedOrderId.value !== orderId || selectedCustomerId.value !== customerId
            || oneTimeAddress.value !== onlyThisOrder || JSON.stringify(toAddress.value) !== JSON.stringify(destination)) return;
        quotedShipment.value = res.shipment;
        quotedRates.value = Array.isArray(res.rates) ? res.rates : [];
        if (!quotedRates.value.length) {
            error.value = 'EasyPost no devolvió tarifas para esta dirección/paquete. Verifica el código postal y peso.';
        } else {
            const savedSuffix = res.customer_address_saved ? ' · Dirección guardada automáticamente en la ficha del cliente.' : '';
            notice.value = `Se encontraron ${quotedRates.value.length} tarifas disponibles.${savedSuffix}`;
        }
        if (res.customer_address_saved) {
            await loadPendingOrders();
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function buyLabel(rate: RateOption) {
    if (!root.value || !quotedShipment.value || busy.value) return;
    const modeLabel = quotedShipment.value.mode === 'production' ? 'PRODUCCIÓN (se cobrará en EasyPost)' : 'PRUEBAS (sin costo real)';
    if (!window.confirm(`¿Comprar etiqueta ${rate.carrier} ${rate.service} por ${amount(rate.rate, rate.currency)} en modo ${modeLabel}?`)) {
        return;
    }
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const bought = (await api.post(`${root.value}/shipments/${quotedShipment.value.id}/buy`, {
            rate_id: rate.id,
        })).data.data as ShipmentRecord;
        purchasedShipment.value = bought;
        quotedShipment.value = null;
        quotedRates.value = [];
        if (bought.mode === 'production' && bought.order_id) {
            labelQueue.value = 'unprinted';
            orderFilter.value = 'with_label';
        }
        notice.value = `¡Etiqueta comprada! Tracking: ${bought.tracking_code || 'generado'}.`;
        await Promise.all([loadPendingOrders(), loadHistory(1)]);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function recoverLabel(shipment: ShipmentRecord) {
    if (!root.value || !shipment.rate_id || busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const result = await api.post(`${root.value}/shipments/${shipment.id}/buy`, { rate_id: shipment.rate_id });
        if (result.data.data.mode === 'production' && shipment.order_id) {
            labelQueue.value = 'unprinted';
            orderFilter.value = 'with_label';
        }
        notice.value = 'Compra confirmada por EasyPost. La etiqueta está disponible.';
        await Promise.all([loadHistory(1), loadPendingOrders()]);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function refundShipment(shipment: ShipmentRecord) {
    if (!root.value || busy.value) return;
    if (!window.confirm(`¿Solicitar anulación y reembolso de la etiqueta ${shipment.tracking_code || `#${shipment.id}`}?`)) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const updated = (await api.post(`${root.value}/shipments/${shipment.id}/refund`)).data.data as ShipmentRecord;
        shipments.value = shipments.value.map(s => (s.id === updated.id ? updated : s));
        notice.value = `Solicitud de reembolso enviada (${updated.refund_status || 'submitted'}).`;
        await loadPendingOrders();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function refreshTracking(shipment: ShipmentRecord) {
    if (!root.value || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const updated = (await api.post(`${root.value}/shipments/${shipment.id}/refresh-tracking`)).data.data as ShipmentRecord;
        shipments.value = shipments.value.map(s => (s.id === updated.id ? updated : s));
        notice.value = `Estado actualizado: ${trackingLabels[updated.tracking_status || ''] || updated.tracking_status || 'pendiente'}.`;
        await loadPendingOrders();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

function openWhatsAppTracking(shipment: ShipmentRecord) {
    const phoneDigits = (shipment.customer?.phone || shipment.to_address?.phone || '').replace(/\D+/g, '');
    const name = shipment.customer?.full_name || shipment.to_address?.name || '';
    const dispatched = shipment.mode === 'production' && [
        'in_transit', 'out_for_delivery', 'delivered', 'available_for_pickup', 'return_to_sender',
    ].includes(shipment.tracking_status || '');
    const status = dispatched ? 'Tu pedido ha sido enviado.' : 'Tu pedido ya tiene guía de envío.';
    const carrier = shipment.carrier ? ` (${shipment.carrier})` : '';
    const link = shipment.tracker_public_url ? `\nPuedes consultar su estado desde este enlace: ${shipment.tracker_public_url}` : '';
    const msg = `${name ? `Hola, ${name}.` : 'Hola.'}\n${status}\nEsta es tu guía de envío${carrier}: ${shipment.tracking_code}${link}`;
    const base = phoneDigits ? `https://wa.me/${phoneDigits}` : 'https://wa.me/';
    window.open(`${base}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener,noreferrer');
}

async function pasteToAddress() {
    const text = await readClipboardText();
    if (!text) return;
    applyPastedToAddress(text);
}

function applyPastedToAddress(raw: string) {
    const p = parseAddressText(raw);
    toAddress.value = {
        ...toAddress.value,
        ...(p.name && !toAddress.value.name ? { name: p.name } : {}),
        ...(p.phone && !toAddress.value.phone ? { phone: p.phone } : {}),
        ...(p.email && !toAddress.value.email ? { email: p.email } : {}),
        ...(p.line1 ? { street1: p.line1 } : {}),
        ...(p.line2 ? { street2: p.line2 } : {}),
        ...(p.city ? { city: p.city } : {}),
        ...(p.state ? { state: p.state } : {}),
        ...(p.postal_code ? { zip: p.postal_code } : {}),
        ...(p.country ? { country: p.country } : {}),
    };
    addressVerified.value = null;
    notice.value = 'Dirección pegada y distribuida en los campos.';
}

function onToStreetPaste(event: ClipboardEvent) {
    const text = event.clipboardData?.getData('text') || '';
    if (looksLikeFullAddress(text)) {
        event.preventDefault();
        applyPastedToAddress(text);
    }
}

async function pasteFromAddress() {
    const text = await readClipboardText();
    if (!text) return;
    const p = parseAddressText(text);
    settingsForm.value.default_from_address = {
        ...settingsForm.value.default_from_address,
        ...(p.name ? { name: p.name } : {}),
        ...(p.phone ? { phone: p.phone } : {}),
        ...(p.email ? { email: p.email } : {}),
        ...(p.line1 ? { street1: p.line1 } : {}),
        ...(p.line2 ? { street2: p.line2 } : {}),
        ...(p.city ? { city: p.city } : {}),
        ...(p.state ? { state: p.state } : {}),
        ...(p.postal_code ? { zip: p.postal_code } : {}),
        ...(p.country ? { country: p.country } : {}),
    };
    notice.value = 'Dirección de origen pegada.';
}

async function copyText(val: string, label: string) {
    try {
        await navigator.clipboard.writeText(val);
        notice.value = `${label} copiado.`;
    } catch {
        error.value = `No se pudo copiar ${label}.`;
    }
}

watch([orderFilter, paymentFilter, queue], () => {
    pendingOrders.value = [];
    queueCounts.value = {};
    loadPendingOrders();
});
watch([historyStatus, historyPrintStatus, historyMode, historyTracking, historyCarrier], () => {
    selectedLabelIds.value = [];
    loadHistory(1);
});
watch(() => props.store?.id, async () => {
    selectedOrder.value = undefined;
    selectedOrderId.value = null;
    purchasedShipment.value = null;
    reviewing.value = [];
    clearBatchPdf();
    await loadSettings(true);
    await Promise.all([loadPendingOrders(), loadHistory(1)]);
});

onMounted(async () => {
    await loadSettings(true);
    await Promise.all([loadPendingOrders(), loadHistory(1)]);
});

onUnmounted(() => {
    clearBatchPdf();
});
</script>

<template>
    <div v-if="store" class="ship-shell">
        <!-- Top Status & Tabs Bar -->
        <section class="panel ship-header">
            <div class="ship-status-row">
                <div class="ship-status-badges">
                    <span class="ship-pill" :class="settings?.mode === 'production' ? 'is-prod' : 'is-test'">
                        {{ settings?.mode === 'production' ? 'MODO PRODUCCIÓN' : 'MODO PRUEBAS (TEST)' }}
                    </span>
                    <span class="ship-pill" :class="settings?.active_key_configured ? 'is-ok' : 'is-warn'">
                        {{ settings?.active_key_configured ? 'EasyPost conectado' : 'Falta API Key' }}
                    </span>
                </div>
                <div class="ship-tabs" role="tablist">
                    <button type="button" class="button" :class="activeTab === 'create' ? 'primary' : 'secondary'" @click="activeTab = 'create'; notice = ''; error = ''">
                        Crear etiqueta
                    </button>
                    <button type="button" class="button" :class="activeTab === 'history' ? 'primary' : 'secondary'" @click="activeTab = 'history'; notice = ''; error = ''; loadHistory(1)">
                        Imprimir y rastreo<template v-if="printableShipments.length"> ({{ printableShipments.length }})</template>
                    </button>
                    <button type="button" class="button" :class="activeTab === 'batches' ? 'primary' : 'secondary'" @click="activeTab = 'batches'; notice = ''; error = ''">
                        Lotes (SCAN Form)
                    </button>
                    <button v-if="canManageSettings" type="button" class="button ship-config-btn" :class="activeTab === 'settings' ? 'primary' : 'secondary'" title="Configuración EasyPost" @click="activeTab = 'settings'; notice = ''; error = ''">
                        ⚙️ Config
                    </button>
                </div>
            </div>
            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
        </section>

        <!-- TAB 1: Create / Quote Label -->
        <div v-if="activeTab === 'create'" class="ship-workspace" :class="{ 'is-mobile-form': mobileShowForm }">
            <section class="panel ship-orders-col">
                <div class="ship-col-head">
                    <h3>Pedidos de envío</h3>
                    <button type="button" class="text-button" @click="startManualShipment">+ Envío manual</button>
                </div>
                <div class="ship-search-row">
                    <input v-model="orderSearch" type="search" placeholder="Buscar pedido o clienta…" @input="loadPendingOrders()" />
                </div>
                <p class="muted">Cada pedido aparece en una sola categoría; «Todos» los incluye a todos.</p>
                <div class="ship-order-filters ship-pill-scroll" role="group" aria-label="Filtrar pedidos por estado de envío">
                    <button type="button" class="ship-filter-pill is-without-label" :class="{ active: orderFilter === 'without_label' }" @click="orderFilter = 'without_label'">
                        Sin etiqueta ({{ orderCounts.without_label }})
                    </button>
                    <button type="button" class="ship-filter-pill is-with-label" :class="{ active: orderFilter === 'with_label' }" @click="orderFilter = 'with_label'">
                        Con etiqueta ({{ orderCounts.with_label }})
                    </button>
                    <button type="button" class="ship-filter-pill" :class="{ active: orderFilter === 'shipped' }" @click="orderFilter = 'shipped'">
                        Enviados ({{ orderCounts.shipped }})
                    </button>
                    <button type="button" class="ship-filter-pill" :class="{ active: orderFilter === 'all' }" @click="orderFilter = 'all'">
                        Todos ({{ orderCounts.all }})
                    </button>
                </div>
                <div v-if="orderFilter === 'with_label' || orderFilter === 'without_label'" class="ship-order-filters" role="group" aria-label="Cola de trabajo">
                    <button v-for="[key, text] in queueOptions" :key="key" type="button" class="ship-filter-pill"
                        :class="{active: queue === key}" :aria-pressed="queue === key"
                        @click="orderFilter === 'with_label' ? labelQueue = key : addressQueue = key">
                        {{ text }}<template v-if="queueCounts[key] != null"> ({{ queueCounts[key] }})</template>
                    </button>
                    <button type="button" class="ship-filter-pill" :disabled="ordersBusy" @click="loadPendingOrders()">Actualizar</button>
                </div>
                <button v-if="orderFilter === 'with_label' && pageLabels.length" type="button" class="button primary"
                    :disabled="ordersBusy || printingBatch" @click="printLabelIds(pageLabels)">
                    {{ printingBatch ? 'Preparando…' : `Imprimir pendientes de esta página (${pageLabels.length})` }}
                </button>
                <div v-if="batchPdfUrl" class="ship-actions-row">
                    <button type="button" class="button secondary" @click="openBatchPdf">Abrir PDF ({{ batchPdfCount }})</button>
                    <button type="button" class="button secondary" @click="reviewPrint(batchItems)">Confirmar impresión</button>
                    <button type="button" class="button secondary" @click="clearBatchPdf">Cerrar PDF</button>
                </div>
                <div v-if="orderLastPage > 1" class="ship-pagination">
                    <button type="button" class="button secondary" :disabled="ordersBusy || orderPage <= 1" @click="loadPendingOrders(orderPage - 1)">Anterior</button>
                    <span>{{ orderPage }} / {{ orderLastPage }}</span>
                    <button type="button" class="button secondary" :disabled="ordersBusy || orderPage >= orderLastPage" @click="loadPendingOrders(orderPage + 1)">Siguiente</button>
                </div>
                <div v-if="!pendingOrders.length" class="muted ship-empty" role="status">{{ ordersBusy ? 'Cargando…' : 'No hay pedidos en este filtro.' }}</div>
                <div v-else ref="orderList" class="ship-order-list">
                    <template v-for="(order, index) in pendingOrders" :key="order.id">
                    <strong v-if="orderFilter === 'with_label' && (!index || labelDay(order) !== labelDay(pendingOrders[index - 1]))" class="ship-day">{{ labelDay(order) }}</strong>
                    <button
                        type="button"
                        class="ship-order-card"
                        :class="{ 'is-selected': selectedOrderId === order.id }"
                        :aria-pressed="selectedOrderId === order.id"
                        @click="selectPendingOrder(order)"
                    >
                        <span class="ship-card-body">
                            <span class="ship-order-top">
                                <span class="ship-card-heading">
                                    <span class="ship-card-id">#{{ order.number }}</span>
                                    <span v-if="order.latest_shipment?.purchased_at" class="ship-card-date">Etiqueta creada: <time :datetime="order.latest_shipment.purchased_at">{{ formatDateTime(order.latest_shipment.purchased_at) }}</time></span>
                                    <span v-else-if="order.created_at" class="ship-card-date">Pedido: <time :datetime="order.created_at">{{ formatDateTime(order.created_at) }}</time></span>
                                </span>
                                <span class="ship-card-total"><small>Total</small><strong class="ship-price">{{ amount(order.grand_total, order.currency) }}</strong></span>
                            </span>
                            <span class="ship-order-badges">
                                <span v-if="orderFilter === 'without_label'" class="ship-mini-pill" :class="order.address_ready ? 'is-prod' : 'is-warn'">{{ order.address_ready ? 'Dirección completa' : 'Esperando dirección' }}</span>
                                <span v-if="order.latest_shipment" class="ship-mini-pill" :class="order.latest_shipment.printed_at ? 'is-prod' : 'is-warn'">
                                    {{ order.latest_shipment.printed_at ? `Impresa: ${formatDateTime(order.latest_shipment.printed_at)}` : 'Pendiente de impresión' }}
                                </span>
                                <span class="ship-mini-pill" :class="order.paid ? 'is-prod' : 'is-warn'">
                                    {{ order.paid ? 'Pagado' : Number(order.paid_total) > 0 ? 'Abono parcial' : 'Pendiente de pago' }}
                                </span>
                                <span v-if="order.order_kind === 'reservation'" class="ship-mini-pill is-test">
                                    {{ order.closed ? 'Cerrado' : 'Abierto' }}
                                </span>
                                <span v-if="order.invoice_generated" class="ship-mini-pill is-test">
                                    {{ order.invoice_sent ? 'Factura enviada' : 'Factura generada' }}
                                </span>
                            </span>
                            <span v-if="!order.paid && order.pending_total != null" class="ship-card-date">Saldo pendiente: {{ amount(order.pending_total, order.currency) }}</span>
                            <span class="ship-card-customer">
                                <span class="ship-card-person"><span class="ship-card-avatar" aria-hidden="true">{{ customerInitials(order.customer?.full_name) }}</span><span class="ship-order-name">{{ order.customer?.full_name || 'Sin cliente' }}</span></span>
                                <span class="ship-card-address">{{ order.customer?.shipping_address?.street1 || 'Sin dirección guardada' }}</span>
                            </span>
                        </span>
                        <span class="ship-card-footer">
                            <span class="ship-card-meta">
                            <span class="ship-mini-pill">Etiqueta: {{ order.latest_shipment ? 'creada' : 'sin crear' }}</span>
                            <span class="ship-mini-pill">Despacho: {{ order.dispatch_source === 'carrier' ? 'confirmado por transportista' : order.dispatch_source === 'manual' ? 'confirmado manualmente' : order.dispatch_source === 'unverified' ? 'por verificar' : 'pendiente' }}</span>
                            <span v-if="order.latest_shipment" class="ship-mini-pill">Rastreo: {{ trackingLabels[order.latest_shipment.tracking_status || ''] || 'información pendiente' }}</span>
                            <span v-if="order.latest_shipment?.tracking_code" class="ship-card-tracking">{{ order.latest_shipment.carrier }} · {{ order.latest_shipment.tracking_code }}</span>
                            </span>
                        </span>
                    </button>
                    </template>
                </div>
            </section>

            <section class="panel ship-form-col">
                <div class="ship-mobile-back">
                    <button type="button" class="button secondary" @click="mobileShowForm = false">← Pedidos</button>
                    <strong>{{ selectedOrderId ? `Pedido #${selectedOrder?.number || selectedOrderId}` : 'Envío manual' }}</strong>
                </div>

                <div v-if="!settings?.active_key_configured" class="notice">
                    Todavía no has guardado tu <strong>API Key de EasyPost</strong>. Ve a <strong>⚙️ Config</strong>, pega tu API Key y pulsa Guardar.
                </div>
                <div v-if="selectedOrder" class="ship-purchased-box" aria-label="Estado del pedido seleccionado">
                    <strong>Pedido #{{ selectedOrder.number }}</strong>
                    <p>Etiqueta: {{ selectedOrder.latest_shipment ? 'creada' : 'sin crear' }} · Impresión: {{ selectedOrder.latest_shipment ? (selectedOrder.latest_shipment.printed_at ? 'confirmada' : 'pendiente') : 'sin etiqueta' }}</p>
                    <p v-if="selectedOrder.latest_shipment?.printed_at">Impresa: {{ formatDateTime(selectedOrder.latest_shipment.printed_at) }}</p>
                    <p>Despacho: {{ selectedOrder.dispatch_source === 'carrier' ? 'confirmado por transportista' : selectedOrder.dispatch_source === 'manual' ? 'confirmado manualmente' : selectedOrder.dispatch_source === 'unverified' ? 'por verificar' : 'pendiente' }}<template v-if="selectedOrder.latest_shipment"> · Rastreo: {{ trackingLabels[selectedOrder.latest_shipment.tracking_status || ''] || 'información pendiente' }}</template></p>
                </div>

                <!-- Purchased label result -->
                <article v-if="purchasedShipment" class="ship-purchased-box">
                    <div class="ship-col-head">
                        <strong>Etiqueta lista · {{ purchasedShipment.carrier }} {{ purchasedShipment.service }}</strong>
                        <span class="ship-pill" :class="purchasedShipment.mode === 'production' ? 'is-prod' : 'is-test'">
                            {{ purchasedShipment.mode === 'production' ? 'Producción' : 'Prueba' }}
                        </span>
                    </div>
                    <p>Tracking: <strong>{{ purchasedShipment.tracking_code }}</strong> · Costo: <strong class="ship-price">{{ amount(purchasedShipment.rate_amount || '0', purchasedShipment.currency) }}</strong></p>
                    <div class="ship-actions-row">
                        <a v-if="purchasedShipment.label_url" :href="purchasedShipment.label_url" @click="reviewSingle(purchasedShipment)" target="_blank" rel="noopener noreferrer" class="button primary">
                            {{ purchasedShipment.printed_at ? 'Reimprimir / Descargar etiqueta 4×6' : 'Imprimir / Descargar etiqueta 4×6' }}
                        </a>
                        <button v-if="purchasedShipment.label_url && !purchasedShipment.printed_at" type="button" class="button secondary" @click="reviewSingle(purchasedShipment)">Confirmar que ya imprimí</button>
                        <a v-if="purchasedShipment.tracker_public_url" :href="purchasedShipment.tracker_public_url" target="_blank" rel="noopener noreferrer" class="button secondary">
                            Ver rastreo
                        </a>
                        <button v-if="purchasedShipment.tracking_code" type="button" class="button secondary" @click="openWhatsAppTracking(purchasedShipment)">
                            Compartir guía por WhatsApp
                        </button>
                    </div>
                </article>

                <div v-if="!selectedOrderId" class="ship-customer-picker">
                    <label>
                        Seleccionar cliente (autocompleta su dirección)
                        <input
                            v-model="customerQuery"
                            type="search"
                            placeholder="Escribe nombre o teléfono del cliente…"
                            autocomplete="off"
                            @input="onCustomerQueryInput"
                        />
                    </label>
                    <p v-if="searchingCustomers" class="muted ship-empty">Buscando clientes…</p>
                    <div v-else-if="customerResults.length" class="ship-customer-results">
                        <button
                            v-for="c in customerResults"
                            :key="c.id"
                            type="button"
                            class="ship-customer-option"
                            @click="pickCustomerForShipping(c); editingAddress = !hasCompleteAddress"
                        >
                            <strong>{{ c.full_name }}</strong>
                            <small class="muted">{{ c.phone || 'Sin teléfono' }} · {{ c.shipping_address?.line1 || c.address || 'Sin dirección' }}</small>
                        </button>
                    </div>
                </div>

                <!-- Destination Card (Summary when complete, full form when editing or missing) -->
                <div class="ship-section-card">
                    <div class="ship-col-head">
                        <div class="ship-dest-summary">
                            <h3>{{ selectedOrderId ? `Destino · Pedido #${pendingOrders.find(o => o.id === selectedOrderId)?.number || selectedOrderId}` : 'Dirección de destino' }}</h3>
                            <template v-if="hasCompleteAddress && !editingAddress && !oneTimeAddress">
                                <p class="ship-dest-name">{{ toAddress.name }}<template v-if="toAddress.phone"> · {{ toAddress.phone }}</template></p>
                                <p class="muted ship-empty">{{ [toAddress.street1, toAddress.street2, toAddress.city, toAddress.state, toAddress.zip, toAddress.country].filter(Boolean).join(', ') }}</p>
                            </template>
                        </div>
                        <div class="ship-actions-row">
                            <button v-if="hasCompleteAddress" type="button" class="button secondary ship-compact-btn" @click="editingAddress = !editingAddress">
                                {{ editingAddress ? 'Ocultar campos' : 'Editar' }}
                            </button>
                            <button type="button" class="button secondary ship-compact-btn" @click="pasteToAddress">
                                📋 Pegar
                            </button>
                            <button
                                v-if="selectedCustomerId && !oneTimeAddress"
                                type="button"
                                class="button secondary ship-compact-btn"
                                :disabled="generatingAddressLink"
                                @click="requestAddressByWhatsApp"
                            >
                                {{ generatingAddressLink ? 'Generando…' : '💬 WhatsApp' }}
                            </button>
                            <button v-if="canCreate" type="button" class="button secondary ship-compact-btn" :disabled="busy || !settings?.active_key_configured || !toAddress.street1" @click="verifyRecipientAddress">
                                ✓ Verificar
                            </button>
                        </div>
                    </div>

                    <div v-if="addressLinkResult" class="ship-addr-link-box">
                        <strong>Enlace de dirección listo para {{ addressLinkResult.customer_name }}</strong>
                        <div class="ship-actions-row">
                            <a :href="addressLinkResult.whatsapp_url" target="_blank" rel="noopener noreferrer" class="button primary">Abrir WhatsApp</a>
                            <button type="button" class="button secondary" @click="copyText(addressLinkResult.url, 'Enlace de dirección')">Copiar enlace</button>
                            <button type="button" class="button secondary" :disabled="busy" @click="reloadSelectedCustomer">Recargar dirección</button>
                        </div>
                    </div>
                    <p v-if="addressVerified === true" class="notice success">Dirección verificada por EasyPost.</p>
                    <p v-else-if="addressVerified === false" class="notice error">Observaciones: {{ addressWarnings.join(' · ') || 'Verifica calle y código postal.' }}</p>

                    <template v-if="!hasCompleteAddress || editingAddress || oneTimeAddress">
                        <label v-if="canCreate && selectedOrderId && !selectedExistingLabel" class="check-label ship-one-time-address">
                            <input v-model="oneTimeAddress" type="checkbox" :disabled="busy || generatingAddressLink" @change="toggleOneTimeAddress" />
                            Usar otra dirección solo para este pedido
                        </label>
                        <p v-if="oneTimeAddress" class="muted ship-empty">Escribe o pega el destino. La dirección habitual de la clienta no cambiará.</p>

                        <div class="ship-grid-2">
                            <label>Nombre destinatario<input v-model="toAddress.name" maxlength="120" required /></label>
                            <label>Teléfono
                                <div class="ship-inline-copy">
                                    <input v-model="toAddress.phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+1..." @paste="onPhonePaste($event, toAddress)" />
                                    <button type="button" class="button secondary ship-paste-mini" @click="pastePhoneInto(toAddress)">📋 Pegar</button>
                                </div>
                            </label>
                            <label class="ship-span-2">Calle y número (Street 1)<input v-model="toAddress.street1" maxlength="160" required @paste="onToStreetPaste" /></label>
                            <label>Apt / Unidad (Street 2)<input v-model="toAddress.street2" maxlength="160" /></label>
                            <label>Ciudad<input v-model="toAddress.city" maxlength="120" required /></label>
                            <label>Estado<input v-model="toAddress.state" maxlength="60" placeholder="NY, FL, NJ…" required /></label>
                            <label>Código postal (ZIP)<input v-model="toAddress.zip" maxlength="30" required /></label>
                            <label>País<input v-model="toAddress.country" maxlength="10" placeholder="US" required /></label>
                            <label>Correo<input v-model="toAddress.email" type="email" maxlength="190" /></label>
                        </div>
                    </template>
                </div>

                <!-- Package & Weight Card -->
                <div class="ship-section-card">
                    <h3>Paquete y peso</h3>
                    <div v-if="settings?.package_presets?.length" class="ship-preset-chips ship-pill-scroll" role="group" aria-label="Paquetes predefinidos">
                        <button
                            v-for="p in settings.package_presets"
                            :key="p.id"
                            type="button"
                            class="ship-filter-pill"
                            :class="{ active: selectedPresetId === p.id }"
                            @click="applyPreset(p.id)"
                        >
                            {{ p.name }} ({{ p.length }}×{{ p.width }})
                        </button>
                    </div>
                    <div class="ship-weight-row">
                        <label class="ship-weight-label">
                            <span>Peso (lb)</span>
                            <div class="ship-stepper">
                                <button type="button" class="button secondary ship-step-btn" @click="stepWeightLb(-0.5)">−</button>
                                <input v-model.number="parcel.weight_lb" type="number" step="0.1" min="0" placeholder="Ej. 1.5" />
                                <button type="button" class="button secondary ship-step-btn" @click="stepWeightLb(0.5)">+</button>
                            </div>
                        </label>
                        <button type="button" class="text-button" @click="showAdvancedDims = !showAdvancedDims">
                            {{ showAdvancedDims ? '▾ Ocultar medidas y oz' : '▸ Medidas exactas y onzas' }}
                        </button>
                    </div>
                    <div v-if="showAdvancedDims" class="ship-grid-4">
                        <label>Largo (in)<input v-model.number="parcel.length" type="number" step="0.1" min="0.1" /></label>
                        <label>Ancho (in)<input v-model.number="parcel.width" type="number" step="0.1" min="0.1" /></label>
                        <label>Alto (in)<input v-model.number="parcel.height" type="number" step="0.1" min="0.1" /></label>
                        <label>Onzas extra (oz)<input v-model.number="parcel.weight_oz_extra" type="number" step="0.1" min="0" placeholder="0" /></label>
                    </div>
                    <p class="muted ship-empty">Total: <strong>{{ (totalParcelOz / 16).toFixed(2) }} lb</strong> ({{ totalParcelOz }} oz) · {{ parcel.length }}×{{ parcel.width }}×{{ parcel.height }} in</p>
                </div>

                <div class="ship-actions-row ship-cta-bar">
                    <button
                        v-if="canCreate"
                        type="button"
                        class="button primary ship-cta-main"
                        :disabled="busy || (settings?.mode === 'production' && !!selectedExistingLabel) || !settings?.active_key_configured || !toAddress.name || !toAddress.street1 || !toAddress.city || !toAddress.state || !toAddress.zip"
                        @click="quoteRates"
                    >
                        {{ busy ? 'Consultando EasyPost…' : 'Cotizar tarifas en vivo' }}
                    </button>
                    <template v-if="settings?.mode === 'production' && selectedExistingLabel">
                        <span class="muted">Este pedido ya tiene etiqueta.</span>
                        <a v-if="selectedExistingLabel.label_url" :href="selectedExistingLabel.label_url" target="_blank" rel="noopener noreferrer" class="button secondary">Abrir etiqueta existente</a>
                    </template>
                </div>

                <!-- Quoted rates -->
                <section v-if="quotedRates.length" class="ship-rates" aria-label="Tarifas disponibles">
                    <h3>Tarifas disponibles ({{ quotedShipment?.mode === 'production' ? 'Producción' : 'Modo Pruebas' }})</h3>
                    <div class="ship-rate-list">
                        <article v-for="(rate, rIdx) in quotedRates" :key="rate.id" class="ship-rate-card" :class="{ 'is-best': rIdx === 0 }">
                            <div class="ship-rate-info">
                                <strong>{{ rate.carrier }} · {{ rate.service }} <span v-if="rIdx === 0" class="ship-mini-pill is-prod">Más económica</span></strong>
                                <small class="muted">{{ rate.delivery_days ? `Entrega estimada: ${rate.delivery_days} ${rate.delivery_days === 1 ? 'día' : 'días'}` : 'Plazo según carrier' }}</small>
                            </div>
                            <div class="ship-rate-buy">
                                <strong class="ship-price">{{ amount(rate.rate, rate.currency) }}</strong>
                                <button type="button" class="button primary" :disabled="busy" @click="buyLabel(rate)">
                                    Comprar · {{ amount(rate.rate, rate.currency) }}
                                </button>
                            </div>
                        </article>
                    </div>
                </section>
            </section>
        </div>

        <!-- TAB 2: History & Tracking -->
        <section v-else-if="activeTab === 'history'" class="panel ship-history">
            <div class="ship-history-topbar">
                <div class="ship-order-filters" role="group" aria-label="Filtro de impresión de etiquetas">
                    <button
                        type="button"
                        class="ship-filter-pill"
                        :class="{ active: historyPrintStatus === 'unprinted' }"
                        :aria-pressed="historyPrintStatus === 'unprinted'"
                        @click="historyPrintStatus = 'unprinted'"
                    >
                        Pendientes de imprimir
                    </button>
                    <button
                        type="button"
                        class="ship-filter-pill"
                        :class="{ active: historyPrintStatus === 'printed' }"
                        :aria-pressed="historyPrintStatus === 'printed'"
                        @click="historyPrintStatus = 'printed'"
                    >
                        Impresas
                    </button>
                    <button
                        type="button"
                        class="ship-filter-pill"
                        :class="{ active: historyPrintStatus === 'shipped' }"
                        :aria-pressed="historyPrintStatus === 'shipped'"
                        @click="historyPrintStatus = 'shipped'"
                    >
                        Enviados
                    </button>
                    <button
                        type="button"
                        class="ship-filter-pill"
                        :class="{ active: historyPrintStatus === 'all' }"
                        :aria-pressed="historyPrintStatus === 'all'"
                        @click="historyPrintStatus = 'all'"
                    >
                        Todas
                    </button>
                </div>
                <div class="ship-search-row ship-history-search">
                    <input v-model="historySearch" type="search" placeholder="Buscar tracking, carrier o clienta…" @keyup.enter="loadHistory(1)" />
                    <button type="button" class="button secondary ship-filter-toggle" :aria-expanded="showHistoryFilters" @click="showHistoryFilters = !showHistoryFilters">
                        Filtros{{ activeHistoryFilterCount ? ` (${activeHistoryFilterCount})` : '' }} ▾
                    </button>
                    <button type="button" class="button secondary ship-compact-btn" :disabled="loading" @click="loadHistory(1)">Buscar</button>
                </div>
            </div>
            <p class="muted">Abrir o preparar el PDF no confirma la impresión. Después de imprimir, marca cada etiqueta como impresa. Impresión y despacho son estados separados.</p>

            <div v-if="showHistoryFilters" class="ship-history-filters ship-collapsible-box">
                <select v-model="historyStatus">
                    <option value="">Todas las etiquetas</option>
                    <option value="purchased">Compradas</option>
                    <option value="purchasing">Pendientes de confirmación</option>
                    <option value="voided">Anuladas / Reembolsadas</option>
                    <option value="quoted">Solo cotizadas</option>
                </select>
                <select v-model="historyTracking">
                    <option value="">Todos los rastreos</option>
                    <option value="pre_transit">Etiqueta creada</option>
                    <option value="in_transit">En tránsito</option>
                    <option value="out_for_delivery">En reparto</option>
                    <option value="delivered">Entregado</option>
                    <option value="issue">Devuelto / Incidencia</option>
                </select>
                <select v-model="historyCarrier">
                    <option value="">Todos los carriers</option>
                    <option value="USPS">USPS</option>
                    <option value="UPS">UPS</option>
                    <option value="FedEx">FedEx</option>
                    <option value="DHL">DHL</option>
                    <option value="CanadaPost">Canada Post</option>
                </select>
                <select v-model="historyMode">
                    <option value="">Test y Producción</option>
                    <option value="test">Solo Pruebas</option>
                    <option value="production">Solo Producción</option>
                </select>
            </div>

            <div v-if="batchPdfUrl" class="ship-purchased-box" role="status">
                <p><strong>PDF 4×6 listo con {{ batchPdfCount }} etiqueta(s)</strong></p>
                <div class="ship-actions-row">
                    <button type="button" class="button primary" @click="openBatchPdf">
                        🖨 Abrir / Imprimir PDF 4×6 ({{ batchPdfCount }})
                    </button>
                    <button type="button" class="button secondary" @click="downloadBatchPdf">
                        Descargar PDF
                    </button>
                    <button v-if="batchItems.length" type="button" class="button secondary" :disabled="confirmingBatch" @click="reviewPrint(batchItems)">
                        Confirmar impresión de {{ batchItems.length }} etiqueta(s)
                    </button>
                    <button type="button" class="button secondary" @click="clearBatchPdf">Cerrar</button>
                </div>
            </div>

            <div class="ship-batch-bar">
                <template v-if="selectableShipments.length || selectedLabelIds.length">
                    <button type="button" class="button secondary" :disabled="printingBatch || !selectableShipments.length" @click="selectAllSelectableLabels">
                        {{ historyPrintStatus === 'unprinted' ? `Seleccionar pendientes (${selectableShipments.length})` : `Seleccionar todas (${selectableShipments.length})` }}
                    </button>
                    <button v-if="selectedLabelIds.length" type="button" class="button secondary" :disabled="printingBatch" @click="clearLabelSelection">
                        Limpiar selección
                    </button>
                    <button type="button" class="button primary" :disabled="printingBatch || !selectedLabelIds.length" @click="printSelectedLabels">
                        {{ printingBatch ? 'Preparando etiquetas…' : hasSelectedPrinted ? `🖨 Reimprimir seleccionadas (${selectedLabelIds.length})` : `🖨 Imprimir seleccionadas (${selectedLabelIds.length})` }}
                    </button>
                </template>
                <span v-else class="muted ship-empty">
                    No hay etiquetas compradas en esta vista.
                </span>
            </div>

            <p v-if="loading" class="muted">Cargando historial de envíos…</p>
            <p v-else-if="!shipments.length" class="muted">No hay envíos con estos filtros.</p>
            <div v-else class="basket-grid-container">
                <section class="basket-grid" aria-label="Envíos del historial">
                    <div
                        v-for="shipment in shipments"
                        :key="shipment.id"
                        class="basket-card ship-history-choice"
                        :class="{ selected: shipment.id === selectedHistoryId || selectedLabelIds.includes(shipment.id) }"
                        role="button"
                        tabindex="0"
                        :aria-pressed="shipment.id === selectedHistoryId"
                        @click="selectHistoryShipment(shipment.id)"
                        @keydown.enter.prevent="selectHistoryShipment(shipment.id)"
                        @keydown.space.prevent="selectHistoryShipment(shipment.id)"
                    >
                        <div class="ship-history-card-top">
                            <small>{{ shipment.mode === 'production' ? 'Producción' : 'Pruebas' }} · Etiqueta #{{ shipment.id }}</small>
                            <label v-if="shipment.status === 'purchased' && shipment.label_url" class="ship-batch-check" @click.stop>
                                <input
                                    type="checkbox"
                                    :checked="selectedLabelIds.includes(shipment.id)"
                                    @change="toggleLabelSelection(shipment.id)"
                                />
                                <span>{{ isShipmentPrinted(shipment) ? 'Reimprimir' : 'Imprimir' }}</span>
                            </label>
                        </div>
                        <strong class="basket-number">{{ shipmentReference(shipment) }}</strong>
                        <small v-if="shipment.purchased_at">Etiqueta creada: <time :datetime="shipment.purchased_at">{{ formatDateTime(shipment.purchased_at) }}</time></small>
                        <small v-if="shipment.printed_at">Impresa: <time :datetime="shipment.printed_at">{{ formatDateTime(shipment.printed_at) }}</time></small>
                        <small>Impresión: {{ isShipmentPrinted(shipment) ? 'confirmada' : 'pendiente' }}</small>
                        <small>Despacho: {{ dispatchLabel(shipment) }}</small>
                        <small>Rastreo: {{ trackingLabels[shipment.tracking_status || ''] || 'información pendiente' }}</small>
                        <small v-if="shipment.order?.created_at" class="muted">
                            Pedido creado: <time :datetime="shipment.order.created_at">{{ formatDateTime(shipment.order.created_at) }}</time>
                        </small>
                        <strong class="basket-customer-name">{{ shipment.customer?.full_name || shipment.to_address?.name || 'Destinatario' }}</strong>
                        <span v-if="shipment.carrier">{{ shipment.carrier }} {{ shipment.service }}</span>
                        <span class="basket-flags">
                            <span>{{ shipmentStatus(shipment) }}</span>
                            <span v-if="isShipmentPrinted(shipment)" class="ship-printed-tag">Impresa</span>
                        </span>
                        <span v-if="shipment.id === selectedHistoryId" class="basket-selection" aria-hidden="true">✓</span>
                    </div>
                </section>
            </div>
            <div v-if="historyLastPage > 1" class="ship-pagination">
                <button type="button" class="button secondary" :disabled="historyPage <= 1 || loading" @click="loadHistory(historyPage - 1)">Anterior</button>
                <span>Página {{ historyPage }} de {{ historyLastPage }}</span>
                <button type="button" class="button secondary" :disabled="historyPage >= historyLastPage || loading" @click="loadHistory(historyPage + 1)">Siguiente</button>
            </div>
            <p v-if="!loading && shipments.length && !selectedHistoryShipment" class="muted">Toca cualquier pedido para ver su rastreo, reembolsar o reimprimir la etiqueta.</p>
                <article v-if="selectedHistoryShipment" class="ship-history-card" aria-labelledby="ship-history-detail-title">
                    <div class="ship-history-top">
                        <div class="ship-status-badges">
                            <h3 id="ship-history-detail-title" ref="historyDetail" tabindex="-1">Rastreo · {{ shipmentReference(selectedHistoryShipment) }}</h3>
                            <span class="ship-pill" :class="selectedHistoryShipment.mode === 'production' ? 'is-prod' : 'is-test'">{{ selectedHistoryShipment.mode === 'production' ? 'Producción' : 'Pruebas' }}</span>
                            <span class="ship-pill is-neutral">{{ shipmentStatus(selectedHistoryShipment) }}</span>
                            <span v-if="selectedHistoryShipment.printed_at" class="ship-pill is-ok">Impresa · {{ formatDateTime(selectedHistoryShipment.printed_at) }}</span>
                            <span v-else-if="isShipmentPrinted(selectedHistoryShipment)" class="ship-pill is-ok">Impresa</span>
                        </div>
                        <strong v-if="selectedHistoryShipment.rate_amount" class="ship-price">{{ amount(selectedHistoryShipment.rate_amount, selectedHistoryShipment.currency) }}</strong>
                    </div>
                    <p class="muted ship-history-meta">
                        {{ selectedHistoryShipment.carrier || '—' }} {{ selectedHistoryShipment.service || '' }}
                        <template v-if="selectedHistoryShipment.tracking_code"> · Número de rastreo: <strong>{{ selectedHistoryShipment.tracking_code }}</strong></template>
                    </p>
                    <p v-if="selectedHistoryShipment.to_address?.street1" class="muted ship-history-meta">
                        Destino de la etiqueta: {{ [selectedHistoryShipment.to_address.street1, selectedHistoryShipment.to_address.street2, selectedHistoryShipment.to_address.city, selectedHistoryShipment.to_address.state, selectedHistoryShipment.to_address.zip, selectedHistoryShipment.to_address.country].filter(Boolean).join(', ') }}
                    </p>
                    <div class="ship-actions-row">
                        <a v-if="selectedHistoryShipment.label_url && !isShipmentPrinted(selectedHistoryShipment)" :href="selectedHistoryShipment.label_url" @click="reviewSingle(selectedHistoryShipment)" target="_blank" rel="noopener noreferrer" class="button primary">Etiqueta 4×6</a>
                        <button v-if="selectedHistoryShipment.label_url && selectedHistoryShipment.status === 'purchased' && !isShipmentPrinted(selectedHistoryShipment)" type="button" class="button secondary" @click="reviewSingle(selectedHistoryShipment)">Confirmar que ya imprimí</button>
                        <a v-if="selectedHistoryShipment.tracker_public_url" :href="selectedHistoryShipment.tracker_public_url" target="_blank" rel="noopener noreferrer" class="button secondary">Abrir rastreo</a>
                        <button v-if="selectedHistoryShipment.tracking_code" type="button" class="button secondary" @click="copyText(selectedHistoryShipment.tracking_code, 'Rastreo')">Copiar rastreo</button>
                        <button v-if="selectedHistoryShipment.tracking_code" type="button" class="button secondary" @click="openWhatsAppTracking(selectedHistoryShipment)">WhatsApp</button>
                        <button v-if="selectedHistoryShipment.status === 'purchased' || selectedHistoryShipment.refund_status === 'submitted'" type="button" class="button secondary" :disabled="busy" @click="refreshTracking(selectedHistoryShipment)">Actualizar estado</button>
                        <button v-if="selectedHistoryShipment.status === 'purchasing' && canCreate" type="button" class="button secondary" :disabled="busy" @click="recoverLabel(selectedHistoryShipment)">Consultar compra</button>
                        <button v-if="selectedHistoryShipment.status === 'purchased' && selectedHistoryShipment.refund_status !== 'submitted' && canCreate" type="button" class="button secondary" :disabled="busy" @click="refundShipment(selectedHistoryShipment)">Reembolsar</button>
                        <button v-if="selectedHistoryShipment.status === 'purchased' && selectedHistoryShipment.label_url && isShipmentPrinted(selectedHistoryShipment)" type="button" class="button primary" :disabled="printingBatch" @click="reprintShipment(selectedHistoryShipment)">
                            {{ printingBatch ? 'Preparando…' : '🖨 Reimprimir' }}
                        </button>
                    </div>
                    <div v-if="batchPdfUrl" class="ship-purchased-box" role="status">
                        <p><strong>PDF 4×6 listo con {{ batchPdfCount }} etiqueta(s)</strong></p>
                        <div class="ship-actions-row">
                            <button type="button" class="button primary" @click="openBatchPdf">
                                🖨 Abrir / Imprimir PDF 4×6 ({{ batchPdfCount }})
                            </button>
                            <button type="button" class="button secondary" @click="downloadBatchPdf">
                                Descargar PDF
                            </button>
                            <button type="button" class="button secondary" @click="clearBatchPdf">Cerrar</button>
                        </div>
                    </div>
                    <div class="ship-events-box">
                        <h4>Eventos de rastreo</h4>
                        <p v-if="!selectedHistoryShipment.events?.length" class="muted ship-empty">
                            Aún no hay eventos registrados para este envío.
                            <template v-if="selectedHistoryShipment.status === 'purchased'"> Pulsa «Actualizar estado» para consultar EasyPost.</template>
                        </p>
                        <ul v-else class="ship-timeline">
                            <li v-for="ev in selectedHistoryShipment.events" :key="ev.id" class="ship-timeline-item">
                                <div class="ship-timeline-head">
                                    <span class="ship-pill is-neutral">{{ trackingLabels[ev.status || ''] || ev.status || ev.event_type }}</span>
                                    <small class="muted">{{ formatDateTime(ev.received_at) }}</small>
                                </div>
                                <p class="ship-timeline-msg">{{ eventSummary(ev).message }}</p>
                                <small v-if="eventSummary(ev).location" class="muted">{{ eventSummary(ev).location }}</small>
                            </li>
                        </ul>
                    </div>
                </article>
        </section>

        <!-- TAB 3: USPS Batches / SCAN Forms -->
        <ShippingScanFormsPanel v-else-if="activeTab === 'batches'" :store="store" />

        <!-- TAB 4: EasyPost Settings -->
        <section v-else-if="activeTab === 'settings' && canManageSettings" class="panel ship-settings">
            <h3>Conexión con EasyPost</h3>
            <p class="muted">Tus llaves se guardan cifradas en el servidor y nunca se exponen en el navegador.</p>
            <div class="ship-grid-2">
                <label>
                    Modo activo
                    <select v-model="settingsForm.mode">
                        <option value="test">Modo Pruebas (Test API Key — sin cargos)</option>
                        <option value="production">Modo Producción (Production API Key — etiquetas reales)</option>
                    </select>
                </label>
                <label>
                    Formato de etiqueta (4×6)
                    <select v-model="settingsForm.label_format">
                        <option value="PDF">PDF 4×6 (Universal / Térmica)</option>
                        <option value="PNG">PNG 4×6</option>
                        <option value="ZPL">ZPL 4×6 (Zebra / Rollo directa)</option>
                    </select>
                </label>
                <label>
                    Test API Key {{ settings?.has_test_api_key ? '✓ Guardada' : '(pendiente)' }}
                    <input v-model="settingsForm.test_api_key" type="password" autocomplete="off" :placeholder="settings?.has_test_api_key ? 'Dejar vacío para conservar la actual' : 'Pega aquí tu EasyPost Test API Key'" />
                </label>
                <label>
                    Production API Key {{ settings?.has_production_api_key ? '✓ Guardada' : '(opcional por ahora)' }}
                    <input v-model="settingsForm.production_api_key" type="password" autocomplete="off" :placeholder="settings?.has_production_api_key ? 'Dejar vacío para conservar la actual' : 'Pega aquí cuando pases a producción'" />
                </label>
                <label>
                    Webhook Secret (opcional) {{ settings?.has_webhook_secret ? '✓ Guardado' : '' }}
                    <input v-model="settingsForm.webhook_secret" type="password" autocomplete="off" placeholder="Opcional: firma HMAC de EasyPost" />
                </label>
                <label>
                    URL de Webhook para EasyPost
                    <div class="ship-inline-copy">
                        <input :value="settings?.webhook_url || ''" readonly />
                        <button type="button" class="button secondary" @click="copyText(settings?.webhook_url || '', 'URL de Webhook')">Copiar</button>
                    </div>
                </label>
            </div>

            <div class="ship-col-head">
                <h3>Dirección de origen (Ship-From)</h3>
                <button type="button" class="button secondary" @click="pasteFromAddress">📋 Pegar dirección</button>
            </div>
            <div class="ship-grid-2">
                <label>Nombre remitente<input v-model="settingsForm.default_from_address.name" maxlength="120" /></label>
                <label>Empresa<input v-model="settingsForm.default_from_address.company" maxlength="120" /></label>
                <label class="ship-span-2">Calle y número<input v-model="settingsForm.default_from_address.street1" maxlength="160" /></label>
                <label>Calle 2 / Suite<input v-model="settingsForm.default_from_address.street2" maxlength="160" /></label>
                <label>Ciudad<input v-model="settingsForm.default_from_address.city" maxlength="120" /></label>
                <label>Estado<input v-model="settingsForm.default_from_address.state" maxlength="60" /></label>
                <label>Código postal<input v-model="settingsForm.default_from_address.zip" maxlength="30" /></label>
                <label>País<input v-model="settingsForm.default_from_address.country" maxlength="10" /></label>
                <label>Teléfono
                    <div class="ship-inline-copy">
                        <input v-model="settingsForm.default_from_address.phone" type="tel" maxlength="40" autocomplete="tel" placeholder="+1..." @paste="onPhonePaste($event, settingsForm.default_from_address)" />
                        <button type="button" class="button secondary ship-paste-mini" @click="pastePhoneInto(settingsForm.default_from_address)">📋 Pegar</button>
                    </div>
                </label>
            </div>

            <div class="ship-col-head">
                <h3>Paquetes predefinidos</h3>
                <div class="ship-actions-row">
                    <button type="button" class="button secondary" @click="loadKeylaPresets">Cargar paquetes frecuentes (Poly Bags)</button>
                    <button type="button" class="button secondary" @click="addEditablePreset">+ Agregar paquete</button>
                </div>
            </div>
            <div class="ship-presets-list">
                <div v-for="(preset, idx) in editablePresets" :key="preset.id" class="ship-preset-row">
                    <label>Nombre<input v-model="preset.name" maxlength="120" /></label>
                    <label>Largo (in)<input v-model.number="preset.length" type="number" step="0.1" min="0.1" /></label>
                    <label>Ancho (in)<input v-model.number="preset.width" type="number" step="0.1" min="0.1" /></label>
                    <label>Alto (in)<input v-model.number="preset.height" type="number" step="0.1" min="0.1" /></label>
                    <label>Peso (lb)<input v-model.number="preset.weight_lb" type="number" step="0.1" min="0.1" /></label>
                    <button type="button" class="button secondary ship-preset-del" @click="removeEditablePreset(idx)">Quitar</button>
                </div>
            </div>

            <div class="ship-actions-row">
                <button type="button" class="button primary" :disabled="busy" @click="saveSettings">
                    {{ busy ? 'Guardando…' : 'Guardar configuración' }}
                </button>
                <button type="button" class="button secondary" :disabled="testingConnection || !settings?.active_key_configured" @click="testConnection">
                    {{ testingConnection ? 'Probando…' : 'Probar conexión con EasyPost' }}
                </button>
            </div>
        </section>
    </div>
    <p v-else class="notice">Selecciona una sucursal autorizada para administrar envíos.</p>
    <AppDialog :open="!!reviewing.length" title="¿Qué etiquetas se imprimieron correctamente?" :busy="confirmingBatch" @close="reviewing = []">
        <p>Deja marcadas solo las que salieron bien. Confirmar la impresión no registra el despacho.</p>
        <label v-for="item in reviewing" :key="item.id" class="ship-print-item">
            <input v-model="printedSelection" type="checkbox" :value="item.id" :disabled="confirmingBatch">
            <span>{{ item.description }}{{ item.reprint ? ' · Reimpresión' : '' }}</span>
        </label>
        <template #footer>
            <button type="button" class="button secondary" :disabled="confirmingBatch" @click="reviewing = []">No se imprimieron</button>
            <button type="button" class="button primary" :disabled="confirmingBatch || !printedSelection.length" @click="confirmBatchPrinted">
                {{ confirmingBatch ? 'Confirmando…' : `Confirmar impresión (${printedSelection.length})` }}
            </button>
        </template>
    </AppDialog>
</template>

<style scoped>
.ship-day { padding: 10px 4px 2px; color: #532ea8; font-size: 16px; }
.ship-print-item { display: flex; align-items: center; min-height: 48px; gap: 12px; cursor: pointer; overflow-wrap: anywhere; }
.ship-print-item input { width: 22px; height: 22px; flex: none; }
.ship-order-badges .ship-mini-pill { white-space: normal; }
.ship-shell { display: grid; gap: 18px; }
.ship-header { display: grid; gap: 12px; }
.ship-status-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.ship-status-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ship-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
.ship-pill { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap; }
.ship-pill.is-test { background: #f2ebff; color: #532ea8; border: 1px solid #d7c7fb; }
.ship-pill.is-prod { background: #e8f8f0; color: #1c6b45; border: 1px solid #bfe6d2; }
.ship-pill.is-ok { background: #eef9f3; color: #206b47; border: 1px solid #c7ead8; }
.ship-pill.is-warn { background: #fff6e6; color: #8c5a08; border: 1px solid #f2d5a0; }
.ship-pill.is-neutral { background: #f4f2f8; color: #4d4264; border: 1px solid #e1dced; }
.ship-workspace { display: grid; grid-template-columns: minmax(260px, 340px) minmax(0, 1fr); gap: 18px; align-items: start; }
.ship-orders-col, .ship-form-col, .ship-history, .ship-settings { display: grid; gap: 14px; min-width: 0; }
.ship-col-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.ship-col-head h3, .ship-form-col h3, .ship-settings h3 { margin: 0; font-size: 16px; color: #362c4d; }
.ship-order-list { display: grid; gap: 8px; max-height: 540px; overflow-y: auto; }
.ship-order-filters { display: flex; flex-wrap: wrap; gap: 6px; }
.ship-filter-pill { min-height: 48px; padding: 5px 10px; border-radius: 999px; border: 1px solid #dfd8f0; background: #faf8ff; color: #4d4264; font-size: 12px; font-weight: 600; cursor: pointer; white-space: nowrap; }
.ship-filter-pill.active { background: #6435ed; border-color: #6435ed; color: #fff; }
.ship-filter-pill.is-with-label, .ship-mini-pill.is-with-label { background: #fff1f2; color: #991b1b; }
.ship-filter-pill.is-without-label, .ship-mini-pill.is-without-label { background: #e8f8f0; color: #14532d; }
.ship-filter-pill.is-with-label.active, .ship-filter-pill.is-without-label.active { border-color: currentColor; }
.ship-order-badges { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 3px; }
.ship-payment-filter { min-height: 48px; font-size: 1rem; }
.ship-one-time-address { min-block-size: 48px; }
.ship-one-time-address input { accent-color: #6435ed; }
.ship-mini-pill { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap; }
.ship-mini-pill.is-test { background: #f2ebff; color: #532ea8; }
.ship-mini-pill.is-prod { background: #e8f8f0; color: #1c6b45; }
.ship-mini-pill.is-warn { background: #fff6e6; color: #8c5a08; }
.ship-order-card { display: block; min-width: 0; width: 100%; text-align: left; padding: 0; border-radius: 14px; border: 1px solid #e2e8f0; background: #fff; color: #0f172a; cursor: pointer; font: inherit; transition: border-color .18s ease, box-shadow .18s ease; }
.ship-order-card:hover { border-color: #cbd5e1; box-shadow: 0 8px 24px -6px rgb(15 23 42 / .08); }
.ship-order-card:focus-visible { outline: 3px solid #6435ed; outline-offset: 2px; }
.ship-order-card.is-selected { border-color: #6435ed; box-shadow: 0 0 0 1px #6435ed; }
.ship-card-body { display: grid; gap: 12px; padding: 16px 16px 14px; }
.ship-order-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; }
.ship-card-heading { display: flex; align-items: baseline; flex-wrap: wrap; gap: 7px; min-width: 0; }
.ship-card-id { font-size: 16px; font-weight: 700; }
.ship-card-date { color: #64748b; font-size: 12px; font-variant-numeric: tabular-nums; }
.ship-card-total { display: grid; text-align: right; gap: 2px; flex-shrink: 0; }
.ship-card-total small { color: #64748b; font-size: 10px; text-transform: uppercase; }
.ship-card-total strong { font-size: 17px; }
.ship-card-customer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; min-width: 0; }
.ship-card-person { display: flex; align-items: center; gap: 9px; min-width: 0; }
.ship-card-avatar { display: grid; place-items: center; width: 30px; height: 30px; flex: 0 0 30px; border-radius: 50%; border: 1px solid #e2e8f0; background: #f1f5f9; color: #334155; font-size: 11px; font-weight: 700; }
.ship-order-name { font-size: 14px; font-weight: 600; color: #1e293b; overflow-wrap: anywhere; }
.ship-card-address { color: #64748b; font-size: 12px; padding: 4px 8px; border: 1px dashed #cbd5e1; border-radius: 8px; background: #f8fafc; overflow-wrap: anywhere; }
.ship-card-footer { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 10px 16px; border-top: 1px solid #f1f5f9; border-radius: 0 0 13px 13px; background: #f8fafc; }
.ship-card-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 5px 10px; min-width: 0; }
.ship-card-meta .ship-mini-pill { white-space: normal; padding: 0; color: #475569; font-size: 12px; font-weight: 500; overflow-wrap: anywhere; }
.ship-card-tracking { font-size: 12px; color: #64748b; overflow-wrap: anywhere; }
@media (prefers-reduced-motion: reduce) { .ship-order-card { transition: none; } }
.ship-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
.ship-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.ship-grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
.ship-grid-5 { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; }
.ship-span-2 { grid-column: 1 / -1; }
.ship-span-4, .ship-span-5 { grid-column: 1 / -1; }
.ship-grid-2 label, .ship-grid-4 label, .ship-grid-5 label, .ship-preset-row label { display: grid; gap: 5px; margin: 0; min-width: 0; font-size: 13px; color: #4d4264; }
.ship-presets-list { display: grid; gap: 10px; }
.ship-preset-row { display: grid; grid-template-columns: minmax(160px, 1.8fr) repeat(4, minmax(70px, 0.7fr)) auto; gap: 8px; align-items: end; padding: 10px; border-radius: 12px; border: 1px solid #e6e0f2; background: #faf9fd; }
.ship-preset-del { min-height: 42px; }
.ship-actions-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ship-purchased-box { display: grid; gap: 10px; padding: 14px; border-radius: 14px; background: #eef9f3; border: 1px solid #bfe6d2; }
.ship-purchased-box p { margin: 0; }
.ship-customer-picker { display: grid; gap: 6px; padding: 12px; border-radius: 12px; background: #faf8ff; border: 1px solid #e6dff6; }
.ship-customer-picker label { display: grid; gap: 5px; margin: 0; font-size: 13px; color: #4d4264; }
.ship-customer-results { display: grid; gap: 6px; max-height: 220px; overflow-y: auto; }
.ship-customer-option { display: grid; gap: 2px; text-align: left; padding: 8px 10px; border-radius: 10px; border: 1px solid #e3dcf4; background: #fff; cursor: pointer; font: inherit; }
.ship-customer-option:hover { border-color: #6b46d9; background: #f4f0ff; }
.ship-addr-link-box { display: grid; gap: 8px; padding: 12px 14px; border-radius: 12px; background: #f4f0ff; border: 1px solid #d7c7fb; }
.ship-rates { display: grid; gap: 10px; padding-top: 8px; border-top: 1px solid #ece7f5; }
.ship-rate-list { display: grid; gap: 8px; }
.ship-rate-card { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border-radius: 12px; border: 1px solid #e4def2; background: #fcfbff; }
.ship-rate-card.is-best { border-color: #9ddcb9; background: #f2fbf6; }
.ship-rate-info { display: grid; gap: 2px; min-width: 0; }
.ship-rate-buy { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.ship-search-row { display: flex; align-items: center; gap: 8px; }
.ship-search-row input { flex: 1; min-width: 0; }
.ship-filter-toggle, .ship-compact-btn { white-space: nowrap; flex-shrink: 0; min-height: 38px; padding: 6px 12px; font-size: 13px; }
.ship-collapsible-box { display: grid; gap: 8px; padding: 10px 12px; border-radius: 12px; background: #faf8ff; border: 1px solid #e6dff6; }
.ship-pill-scroll { flex-wrap: wrap; }
.ship-pill-scroll::-webkit-scrollbar { display: none; }
.ship-mobile-back { display: none; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 8px; border-bottom: 1px solid #ece7f5; }
.ship-section-card { display: grid; gap: 10px; padding: 14px; border-radius: 14px; background: #fcfbff; border: 1px solid #e9e3f5; }
.ship-dest-summary { display: grid; gap: 2px; min-width: 0; }
.ship-dest-name { margin: 2px 0 0; font-size: 14px; font-weight: 650; color: #2f2544; }
.ship-preset-chips { display: flex; gap: 8px; }
.ship-weight-row { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.ship-weight-label { display: grid; gap: 5px; margin: 0; font-size: 13px; color: #4d4264; }
.ship-stepper { display: flex; align-items: center; gap: 6px; }
.ship-stepper input { width: 88px; text-align: center; font-weight: 700; }
.ship-step-btn { min-width: 40px; min-height: 40px; padding: 0; font-size: 18px; font-weight: 700; }
.ship-history-topbar { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.ship-history-search { flex: 1; min-width: min(100%, 260px); }
.ship-history-filters { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
.ship-history-choice .basket-number { font-size: 1.1rem; }
.ship-history-card h3 { scroll-margin-top: 6rem; }
.ship-history-card { display: grid; gap: 8px; padding: 14px; border-radius: 12px; border: 1px solid #e6e0f2; background: #fff; }
.ship-history-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.ship-history-meta { margin: 0; font-size: 13px; }
.ship-events-box { padding: 12px; border-radius: 10px; background: #faf8ff; border: 1px solid #e6dff6; }
.ship-timeline { list-style: none; padding: 0; margin: 0; display: grid; gap: 10px; }
.ship-timeline-item { display: grid; gap: 3px; padding-left: 12px; border-left: 2px solid #8a6ae8; }
.ship-timeline-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.ship-timeline-msg { margin: 0; font-size: 13px; color: #2f2544; }
.ship-inline-copy { display: flex; gap: 8px; }
.ship-inline-copy input { flex: 1; min-width: 0; }
.ship-paste-mini { white-space: nowrap; flex-shrink: 0; padding-inline: 10px; }
.ship-batch-bar { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 10px 12px; border-radius: 12px; background: #faf8ff; border: 1px solid #e6dff6; }
.ship-history-card-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; }
.ship-batch-check { display: inline-flex; flex-direction: row; align-items: center; gap: 5px; font-size: 12px; font-weight: 650; color: #532ea8; background: #f2ebff; padding: 3px 9px; border-radius: 999px; cursor: pointer; white-space: nowrap; flex-shrink: 0; }
.ship-batch-check input { margin: 0; accent-color: #6435ed; width: 15px; height: 15px; flex-shrink: 0; }
.ship-printed-tag { display: inline-flex; align-items: center; font-size: 11px; font-weight: 700; color: #206b47; background: #eef9f3; border: 1px solid #c7ead8; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
.ship-pagination { display: flex; align-items: center; justify-content: center; gap: 12px; flex-wrap: wrap; }
.ship-empty { font-size: 13px; }
@media (max-width: 900px) {
    .ship-pill-scroll { flex-wrap: nowrap; overflow-x: auto; padding-bottom: 2px; scrollbar-width: none; }
    .ship-workspace { grid-template-columns: minmax(0, 1fr); }
    .ship-workspace:not(.is-mobile-form) .ship-form-col { display: none; }
    .ship-workspace.is-mobile-form .ship-orders-col { display: none; }
    .ship-mobile-back { display: flex; }
    .ship-order-list { max-height: none; }
    .ship-cta-bar { position: sticky; bottom: 8px; z-index: 5; background: rgba(255, 255, 255, 0.96); padding: 8px; border-radius: 12px; box-shadow: 0 6px 20px rgba(47, 37, 68, 0.12); }
    .ship-cta-main { width: 100%; }
    .ship-batch-bar { position: sticky; bottom: 8px; z-index: 5; box-shadow: 0 6px 20px rgba(47, 37, 68, 0.12); }
    .ship-grid-2, .ship-grid-4, .ship-grid-5, .ship-preset-row, .ship-history-filters { grid-template-columns: minmax(0, 1fr); }
}
</style>
