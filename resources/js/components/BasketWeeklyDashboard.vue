<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { use, type EChartsCoreOption } from 'echarts/core';
import { BarChart } from 'echarts/charts';
import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components';
import { SVGRenderer } from 'echarts/renderers';
import VChart from 'vue-echarts';
import { api, errorMessage } from '../api';
import { amount } from '../catalog';

use([SVGRenderer, BarChart, GridComponent, LegendComponent, TooltipComponent]);

export interface BasketPeriodFilter {
    enabled: boolean;
    mode: 'week' | 'custom';
    week?: string;
    from?: string;
    to?: string;
    label?: string;
}

interface DashboardPeriod {
    mode: 'week' | 'custom';
    week_key: string;
    from: string;
    to: string;
    label: string;
    timezone: string;
    current_week_key: string;
    is_current_week: boolean;
    prev_week_key: string;
    next_week_key: string;
}

interface DashboardSummary {
    total_packages: number;
    paid_packages: number;
    invoiced_packages: number;
    shipped_packages: number;
    open_packages: number;
    total_amount: string;
    paid_amount: string;
    pending_amount: string;
    currency: string;
}

interface DailyPoint {
    date: string;
    label: string;
    count: number;
    paid: number;
    shipped: number;
    total_amount: string;
}

interface WeeklyPoint {
    week_key: string;
    label: string;
    count: number;
    paid: number;
    shipped: number;
    total_amount: string;
    is_selected: boolean;
    is_current: boolean;
}

interface DashboardPayload {
    period: DashboardPeriod;
    summary: DashboardSummary;
    daily: DailyPoint[];
    weekly_trend: WeeklyPoint[];
}

const props = defineProps<{
    root: string;
    refreshTick?: number;
}>();

const emit = defineEmits<{
    periodChange: [BasketPeriodFilter];
}>();

const loading = ref(false);
const error = ref('');
const data = ref<DashboardPayload | null>(null);
const chartMode = ref<'daily' | 'weekly'>('daily');
const showChart = ref(true);
const showDateInputs = ref(false);
const filterBoardByPeriod = ref(true);

const activeMode = ref<'week' | 'custom'>('week');
const selectedWeek = ref<string>('');
const customFrom = ref('');
const customTo = ref('');

