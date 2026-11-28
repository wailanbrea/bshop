<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import axios from 'axios';
import { api, errorMessage } from '../api';
import { amount } from '../catalog';
import type { SalesProduct, SalesVariant } from '../sales';
import AppDialog from './AppDialog.vue';

const MAX_VARIANTS = 200;

const props = withDefaults(defineProps<{
    root: string;
    customerId: number;
    customerActive: boolean;
    currency: string;
    inline?: boolean;
}>(), {
    inline: false,
});

type Link = { id: number; status: string; expires_at: string };
type OpenOrder = { id: number; number: string; warehouse_id: number; shipping_total: string; total: string };
type WarehouseOption = { id: number; name: string; is_active: boolean; is_default?: boolean };

const open = ref(false);
const busy = ref(false);
const catalogLoading = ref(false);
const error = ref('');
const opener = ref<HTMLElement | null>(null);
const linkBox = ref<HTMLElement | null>(null);

const warehouses = ref<WarehouseOption[]>([]);
const warehouse = ref('');
const targetOrderId = ref<number | ''>('');
const openOrders = ref<OpenOrder[]>([]);
const hours = ref('24');
const shipping = ref('0');
const query = ref('');
const categoryId = ref<number | ''>('');
const brandId = ref<number | ''>('');
const sort = ref<'newest' | 'name' | 'price_asc' | 'price_desc'>('newest');
const inStockOnly = ref(false);
const categories = ref<{ id: number; name: string; is_active: boolean }[]>([]);
const brands = ref<{ id: number; name: string; is_active: boolean }[]>([]);
const products = ref<SalesProduct[]>([]);
const page = ref(1);
const lastPage = ref(1);
const totalProducts = ref(0);
const selected = ref<{ id: number; name: string }[]>([]);

const links = ref<Link[]>([]);
const url = ref('');
const urlId = ref<number | null>(null);
const copied = ref(false);
const pending = ref<Record<string, unknown> | null>(null);
const sendingWs = ref(false);
const wsSent = ref('');

const endpoint = computed(() => `${props.root}/order-request-links`);
const selectedIdSet = computed(() => new Set(selected.value.map(v => v.id)));
const storeIdFromRoot = computed(() => {
    const match = props.root.match(/\/stores\/(\d+)/);
    return match ? Number(match[1]) : undefined;
});
const hasActiveFilters = computed(() => Boolean(query.value.trim() || categoryId.value !== '' || brandId.value !== '' || inStockOnly.value || sort.value !== 'newest'));

let timer: ReturnType<typeof setTimeout> | undefined;
let token = 0;

function variantAvailableNumber(variant: SalesVariant): number | null {
    if (variant.available === null || variant.available === undefined || variant.available === '') return null;
    const num = Number(variant.available);
    return Number.isFinite(num) ? num : null;
}

function isOutOfStock(product: SalesProduct, variant: SalesVariant): boolean {
    if (!product.track_stock) return false;
    const avail = variantAvailableNumber(variant);
    return avail !== null && avail <= 0;
}

function formatStockLabel(product: SalesProduct, variant: SalesVariant): string {
    if (!product.track_stock) return 'Disponible';
    const avail = variantAvailableNumber(variant);
    if (avail === null) return 'Disponible';
    if (avail <= 0) return 'Agotado';
    const qty = Number.isInteger(avail) ? String(avail) : avail.toFixed(2).replace(/\.?0+$/, '');
    return `Disp: ${qty}`;
}

function variantLabel(variant: SalesVariant): string {
    const attrs = variant.attributes.map(a => `${a.name}: ${a.value}`).join(' / ');
    return attrs || variant.sku;
}

async function loadCatalogOptions() {
    try {
        const params = storeIdFromRoot.value ? { store_id: storeIdFromRoot.value, used_only: 1 } : undefined;
        const res = await api.get('/business/catalog/options', { params });
        const data = res.data?.data;
        categories.value = Array.isArray(data?.categories) ? data.categories.filter((c: { is_active: boolean }) => Boolean(c.is_active)) : [];
        brands.value = Array.isArray(data?.brands) ? data.brands.filter((b: { is_active: boolean }) => Boolean(b.is_active)) : [];
    } catch {
        // Non-fatal if role cannot read catalog options
    }
}

async function search(targetPage = 1) {
    const current = ++token;
    if (!warehouse.value) {
        products.value = [];
        return;
    }
    catalogLoading.value = true;
    try {
        const result = await api.get(`${props.root}/sales/catalog`, {
            params: {
                warehouse_id: Number(warehouse.value),
                q: query.value.trim() || undefined,
                category_id: categoryId.value !== '' ? Number(categoryId.value) : undefined,
                brand_id: brandId.value !== '' ? Number(brandId.value) : undefined,
                in_stock: inStockOnly.value ? 1 : undefined,
                sort: sort.value,
                page: targetPage,
            },
        });
        if (current === token) {
            products.value = Array.isArray(result.data?.data) ? result.data.data : [];
            page.value = Number(result.data?.meta?.current_page || targetPage);
            lastPage.value = Math.max(1, Number(result.data?.meta?.last_page || 1));
            totalProducts.value = Number(result.data?.meta?.total ?? products.value.length);
        }
    } catch (e) {
        if (current === token) error.value = errorMessage(e);
    } finally {
        if (current === token) catalogLoading.value = false;
    }
}

