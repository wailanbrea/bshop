<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api, errorMessage } from '../api';
import type { ShippingAddress } from '../sales';
import AppDialog from './AppDialog.vue';

type ParsedContact = {
    id: string;
    full_name: string;
    phone: string;
    email: string;
    address: string;
    shipping_address: ShippingAddress;
    shipments: number;
    alt_addresses: string[];
    notes: string;
    selected: boolean;
};

type RawContactInput = {
    full_name: string;
    phone?: string;
    email?: string;
    shipping_address?: ShippingAddress;
    shipments?: number;
    notes?: string;
};

const props = defineProps<{
    open: boolean;
    root: string;
    opener: HTMLElement | null;
}>();

const emit = defineEmits<{
    close: [];
    imported: [number];
}>();

const activeTab = ref<'phone' | 'file' | 'paste'>('phone');
const defaultCountryCode = ref('+1');
const enrichExisting = ref(true);
const pasteText = ref('');
const contacts = ref<ParsedContact[]>([]);
const busy = ref(false);
const progressText = ref('');
const error = ref('');
const notice = ref('');

const PREVIEW_LIMIT = 100;
const BATCH_SIZE = 400;

const supportsContactPicker = computed(() => typeof navigator !== 'undefined' && 'contacts' in navigator && typeof (navigator as any).contacts?.select === 'function');
const selectedContacts = computed(() => contacts.value.filter(c => c.selected));
const previewContacts = computed(() => contacts.value.slice(0, PREVIEW_LIMIT));

function normalizeDisplayPhone(raw: string): string {
    const trimmed = raw.trim();
    if (!trimmed) return '';
    const hasPlus = trimmed.startsWith('+');
    const digits = trimmed.replace(/\D+/g, '');
    if (digits.length < 7) return trimmed;
    if (hasPlus) return `+${digits}`;
    if (digits.length === 10 && defaultCountryCode.value === '+1') return `+1${digits}`;
    if (digits.length === 11 && digits.startsWith('1') && defaultCountryCode.value === '+1') return `+${digits}`;
    return `${defaultCountryCode.value}${digits}`;
}

function normalizeNameKey(raw: string): string {
    return raw
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/^[.,;:\-?]+|[.,;:\-?]+$/g, '')
        .toLowerCase();
}

function cleanEmail(raw: string | undefined): string {
    const val = (raw || '').trim();
    if (!val) return '';
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val) ? val : '';
}

function cleanShipping(raw?: ShippingAddress): ShippingAddress {
    if (!raw) return {};
    const out: ShippingAddress = {};
    for (const key of ['line1', 'line2', 'city', 'state', 'postal_code', 'country'] as const) {
        const val = (raw[key] || '').trim();
        if (val) out[key] = val.slice(0, 120);
    }
    return out;
}

function hasShipping(shipping: ShippingAddress): boolean {
    return Object.values(shipping).some(v => Boolean(v && v.trim()));
}

function formatAddress(shipping: ShippingAddress): string {
    const stateZip = [shipping.state, shipping.postal_code].filter(Boolean).join(' ').trim();
    return [shipping.line1, shipping.line2, shipping.city, stateZip, shipping.country]
        .filter((part): part is string => Boolean(part && part.trim()))
        .join(', ')
        .slice(0, 255);
}

function buildNotes(contact: ParsedContact): string {
    const parts: string[] = [];
    if (contact.notes.trim()) parts.push(contact.notes.trim());
    if (contact.shipments > 0) {
        parts.push(`Historial CSV: ${contact.shipments} ${contact.shipments === 1 ? 'envío' : 'envíos'}`);
    }
    if (contact.alt_addresses.length > 0) {
        parts.push(`Dir. alternas: ${contact.alt_addresses.slice(0, 3).join(' | ')}`);
    }
    return parts.join(' · ').slice(0, 4000);
}