async function loadDashboard() {
    if (!props.root) return;
    loading.value = true;
    error.value = '';
    try {
        const params: Record<string, string> = {};
        if (activeMode.value === 'custom' && customFrom.value && customTo.value) {
            params.from = customFrom.value;
            params.to = customTo.value;
        } else if (selectedWeek.value) {
            params.week = selectedWeek.value;
        }
        const res = (await api.get(`${props.root}/baskets/dashboard`, { params })).data.data as DashboardPayload;
        data.value = res;
        if (!selectedWeek.value) {
            selectedWeek.value = res.period.week_key;
        }
        if (!customFrom.value) customFrom.value = res.period.from;
        if (!customTo.value) customTo.value = res.period.to;
        emitPeriod();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

function emitPeriod() {
    const p = data.value?.period;
    emit('periodChange', {
        enabled: filterBoardByPeriod.value,
        mode: activeMode.value,
        week: activeMode.value === 'week' ? (p?.week_key || selectedWeek.value || undefined) : undefined,
        from: activeMode.value === 'custom' ? (p?.from || customFrom.value || undefined) : undefined,
        to: activeMode.value === 'custom' ? (p?.to || customTo.value || undefined) : undefined,
        label: p?.label,
    });
}

function goWeek(weekKey: string) {
    activeMode.value = 'week';
    selectedWeek.value = weekKey;
    showDateInputs.value = false;
    loadDashboard();
}

function goCurrentWeek() {
    activeMode.value = 'week';
    selectedWeek.value = data.value?.period.current_week_key || '';
    showDateInputs.value = false;
    loadDashboard();
}

function applyCustomRange() {
    if (!customFrom.value || !customTo.value) return;
    activeMode.value = 'custom';
    loadDashboard();
}

function toggleFilterBoard() {
    filterBoardByPeriod.value = !filterBoardByPeriod.value;
    emitPeriod();
}

const chartOption = computed<EChartsCoreOption>(() => {
    const payload = data.value;
    if (!payload) return {};

    const isWeekly = chartMode.value === 'weekly';
    const items = isWeekly ? payload.weekly_trend : payload.daily;
    const labels = items.map(i => i.label);
    const totalSeries = items.map(i => i.count);
    const paidSeries = items.map(i => i.paid);
    const shippedSeries = items.map(i => i.shipped);

    return {
        animationDuration: 350,
        textStyle: { fontFamily: 'inherit', fontSize: 12 },
        tooltip: {
            trigger: 'axis',
            axisPointer: { type: 'shadow' },
        },
        legend: {
            top: 0,
            right: 4,
            itemWidth: 10,
            itemHeight: 10,
            textStyle: { fontSize: 11, color: '#5c5270' },
        },
        grid: {
            left: 10,
            right: 12,
            top: 30,
            bottom: 24,
            containLabel: true,
        },
        xAxis: {
            type: 'category',
            data: labels,
            axisLine: { lineStyle: { color: '#e3dcf2' } },
            axisLabel: { color: '#5c5270', fontSize: 11, interval: 0, rotate: isWeekly ? 18 : 0 },
        },
        yAxis: {
            type: 'value',
            minInterval: 1,
            splitLine: { lineStyle: { color: '#f1ecf8' } },
            axisLabel: { color: '#776c8d', fontSize: 11 },
        },
        series: [
            {
                name: 'Trabajados',
                type: 'bar',
                data: totalSeries,
                barMaxWidth: 26,
                itemStyle: { color: '#6435ed', borderRadius: [6, 6, 0, 0] },
            },
            {
                name: 'Pagados',
                type: 'bar',
                data: paidSeries,
                barMaxWidth: 20,
                itemStyle: { color: '#1f9d68', borderRadius: [6, 6, 0, 0] },
            },
            {
                name: 'Enviados',
                type: 'bar',
                data: shippedSeries,
                barMaxWidth: 20,
                itemStyle: { color: '#3b82f6', borderRadius: [6, 6, 0, 0] },
            },
        ],
    };
});

watch(() => props.root, () => {
    selectedWeek.value = '';
    activeMode.value = 'week';
    loadDashboard();
});

watch(() => props.refreshTick, () => {
    loadDashboard();
});

onMounted(() => {
    loadDashboard();
});
</script>

<template>
    <section class="panel basket-dash" aria-label="Resumen semanal de paquetes trabajados">
        <div class="basket-dash-head">
            <div class="basket-dash-title">
                <h3>Paquetes trabajados por semana</h3>
                <span v-if="data?.period" class="basket-week-badge" :class="{ 'is-past': !data.period.is_current_week }">
                    <template v-if="data.period.mode === 'custom'">Rango · </template>
                    <template v-else-if="data.period.is_current_week">Semana actual · </template>
                    <template v-else>Otra semana · </template>
                    {{ data.period.label }}
                </span>
            </div>
            <div class="basket-dash-controls">
                <button
                    v-if="data?.period"
                    type="button"
                    class="button secondary dash-mini-btn"
                    :disabled="loading"
                    @click="goWeek(data.period.prev_week_key)"
                >
                    ← Anterior
                </button>
                <button
                    v-if="data?.period && !data.period.is_current_week"
                    type="button"
                    class="button secondary dash-mini-btn"
                    :disabled="loading"
                    @click="goCurrentWeek"
                >
                    ↩ Volver a semana actual
                </button>
                <button
                    v-if="data?.period"
                    type="button"
                    class="button secondary dash-mini-btn"
                    :disabled="loading"
                    @click="goWeek(data.period.next_week_key)"
                >
                    Siguiente →
                </button>
                <button
                    type="button"
                    class="button secondary dash-mini-btn"
                    :aria-expanded="showDateInputs"
                    @click="showDateInputs = !showDateInputs"
                >
                    📅 Por fecha
                </button>
                <button
                    type="button"
                    class="button dash-mini-btn"
                    :class="filterBoardByPeriod ? 'primary' : 'secondary'"
                    @click="toggleFilterBoard"
                >
                    {{ filterBoardByPeriod ? 'Filtrando lista ✓' : 'Mostrando todas las fechas' }}
                </button>
            </div>
        </div>

        <div v-if="showDateInputs" class="basket-dash-dates">
            <label>
                Desde
                <input v-model="customFrom" type="date" />
            </label>
            <label>
                Hasta
                <input v-model="customTo" type="date" />
            </label>
            <button type="button" class="button primary dash-mini-btn" :disabled="loading || !customFrom || !customTo" @click="applyCustomRange">
                Aplicar fechas
            </button>
            <select
                v-if="data?.weekly_trend?.length"
                class="dash-week-select"
                :value="activeMode === 'week' ? data.period.week_key : ''"
                @change="goWeek(($event.target as HTMLSelectElement).value)"
            >
                <option value="" disabled>Ir a una semana…</option>
                <option v-for="wk in [...data.weekly_trend].reverse()" :key="wk.week_key" :value="wk.week_key">
                    {{ wk.label }}{{ wk.is_current ? ' (Actual)' : '' }} · {{ wk.count }} paq.
                </option>
            </select>
        </div>

        <p v-if="error" class="notice error" role="alert">{{ error }}</p>

        <div v-if="data?.summary" class="basket-dash-kpis">
            <article class="dash-kpi is-primary">
                <span class="dash-kpi-label">Paquetes trabajados</span>
                <strong class="dash-kpi-val">{{ data.summary.total_packages }}</strong>
            </article>
            <article class="dash-kpi">
                <span class="dash-kpi-label">Pagados</span>
                <strong class="dash-kpi-val is-ok">{{ data.summary.paid_packages }}</strong>
            </article>
            <article class="dash-kpi">
                <span class="dash-kpi-label">Facturados</span>
                <strong class="dash-kpi-val">{{ data.summary.invoiced_packages }}</strong>
            </article>
            <article class="dash-kpi">
                <span class="dash-kpi-label">Enviados</span>
                <strong class="dash-kpi-val is-blue">{{ data.summary.shipped_packages }}</strong>
            </article>
            <article class="dash-kpi">
                <span class="dash-kpi-label">Total trabajado</span>
                <strong class="dash-kpi-val dash-kpi-money">{{ amount(data.summary.total_amount, data.summary.currency) }}</strong>
            </article>
        </div>

        <div v-if="data" class="basket-dash-chart-head">
            <div class="dash-chart-tabs" role="tablist">
                <button type="button" class="dash-tab" :class="{ active: chartMode === 'daily' }" @click="chartMode = 'daily'">
                    Por día (Vie–Jue)
                </button>
                <button type="button" class="dash-tab" :class="{ active: chartMode === 'weekly' }" @click="chartMode = 'weekly'">
                    Por semana (8 semanas)
                </button>
            </div>
            <button type="button" class="text-button" @click="showChart = !showChart">
                {{ showChart ? 'Ocultar gráfico' : 'Ver gráfico' }}
            </button>
        </div>

        <div v-if="data && showChart" class="basket-dash-chart">
            <VChart :option="chartOption" autoresize class="dash-echart" />
        </div>
    </section>
</template>

<style scoped>
.basket-dash { display: grid; gap: 12px; padding: 14px 16px; min-width: 0; max-width: 100%; overflow: hidden; box-sizing: border-box; }
.basket-dash-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; min-width: 0; }
.basket-dash-title { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-width: 0; }
.basket-dash-title h3 { margin: 0; font-size: 15px; color: #2f2544; }
.basket-week-badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; background: #e8f8f0; color: #197a50; max-width: 100%; white-space: normal; }
.basket-week-badge.is-past { background: #f3effa; color: #5c5270; }
.basket-dash-controls { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; min-width: 0; }
.dash-mini-btn { min-height: 36px; padding: 5px 10px; font-size: 12.5px; white-space: nowrap; }
.basket-dash-dates { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; padding: 10px 12px; border-radius: 12px; background: #faf8ff; border: 1px solid #e6dff6; min-width: 0; }
.basket-dash-dates label { display: grid; gap: 4px; margin: 0; font-size: 12px; color: #5c5270; min-width: 0; }
.dash-week-select { min-height: 38px; font-size: 12.5px; max-width: 100%; }
.basket-dash-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 145px), 1fr)); gap: 10px; min-width: 0; }
.dash-kpi { display: grid; gap: 4px; padding: 10px 12px; border-radius: 12px; background: #faf9fd; border: 1px solid #eae4f6; min-width: 0; }
.dash-kpi.is-primary { background: #f4efff; border-color: #d6c5fa; }
.dash-kpi-label { font-size: 11.5px; color: #675d7d; font-weight: 600; }
.dash-kpi-val { font-size: 20px; font-weight: 800; color: #2b2140; white-space: nowrap; font-variant-numeric: tabular-nums; }
.dash-kpi-val.is-ok { color: #197a50; }
.dash-kpi-val.is-blue { color: #2563eb; }
.dash-kpi-money { font-size: 17px; }
.basket-dash-chart-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; min-width: 0; }
.dash-chart-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
.dash-tab { padding: 4px 10px; border-radius: 999px; border: 1px solid #dfd8f0; background: #faf8ff; color: #4d4264; font-size: 12px; font-weight: 600; cursor: pointer; }
.dash-tab.active { background: #6435ed; border-color: #6435ed; color: #fff; }
.basket-dash-chart { width: 100%; min-width: 0; max-width: 100%; height: 220px; overflow: hidden; }
.dash-echart { width: 100%; max-width: 100%; height: 100%; }
@media (max-width: 640px) {
    .basket-dash-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .basket-dash-kpis .dash-kpi:last-child { grid-column: 1 / -1; }
    .basket-dash-chart { height: 200px; }
}
</style>
