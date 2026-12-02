<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api, errorMessage } from '../api';
import type { Store } from '../types';

type RuleConfig = {
    enabled: boolean;
    template: string;
    hours_before?: number;
    threshold?: number;
};

type LogEntry = {
    id: number;
    event_type: string;
    destination: string;
    template_name: string;
    status: string;
    error_code: string | null;
    created_at: string;
};

type MetaTemplateInfo = {
    name: string;
    status: string;
    language: string;
    category: string;
    rejected_reason?: string | null;
};

const props = defineProps<{ store?: Store }>();

const loading = ref(false);
const saving = ref(false);
const testing = ref(false);
const checkingTemplates = ref(false);
const error = ref('');
const notice = ref('');
const whatsappReady = ref(false);
const logs = ref<LogEntry[]>([]);
const metaTemplates = ref<MetaTemplateInfo[]>([]);
const metaChecked = ref(false);

const form = reactive<{
    owner_phone: string;
    daily_summary_time: string;
    rules: Record<string, RuleConfig>;
}>({
    owner_phone: '',
    daily_summary_time: '21:00',
    rules: {
        auto_apartado: { enabled: false, template: 'auto_apartado' },
        payment_receipt: { enabled: false, template: 'recibo_abono' },
        order_dispatched: { enabled: false, template: 'pedido_despachado' },
        shipping_label_ready: { enabled: false, template: 'guia_envio_lista' },
        receivables_reminder: { enabled: false, template: 'recordatorio_saldo' },
        expiry_warning: { enabled: false, template: 'apartado_por_vencer', hours_before: 24 },
        weekly_close_pdf: { enabled: false, template: 'cuenta_semanal_pdf' },
        catalog_link: { enabled: false, template: 'enlace_catalogo_cliente' },
        address_link: { enabled: false, template: 'solicitud_direccion' },
        owner_daily_summary: { enabled: false, template: 'resumen_diario_dueno' },
        low_stock_alert: { enabled: false, template: 'alerta_stock_bajo', threshold: 2 },
    },
});

const catalog = [
    { key: 'auto_apartado', title: 'Auto-apartado por código en WhatsApp', desc: 'Cuando una clienta envía el código (ej. K-42 o SKU), agrega la prenda a su apartado, reserva stock y confirma gratis (ventana 24h).', noTemplate: true },
    { key: 'payment_receipt', title: 'Recibo automático de abono / pago', desc: 'Envía confirmación al cliente cada vez que registras un abono.' },
    { key: 'order_dispatched', title: 'Aviso de pedido listo / despachado', desc: 'Notifica al cliente al marcar un pedido o apartado como entregado.' },
    { key: 'shipping_label_ready', title: 'Guía de envío por WhatsApp', desc: 'Avisa automáticamente al confirmar una etiqueta de producción. La plantilla aprobada recibe nombre, número de rastreo y enlace, en ese orden.' },
    { key: 'receivables_reminder', title: 'Recordatorio de saldo pendiente (CxC)', desc: 'Habilita envío con plantilla oficial desde Cuentas por cobrar.' },
    { key: 'expiry_warning', title: 'Aviso de apartado por vencer', desc: 'Avisa automáticamente antes de que expire un apartado abierto.', extra: 'hours_before' as const },
    { key: 'weekly_close_pdf', title: 'Cierre de cuenta semanal (PDF)', desc: 'Envía el PDF consolidado al cerrar la cuenta semanal del cliente.' },
    { key: 'catalog_link', title: 'Enlace de Vista del Cliente (/s/...)', desc: 'Envía el catálogo personalizado directo al WhatsApp del cliente.' },
    { key: 'address_link', title: 'Solicitud de dirección de envío (/s/address/...)', desc: 'Envía el formulario por plantilla oficial fuera de la ventana de 24h para que el cliente actualice su dirección.' },
    { key: 'owner_daily_summary', title: 'Resumen diario para el dueño', desc: 'Envía ventas, cobros, apartados y CxC al teléfono del dueño.' },
    { key: 'low_stock_alert', title: 'Alerta de stock bajo para el dueño', desc: 'Avisa al dueño cuando una variante baja del umbral configurado.', extra: 'threshold' as const },
];

const root = computed(() => `/business/stores/${props.store?.id}/whatsapp`);

