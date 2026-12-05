<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { api, errorMessage } from '../api';
import { amount } from '../catalog';
import { extractCleanPhone, pasteCleanPhone } from '../lib/parseAddress';
import type { Business, Store } from '../types';

type PickupAddress = {
    name: string;
    company: string;
    street1: string;
    street2: string;
    city: string;
    state: string;
    zip: string;
    country: string;
    phone: string;
    email: string;
};

type EligibleShipment = {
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

type PickupRate = {
    id: string | null;
    carrier: string;
    service: string;
    rate: string;
    currency: string;
};

type PickupRecord = {
    id: number;
    mode: 'test' | 'production';
    status: 'quoted' | 'scheduled' | 'cancelled';
    easypost_pickup_id: string | null;
    carrier: string | null;
    service: string | null;
    rate_amount: string | null;
    currency: string;
    confirmation: string | null;
    min_datetime: string | null;
    max_datetime: string | null;
    instructions: string | null;
    address: PickupAddress | null;
    shipment_ids: number[] | null;
    pickup_rates: PickupRate[] | null;
    scheduled_at: string | null;
    cancelled_at: string | null;
    created_at: string | null;
};

const props = defineProps<{
    business: Business;
    store?: Store;
    permissions: string[];
}>();

const root = computed(() => (props.store ? `/business/stores/${props.store.id}/shipping/pickups` : ''));
const canCreate = computed(() => props.permissions.includes('sales.create'));

const loading = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const mode = ref<'test' | 'production'>('production');
const activeKeyConfigured = ref(false);
const timezone = ref('America/New_York');

const eligibleShipments = ref<EligibleShipment[]>([]);
const pickups = ref<PickupRecord[]>([]);
const selectedCarrier = ref('');
const selectedIds = ref<number[]>([]);
const editingAddress = ref(false);

const todayPlusOne = () => {
    const d = new Date();
    d.setDate(d.getDate() + 1);
    // If Sunday, move to Monday
    if (d.getDay() === 0) d.setDate(d.getDate() + 1);
    return d.toISOString().slice(0, 10);
};

const pickupDate = ref(todayPlusOne());
const minTime = ref('10:00');
const maxTime = ref('16:00');
const instructions = ref('Paquetes listos en la puerta principal. Tocar timbre.');
const isAccountAddress = ref(false);
const address = ref<PickupAddress>({
    name: '',
    company: '',
    street1: '',
    street2: '',
    city: '',
    state: '',
    zip: '',
    country: 'US',
    phone: '',
    email: '',
});

const quotedPickup = ref<PickupRecord | null>(null);
const quotedRates = ref<PickupRate[]>([]);

const carriers = computed(() => {
    const set = new Set<string>();
    for (const s of eligibleShipments.value) {
        if (s.carrier) set.add(s.carrier);
    }
    return Array.from(set);
});

const filteredShipments = computed(() => {
    if (!selectedCarrier.value) return eligibleShipments.value;
    return eligibleShipments.value.filter(s => s.carrier === selectedCarrier.value);
});

const hasCompleteAddress = computed(() => Boolean(
    address.value.name.trim()
    && address.value.street1.trim()
    && address.value.city.trim()
    && address.value.state.trim()
    && address.value.zip.trim()
    && address.value.phone.trim()
));

function toggleShipment(s: EligibleShipment) {
    if (selectedCarrier.value !== s.carrier) {
        selectedCarrier.value = s.carrier;
        selectedIds.value = [s.id];
        return;
    }
    const idx = selectedIds.value.indexOf(s.id);
    if (idx >= 0) selectedIds.value.splice(idx, 1);
    else selectedIds.value.push(s.id);
}

function selectAllOfCarrier() {
    if (!selectedCarrier.value && carriers.value.length) {
        selectedCarrier.value = carriers.value[0];
    }
    selectedIds.value = filteredShipments.value.map(s => s.id);
}

function chooseCarrier(c: string) {
    selectedCarrier.value = c;
    selectedIds.value = eligibleShipments.value.filter(s => s.carrier === c).map(s => s.id);
    quotedPickup.value = null;
    quotedRates.value = [];
}

async function pastePickupPhone() {
    const cleaned = await pasteCleanPhone('+1');
    if (cleaned) address.value.phone = cleaned;
}

function onPickupPhonePaste(event: ClipboardEvent) {
    const raw = event.clipboardData?.getData('text') || '';
    if (!raw.trim()) return;
    const cleaned = extractCleanPhone(raw, '+1');
    if (cleaned && cleaned !== raw.trim()) {
        event.preventDefault();
        address.value.phone = cleaned;
    }
}

function formatDateTime(iso: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    try {
        return new Intl.DateTimeFormat('es-DO', {
            timeZone: timezone.value || 'America/New_York',
            day: '2-digit',
            month: 'short',
            hour: 'numeric',
            minute: '2-digit',
            hour12: true,
        }).format(d);
    } catch {
        return d.toLocaleString('es-DO');
    }
}

async function load() {
    if (!root.value) return;
    loading.value = true;
    error.value = '';
    try {
        const data = (await api.get(root.value)).data.data;
        mode.value = data.mode === 'production' ? 'production' : 'test';
        activeKeyConfigured.value = Boolean(data.active_key_configured);
        timezone.value = data.timezone || 'America/New_York';
        eligibleShipments.value = Array.isArray(data.eligible_shipments) ? data.eligible_shipments : [];
        pickups.value = Array.isArray(data.pickups) ? data.pickups : [];
        if (data.default_address && !address.value.street1) {
            address.value = {
                name: data.default_address.name || '',
                company: data.default_address.company || '',
                street1: data.default_address.street1 || '',
                street2: data.default_address.street2 || '',
                city: data.default_address.city || '',
                state: data.default_address.state || '',
                zip: data.default_address.zip || '',
                country: data.default_address.country || 'US',
                phone: data.default_address.phone || '',
                email: data.default_address.email || '',
            };
        }
        if (!hasCompleteAddress.value) {
            editingAddress.value = true;
        }
        if (carriers.value.length && !carriers.value.includes(selectedCarrier.value)) {
            selectedCarrier.value = carriers.value[0];
            selectedIds.value = eligibleShipments.value.filter(s => s.carrier === selectedCarrier.value).map(s => s.id);
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function quotePickup() {
    if (!root.value || busy.value || !selectedIds.value.length) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    quotedPickup.value = null;
    quotedRates.value = [];
    try {
        const res = (await api.post(`${root.value}/quote`, {
            shipment_ids: selectedIds.value,
            date: pickupDate.value,
            min_time: minTime.value,
            max_time: maxTime.value,
            instructions: instructions.value,
            is_account_address: isAccountAddress.value,
            address: address.value,
        }, { timeout: 60000 })).data.data;
        quotedPickup.value = res.pickup;
        quotedRates.value = Array.isArray(res.rates) ? res.rates : [];
        notice.value = quotedRates.value.length
            ? `Se encontraron ${quotedRates.value.length} opción(es) de recogida. Revisa el costo y confirma.`
            : 'EasyPost no devolvió horarios disponibles para esa fecha/carrier. Intenta otro horario o día hábil.';
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function buyPickupRate(rate: PickupRate) {
    if (!root.value || !quotedPickup.value || busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const scheduled = (await api.post(`${root.value}/${quotedPickup.value.id}/buy`, {
            carrier: rate.carrier,
            service: rate.service,
        }, { timeout: 60000 })).data.data as PickupRecord;
        quotedPickup.value = null;
        quotedRates.value = [];
        notice.value = `Recogida programada con ${scheduled.carrier}. Confirmación: ${scheduled.confirmation || 'registrada en EasyPost'}.`;
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function cancelPickup(pickup: PickupRecord) {
    if (!root.value || busy.value) return;
    if (!window.confirm('¿Cancelar esta recogida programada en EasyPost?')) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        await api.post(`${root.value}/${pickup.id}/cancel`);
        notice.value = `Recogida #${pickup.id} cancelada en EasyPost.`;
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

watch(() => props.store?.id, () => {
    quotedPickup.value = null;
    quotedRates.value = [];
    load();
});

onMounted(() => {
    load();
});
</script>

<template>
    <div v-if="store" class="pickup-shell">
        <section class="panel pickup-header">
            <div class="pickup-head-row">
                <div>
                    <h2>Recogidas (Pickup)</h2>
                    <p class="muted pickup-sub">Programa que el camión de UPS o USPS recoja tus paquetes en tu dirección.</p>
                </div>
                <div class="pickup-badges">
                    <span class="pickup-pill" :class="mode === 'production' ? 'is-prod' : 'is-test'">
                        {{ mode === 'production' ? 'MODO PRODUCCIÓN' : 'MODO PRUEBAS' }}
                    </span>
                    <button type="button" class="button secondary pickup-mini-btn" :disabled="loading" @click="load">
                        Actualizar
                    </button>
                </div>
            </div>
            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
        </section>

        <div class="pickup-grid">
            <!-- Left: Select purchased labels to hand off -->
            <section class="panel pickup-card">
                <div class="pickup-card-head">
                    <h3>1. Paquetes para entregar al chofer</h3>
                    <button v-if="filteredShipments.length" type="button" class="text-button" @click="selectAllOfCarrier">
                        Seleccionar todos ({{ filteredShipments.length }})
                    </button>
                </div>
                <p class="muted pickup-sub">EasyPost requiere seleccionar al menos 1 etiqueta comprada del mismo carrier.</p>

                <div v-if="carriers.length" class="pickup-carrier-pills" role="group" aria-label="Filtrar por carrier">
                    <button
                        v-for="c in carriers"
                        :key="c"
                        type="button"
                        class="pickup-filter-pill"
                        :class="{ active: selectedCarrier === c }"
                        @click="chooseCarrier(c)"
                    >
                        {{ c }} ({{ eligibleShipments.filter(s => s.carrier === c).length }})
                    </button>
                </div>

                <p v-if="loading" class="muted">Cargando etiquetas disponibles…</p>
                <p v-else-if="!filteredShipments.length" class="muted pickup-empty">
                    No hay etiquetas compradas pendientes de entrega en este modo. Compra primero tus etiquetas en <strong>Envíos</strong>.
                </p>
                <div v-else class="pickup-ship-list">
                    <label
                        v-for="s in filteredShipments"
                        :key="s.id"
                        class="pickup-ship-row"
                        :class="{ selected: selectedIds.includes(s.id) }"
                    >
                        <input
                            type="checkbox"
                            :checked="selectedIds.includes(s.id)"
                            @change="toggleShipment(s)"
                        />
                        <div class="pickup-ship-info">
                            <strong>{{ s.order_number ? `Pedido #${s.order_number}` : `Etiqueta #${s.id}` }} · {{ s.customer_name }}</strong>
                            <small class="muted">{{ s.carrier }} {{ s.service || '' }}<template v-if="s.tracking_code"> · {{ s.tracking_code }}</template></small>
                        </div>
                    </label>
                </div>
            </section>

            <!-- Right: Schedule form + quote + buy -->
            <section class="panel pickup-card">
                <h3>2. Dirección y horario de recogida</h3>

                <div class="pickup-addr-summary">
                    <div class="pickup-card-head">
                        <div>
                            <strong v-if="address.name">{{ address.name }}<template v-if="address.phone"> · {{ address.phone }}</template></strong>
                            <strong v-else>Falta completar dirección / teléfono</strong>
                            <p v-if="address.street1" class="muted pickup-sub">
                                {{ [address.street1, address.street2, address.city, address.state, address.zip, address.country].filter(Boolean).join(', ') }}
                            </p>
                        </div>
                        <button type="button" class="button secondary pickup-mini-btn" @click="editingAddress = !editingAddress">
                            {{ editingAddress ? 'Ocultar' : 'Editar' }}
                        </button>
                    </div>

                    <div v-if="editingAddress || !hasCompleteAddress" class="pickup-form-grid">
                        <label>Nombre de contacto<input v-model="address.name" required maxlength="120" /></label>
                        <label>Teléfono (requerido por el chofer)
                            <div class="pickup-inline">
                                <input v-model="address.phone" type="tel" required maxlength="40" placeholder="+1..." @paste="onPickupPhonePaste" />
                                <button type="button" class="button secondary pickup-mini-btn" @click="pastePickupPhone">📋 Pegar</button>
                            </div>
                        </label>
                        <label class="pickup-span-2">Calle y número<input v-model="address.street1" required maxlength="160" /></label>
                        <label>Apt / Local<input v-model="address.street2" maxlength="160" /></label>
                        <label>Ciudad<input v-model="address.city" required maxlength="120" /></label>
                        <label>Estado<input v-model="address.state" required maxlength="60" /></label>
                        <label>Código postal (ZIP)<input v-model="address.zip" required maxlength="30" /></label>
                    </div>
                </div>

                <div class="pickup-time-grid">
                    <label>Fecha de recogida<input v-model="pickupDate" type="date" required /></label>
                    <label>Desde (hora {{ timezone }})<input v-model="minTime" type="time" required /></label>
                    <label>Hasta<input v-model="maxTime" type="time" required /></label>
                </div>

                <label class="pickup-field">
                    Instrucciones para el chofer
                    <input v-model="instructions" maxlength="500" placeholder="Ej. Paquetes en la puerta principal / tocar timbre" />
                </label>

                <div class="pickup-actions">
                    <button
                        v-if="canCreate"
                        type="button"
                        class="button primary"
                        :disabled="busy || !activeKeyConfigured || !selectedIds.length || !hasCompleteAddress || !pickupDate"
                        @click="quotePickup"
                    >
                        {{ busy ? 'Consultando EasyPost…' : `Cotizar recogida (${selectedIds.length} paq.)` }}
                    </button>
                </div>

                <div v-if="quotedRates.length && quotedPickup" class="pickup-rates">
                    <h4>Opciones disponibles de {{ selectedCarrier }}</h4>
                    <article v-for="rate in quotedRates" :key="`${rate.carrier}-${rate.service}`" class="pickup-rate-row">
                        <div>
                            <strong>{{ rate.carrier }} · {{ rate.service }}</strong>
                            <small v-if="Number(rate.rate) === 0" class="pickup-free">Gratis</small>
                        </div>
                        <div class="pickup-rate-buy">
                            <strong class="pickup-price">{{ amount(rate.rate, rate.currency) }}</strong>
                            <button type="button" class="button primary pickup-mini-btn" :disabled="busy" @click="buyPickupRate(rate)">
                                Confirmar recogida
                            </button>
                        </div>
                    </article>
                </div>
            </section>
        </div>

        <!-- Scheduled pickups history -->
        <section class="panel pickup-card">
            <h3>Historial de recogidas</h3>
            <p v-if="!pickups.length" class="muted pickup-sub">Aún no has programado recogidas.</p>
            <div v-else class="pickup-history-list">
                <article v-for="p in pickups" :key="p.id" class="pickup-history-row">
                    <div class="pickup-history-main">
                        <div class="pickup-badges">
                            <strong>Recogida #{{ p.id }} · {{ p.carrier || 'Carrier' }} {{ p.service || '' }}</strong>
                            <span class="pickup-pill" :class="p.status === 'scheduled' ? 'is-prod' : p.status === 'cancelled' ? 'is-warn' : 'is-test'">
                                {{ p.status === 'scheduled' ? 'Programada' : p.status === 'cancelled' ? 'Cancelada' : 'Solo cotizada' }}
                            </span>
                        </div>
                        <small class="muted">
                            Ventana: {{ formatDateTime(p.min_datetime) }} – {{ formatDateTime(p.max_datetime) }}
                            · {{ p.shipment_ids?.length || 0 }} paquete(s)
                            <template v-if="p.confirmation"> · Confirmación: <strong>{{ p.confirmation }}</strong></template>
                        </small>
                        <small v-if="p.instructions" class="muted">Nota: {{ p.instructions }}</small>
                    </div>
                    <div class="pickup-history-right">
                        <strong v-if="p.rate_amount !== null" class="pickup-price">{{ amount(p.rate_amount, p.currency) }}</strong>
                        <button
                            v-if="p.status === 'scheduled' && canCreate"
                            type="button"
                            class="button secondary pickup-mini-btn"
                            :disabled="busy"
                            @click="cancelPickup(p)"
                        >
                            Cancelar recogida
                        </button>
                    </div>
                </article>
            </div>
        </section>
    </div>
</template>

<style scoped>
.pickup-shell { display: grid; gap: 16px; min-width: 0; max-width: 100%; }
.pickup-header, .pickup-card { display: grid; gap: 12px; min-width: 0; }
.pickup-head-row, .pickup-card-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.pickup-header h2, .pickup-card h3, .pickup-rates h4 { margin: 0; color: #2f2544; }
.pickup-sub { margin: 2px 0 0; font-size: 13px; }
.pickup-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.pickup-pill { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
.pickup-pill.is-prod { background: #e8f8f0; color: #197a50; border: 1px solid #bce8d1; }
.pickup-pill.is-test { background: #f2ebff; color: #532ea8; border: 1px solid #dcccf9; }
.pickup-pill.is-warn { background: #fff4e5; color: #9a5b00; border: 1px solid #f5d6a7; }
.pickup-mini-btn { min-height: 36px; padding: 6px 12px; font-size: 12.5px; white-space: nowrap; flex-shrink: 0; }
.pickup-grid { display: grid; grid-template-columns: minmax(280px, 1fr) minmax(0, 1.25fr); gap: 16px; align-items: start; min-width: 0; }
.pickup-carrier-pills { display: flex; gap: 6px; flex-wrap: wrap; }
.pickup-filter-pill { padding: 6px 12px; border-radius: 999px; border: 1px solid #dfd8f0; background: #faf8ff; color: #4d4264; font-size: 12.5px; font-weight: 600; cursor: pointer; }
.pickup-filter-pill.active { background: #6435ed; border-color: #6435ed; color: #fff; }
.pickup-ship-list { display: grid; gap: 8px; max-height: 400px; overflow-y: auto; }
.pickup-ship-row { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; border-radius: 12px; border: 1px solid #e6e0f2; background: #fff; cursor: pointer; }
.pickup-ship-row.selected { border-color: #6435ed; background: #f5f0ff; }
.pickup-ship-row input { margin-top: 3px; accent-color: #6435ed; width: 16px; height: 16px; flex-shrink: 0; }
.pickup-ship-info { display: grid; gap: 2px; min-width: 0; font-size: 13px; }
.pickup-addr-summary { display: grid; gap: 10px; padding: 12px; border-radius: 12px; background: #faf9fd; border: 1px solid #e8e2f4; }
.pickup-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.pickup-span-2 { grid-column: 1 / -1; }
.pickup-time-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.pickup-form-grid label, .pickup-time-grid label, .pickup-field { display: grid; gap: 4px; margin: 0; font-size: 12.5px; color: #4d4264; min-width: 0; }
.pickup-inline { display: flex; gap: 6px; }
.pickup-inline input { flex: 1; min-width: 0; }
.pickup-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.pickup-rates { display: grid; gap: 8px; padding-top: 10px; border-top: 1px solid #ece7f5; }
.pickup-rate-row, .pickup-history-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px; border-radius: 12px; border: 1px solid #e4def2; background: #fcfbff; }
.pickup-rate-buy, .pickup-history-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.pickup-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
.pickup-free { display: inline-block; margin-left: 6px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #e8f8f0; color: #197a50; }
.pickup-history-list { display: grid; gap: 8px; }
.pickup-history-main { display: grid; gap: 3px; min-width: 0; }
.pickup-empty { font-size: 13px; }
@media (max-width: 900px) {
    .pickup-grid, .pickup-form-grid, .pickup-time-grid { grid-template-columns: minmax(0, 1fr); }
}
</style>
