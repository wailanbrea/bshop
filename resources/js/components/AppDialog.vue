<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue';
import { lockPageScroll } from '../lib/scrollLock';

const props = withDefaults(defineProps<{ open: boolean; title: string; busy?: boolean; wide?: boolean; drawer?: boolean; returnFocus?: HTMLElement | null }>(), { busy: false, wide: false });
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement>();
const heading = ref<HTMLElement>();
const titleId = useId();
let previousFocus: HTMLElement | null = null;
let unlock: (() => void) | undefined;

function release() {
    unlock?.(); unlock = undefined;
    const target = previousFocus; previousFocus = null;
    // WebKit touch events can clear focus at the end of a click/close event.
    requestAnimationFrame(() => { if (target?.isConnected) target.focus({ preventScroll: true }); });
}
function cancel(event: Event) {
    event.preventDefault();
    if (!props.busy) emit('close');
}
onMounted(() => {
    watch(() => props.open, async open => {
        await nextTick();
        if (!dialog.value) return;
        if (open && !dialog.value.open) {
            previousFocus = props.returnFocus || document.activeElement as HTMLElement | null;
            unlock = lockPageScroll();
            dialog.value.showModal();
            // A touch user chooses when to open the keyboard by tapping a field.
            heading.value?.focus({ preventScroll: true });
        } else if (!open && dialog.value.open) {
            dialog.value.close(); release();
        }
    }, { immediate: true, flush: 'post' });
});
onUnmounted(() => { dialog.value?.close(); release(); });
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" class="app-dialog" :class="{ 'app-dialog-wide': wide, 'app-dialog-drawer': drawer }" :aria-labelledby="titleId" :aria-busy="busy" @cancel="cancel">
            <header class="dialog-heading">
                <h2 :id="titleId" ref="heading" tabindex="-1">{{ title }}</h2>
                <button type="button" class="icon-button dialog-close-btn" aria-label="Cerrar formulario" :disabled="busy" @click="emit('close')">×</button>
            </header>
            <div v-if="$slots.notice" class="dialog-notice"><slot name="notice" /></div>
            <div class="dialog-content"><slot /></div>
            <footer v-if="$slots.footer" class="dialog-actions"><slot name="footer" /></footer>
        </dialog>
    </Teleport>
</template>
<style scoped>.dialog-notice{flex-shrink:0;min-width:0;padding:0 24px;max-height:30dvh;overflow-y:auto}.dialog-notice :deep(.notice){margin:12px 0;overflow-wrap:anywhere}
.app-dialog.app-dialog-drawer { position:fixed; inset:0 0 0 auto; margin:0; width:min(100%, 620px); max-width:none; height:100dvh; max-height:none; border-radius:0; }
.dialog-close-btn { background:#dc2626; color:#ffffff; font-size:24px; font-weight:700; line-height:1; border-radius:10px; box-shadow:0 2px 6px rgba(220,38,38,0.25); cursor:pointer; }
.dialog-close-btn:hover:not(:disabled) { background:#b91c1c; color:#ffffff; }
.dialog-close-btn:focus-visible { outline:3px solid #fca5a5; outline-offset:2px; }
</style>