function addParsed(rows: RawContactInput[], skippedNoName = 0) {
    const byName = new Map<string, ParsedContact>();
    for (const existing of contacts.value) {
        const key = normalizeNameKey(existing.full_name);
        if (key) byName.set(key, existing);
    }

    let added = 0;
    let merged = 0;

    for (const r of rows) {
        const name = r.full_name.trim().replace(/\s+/g, ' ');
        const phone = normalizeDisplayPhone(r.phone || '');
        const email = cleanEmail(r.email);
        const shipping = cleanShipping(r.shipping_address);
        const formattedAddress = formatAddress(shipping);
        const shipments = Number.isFinite(r.shipments) && (r.shipments || 0) > 0 ? Math.floor(r.shipments || 0) : 0;
        const notes = (r.notes || '').trim();

        if (!name && !phone) continue;
        const finalName = name || phone;
        const key = normalizeNameKey(finalName);
        if (!key) continue;

        const existing = byName.get(key);
        if (existing) {
            merged++;
            if (!existing.phone && phone) existing.phone = phone;
            if (!existing.email && email) existing.email = email;
            if (notes && !existing.notes.includes(notes)) {
                existing.notes = existing.notes ? `${existing.notes} · ${notes}` : notes;
            }

            const existingAddr = existing.address;
            const shouldReplacePrimaryAddress =
                hasShipping(shipping) &&
                (!hasShipping(existing.shipping_address) || shipments > existing.shipments);

            if (shouldReplacePrimaryAddress) {
                if (existingAddr && existingAddr.toLowerCase() !== formattedAddress.toLowerCase() && !existing.alt_addresses.includes(existingAddr)) {
                    existing.alt_addresses.push(existingAddr);
                }
                existing.shipping_address = { ...existing.shipping_address, ...shipping };
                existing.address = formatAddress(existing.shipping_address);
            } else if (formattedAddress && existingAddr && formattedAddress.toLowerCase() !== existingAddr.toLowerCase() && !existing.alt_addresses.includes(formattedAddress)) {
                existing.alt_addresses.push(formattedAddress);
            } else if (hasShipping(shipping)) {
                for (const k of ['line1', 'line2', 'city', 'state', 'postal_code', 'country'] as const) {
                    if (!existing.shipping_address[k] && shipping[k]) {
                        existing.shipping_address[k] = shipping[k];
                    }
                }
                existing.address = formatAddress(existing.shipping_address);
            }

            existing.shipments += shipments;
            continue;
        }

        const item: ParsedContact = {
            id: crypto.randomUUID(),
            full_name: finalName,
            phone,
            email,
            address: formattedAddress,
            shipping_address: shipping,
            shipments,
            alt_addresses: [],
            notes,
            selected: true,
        };
        byName.set(key, item);
        contacts.value.push(item);
        added++;
    }

    const summaryParts: string[] = [];
    if (added > 0) summaryParts.push(`${added} ${added === 1 ? 'contacto único' : 'contactos únicos'}`);
    if (merged > 0) summaryParts.push(`${merged} duplicados unificados`);
    if (skippedNoName > 0) summaryParts.push(`${skippedNoName} filas sin nombre omitidas`);
    if (summaryParts.length > 0) {
        notice.value = `Vista previa lista: ${summaryParts.join(' · ')}.`;
    }
}

async function pickFromPhone() {
    error.value = '';
    notice.value = '';
    if (!supportsContactPicker.value) {
        error.value = 'Tu navegador no permite abrir la libreta directamente. Usa la pestaña «Archivo .vcf / .csv» o «Pegar lista».';
        return;
    }
    try {
        const picked = await (navigator as any).contacts.select(['name', 'tel', 'email'], { multiple: true });
        if (!Array.isArray(picked) || !picked.length) return;
        const parsed = picked.map((item: any) => ({
            full_name: Array.isArray(item.name) ? (item.name[0] || '') : String(item.name || ''),
            phone: Array.isArray(item.tel) ? (item.tel[0] || '') : String(item.tel || ''),
            email: Array.isArray(item.email) ? (item.email[0] || '') : String(item.email || ''),
        }));
        addParsed(parsed);
    } catch (e: any) {
        if (e?.name !== 'AbortError') {
            error.value = 'No se pudieron leer los contactos del dispositivo.';
        }
    }
}

