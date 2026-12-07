<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { api, errorMessage } from '../api';
import type { Store } from '../types';

type EligibleUspsShipment = {
    id: number;
    order_number: string | null;
    customer_name: string;
    carrier: string;
    service: string | null;
    tracking_code: string | null;
    tracking_status: string | null;
    purchased_at: string | null;
    printed_at: string | null;
};

type ScanFormRecord = {
    id: number;
    mode: string;
    carrier: string;
    easypost_scan_form_id: string | null;
    easypost_batch_id: string | null;
    status: string;
    form_url: string | null;
    form_file_type: string | null;
    message: string | null;
    shipment_ids: number[] | null;
    tracking_codes: string[] | null;
    shipments_count: number;
    created_at: string;
};

const props = defineProps<{
    store?: Store;
}>();

const loading = ref(false);
const creating = ref(false);
const refreshingId = ref<number | null>(null);
const error = ref('');
const notice = ref('');
const mode = ref<'test' | 'production'>('production');
const activeKeyConfigured = ref(true);
const eligible = ref<EligibleUspsShipment[]>([]);
const selectedIds = ref<number[]>([]);
const scanForms = ref<ScanFormRecord[]>([]);

const allSelected = computed(() => eligible.value.length > 0 && selectedIds.value.length === eligible.value.length);

function formatDateTime(iso?: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return new Intl.DateTimeFormat('es-DO', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    }).format(d);
}

function statusLabel(status: string): string {
    if (status === 'created') return 'Listo para imprimir';
    if (status === 'creating') return 'Generando en EasyPost…';
    if (status === 'failed') return 'Error';
    return status;
}

