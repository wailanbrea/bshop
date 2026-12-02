<script setup lang="ts">
import BasketCard from './BasketCard.vue';
import type { BasketCardData } from '../baskets';
withDefaults(defineProps<{ baskets: BasketCardData[]; selectedId: number | null; busy: boolean; columns?: 2 | 4 | 6; multiple?: boolean; checkedIds?: number[] }>(), { columns: 4 });
const emit = defineEmits<{ select: [number] }>();
</script>
<template>
    <div class="basket-grid-container">
    <section class="basket-grid" :class="`basket-grid-view-${columns}`" :data-requested-columns="columns" aria-label="Apartados guardados">
        <template v-if="multiple">
            <label v-for="basket in baskets" :key="basket.id" class="basket-bulk-choice">
                <input type="checkbox" :checked="checkedIds?.includes(basket.id)" :disabled="busy" @change="emit('select', basket.id)" />
                <span><strong>#{{ basket.number }}</strong> · {{ basket.customer_name }}</span>
            </label>
        </template>
        <BasketCard
            v-else
            v-for="basket in baskets"
            :key="basket.id"
            :basket="basket"
            :selected="basket.id === selectedId"
            :disabled="busy"
            @select="emit('select', $event)"
        />
    </section>
    </div>
</template>
<style scoped>
.basket-bulk-choice { display: flex; align-items: center; gap: .6rem; min-height: 48px; padding: .6rem; border: 1px solid #ddd6e8; border-radius: .75rem; overflow-wrap: anywhere; }
.basket-bulk-choice input { flex: 0 0 auto; width: 1.25rem; height: 1.25rem; }
</style>