function parseVcf(text: string): RawContactInput[] {
    const cards = text.split(/BEGIN:VCARD/i).slice(1);
    const out: RawContactInput[] = [];
    for (const rawCard of cards) {
        const unfolded = rawCard.replace(/\r?\n[ \t]/g, '');
        const lines = unfolded.split(/\r?\n/);
        let fn = '';
        let nName = '';
        let tel = '';
        let email = '';
        for (const line of lines) {
            if (/^FN[;:]/i.test(line)) {
                fn = line.slice(line.indexOf(':') + 1).trim();
            } else if (/^N[;:]/i.test(line) && !nName) {
                const parts = line.slice(line.indexOf(':') + 1).split(';').map(s => s.trim()).filter(Boolean);
                if (parts.length >= 2) nName = `${parts[1]} ${parts[0]}`.trim();
                else if (parts.length === 1) nName = parts[0];
            } else if (/^TEL[;:]/i.test(line) && !tel) {
                tel = line.slice(line.indexOf(':') + 1).trim();
            } else if (/^EMAIL[;:]/i.test(line) && !email) {
                email = line.slice(line.indexOf(':') + 1).trim();
            }
        }
        const name = fn || nName;
        if (name || tel) {
            out.push({ full_name: name || tel, phone: tel, email });
        }
    }
    return out;
}

function parseCsvRows(text: string, sep: string): string[][] {
    const clean = text.replace(/^\uFEFF/, '');
    const rows: string[][] = [];
    let row: string[] = [];
    let field = '';
    let inQuotes = false;

    for (let i = 0; i < clean.length; i++) {
        const ch = clean[i];
        if (inQuotes) {
            if (ch === '"') {
                if (clean[i + 1] === '"') {
                    field += '"';
                    i++;
                } else {
                    inQuotes = false;
                }
            } else {
                field += ch;
            }
        } else if (ch === '"') {
            inQuotes = true;
        } else if (ch === sep) {
            row.push(field.trim());
            field = '';
        } else if (ch === '\r' || ch === '\n') {
            if (ch === '\r' && clean[i + 1] === '\n') i++;
            row.push(field.trim());
            if (row.some(cell => cell !== '')) rows.push(row);
            row = [];
            field = '';
        } else {
            field += ch;
        }
    }
    row.push(field.trim());
    if (row.some(cell => cell !== '')) rows.push(row);
    return rows;
}

function parseCsv(text: string): { rows: RawContactInput[]; skippedNoName: number } {
    const firstLine = text.replace(/^\uFEFF/, '').split(/\r?\n/, 1)[0] || '';
    if (!firstLine.trim()) return { rows: [], skippedNoName: 0 };
    const sep = firstLine.includes(';') && !firstLine.includes(',') ? ';' : ',';
    const parsedRows = parseCsvRows(text, sep);
    if (!parsedRows.length) return { rows: [], skippedNoName: 0 };

    const normalizeHeader = (h: string) => h.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    const header = parsedRows[0].map(normalizeHeader);

    const nameIdx = header.findIndex(h => /^(nombre|name|full_name|cliente|contacto)$/.test(h) || /name|nombre|cliente|contacto/.test(h));
    const phoneIdx = header.findIndex(h => /phone|tel|whats|cel|movil|numero/.test(h));
    const emailIdx = header.findIndex(h => /mail|correo/.test(h));
    const line1Idx = header.findIndex(h => /direccion[_\s-]?1|address[_\s-]?1|line[_\s-]?1|street|^direccion$|^address$/.test(h));
    const line2Idx = header.findIndex(h => /direccion[_\s-]?2|address[_\s-]?2|line[_\s-]?2|apt|suite|unidad/.test(h));
    const cityIdx = header.findIndex(h => /ciudad|city/.test(h));
    const stateIdx = header.findIndex(h => /estado|state|provincia/.test(h));
    const postalIdx = header.findIndex(h => /codigo[_\s-]?postal|postal|zip|^cp$/.test(h));
    const countryIdx = header.findIndex(h => /pais|country/.test(h));
    const shipmentsIdx = header.findIndex(h => /envios|shipments|pedidos/.test(h));
    const notesIdx = header.findIndex(h => /notas|notes/.test(h));

    const hasHeader = nameIdx >= 0 || phoneIdx >= 0 || line1Idx >= 0;
    const dataRows = hasHeader ? parsedRows.slice(1) : parsedRows;
    const out: RawContactInput[] = [];
    let skippedNoName = 0;

    for (const cols of dataRows) {
        const name = (cols[nameIdx >= 0 ? nameIdx : 0] || '').trim();
        const phone = (cols[phoneIdx >= 0 ? phoneIdx : 1] || '').trim();
        const email = emailIdx >= 0 ? (cols[emailIdx] || '').trim() : '';

        if (hasHeader && nameIdx >= 0 && !name) {
            skippedNoName++;
            continue;
        }
        if (!name && !phone) {
            skippedNoName++;
            continue;
        }

        const shipping_address: ShippingAddress = {
            line1: line1Idx >= 0 ? (cols[line1Idx] || '').trim() : '',
            line2: line2Idx >= 0 ? (cols[line2Idx] || '').trim() : '',
            city: cityIdx >= 0 ? (cols[cityIdx] || '').trim() : '',
            state: stateIdx >= 0 ? (cols[stateIdx] || '').trim() : '',
            postal_code: postalIdx >= 0 ? (cols[postalIdx] || '').trim() : '',
            country: countryIdx >= 0 ? (cols[countryIdx] || '').trim() : '',
        };
        const shipmentsRaw = shipmentsIdx >= 0 ? Number.parseInt((cols[shipmentsIdx] || '').replace(/\D+/g, ''), 10) : 0;
        const notes = notesIdx >= 0 ? (cols[notesIdx] || '').trim() : '';

        out.push({
            full_name: name || phone,
            phone,
            email,
            shipping_address,
            shipments: Number.isFinite(shipmentsRaw) ? shipmentsRaw : 0,
            notes,
        });
    }

    return { rows: out, skippedNoName };
}

