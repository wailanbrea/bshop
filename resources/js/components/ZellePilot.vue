<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { api, errorMessage } from '../api';
import type { Store } from '../types';

type Pilot = {
    device: number | null;
    last_seen: string | null;
    pattern: string;
    events: { id: number; received: string; payer: string; amount: string; duplicate: boolean }[];
};
const props = defineProps<{ store: Store }>();
const root = `/business/stores/${props.store.id}/zelle-pilot`;
const endpoint = `${location.origin}/api/v1/integrations/zelle/events`;
const sample = "Chase | Zelle(R): PRUEBA KEYLA sent you $1.00 & it's ready now. Reply STOP to cancel these texts.";
const state = ref<Pilot>();
const secret = ref('');
const show = ref(false);
const confirming = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
let timer: number;
let hideTimer: number;
let disposed = false;

function forget() {
    secret.value = '';
    show.value = false;
    window.clearTimeout(hideTimer);
}
async function copy(value: string, label: string) {
    try {
        await navigator.clipboard.writeText(value);
        notice.value = `${label}: copiado.`;
    } catch {
        notice.value = 'Selecciona el texto y cópialo manualmente.';
    }
}
async function update(action: 'load' | 'issue' | 'revoke' = 'load') {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        if (action === 'issue') {
            const result = await api.post(`${root}/devices`);
            if (disposed) return;
            secret.value = result.data.token;
            hideTimer = window.setTimeout(forget, 300000);
        } else if (action === 'revoke') {
            await api.delete(`${root}/devices/${state.value?.device}`);
            forget();
            notice.value = 'Clave revocada. Se conserva el historial.';
        }
        const { data } = await api.get<Pilot>(root);
        if (state.value?.device && state.value.device !== data.device) {
            forget();
            confirming.value = false;
        }
        state.value = data;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        if (action !== 'load') confirming.value = false;
        busy.value = false;
    }
}
onMounted(() => {
    void update();
    timer = window.setInterval(() => {
        if (!document.hidden && !confirming.value && !error.value) void update();
    }, 15000);
});
onUnmounted(() => {
    disposed = true;
    window.clearInterval(timer);
    forget();
});
</script>