function clearFilters() {
    query.value = '';
    categoryId.value = '';
    brandId.value = '';
    inStockOnly.value = false;
    sort.value = 'newest';
}

function selectCurrentPage() {
    if (busy.value || pending.value || !props.customerActive) return;
    const next = [...selected.value];
    const seen = new Set(next.map(v => v.id));
    for (const product of products.value) {
        const eligible = product.variants.filter(v => !isOutOfStock(product, v));
        const list = eligible.length ? eligible : product.variants;
        for (const v of list) {
            if (next.length >= MAX_VARIANTS) break;
            if (!seen.has(v.id)) {
                seen.add(v.id);
                next.push({ id: v.id, name: `${product.name} · ${variantLabel(v)}` });
            }
        }
        if (next.length >= MAX_VARIANTS) break;
    }
    selected.value = next;
}

async function loadInitial() {
    busy.value = true;
    error.value = '';
    try {
        const [list, locations] = await Promise.all([
            api.get(endpoint.value, { params: { customer_id: props.customerId } }),
            api.get(`${props.root}/warehouses`),
            loadCatalogOptions(),
        ]);
        links.value = Array.isArray(list.data?.data) ? list.data.data : [];
        openOrders.value = Array.isArray(list.data?.open_orders) ? list.data.open_orders : [];
        const activeWarehouses = (Array.isArray(locations.data?.data) ? locations.data.data : [])
            .filter((w: WarehouseOption) => Boolean(w.is_active));
        warehouses.value = activeWarehouses;
        const preferred = activeWarehouses.find((w: WarehouseOption) => Boolean(w.is_default)) || activeWarehouses[0];
        const nextWarehouse = preferred ? String(preferred.id) : '';
        if (!warehouse.value && nextWarehouse) {
            warehouse.value = nextWarehouse;
        } else if (warehouse.value) {
            await search(1);
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

watch(query, () => {
    clearTimeout(timer);
    ++token;
    timer = setTimeout(() => search(1), 220);
});

watch([categoryId, brandId, sort, inStockOnly], () => {
    if (warehouse.value) {
        search(1);
    }
});

watch(warehouse, () => {
    selected.value = [];
    products.value = [];
    page.value = 1;
    lastPage.value = 1;
    if (warehouse.value) {
        search(1);
    }
});

watch(targetOrderId, (val) => {
    if (val) {
        const ord = openOrders.value.find(o => o.id === Number(val));
        if (ord && ord.warehouse_id) warehouse.value = String(ord.warehouse_id);
    }
});

async function show(event: Event) {
    opener.value = event.currentTarget as HTMLElement;
    open.value = true;
    await loadInitial();
}

function toggle(id: number, name: string) {
    if (busy.value || pending.value || !props.customerActive) return;
    if (selectedIdSet.value.has(id)) {
        selected.value = selected.value.filter(v => v.id !== id);
    } else if (selected.value.length < MAX_VARIANTS) {
        selected.value = [...selected.value, { id, name }];
    }
}

function allProductVariantsSelected(product: SalesProduct): boolean {
    const eligible = product.variants.filter(v => !isOutOfStock(product, v));
    const list = eligible.length ? eligible : product.variants;
    return list.length > 0 && list.every(v => selectedIdSet.value.has(v.id));
}

function toggleProduct(product: SalesProduct) {
    if (busy.value || pending.value || !props.customerActive) return;
    const eligible = product.variants.filter(v => !isOutOfStock(product, v));
    const targetVariants = eligible.length ? eligible : product.variants;
    const targetIds = new Set(targetVariants.map(v => v.id));

    if (allProductVariantsSelected(product)) {
        selected.value = selected.value.filter(v => !targetIds.has(v.id));
        return;
    }

    const next = [...selected.value];
    for (const v of targetVariants) {
        if (next.length >= MAX_VARIANTS) break;
        if (!selectedIdSet.value.has(v.id)) {
            next.push({ id: v.id, name: `${product.name} · ${variantLabel(v)}` });
        }
    }
    selected.value = next;
}

function clearSelection() {
    if (busy.value || pending.value) return;
    selected.value = [];
}

async function generate() {
    if (busy.value || !props.customerActive || !warehouse.value || !selected.value.length) return;
    busy.value = true;
    error.value = '';
    copied.value = false;
    wsSent.value = '';
    pending.value ??= {
        request_key: crypto.randomUUID(),
        customer_id: props.customerId,
        warehouse_id: Number(warehouse.value),
        ...(targetOrderId.value ? { target_order_id: Number(targetOrderId.value) } : {}),
        variant_ids: selected.value.map(v => v.id),
        hours: Number(hours.value),
        shipping: shipping.value,
    };
    try {
        const result = (await api.post(endpoint.value, pending.value)).data.data;
        pending.value = null;
        url.value = result.path ? new URL(result.path, location.origin).href : '';
        urlId.value = result.link.id;
        links.value = [result.link, ...links.value.filter(l => l.id !== result.link.id)].slice(0, 20);
        requestAnimationFrame(() => linkBox.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }));
    } catch (e) {
        error.value = errorMessage(e);
        if (axios.isAxiosError(e) && e.response && [409, 422].includes(e.response.status)) pending.value = null;
    } finally {
        busy.value = false;
    }
}

async function revoke(link: Link) {
    busy.value = true;
    error.value = '';
    try {
        const result = (await api.post(`${endpoint.value}/${link.id}/revoke`)).data.data;
        links.value = links.value.map(l => (l.id === link.id ? result : l));
        if (urlId.value === link.id) {
            url.value = '';
            copied.value = false;
            wsSent.value = '';
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function copy() {
    try {
        await navigator.clipboard.writeText(url.value);
        copied.value = true;
    } catch {
        error.value = 'Selecciona y copia el enlace del campo.';
    }
}

async function sendLinkWhatsApp() {
    if (!url.value || sendingWs.value) return;
    sendingWs.value = true;
    error.value = '';
    wsSent.value = '';
    const activeLink = links.value.find(l => l.id === urlId.value) || links.value[0];
    try {
        await api.post(`${props.root}/whatsapp/catalog-link`, {
            customer_id: props.customerId,
            share_url: url.value,
            expires_at: activeLink?.expires_at || new Date(Date.now() + 86400000).toISOString(),
        });
        wsSent.value = 'Enlace enviado por WhatsApp API al cliente.';
    } catch {
        const text = `Hola, aquí tienes tu enlace de catálogo personalizado para elegir tus artículos: ${url.value}`;
        window.open(`https://wa.me/?text=${encodeURIComponent(text)}`, '_blank', 'noopener,noreferrer');
    } finally {
        sendingWs.value = false;
    }
}

const statusLabels: Record<string, string> = {
    active: 'Activo',
    used: 'Pedido confirmado',
    expired: 'Caducado',
    revoked: 'Revocado',
};

onMounted(() => {
    if (props.inline) {
        loadInitial();
    }
});

onUnmounted(() => {
    ++token;
    clearTimeout(timer);
});
</script>

<template>
    <template v-if="inline">
        <div class="rlm-body">
            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="!customerActive" class="notice">Reactiva el cliente para generar nuevos enlaces. Puedes revocar los existentes.</p>

            <!-- Generated URL banner highlighted at top -->
            <section v-if="url" ref="linkBox" class="rlm-generated" aria-label="Enlace generado">
                <div class="rlm-generated-head">
                    <strong>Enlace de pedido listo para compartir</strong>
                    <span class="rlm-badge is-active">Activo</span>
                </div>
                <label class="rlm-url-label">
                    Enlace de pedido para el cliente
                    <input :value="url" type="url" readonly @focus="($event.target as HTMLInputElement).select()" />
                </label>
                <div class="rlm-generated-actions">
                    <button type="button" class="button primary" :disabled="sendingWs" @click="sendLinkWhatsApp">
                        {{ sendingWs ? 'Enviando…' : 'Enviar por WhatsApp' }}
                    </button>
                    <button type="button" class="button secondary" @click="copy">Copiar enlace de pedido</button>
                    <a class="button secondary" :href="url" target="_blank" rel="noopener noreferrer">Abrir vista del cliente</a>
                </div>
                <p v-if="copied" class="notice success" role="status">Enlace copiado al portapapeles.</p>
                <p v-if="wsSent" class="notice success" role="status">{{ wsSent }}</p>
                <p class="muted rlm-hint">La confirmación en esta vista crea un apartado real. No confirmes si solo deseas probar.</p>
            </section>

            <!-- Settings -->
            <fieldset class="rlm-config" :disabled="busy || !!pending || !customerActive">
                <label v-if="openOrders.length" class="rlm-span-2">
                    Destino del enlace
                    <select v-model="targetOrderId">
                        <option value="">Crear un apartado nuevo</option>
                        <option v-for="ord in openOrders" :key="ord.id" :value="ord.id">
                            Agregar artículos al apartado abierto #{{ ord.number }} ({{ amount(ord.total, currency) }})
                        </option>
                    </select>
                </label>
                <label>
                    Almacén del pedido
                    <select v-model="warehouse" :disabled="!!targetOrderId">
                        <option v-for="w in warehouses" :key="w.id" :value="String(w.id)">{{ w.name }}</option>
                    </select>
                </label>
                <label>
                    Duración del enlace
                    <select v-model="hours">
                        <option value="1">1 hora</option>
                        <option value="24">24 horas</option>
                        <option value="72">3 días</option>
                        <option value="168">7 días</option>
                    </select>
                </label>
                <label>
                    Envío acordado
                    <input v-model="shipping" inputmode="decimal" maxlength="20" />
                </label>
            </fieldset>

            <!-- Selection summary & primary action -->
            <section class="rlm-selection-bar" aria-label="Variantes seleccionadas">
                <div class="rlm-selection-meta">
                    <strong>{{ selected.length }} {{ selected.length === 1 ? 'variante autorizada' : 'variantes autorizadas' }}</strong>
                    <span class="muted">(máximo {{ MAX_VARIANTS }})</span>
                    <button v-if="selected.length" type="button" class="text-button" :disabled="busy || !!pending" @click="clearSelection">
                        Limpiar selección
                    </button>
                </div>
                <button
                    type="button"
                    class="button primary"
                    :disabled="busy || !customerActive || !warehouse || !selected.length"
                    @click="generate"
                >
                    {{ pending ? 'Reintentar enlace de pedido' : 'Generar enlace de pedido' }}
                </button>
            </section>
            <p v-if="pending" class="notice">Reintentar conserva la misma autorización y duración.</p>

            <ul v-if="selected.length" class="rlm-chips">
                <li v-for="variant in selected" :key="variant.id" class="rlm-chip">
                    <span>{{ variant.name }}</span>
                    <button
                        type="button"
                        class="rlm-chip-remove"
                        :aria-label="`Retirar autorización ${variant.name}`"
                        :disabled="busy || !!pending"
                        @click="toggle(variant.id, variant.name)"
                    >×</button>
                </li>
            </ul>

            <!-- Catalog filters -->
            <section class="rlm-filters" aria-label="Filtros del catálogo">
                <div v-if="categories.length" class="rlm-category-pills" role="group" aria-label="Categorías">
                    <button
                        type="button"
                        class="button rlm-pill"
                        :class="categoryId === '' ? 'primary' : 'secondary'"
                        :aria-pressed="categoryId === ''"
                        @click="categoryId = ''"
                    >Todas</button>
                    <button
                        v-for="cat in categories"
                        :key="cat.id"
                        type="button"
                        class="button rlm-pill"
                        :class="categoryId === cat.id ? 'primary' : 'secondary'"
                        :aria-pressed="categoryId === cat.id"
                        @click="categoryId = cat.id"
                    >{{ cat.name }}</button>
                </div>
                <div class="rlm-filter-row">
                    <label>
                        Buscar en catálogo
                        <input v-model="query" type="search" maxlength="120" placeholder="Nombre, categoría, marca o SKU…" />
                    </label>
                    <label v-if="brands.length">
                        Marca
                        <select v-model="brandId">
                            <option value="">Todas las marcas</option>
                            <option v-for="b in brands" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                    </label>
                    <label>
                        Ordenar
                        <select v-model="sort">
                            <option value="newest">Más recientes</option>
                            <option value="name">Nombre (A–Z)</option>
                            <option value="price_asc">Menor precio</option>
                            <option value="price_desc">Mayor precio</option>
                        </select>
                    </label>
                </div>
                <div class="rlm-filter-toggles">
                    <label class="rlm-checkbox">
                        <input v-model="inStockOnly" type="checkbox" />
                        <span>Solo con stock disponible</span>
                    </label>
                    <div class="rlm-filter-actions">
                        <button v-if="hasActiveFilters" type="button" class="text-button" @click="clearFilters">Limpiar filtros</button>
                        <button v-if="products.length" type="button" class="text-button" :disabled="busy || !!pending || !customerActive" @click="selectCurrentPage">
                            Seleccionar esta página
                        </button>
                    </div>
                </div>
            </section>

            <!-- Product & variant picker -->
            <section aria-label="Variantes autorizables" class="rlm-catalog">
                <div class="rlm-catalog-head">
                    <h3>Catálogo disponible</h3>
                    <span v-if="!catalogLoading && totalProducts > 0" class="muted">{{ totalProducts }} {{ totalProducts === 1 ? 'producto' : 'productos' }}</span>
                </div>
                <p v-if="busy || catalogLoading" class="muted" role="status">Cargando catálogo…</p>
                <p v-else-if="!warehouse" class="notice">No hay almacenes activos disponibles en esta sucursal.</p>
                <p v-else-if="!products.length" class="muted">No se encontraron productos activos con esa búsqueda.</p>
                <div v-else class="rlm-product-grid">
                    <article v-for="product in products" :key="product.id" class="rlm-product-card">
                        <div class="rlm-product-top">
                            <img
                                v-if="product.image?.renditions?.card?.url || product.variants.find(v => v.image_url)?.image_url"
                                :src="product.image?.renditions?.card?.url || product.variants.find(v => v.image_url)?.image_url || undefined"
                                :alt="`Foto de ${product.name}`"
                                class="rlm-product-photo"
                                loading="lazy"
                            />
                            <div class="rlm-product-info">
                                <strong>{{ product.name }}</strong>
                                <button
                                    type="button"
                                    class="text-button rlm-select-all"
                                    :disabled="busy || !!pending || !customerActive"
                                    @click="toggleProduct(product)"
                                >
                                    {{ allProductVariantsSelected(product) ? 'Quitar todas' : 'Seleccionar disponibles' }}
                                </button>
                            </div>
                        </div>
                        <div class="rlm-variants">
                            <button
                                v-for="variant in product.variants"
                                :key="variant.id"
                                type="button"
                                class="rlm-variant-btn"
                                :class="{ 'is-selected': selectedIdSet.has(variant.id), 'is-out': isOutOfStock(product, variant) }"
                                :aria-pressed="selectedIdSet.has(variant.id)"
                                :disabled="busy || !!pending || !customerActive || (!selectedIdSet.has(variant.id) && selected.length >= MAX_VARIANTS)"
                                @click="toggle(variant.id, `${product.name} · ${variantLabel(variant)}`)"
                            >
                                <span class="rlm-variant-title">
                                    {{ selectedIdSet.has(variant.id) ? '✓ ' : '' }}{{ variantLabel(variant) }}
                                </span>
                                <span class="rlm-variant-meta">
                                    <span class="rlm-variant-price">{{ amount(variant.price, currency) }}</span>
                                    <span class="rlm-variant-stock" :class="{ 'is-out': isOutOfStock(product, variant) }">
                                        {{ formatStockLabel(product, variant) }}
                                    </span>
                                </span>
                            </button>
                        </div>
                    </article>
                </div>
                <div v-if="lastPage > 1" class="rlm-pagination">
                    <button type="button" class="button secondary" :disabled="catalogLoading || page <= 1" @click="search(page - 1)">Anterior</button>
                    <span>Página {{ page }} de {{ lastPage }}</span>
                    <button type="button" class="button secondary" :disabled="catalogLoading || page >= lastPage" @click="search(page + 1)">Siguiente</button>
                </div>
            </section>

            <!-- Recent links -->
            <section aria-label="Enlaces de pedido recientes" class="rlm-recent">
                <div class="rlm-catalog-head">
                    <h3>Enlaces recientes</h3>
                    <span class="muted">Por seguridad, la URL solo se muestra al generarla.</span>
                </div>
                <p v-if="!links.length" class="muted">Este cliente todavía no tiene enlaces generados.</p>
                <div v-else class="rlm-recent-list">
                    <article v-for="link in links" :key="link.id" class="rlm-recent-card">
                        <div class="rlm-recent-info">
                            <strong>#{{ link.id }} · {{ statusLabels[link.status] || link.status }}</strong>
                            <small class="muted">Vence: {{ new Date(link.expires_at).toLocaleString('es') }}</small>
                        </div>
                        <button
                            v-if="link.status !== 'revoked'"
                            type="button"
                            class="button secondary"
                            :disabled="busy"
                            :aria-label="`Revocar enlace de pedido #${link.id}`"
                            @click="revoke(link)"
                        >Revocar acceso</button>
                    </article>
                </div>
            </section>
        </div>
    </template>

    <template v-else>
        <button type="button" class="button secondary" @click="show">Enlace para nuevo pedido</button>
        <AppDialog :open="open" title="Enlace para nuevo pedido" :busy="busy" wide :return-focus="opener" @close="open = false">
            <div class="rlm-body">
                <p class="muted rlm-hint">El cliente podrá elegir únicamente las variantes que autorices y confirmar un apartado con los precios vigentes.</p>
                <p v-if="error" class="notice error" role="alert">{{ error }}</p>
                <p v-if="!customerActive" class="notice">Reactiva el cliente para generar nuevos enlaces. Puedes revocar los existentes.</p>

                <section v-if="url" ref="linkBox" class="rlm-generated" aria-label="Enlace generado">
                    <div class="rlm-generated-head">
                        <strong>Enlace de pedido listo para compartir</strong>
                        <span class="rlm-badge is-active">Activo</span>
                    </div>
                    <label class="rlm-url-label">
                        Enlace de pedido para el cliente
                        <input :value="url" type="url" readonly @focus="($event.target as HTMLInputElement).select()" />
                    </label>
                    <div class="rlm-generated-actions">
                        <button type="button" class="button primary" :disabled="sendingWs" @click="sendLinkWhatsApp">
                            {{ sendingWs ? 'Enviando…' : 'Enviar por WhatsApp' }}
                        </button>
                        <button type="button" class="button secondary" @click="copy">Copiar enlace de pedido</button>
                        <a class="button secondary" :href="url" target="_blank" rel="noopener noreferrer">Abrir vista del cliente</a>
                    </div>
                    <p v-if="copied" class="notice success" role="status">Enlace copiado al portapapeles.</p>
                    <p v-if="wsSent" class="notice success" role="status">{{ wsSent }}</p>
                    <p class="muted rlm-hint">La confirmación en esta vista crea un apartado real. No confirmes si solo deseas probar.</p>
                </section>

                <fieldset class="rlm-config" :disabled="busy || !!pending || !customerActive">
                    <label v-if="openOrders.length" class="rlm-span-2">
                        Destino del enlace
                        <select v-model="targetOrderId">
                            <option value="">Crear un apartado nuevo</option>
                            <option v-for="ord in openOrders" :key="ord.id" :value="ord.id">
                                Agregar artículos al apartado abierto #{{ ord.number }} ({{ amount(ord.total, currency) }})
                            </option>
                        </select>
                    </label>
                    <label>
                        Almacén del pedido
                        <select v-model="warehouse" :disabled="!!targetOrderId">
                            <option v-for="w in warehouses" :key="w.id" :value="String(w.id)">{{ w.name }}</option>
                        </select>
                    </label>
                    <label>
                        Duración del enlace
                        <select v-model="hours">
                            <option value="1">1 hora</option>
                            <option value="24">24 horas</option>
                            <option value="72">3 días</option>
                            <option value="168">7 días</option>
                        </select>
                    </label>
                    <label>
                        Envío acordado
                        <input v-model="shipping" inputmode="decimal" maxlength="20" />
                    </label>
                </fieldset>

                <section class="rlm-selection-bar" aria-label="Variantes seleccionadas">
                    <div class="rlm-selection-meta">
                        <strong>{{ selected.length }} {{ selected.length === 1 ? 'variante autorizada' : 'variantes autorizadas' }}</strong>
                        <span class="muted">(máximo {{ MAX_VARIANTS }})</span>
                        <button v-if="selected.length" type="button" class="text-button" :disabled="busy || !!pending" @click="clearSelection">
                            Limpiar selección
                        </button>
                    </div>
                    <button
                        type="button"
                        class="button primary"
                        :disabled="busy || !customerActive || !warehouse || !selected.length"
                        @click="generate"
                    >
                        {{ pending ? 'Reintentar enlace de pedido' : 'Generar enlace de pedido' }}
                    </button>
                </section>
                <p v-if="pending" class="notice">Reintentar conserva la misma autorización y duración.</p>

                <ul v-if="selected.length" class="rlm-chips">
                    <li v-for="variant in selected" :key="variant.id" class="rlm-chip">
                        <span>{{ variant.name }}</span>
                        <button
                            type="button"
                            class="rlm-chip-remove"
                            :aria-label="`Retirar autorización ${variant.name}`"
                            :disabled="busy || !!pending"
                            @click="toggle(variant.id, variant.name)"
                        >×</button>
                    </li>
                </ul>

                <section class="rlm-filters" aria-label="Filtros del catálogo">
                    <div v-if="categories.length" class="rlm-category-pills" role="group" aria-label="Categorías">
                        <button
                            type="button"
                            class="button rlm-pill"
                            :class="categoryId === '' ? 'primary' : 'secondary'"
                            :aria-pressed="categoryId === ''"
                            @click="categoryId = ''"
                        >Todas</button>
                        <button
                            v-for="cat in categories"
                            :key="cat.id"
                            type="button"
                            class="button rlm-pill"
                            :class="categoryId === cat.id ? 'primary' : 'secondary'"
                            :aria-pressed="categoryId === cat.id"
                            @click="categoryId = cat.id"
                        >{{ cat.name }}</button>
                    </div>
                    <div class="rlm-filter-row">
                        <label>
                            Buscar en catálogo
                            <input v-model="query" type="search" maxlength="120" placeholder="Nombre, categoría, marca o SKU…" />
                        </label>
                        <label v-if="brands.length">
                            Marca
                            <select v-model="brandId">
                                <option value="">Todas las marcas</option>
                                <option v-for="b in brands" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </select>
                        </label>
                        <label>
                            Ordenar
                            <select v-model="sort">
                                <option value="newest">Más recientes</option>
                                <option value="name">Nombre (A–Z)</option>
                                <option value="price_asc">Menor precio</option>
                                <option value="price_desc">Mayor precio</option>
                            </select>
                        </label>
                    </div>
                    <div class="rlm-filter-toggles">
                        <label class="rlm-checkbox">
                            <input v-model="inStockOnly" type="checkbox" />
                            <span>Solo con stock disponible</span>
                        </label>
                        <div class="rlm-filter-actions">
                            <button v-if="hasActiveFilters" type="button" class="text-button" @click="clearFilters">Limpiar filtros</button>
                            <button v-if="products.length" type="button" class="text-button" :disabled="busy || !!pending || !customerActive" @click="selectCurrentPage">
                                Seleccionar esta página
                            </button>
                        </div>
                    </div>
                </section>

                <section aria-label="Variantes autorizables" class="rlm-catalog">
                    <p v-if="busy || catalogLoading" class="muted" role="status">Cargando catálogo…</p>
                    <p v-else-if="!products.length" class="muted">No se encontraron productos activos con esa búsqueda.</p>
                    <div v-else class="rlm-product-grid">
                        <article v-for="product in products" :key="product.id" class="rlm-product-card">
                            <div class="rlm-product-top">
                                <img
                                    v-if="product.image?.renditions?.card?.url || product.variants.find(v => v.image_url)?.image_url"
                                    :src="product.image?.renditions?.card?.url || product.variants.find(v => v.image_url)?.image_url || undefined"
                                    :alt="`Foto de ${product.name}`"
                                    class="rlm-product-photo"
                                    loading="lazy"
                                />
                                <div class="rlm-product-info">
                                    <strong>{{ product.name }}</strong>
                                    <button
                                        type="button"
                                        class="text-button rlm-select-all"
                                        :disabled="busy || !!pending || !customerActive"
                                        @click="toggleProduct(product)"
                                    >
                                        {{ allProductVariantsSelected(product) ? 'Quitar todas' : 'Seleccionar disponibles' }}
                                    </button>
                                </div>
                            </div>
                            <div class="rlm-variants">
                                <button
                                    v-for="variant in product.variants"
                                    :key="variant.id"
                                    type="button"
                                    class="rlm-variant-btn"
                                    :class="{ 'is-selected': selectedIdSet.has(variant.id), 'is-out': isOutOfStock(product, variant) }"
                                    :aria-pressed="selectedIdSet.has(variant.id)"
                                    :disabled="busy || !!pending || !customerActive || (!selectedIdSet.has(variant.id) && selected.length >= MAX_VARIANTS)"
                                    @click="toggle(variant.id, `${product.name} · ${variantLabel(variant)}`)"
                                >
                                    <span class="rlm-variant-title">
                                        {{ selectedIdSet.has(variant.id) ? '✓ ' : '' }}{{ variantLabel(variant) }}
                                    </span>
                                    <span class="rlm-variant-meta">
                                        <span class="rlm-variant-price">{{ amount(variant.price, currency) }}</span>
                                        <span class="rlm-variant-stock" :class="{ 'is-out': isOutOfStock(product, variant) }">
                                            {{ formatStockLabel(product, variant) }}
                                        </span>
                                    </span>
                                </button>
                            </div>
                        </article>
                    </div>
                    <div v-if="lastPage > 1" class="rlm-pagination">
                        <button type="button" class="button secondary" :disabled="catalogLoading || page <= 1" @click="search(page - 1)">Anterior</button>
                        <span>Página {{ page }} de {{ lastPage }}</span>
                        <button type="button" class="button secondary" :disabled="catalogLoading || page >= lastPage" @click="search(page + 1)">Siguiente</button>
                    </div>
                </section>

                <section aria-label="Enlaces de pedido recientes" class="rlm-recent">
                    <h3>Enlaces recientes</h3>
                    <p v-if="!links.length" class="muted">Este cliente todavía no tiene enlaces generados.</p>
                    <div v-else class="rlm-recent-list">
                        <article v-for="link in links" :key="link.id" class="rlm-recent-card">
                            <div class="rlm-recent-info">
                                <strong>#{{ link.id }} · {{ statusLabels[link.status] || link.status }}</strong>
                                <small class="muted">Vence: {{ new Date(link.expires_at).toLocaleString('es') }}</small>
                            </div>
                            <button
                                v-if="link.status !== 'revoked'"
                                type="button"
                                class="button secondary"
                                :disabled="busy"
                                :aria-label="`Revocar enlace de pedido #${link.id}`"
                                @click="revoke(link)"
                            >Revocar acceso</button>
                        </article>
                    </div>
                </section>
            </div>
            <template #footer>
                <button type="button" class="button secondary" :disabled="busy" @click="open = false">Cerrar</button>
            </template>
        </AppDialog>
    </template>
</template>

<style scoped>
.rlm-body { display: grid; gap: 16px; }
.rlm-hint { margin: 0; font-size: 13px; }
.rlm-generated { display: grid; gap: 12px; padding: 16px; border-radius: 14px; background: #f4f0ff; border: 1px solid #d5c7fb; }
.rlm-generated-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.rlm-badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap; }
.rlm-badge.is-active { background: #e8f8f0; color: #1f6b47; border: 1px solid #c3ead7; }
.rlm-url-label { display: grid; gap: 6px; margin: 0; }
.rlm-generated-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.rlm-config { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; border: 0; padding: 0; margin: 0; }
.rlm-config label { display: grid; gap: 6px; margin: 0; min-width: 0; font-size: 13px; color: #4d4264; }
.rlm-span-2 { grid-column: 1 / -1; }
.rlm-filters { display: grid; gap: 10px; padding: 12px 14px; border-radius: 12px; background: #faf9fd; border: 1px solid #e7e1f4; }
.rlm-category-pills { display: flex; flex-wrap: wrap; gap: 6px; }
.rlm-pill { min-height: 36px; padding: 6px 12px; font-size: 13px; border-radius: 999px; }
.rlm-filter-row { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
.rlm-filter-row label { display: grid; gap: 5px; margin: 0; min-width: 0; font-size: 12.5px; color: #55486e; }
.rlm-filter-toggles { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.rlm-checkbox { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; color: #3d3253; cursor: pointer; margin: 0; }
.rlm-checkbox input[type="checkbox"] { width: 18px; height: 18px; accent-color: #6435ed; flex-shrink: 0; }
.rlm-filter-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.rlm-selection-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border-radius: 12px; background: #faf8ff; border: 1px solid #e5dff5; }
.rlm-selection-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 13.5px; }
.rlm-chips { display: flex; flex-wrap: wrap; gap: 6px; list-style: none; padding: 0; margin: 0; max-height: 120px; overflow-y: auto; }
.rlm-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 999px; background: #efe9ff; border: 1px solid #d4c6fa; color: #3c227a; font-size: 12.5px; max-width: 100%; }
.rlm-chip span { overflow-wrap: anywhere; }
.rlm-chip-remove { border: 0; background: transparent; color: #5b3da8; font-size: 16px; line-height: 1; padding: 0 2px; cursor: pointer; }
.rlm-catalog { display: grid; gap: 12px; }
.rlm-catalog-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.rlm-catalog-head h3 { margin: 0; font-size: 15px; color: #3d3253; }
.rlm-product-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.rlm-product-card { display: grid; align-content: start; gap: 10px; padding: 14px; border-radius: 14px; border: 1px solid #e5dff0; background: #fff; min-width: 0; }
.rlm-product-top { display: flex; align-items: center; gap: 12px; min-width: 0; }
.rlm-product-photo { width: 64px; height: 64px; object-fit: contain; border-radius: 10px; background: #f7f5fa; flex-shrink: 0; border: 1px solid #eee9f8; }
.rlm-product-info { display: grid; gap: 4px; min-width: 0; }
.rlm-product-info strong { font-size: 14px; color: #2f2544; overflow-wrap: anywhere; }
.rlm-select-all { justify-self: start; font-size: 12.5px; padding: 0; min-height: auto; }
.rlm-variants { display: grid; gap: 6px; }
.rlm-variant-btn { display: grid; gap: 4px; width: 100%; text-align: left; padding: 9px 11px; border-radius: 10px; border: 1px solid #e2dcf0; background: #fcfbff; color: #362c4d; cursor: pointer; font: inherit; transition: border-color 0.15s, background 0.15s; }
.rlm-variant-btn:hover:not(:disabled) { border-color: #8c6be6; background: #f6f2ff; }
.rlm-variant-btn.is-selected { background: #ede6ff; border-color: #6b46d9; color: #2b1469; }
.rlm-variant-btn.is-out:not(.is-selected) { opacity: 0.72; }
.rlm-variant-title { font-size: 13px; font-weight: 600; overflow-wrap: anywhere; }
.rlm-variant-meta { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.rlm-variant-price { font-size: 13px; font-weight: 700; white-space: nowrap; }
.rlm-variant-stock { font-size: 11.5px; font-weight: 600; padding: 2px 7px; border-radius: 999px; background: #eef9f3; color: #216e49; white-space: nowrap; }
.rlm-variant-stock.is-out { background: #fdf0f2; color: #a63244; }
.rlm-pagination { display: flex; align-items: center; justify-content: center; gap: 12px; flex-wrap: wrap; }
.rlm-recent { display: grid; gap: 10px; padding-top: 8px; border-top: 1px solid #ece7f5; }
.rlm-recent h3 { margin: 0; font-size: 15px; color: #3d3253; }
.rlm-recent-list { display: grid; gap: 8px; }
.rlm-recent-card { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 10px 12px; border-radius: 12px; border: 1px solid #e7e2f2; background: #fff; }
.rlm-recent-info { display: grid; gap: 2px; }
@media (max-width: 760px) {
    .rlm-config, .rlm-filter-row, .rlm-product-grid { grid-template-columns: minmax(0, 1fr); }
}
</style>