async function onFileSelected(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    error.value = '';
    notice.value = '';
    try {
        const text = await file.text();
        const isVcf = /\.vcf$/i.test(file.name) || /BEGIN:VCARD/i.test(text);
        if (isVcf) {
            const parsed = parseVcf(text);
            if (!parsed.length) {
                error.value = 'No se encontraron contactos válidos en ese archivo.';
                return;
            }
            addParsed(parsed);
        } else {
            const { rows, skippedNoName } = parseCsv(text);
            if (!rows.length) {
                error.value = 'No se encontraron contactos válidos en ese archivo CSV.';
                return;
            }
            addParsed(rows, skippedNoName);
        }
    } catch {
        error.value = 'No se pudo leer el archivo seleccionado.';
    }
}

function parsePastedList() {
    error.value = '';
    notice.value = '';
    const raw = pasteText.value.trim();
    if (!raw) {
        error.value = 'Pega al menos un contacto (o una tabla CSV completa con encabezados).';
        return;
    }

    const firstLine = raw.split(/\r?\n/, 1)[0] || '';
    if (/nombre|name|direccion|ciudad|telefono|correo/i.test(firstLine) && (firstLine.includes(',') || firstLine.includes(';'))) {
        const { rows, skippedNoName } = parseCsv(raw);
        if (!rows.length) {
            error.value = 'No se detectaron contactos válidos en el CSV pegado.';
            return;
        }
        addParsed(rows, skippedNoName);
        pasteText.value = '';
        return;
    }

    const lines = raw.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
    const parsed: RawContactInput[] = [];
    for (const line of lines) {
        const phoneMatch = line.match(/(\+?\d[\d\s().-]{6,}\d)/);
        const phone = phoneMatch ? phoneMatch[1].trim() : '';
        const name = (phoneMatch ? line.replace(phoneMatch[0], '') : line)
            .replace(/^[\s,;:\-–•]+|[\s,;:\-–•]+$/g, '')
            .trim();
        if (name || phone) {
            parsed.push({ full_name: name || phone, phone });
        }
    }
    if (!parsed.length) {
        error.value = 'No se detectaron contactos válidos en el texto pegado.';
        return;
    }
    addParsed(parsed);
    pasteText.value = '';
}

function toggleAll(checked: boolean) {
    for (const c of contacts.value) c.selected = checked;
}