<template>
    <section class="panel zelle-pilot" aria-label="Prueba de Zelle">
        <header>
            <div>
                <strong>{{ store.name }} · Solo diagnóstico</strong>
                <h2>{{ !state ? 'Conexión' : !state.device ? 'Sin clave activa' : state.last_seen ? 'Aviso recibido' : 'Esperando al iPhone' }}</h2>
                <p v-if="state?.last_seen">Última recepción: {{ new Date(state.last_seen).toLocaleString('es') }}</p>
            </div>
            <button type="button" class="button secondary" :disabled="busy" @click="update()">Actualizar</button>
        </header>
        <p>Estos avisos no confirman depósitos ni modifican saldos. Verifica los pagos en Chase.</p>
        <p v-if="error" class="notice error" role="alert">{{ error }} Pulsa Actualizar para reintentar.</p>
        <div v-if="state" class="actions">
            <button v-if="!state.device && !secret" type="button" class="button primary" :disabled="busy" @click="update('issue')">Generar clave para el iPhone</button>
            <template v-else-if="confirming">
                <p>El iPhone dejará de enviar avisos con esta clave.</p>
                <button type="button" class="button secondary" :disabled="busy" @click="confirming = false">Cancelar</button>
                <button type="button" class="button primary" :disabled="busy" @click="update('revoke')">Confirmar revocación</button>
            </template>
            <button v-else-if="state.device" type="button" class="button secondary" :disabled="busy" @click="confirming = true">Revocar clave</button>
        </div>
        <div v-if="secret" class="key-box">
            <p>Solo disponible durante 5 minutos en esta vista. La clave sigue activa hasta revocarla. No compartas el atajo ni la clave.</p>
            <code v-if="show">{{ secret }}</code>
            <div class="actions">
                <button type="button" class="button primary" @click="copy(secret, 'Clave')">Copiar clave</button>
                <button type="button" class="button secondary" :aria-pressed="show" @click="show = !show">{{ show ? 'Ocultar' : 'Ver autorización' }}</button>
                <button type="button" class="button secondary" @click="forget">Ya la pegué</button>
            </div>
        </div>
        <p role="status">{{ notice }}</p>
        <details v-if="state">
            <summary>Cómo configurar Atajos en el iPhone</summary>
            <p>Usa solo el iPhone que recibe los SMS. En el iPad abre esta misma pantalla para ver los resultados. Los nombres de las acciones pueden variar con iOS.</p>
            <ol>
                <li>En <strong>Atajos → +</strong> crea «Zelle Keyla». Añade <strong>Texto</strong> y pega este ejemplo ficticio para la primera prueba:
                    <code>{{ sample }}</code>
                    <button type="button" class="button secondary" @click="copy(sample, 'Ejemplo')">Copiar ejemplo</button>
                </li>
                <li>Añade <strong>Buscar coincidencias en texto</strong> (Match Text) sobre el texto anterior. Pega este patrón completo, sin barras adicionales:
                    <code>{{ state.pattern }}</code>
                    <button type="button" class="button secondary" @click="copy(state!.pattern, 'Patrón')">Copiar patrón</button>
                </li>
                <li>Añade <strong>Si</strong> las coincidencias no tienen valor → <strong>Detener este atajo</strong> → Fin de Si. Fuera del Si, usa dos veces «Obtener grupo del texto coincidente» sobre <strong>las mismas coincidencias</strong>. Guarda el grupo 1 como <b>Pagador</b> y el grupo 2 como <b>Importe</b>.</li>
                <li>Añade dos acciones «Número aleatorio», cada una entre 100000000 y 999999999. En «Texto» une ambos resultados con un guion, sin espacios (ejemplo: 123456789-987654321). Guarda ese texto como <b>Evento</b>. Para reintentar la misma solicitud reutiliza ese valor.</li>
                <li>Añade <strong>Obtener contenido de URL</strong>. Pega esta dirección y elige método <b>POST</b>:
                    <code>{{ endpoint }}</code>
                    <button type="button" class="button secondary" @click="copy(endpoint, 'URL')">Copiar URL</button>
                </li>
                <li>Vuelve aquí en el iPhone. Genera la clave arriba y toca «Copiar clave». En Atajos, añade el encabezado <b>X-Zelle-Key</b> y pega la clave como valor, sin prefijo ni espacios. Si perdiste la clave, revócala y genera otra.</li>
                <li>En <strong>Cuerpo de la solicitud → JSON</strong> añade solo tres campos de tipo <strong>Texto</strong>. Inserta las variables, no escribas sus nombres como valores:
                    <code>event_id → Evento<br>payer → Pagador<br>amount → Importe</code>
                    No adjuntes el SMS, el remitente ni códigos de seguridad.
                </li>
                <li>Ejecuta el atajo con el iPhone desbloqueado y permite la conexión a este sitio. Comprueba en el iPad que aparece <b>PRUEBA KEYLA · US$1.00</b>. Si falla, revisa la conexión, el encabezado y los tres campos.</li>
                <li><strong>Sustituye el ejemplo</strong> del primer Texto por la variable «Entrada del atajo». En <b>Atajos → Automatización → + → Mensaje</b>, elige el remitente <b>24273</b> si iOS lo permite y «El mensaje contiene» <b>Chase | Zelle(R):</b>. Elige «Ejecutar inmediatamente». En «Ejecutar atajo» selecciona «Zelle Keyla» y pásale el <b>contenido</b> del mensaje recibido como entrada. Si no puedes seleccionar el contenido, detente y revisa la versión de iOS.</li>
                <li>En los detalles del atajo, permite la ejecución con el dispositivo bloqueado si está disponible. Comprueba el próximo aviso primero desbloqueado y luego otro con la pantalla bloqueada. Si no hay internet, revisa manualmente Chase: la entrega no está garantizada.</li>
            </ol>
        </details>
        <h3>Últimos 50 avisos · USD</h3>
        <p>Actualización cada 15 segundos mientras esta pantalla esté visible. Un mismo nombre e importe en 10 minutos se marca para revisión.</p>
        <p v-if="state && !state.events.length">Sin avisos todavía.</p>
        <article v-for="event in state?.events" :key="event.id">
            <div><strong>{{ event.payer }}</strong><p>{{ new Date(event.received).toLocaleString('es') }}</p></div>
            <div><b>US${{ event.amount }}</b><p>{{ event.duplicate ? 'Posible duplicado' : 'Sin verificar' }}</p></div>
        </article>
    </section>
</template>

<style scoped>
.zelle-pilot { min-width: 0; display: grid; grid-template-columns: minmax(0,1fr); gap: 1rem; overflow-wrap: anywhere; line-height: 1.5; }
.zelle-pilot :is(p,h2,h3) { margin: 0; }
.zelle-pilot :is(header,article,.actions) { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
.zelle-pilot :is(header,article) { justify-content: space-between; }
.zelle-pilot :is(button,summary) { min-height: 48px; max-width: 100%; white-space: normal; font-size: 1rem; }
.zelle-pilot summary { cursor: pointer; padding: .8rem; background: #f4efff; color: #4825a7; font-weight: 700; border-radius: 12px; }
.zelle-pilot :is(code,.key-box) { display: block; padding: .8rem; background: #f6f7fb; border-radius: 10px; margin-block: .6rem; white-space: normal; }
.zelle-pilot code { user-select: all; }
.zelle-pilot ol { padding-inline-start: 1.5rem; }
.zelle-pilot li { margin-block: 1rem; }
.zelle-pilot article { padding-block: .8rem; border-top: 1px solid #ddd; }
.zelle-pilot article b { color: #5827bc; font-size: 1.2rem; }
</style>