async function loadData() {
    if (!props.store?.id) return;
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get(`/business/stores/${props.store.id}/shipping/scan-forms`);
        const payload = res.data.data || {};
        mode.value = payload.mode === 'production' ? 'production' : 'test';
        activeKeyConfigured.value = Boolean(payload.active_key_configured);
        eligible.value = payload.eligible_shipments || [];
        scanForms.value = payload.scan_forms || [];
        selectedIds.value = eligible.value.map((s) => s.id);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

function toggleAll() {
    if (allSelected.value) {
        selectedIds.value = [];
    } else {
        selectedIds.value = eligible.value.map((s) => s.id);
    }
}

function toggleOne(id: number) {
    if (selectedIds.value.includes(id)) {
        selectedIds.value = selectedIds.value.filter((x) => x !== id);
    } else {
        selectedIds.value = [...selectedIds.value, id];
    }
}

async function createScanForm() {
    if (!props.store?.id || selectedIds.value.length === 0 || creating.value) return;
    creating.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await api.post(`/business/stores/${props.store.id}/shipping/scan-forms`, {
            shipment_ids: selectedIds.value,
        });
        const created: ScanFormRecord = res.data.data;
        scanForms.value = [created, ...scanForms.value];
        const included = new Set(created.shipment_ids || selectedIds.value);
        eligible.value = eligible.value.filter((s) => !included.has(s.id));
        selectedIds.value = eligible.value.map((s) => s.id);

        if (created.form_url) {
            notice.value = `SCAN Form generado con ${created.shipments_count} paquete${created.shipments_count === 1 ? '' : 's'}. Ya puedes abrir e imprimir el PDF.`;
        } else {
            notice.value = `Lote creado (${created.shipments_count} paquetes). Si todavía dice "Generando…", pulsa Actualizar en unos segundos.`;
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        creating.value = false;
    }
}

async function refreshScanForm(form: ScanFormRecord) {
    if (!props.store?.id || refreshingId.value !== null) return;
    refreshingId.value = form.id;
    error.value = '';
    try {
        const res = await api.post(`/business/stores/${props.store.id}/shipping/scan-forms/${form.id}/refresh`);
        const updated: ScanFormRecord = res.data.data;
        scanForms.value = scanForms.value.map((f) => (f.id === updated.id ? updated : f));
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        refreshingId.value = null;
    }
}

watch(() => props.store?.id, () => {
    void loadData();
});

onMounted(() => {
    void loadData();
});
</script>

<template>
    <div class="scan-forms-wrap">
        <section class="panel scan-card">
            <div class="scan-head">
                <div>
                    <h3>Lotes USPS (SCAN Form / Manifiesto)</h3>
                    <p class="muted small-text" style="margin: 4px 0 0;">
                        Agrupa tus etiquetas <strong>USPS</strong> pendientes en un solo lote para imprimir <strong>una sola hoja con 1 código de barras</strong>. Al escanearla en USPS, todos los paquetes del lote pasan a en tránsito a la vez.
                    </p>
                </div>
                <button type="button" class="button secondary" :disabled="loading" @click="loadData">
                    {{ loading ? 'Cargando…' : '↻ Actualizar' }}
                </button>
            </div>

            <p v-if="!activeKeyConfigured" class="notice error">
                Configura tu API Key de EasyPost en <strong>Envíos → ⚙️ Config</strong> antes de generar lotes.
            </p>
            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="notice" class="notice success" role="status">{{ notice }}</p>

            <div class="scan-toolbar">
                <button
                    v-if="eligible.length > 0"
                    type="button"
                    class="text-button"
                    :disabled="creating"
                    @click="toggleAll"
                >
                    {{ allSelected ? 'Desmarcar todos' : 'Seleccionar todos' }} ({{ eligible.length }})
                </button>
                <span v-else class="muted small-text">0 etiquetas USPS pendientes de manifiesto</span>

                <button
                    type="button"
                    class="button primary"
                    :disabled="creating || selectedIds.length === 0 || !activeKeyConfigured"
                    @click="createScanForm"
                >
                    {{ creating ? 'Generando SCAN Form…' : `Generar SCAN Form (${selectedIds.length})` }}
                </button>
            </div>

            <div v-if="loading" class="scan-empty">Cargando etiquetas USPS pendientes…</div>
            <div v-else-if="eligible.length === 0" class="scan-empty">
                No hay etiquetas <strong>USPS</strong> pendientes de manifiesto en modo <strong>{{ mode === 'production' ? 'Producción' : 'Pruebas' }}</strong>.
                <br />
                <small class="muted">(Solo aparecen etiquetas USPS compradas que aún no están en tránsito ni incluidas en otro SCAN Form.)</small>
            </div>
            <ul v-else class="scan-shipments-list">
                <li
                    v-for="item in eligible"
                    :key="item.id"
                    class="scan-shipment-row"
                    :class="{ checked: selectedIds.includes(item.id) }"
                    @click="toggleOne(item.id)"
                >
                    <input
                        type="checkbox"
                        :checked="selectedIds.includes(item.id)"
                        :disabled="creating"
                        @click.stop="toggleOne(item.id)"
                    />
                    <div class="scan-shipment-info">
                        <strong>
                            <template v-if="item.order_number">Pedido #{{ item.order_number }} · </template>
                            {{ item.customer_name }}
                        </strong>
                        <small class="muted">
                            {{ item.carrier }}<template v-if="item.service"> · {{ item.service }}</template>
                            <template v-if="item.tracking_code"> · {{ item.tracking_code }}</template>
                        </small>
                    </div>
                    <span class="scan-date muted small-text">{{ formatDateTime(item.purchased_at) }}</span>
                </li>
            </ul>
        </section>

        <section class="panel scan-card">
            <div class="scan-head">
                <h3>Historial de lotes (SCAN Forms)</h3>
                <span class="muted small-text">{{ scanForms.length }} lote{{ scanForms.length === 1 ? '' : 's' }}</span>
            </div>

            <div v-if="scanForms.length === 0" class="scan-empty">
                Todavía no has generado ningún SCAN Form. Cuando generes uno arriba, quedará guardado aquí para abrirlo o reimprimirlo cuando quieras.
            </div>
            <div v-else class="scan-history-grid">
                <article v-for="form in scanForms" :key="form.id" class="scan-history-card">
                    <div class="scan-history-top">
                        <span class="scan-status-pill" :class="`st-${form.status}`">{{ statusLabel(form.status) }}</span>
                        <span class="muted small-text">{{ formatDateTime(form.created_at) }}</span>
                    </div>
                    <strong>{{ form.shipments_count }} paquete{{ form.shipments_count === 1 ? '' : 's' }} · {{ form.carrier }}</strong>
                    <div class="scan-ids muted small-text">
                        <span v-if="form.easypost_batch_id">Batch: <code>{{ form.easypost_batch_id }}</code></span>
                        <span v-if="form.easypost_scan_form_id">ID: <code>{{ form.easypost_scan_form_id }}</code></span>
                    </div>
                    <p v-if="form.message" class="scan-msg">{{ form.message }}</p>
                    <div class="scan-history-actions">
                        <a
                            v-if="form.form_url"
                            :href="form.form_url"
                            target="_blank"
                            rel="noopener"
                            class="button primary compact-btn"
                        >
                            🖨️ Abrir / Imprimir SCAN Form
                        </a>
                        <button
                            v-if="form.status === 'creating' || !form.form_url"
                            type="button"
                            class="button secondary compact-btn"
                            :disabled="refreshingId === form.id"
                            @click="refreshScanForm(form)"
                        >
                            {{ refreshingId === form.id ? 'Consultando…' : '↻ Actualizar estado' }}
                        </button>
                    </div>
                </article>
            </div>
        </section>
    </div>
</template>

<style scoped>
.scan-forms-wrap {
    display: grid;
    gap: 16px;
}

.scan-card {
    display: grid;
    gap: 12px;
    padding: 16px;
}

.scan-head {
    display: flex;
    flex-wrap: wrap;
    align-items: start;
    justify-content: space-between;
    gap: 10px;
}

.scan-head h3 {
    margin: 0;
    font-size: 1.05rem;
}

.scan-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding-top: 4px;
}