async function submitImport() {
    if (busy.value || !selectedContacts.value.length) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    progressText.value = '';

    const list = selectedContacts.value;
    const totalBatches = Math.ceil(list.length / BATCH_SIZE);
    let totalCreated = 0;
    let totalUpdated = 0;
    let totalSkipped = 0;

    try {
        for (let i = 0; i < totalBatches; i++) {
            const chunk = list.slice(i * BATCH_SIZE, (i + 1) * BATCH_SIZE);
            progressText.value = totalBatches > 1 ? `Importando lote ${i + 1} de ${totalBatches}…` : 'Importando contactos…';

            const payload = {
                default_country_code: defaultCountryCode.value.trim() || '+1',
                enrich_existing: enrichExisting.value,
                contacts: chunk.map(c => ({
                    full_name: c.full_name,
                    phone: c.phone || null,
                    email: c.email || null,
                    address: c.address || null,
                    shipping_address: hasShipping(c.shipping_address) ? c.shipping_address : null,
                    notes: buildNotes(c) || null,
                })),
            };
            const res = (await api.post(`${props.root}/customers/import`, payload)).data.data;
            totalCreated += Number(res.created_count || 0);
            totalUpdated += Number(res.updated_count || 0);
            totalSkipped += Number(res.skipped_count || 0);
        }

        notice.value = `Importación completada: ${totalCreated} nuevo(s), ${totalUpdated} actualizado(s) con datos faltantes, ${totalSkipped} sin cambios.`;
        contacts.value = [];
        emit('imported', totalCreated + totalUpdated);
    } catch (e) {
        error.value = errorMessage(e);
        if (totalCreated > 0 || totalUpdated > 0) {
            notice.value = `Avance parcial guardado: ${totalCreated} nuevo(s) y ${totalUpdated} actualizado(s) antes del error.`;
            emit('imported', totalCreated + totalUpdated);
        }
    } finally {
        busy.value = false;
        progressText.value = '';
    }
}

watch(() => props.open, (isOpen) => {
    if (isOpen) {
        error.value = '';
        notice.value = '';
        progressText.value = '';
        contacts.value = [];
        pasteText.value = '';
        enrichExisting.value = true;
        activeTab.value = supportsContactPicker.value ? 'phone' : 'file';
    }
});
</script>

<template>
    <AppDialog
        :open="open"
        title="Importar contactos y direcciones"
        :busy="busy"
        :return-focus="opener"
        @close="emit('close')"
    >
        <div class="wa-imp-shell">
            <div class="wa-imp-tabs" role="tablist">
                <button type="button" class="button" :class="activeTab === 'phone' ? 'primary' : 'secondary'" @click="activeTab = 'phone'">
                    Desde el teléfono
                </button>
                <button type="button" class="button" :class="activeTab === 'file' ? 'primary' : 'secondary'" @click="activeTab = 'file'">
                    Archivo .vcf / .csv
                </button>
                <button type="button" class="button" :class="activeTab === 'paste' ? 'primary' : 'secondary'" @click="activeTab = 'paste'">
                    Pegar lista / CSV
                </button>
            </div>

            <div class="wa-imp-options">
                <label class="wa-imp-code">
                    Código de país por defecto (para números locales)
                    <input v-model="defaultCountryCode" maxlength="5" placeholder="+1" />
                </label>
                <label class="wa-imp-enrich">
                    <input v-model="enrichExisting" type="checkbox" />
                    <span>Rellenar datos vacíos de clientes existentes (sin sobrescribir los que ya tienen)</span>
                </label>
            </div>

            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="notice" class="notice success" role="status">{{ notice }}</p>

            <!-- Tab 1: Phone Contact Picker -->
            <section v-if="activeTab === 'phone'" class="wa-imp-box">
                <p class="muted">
                    Abre la libreta de tu celular (donde están sincronizados tus contactos de WhatsApp) y elige todos los clientes que quieras traer de una sola vez.
                </p>
                <button v-if="supportsContactPicker" type="button" class="button primary full" :disabled="busy" @click="pickFromPhone">
                    Elegir contactos del teléfono
                </button>
                <div v-else class="notice">
                    En iPhone o computadora, exporta tus contactos como <strong>.vcf</strong> o sube un <strong>.csv</strong> (Pirate Ship / Excel) en la pestaña <strong>Archivo .vcf / .csv</strong>.
                </div>
            </section>

            <!-- Tab 2: .vcf / .csv file -->
            <section v-else-if="activeTab === 'file'" class="wa-imp-box">
                <p class="muted">
                    Sube un <strong>.csv</strong> (Pirate Ship, Excel o WhatsApp con nombre, teléfono, correo y dirección de envío) o un <strong>.vcf</strong>. Los repetidos se unifican automáticamente priorizando la dirección con más envíos.
                </p>
                <label class="button secondary full wa-imp-file-btn">
                    Seleccionar archivo .vcf o .csv
                    <input type="file" accept=".vcf,.vcard,.csv,.txt,text/vcard,text/csv" hidden @change="onFileSelected" />
                </label>
            </section>

            <!-- Tab 3: Paste list -->
            <section v-else class="wa-imp-box">
                <label>
                    Pega tus contactos (uno por línea o el contenido completo de un CSV)
                    <textarea
                        v-model="pasteText"
                        rows="4"
                        placeholder="Daniel +18092374444&#10;O pega tu CSV con encabezados: nombre,telefono,correo,direccion_1,ciudad,estado,codigo_postal,pais,envios"
                    ></textarea>
                </label>
                <button type="button" class="button secondary" :disabled="busy" @click="parsePastedList">
                    Detectar contactos
                </button>
            </section>

            <!-- Preview list -->
            <section v-if="contacts.length" class="wa-imp-preview">
                <div class="wa-imp-preview-head">
                    <strong>Vista previa ({{ selectedContacts.length }} de {{ contacts.length }} seleccionados)</strong>
                    <div class="actions">
                        <button type="button" class="text-button" @click="toggleAll(true)">Marcar todos</button>
                        <button type="button" class="text-button" @click="toggleAll(false)">Desmarcar</button>
                    </div>
                </div>
                <p v-if="contacts.length > PREVIEW_LIMIT" class="muted wa-imp-limit-note">
                    Mostrando los primeros {{ PREVIEW_LIMIT }} de {{ contacts.length }} contactos. Se importarán todos los seleccionados en lotes automáticos.
                </p>
                <div class="wa-imp-list">
                    <label v-for="c in previewContacts" :key="c.id" class="wa-imp-row">
                        <input v-model="c.selected" type="checkbox" />
                        <span class="wa-imp-info">
                            <strong>{{ c.full_name }}</strong>
                            <small>{{ c.phone || 'Sin teléfono' }}{{ c.email ? ` · ${c.email}` : '' }}</small>
                            <small v-if="c.address" class="wa-imp-addr">{{ c.address }}{{ c.shipments > 0 ? ` · ${c.shipments} env.` : '' }}</small>
                        </span>
                    </label>
                </div>
            </section>
        </div>

        <template #footer>
            <button type="button" class="button secondary" :disabled="busy" @click="emit('close')">Cerrar</button>
            <button
                type="button"
                class="button primary"
                :disabled="busy || !selectedContacts.length"
                @click="submitImport"
            >
                {{ busy ? (progressText || 'Importando…') : `Importar ${selectedContacts.length} ${selectedContacts.length === 1 ? 'contacto' : 'contactos'}` }}
            </button>
        </template>
    </AppDialog>
