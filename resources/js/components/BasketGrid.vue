<script setup lang="ts">
import BasketCard from './BasketCard.vue';
import type { BasketCardData } from '../baskets';
withDefaults(defineProps<{ baskets: BasketCardData[]; selectedId: number | null; busy: boolean; columns?: 2 | 4 | 6; multiple?: boolean; checkedIds?: number[] }>(), { columns: 4 });
const emit = defineEmits<{ select: [number] }>();
</script>
<template>
    <div class="basket-grid-container">
    <section class="basket-grid" :class="`basket-grid-view-${columns}`" :data-requested-columns="columns" aria-label="Apartados guardados">
        <div v-for="basket in baskets" :key="basket.id" class="basket-grid-item">
            <BasketCard
                :basket="basket"
                :selected="multiple ? !!checkedIds?.includes(basket.id) : basket.id === selectedId"
                :show-selection-mark="!multiple"
                :disabled="busy"
                @select="emit('select', $event)"
            />
            <label v-if="multiple" class="basket-bulk-choice">
                <input type="checkbox" :checked="checkedIds?.includes(basket.id)" :disabled="busy" @change="emit('select', basket.id)" />
                <span class="sr-only">Marcar apartado {{ basket.number }} de {{ basket.customer_name }}</span>
            </label>
        </div>
    </section>
    </div>
</template>
<style scoped>
.basket-grid-item { position: relative; display: grid; min-width: 0; }
.basket-grid-item :deep(.basket-flags) { padding-inline-end: 32px; }
.basket-bulk-choice { position: absolute; inset-inline-end: 0; inset-block-end: 0; display: grid; place-items: center; inline-size: 48px; block-size: 48px; cursor: pointer; }
.basket-bulk-choice input { inline-size: 1.25rem; block-size: 1.25rem; margin: 0; accent-color: #5d3cef; }
</style>