async function load() {
    if (!props.store?.id) return;
    loading.value = true;
    error.value = '';
    try {
        const res = (await api.get(`${root.value}/automations`)).data.data;
        whatsappReady.value = !!res.whatsapp?.ready;
        form.owner_phone = res.owner_phone || '';
        form.daily_summary_time = res.daily_summary_time || '21:00';
        for (const key of Object.keys(form.rules)) {
            if (res.rules?.[key]) {
                form.rules[key] = { ...form.rules[key], ...res.rules[key] };
            }
        }
        logs.value = res.logs || [];
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function save() {
    if (saving.value || !props.store?.id) return;
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = (await api.patch(`${root.value}/automations`, {
            owner_phone: form.owner_phone.trim() || null,
            daily_summary_time: form.daily_summary_time,
            rules: form.rules,
        })).data.data;
        logs.value = res.logs || [];
        notice.value = `Automatizaciones de WhatsApp guardadas para ${props.store.name}.`;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

async function testSummary() {
    if (testing.value || !props.store?.id) return;
    testing.value = true;
    error.value = '';
    notice.value = '';
    try {
        await api.post(`${root.value}/owner-summary/test`);
        notice.value = 'Resumen diario de prueba enviado al WhatsApp del dueño.';
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        testing.value = false;
    }
}

async function checkMetaTemplates() {
    if (checkingTemplates.value || !props.store?.id) return;
    checkingTemplates.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = (await api.get(`${root.value}/templates/status`)).data.data;
        metaTemplates.value = Array.isArray(res.templates) ? res.templates : [];
        metaChecked.value = true;
        notice.value = `Consulta en Meta completada: ${metaTemplates.value.length} plantilla(s) encontrada(s) en WABA ${res.waba_id || ''}.`;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        checkingTemplates.value = false;
    }
}

function metaStatusFor(templateName: string): MetaTemplateInfo | null {
    const clean = templateName.trim();
    if (!clean) return null;
    return metaTemplates.value.find(t => t.name === clean) || null;
}

watch(() => props.store?.id, () => load(), { immediate: true });
</script>

<template>
    <section v-if="store" class="panel wa-auto-panel" aria-label="Automatizaciones de WhatsApp por tienda">
        <div class="panel-heading">
            <div>
                <h2>Automatizaciones WhatsApp · {{ store.name }}</h2>
                <p class="muted">Activa cada plantilla una vez Meta la apruebe. Todas las reglas están aisladas para esta tienda.</p>
            </div>
            <span class="badge" :class="{ inactive: !whatsappReady }">
                {{ whatsappReady ? 'WhatsApp API lista ✓' : 'WhatsApp API pendiente' }}
            </span>
        </div>

        <p v-if="error" class="notice error" role="alert">{{ error }}</p>
        <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
        <p v-if="loading" class="muted" role="status">Cargando automatizaciones…</p>

        <form v-else class="form-stack" @submit.prevent="save">
            <div class="wa-auto-owner-grid">
                <label>
                    WhatsApp del dueño (para resumen diario y alertas de stock)
                    <input v-model="form.owner_phone" type="tel" placeholder="+18092374444" maxlength="40" />
                </label>
                <label>
                    Hora del resumen diario
                    <input v-model="form.daily_summary_time" type="time" />
                </label>
            </div>

            <div class="wa-auto-grid">
                <article v-for="item in catalog" :key="item.key" class="wa-auto-card" :class="{ active: form.rules[item.key].enabled }">
                    <label class="wa-auto-switch">
                        <input v-model="form.rules[item.key].enabled" type="checkbox" />
                        <div>
                            <strong>{{ item.title }}</strong>
                            <small class="muted">{{ item.desc }}</small>
                        </div>
                    </label>
                    <div class="wa-auto-fields">
                        <span v-if="item.noTemplate" class="muted" style="font-size: 0.82rem;">
                            Funciona en ventana gratis de 24h · no requiere plantilla Meta.
                        </span>
                        <label v-else>
                            Plantilla Meta
                            <input v-model="form.rules[item.key].template" maxlength="120" pattern="[a-z0-9_]+" required />
                            <small v-if="metaChecked" class="wa-meta-status" :class="metaStatusFor(form.rules[item.key].template)?.status === 'APPROVED' ? 'is-ok' : 'is-warn'">
                                <template v-if="metaStatusFor(form.rules[item.key].template)">
                                    Meta: <strong>{{ metaStatusFor(form.rules[item.key].template)?.status }}</strong> ({{ metaStatusFor(form.rules[item.key].template)?.language }})
                                    <template v-if="metaStatusFor(form.rules[item.key].template)?.rejected_reason"> · {{ metaStatusFor(form.rules[item.key].template)?.rejected_reason }}</template>
                                </template>
                                <template v-else>
                                    Meta: no encontrada en tu cuenta
                                </template>
                            </small>
                        </label>
                        <label v-if="item.extra === 'hours_before'">
                            Horas antes
                            <input v-model.number="form.rules[item.key].hours_before" type="number" min="1" max="168" />
                        </label>
                        <label v-if="item.extra === 'threshold'">
                            Avisar si stock ≤
                            <input v-model.number="form.rules[item.key].threshold" type="number" min="0" max="1000" />
                        </label>
                    </div>
                </article>
            </div>

            <div class="actions" style="flex-wrap: wrap;">
                <button type="submit" class="button primary" :disabled="saving">
                    {{ saving ? 'Guardando…' : 'Guardar automatizaciones' }}
                </button>
                <button
                    type="button"
                    class="button secondary"
                    :disabled="testing || !whatsappReady || !form.owner_phone"
                    @click="testSummary"
                >
                    {{ testing ? 'Enviando…' : 'Probar resumen diario ahora' }}
                </button>
                <button
                    type="button"
                    class="button secondary"
                    :disabled="checkingTemplates || !whatsappReady"
                    @click="checkMetaTemplates"
                >
                    {{ checkingTemplates ? 'Consultando Meta…' : 'Verificar plantillas en Meta' }}
                </button>
            </div>
        </form>

        <div v-if="metaChecked" class="wa-auto-logs">
            <h3>Plantillas detectadas en Meta ({{ metaTemplates.length }})</h3>
            <p v-if="!metaTemplates.length" class="muted">No hay plantillas registradas en esta cuenta de WhatsApp Business.</p>
            <div v-else class="wa-log-list">
                <div v-for="tpl in metaTemplates" :key="`${tpl.name}:${tpl.language}`" class="wa-log-row">
                    <span><strong>{{ tpl.name }}</strong> · {{ tpl.language }} · {{ tpl.category }}</span>
                    <span class="badge" :class="{ inactive: tpl.status !== 'APPROVED' }">{{ tpl.status }}</span>
                </div>
            </div>
        </div>

        <div v-if="logs.length" class="wa-auto-logs">
            <h3>Últimas notificaciones enviadas</h3>
            <div class="wa-log-list">
                <div v-for="log in logs.slice(0, 10)" :key="log.id" class="wa-log-row">
                    <span><strong>{{ log.template_name }}</strong> → {{ log.destination }}</span>
                    <span class="badge" :class="{ inactive: log.status !== 'sent' }">{{ log.status }}{{ log.error_code ? ` (${log.error_code})` : '' }}</span>
                </div>
            </div>
        </div>
    </section>
</template>

<style scoped>
.wa-auto-panel { display: grid; gap: 14px; }
.wa-auto-owner-grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(150px, 0.6fr); gap: 12px; }
.wa-auto-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.wa-auto-card { border: 1px solid #e4e0f2; border-radius: 13px; padding: 12px; background: #fcfbfe; display: grid; gap: 10px; }
.wa-auto-card.active { border-color: #6435ed; background: #faf8ff; }
.wa-auto-switch { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: start; min-block-size: 48px; gap: 10px; text-align: start; cursor: pointer; }
.wa-auto-switch strong { display: block; font-size: 13.5px; }
.wa-auto-switch small { display: block; font-size: 11.5px; margin-top: 2px; }
.wa-auto-switch input[type="checkbox"] { width: 20px; height: 20px; accent-color: #6435ed; flex-shrink: 0; margin-top: 2px; }
.wa-auto-fields { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px; }
.wa-auto-fields label { font-size: 12px; }
.wa-auto-logs { border-top: 1px solid #e6e3f3; padding-top: 12px; display: grid; gap: 8px; }
.wa-auto-logs h3 { font-size: 14px; margin: 0; }
.wa-log-list { display: grid; gap: 6px; font-size: 12.5px; }
.wa-log-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; padding: 6px 8px; border-radius: 8px; background: #f8f7fc; }
.wa-meta-status { font-size: 11.5px; margin-top: 2px; }
.wa-meta-status.is-ok { color: #1d6b45; }
.wa-meta-status.is-warn { color: #9a5b13; }
@media (max-width: 767px) {
    .wa-auto-owner-grid, .wa-auto-grid, .wa-auto-fields { grid-template-columns: 1fr; }
}
</style>