</template>

<style scoped>
.wa-imp-shell { display: grid; gap: 12px; }
.wa-imp-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
.wa-imp-tabs .button { flex: 1; min-width: 120px; }
.wa-imp-options { display: grid; gap: 10px; }
.wa-imp-code { max-width: 260px; }
.wa-imp-enrich { display: flex; align-items: flex-start; gap: 8px; font-size: 13px; color: #3d3253; cursor: pointer; }
.wa-imp-enrich input[type="checkbox"] { width: 18px; height: 18px; margin-top: 1px; accent-color: #6435ed; flex-shrink: 0; }
.wa-imp-box { display: grid; gap: 10px; padding: 12px; border-radius: 12px; background: #faf8ff; border: 1px solid #e3dcfb; }
.wa-imp-box p { margin: 0; font-size: 13px; }
.wa-imp-file-btn { cursor: pointer; text-align: center; }
.wa-imp-preview { display: grid; gap: 8px; }
.wa-imp-preview-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; font-size: 13px; }
.wa-imp-limit-note { margin: 0; font-size: 12px; }
.wa-imp-list { display: grid; gap: 6px; max-height: 240px; overflow-y: auto; padding-right: 4px; }
.wa-imp-row { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 10px; border: 1px solid #e6e3f3; background: #fff; cursor: pointer; }
.wa-imp-row input[type="checkbox"] { width: 18px; height: 18px; accent-color: #6435ed; flex-shrink: 0; }
.wa-imp-info { display: grid; gap: 1px; min-width: 0; }
.wa-imp-info strong { font-size: 13.5px; overflow-wrap: anywhere; }
.wa-imp-info small { font-size: 12px; color: #63607d; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wa-imp-addr { color: #4c3b73; }
</style>