.scan-empty {
    padding: 20px 14px;
    text-align: center;
    border-radius: 12px;
    background: #f8f7fc;
    color: #5b537a;
    font-size: 0.9rem;
}

.scan-shipments-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 6px;
    max-block-size: 360px;
    overflow-y: auto;
}

.scan-shipment-row {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px solid #ebe7f7;
    background: #fff;
    cursor: pointer;
}

.scan-shipment-row.checked {
    border-color: #c4b5fd;
    background: #faf8ff;
}

.scan-shipment-info {
    display: grid;
    gap: 2px;
    min-inline-size: 0;
}

.scan-shipment-info strong {
    font-size: 0.9rem;
    color: #1f1937;
}

.scan-shipment-info small {
    word-break: break-all;
}

.scan-date {
    white-space: nowrap;
}

.scan-history-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 10px;
}

.scan-history-card {
    border: 1px solid #ebe7f7;
    border-radius: 12px;
    padding: 12px 14px;
    background: #fcfbff;
    display: grid;
    gap: 8px;
}

.scan-history-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.scan-status-pill {
    padding: 2px 9px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
}

.scan-status-pill.st-created {
    background: #dcfce7;
    color: #166534;
}

.scan-status-pill.st-creating {
    background: #fef3c7;
    color: #92400e;
}

.scan-status-pill.st-failed {
    background: #fee2e2;
    color: #991b1b;
}

.scan-ids {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.scan-msg {
    margin: 0;
    font-size: 0.82rem;
    color: #92400e;
}

.scan-history-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 2px;
}

.compact-btn {
    padding: 8px 12px;
    font-size: 0.84rem;
    text-decoration: none;
}

@media (max-width: 600px) {
    .scan-shipment-row {
        grid-template-columns: auto minmax(0, 1fr);
    }
    .scan-date {
        grid-column: 2;
    }
}
</style>
