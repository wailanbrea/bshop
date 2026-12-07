<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { api, errorMessage } from '../api';
import { amount } from '../catalog';
import type { Business, Store } from '../types';

type ViewTab = 'wheel' | 'config';
type ModeType = 'baskets' | 'top_customers';
type PeriodType = 'week' | 'prev_week' | 'month' | 'year' | 'custom' | 'all';
type BasketFilterType = 'all' | 'paid' | 'pending';
type PrizeType = 'full_basket' | 'free_shipping' | 'physical_gift' | 'coupon_amount' | 'coupon_percent' | 'custom';

type CatalogPrizeOption = {
    variantId: number;
    productId: number;
    productName: string;
    categoryId: number | null;
    categoryName: string;
    brandId: number | null;
    brandName: string;
    variantLabel: string;
    sku: string;
    price: string;
    thumb: string | null;
    available: string | null;
    trackStock: boolean;
};

type CatalogSort = 'newest' | 'name' | 'price_asc' | 'price_desc';

type PrizeSlot = {
    place: 1 | 2 | 3;
    type: PrizeType;
    amount: string;
    percent: string;
    physicalTitle: string;
    variantId: number | null;
    variantLabel: string;
    variantThumb: string | null;
    catalogQuery: string;
    catalogCategoryId: number | '';
    catalogBrandId: number | '';
    catalogInStock: boolean;
    catalogSort: CatalogSort;
    catalogPage: number;
    customTitle: string;
    description: string;
    winner: RouletteParticipant | null;
};

type RouletteParticipant = {
    key: string;
    type: 'basket' | 'customer';
    rank?: number;
    order_id: number | null;
    customer_id: number | null;
    basket_number: string | null;
    customer_name: string;
    phone: string | null;
    label: string;
    short_label: string;
    amount: string;
    currency: string;
    orders_count: number;
    is_paid: boolean;
    created_at: string | null;
};

type RouletteDraw = {
    id: number;
    mode: ModeType;
    period_type: PeriodType;
    period_label: string | null;
    prize_type: PrizeType;
    prize_title: string;
    prize_value: string | null;
    prize_description: string | null;
    winner_type: 'basket' | 'customer';
    winner_order_id: number | null;
    winner_customer_id: number | null;
    winner_label: string;
    winner_amount: string;
    winner_meta: Record<string, any> | null;
    participants_count: number;
    drawn_at: string;
};

const props = defineProps<{
    business: Business;
    store?: Store;
    permissions: string[];
}>();

const PALETTE = [
    ['#7c3aed', '#5b21b6'],
    ['#ec4899', '#be185d'],
    ['#2563eb', '#1d4ed8'],
    ['#0ea5e9', '#0369a1'],
    ['#f59e0b', '#d97706'],
    ['#10b981', '#047857'],
    ['#f43f5e', '#be123c'],
    ['#8b5cf6', '#6d28d9'],
    ['#14b8a6', '#0f766e'],
    ['#eab308', '#ca8a04'],
];

const PLACE_META: Record<1 | 2 | 3, { medal: string; label: string; short: string; accent: string }> = {
    1: { medal: '🥇', label: '1er Lugar', short: '1º', accent: '#f59e0b' },
    2: { medal: '🥈', label: '2do Lugar', short: '2º', accent: '#94a3b8' },
    3: { medal: '🥉', label: '3er Lugar', short: '3º', accent: '#d97706' },
};

const nowDate = new Date();
const defaultMonth = `${nowDate.getFullYear()}-${String(nowDate.getMonth() + 1).padStart(2, '0')}`;
const currentYear = nowDate.getFullYear();
const yearOptions = [currentYear, currentYear - 1, currentYear - 2];

const activeTab = ref<ViewTab>('wheel');
const mode = ref<ModeType>('baskets');
const period = ref<PeriodType>('week');
const selectedMonth = ref(defaultMonth);
const selectedYear = ref(currentYear);
const customFrom = ref(`${nowDate.getFullYear()}-${String(nowDate.getMonth() + 1).padStart(2, '0')}-01`);
const customTo = ref(`${nowDate.getFullYear()}-${String(nowDate.getMonth() + 1).padStart(2, '0')}-${String(nowDate.getDate()).padStart(2, '0')}`);
const basketFilter = ref<BasketFilterType>('all');
const topLimit = ref(15);

// Multi-tier prize configuration (1st, 2nd, 3rd place)
const prizeCount = ref<1 | 2 | 3>(3);
const prizeSlots = ref<PrizeSlot[]>([
    {
        place: 1,
        type: 'full_basket',
        amount: '50',
        percent: '30',
        physicalTitle: '',
        variantId: null,
        variantLabel: '',
        variantThumb: null,
        catalogQuery: '',
        catalogCategoryId: '',
        catalogBrandId: '',
        catalogInStock: false,
        catalogSort: 'newest',
        catalogPage: 1,
        customTitle: 'Gran premio 1er lugar',
        description: '',
        winner: null,
    },
    {
        place: 2,
        type: 'free_shipping',
        amount: '25',
        percent: '20',
        physicalTitle: '',
        variantId: null,
        variantLabel: '',
        variantThumb: null,
        catalogQuery: '',
        catalogCategoryId: '',
        catalogBrandId: '',
        catalogInStock: false,
        catalogSort: 'newest',
        catalogPage: 1,
        customTitle: 'Premio 2do lugar',
        description: '',
        winner: null,
    },
    {
        place: 3,
        type: 'coupon_amount',
        amount: '15',
        percent: '15',
        physicalTitle: '',
        variantId: null,
        variantLabel: '',
        variantThumb: null,
        catalogQuery: '',
        catalogCategoryId: '',
        catalogBrandId: '',
        catalogInStock: false,
        catalogSort: 'newest',
        catalogPage: 1,
        customTitle: 'Premio 3er lugar',
        description: '',
        winner: null,
    },
]);
const catalogOptions = ref<CatalogPrizeOption[]>([]);
const catalogCategories = ref<Array<{ id: number; name: string }>>([]);
const catalogBrands = ref<Array<{ id: number; name: string }>>([]);
const brokenThumbs = ref<Record<number, boolean>>({});
const loadingCatalog = ref(false);
const lastAssignedBasketMsg = ref('');
const currentPlaceIndex = ref(0); // 0 = 1st, 1 = 2nd, 2 = 3rd

const loading = ref(false);
const error = ref('');
const notice = ref('');
const currency = ref(props.business.default_currency || 'USD');
const periodLabel = ref('');
const allParticipants = ref<RouletteParticipant[]>([]);
const selectedKeys = ref<string[]>([]);
const excludedWinnerKeys = ref<string[]>([]);
const excludePreviousWinners = ref(true);
const search = ref('');
const soundEnabled = ref(true);
const liveMode = ref(false);

const draws = ref<RouletteDraw[]>([]);
const loadingDraws = ref(false);
const savingDraw = ref(false);

const canvasRef = ref<HTMLCanvasElement | null>(null);
const confettiCanvasRef = ref<HTMLCanvasElement | null>(null);
const rotation = ref(0);
const spinning = ref(false);
const pointerKick = ref(false);
const currentTickerName = ref('');
const ledTick = ref(0);

const lastWonPlace = ref<1 | 2 | 3>(1);
const lastWonPrizeTitle = ref('');
const lastWonPrizeDescription = ref('');
const winner = ref<RouletteParticipant | null>(null);
const showWinnerModal = ref(false);
const copiedWinner = ref(false);
const copiedPodium = ref(false);

let rafId: number | null = null;
let confettiRafId: number | null = null;
let ledInterval: ReturnType<typeof setInterval> | null = null;
let pointerKickTimer: ReturnType<typeof setTimeout> | null = null;
let audioCtx: AudioContext | null = null;
let lastTickIndex = -1;

const activePrizeSlots = computed(() => prizeSlots.value.slice(0, prizeCount.value));

const roundCompleted = computed(() =>
    activePrizeSlots.value.length > 0 && activePrizeSlots.value.every((s) => s.winner !== null),
);

const currentSlot = computed<PrizeSlot>(() => {
    const slots = activePrizeSlots.value;
    const idx = Math.min(currentPlaceIndex.value, slots.length - 1);
    return slots[Math.max(0, idx)];
});

function formatSlotTitle(slot: PrizeSlot): string {
    if (slot.type === 'full_basket') {
        return mode.value === 'baskets'
            ? 'Pago completo del apartado (100%)'
            : 'Apartado gratis (100%)';
    }
    if (slot.type === 'free_shipping') {
        return 'Envío gratis';
    }
    if (slot.type === 'physical_gift') {
        if (slot.physicalTitle.trim()) {
            return slot.variantLabel ? `${slot.physicalTitle.trim()} (${slot.variantLabel})` : slot.physicalTitle.trim();
        }
        return 'Premio físico del catálogo';
    }
    if (slot.type === 'coupon_amount') {
        const val = Number(slot.amount || 0);
        return `Cupón de ${amount(String(Number.isFinite(val) ? val : 0), currency.value)}`;
    }
    if (slot.type === 'coupon_percent') {
        const pct = Math.max(1, Math.min(100, Number(slot.percent || 0)));
        return `Cupón de ${pct}% de descuento`;
    }
    return slot.customTitle.trim() || 'Premio sorpresa';
}

function slotPrizeValue(slot: PrizeSlot): number | null {
    if (slot.type === 'coupon_amount') {
        const n = Number(slot.amount);
        return Number.isFinite(n) && n > 0 ? n : null;
    }
    if (slot.type === 'coupon_percent') {
        const n = Number(slot.percent);
        return Number.isFinite(n) && n > 0 ? n : null;
    }
    return null;
}

const currentPrizeTitle = computed(() => formatSlotTitle(currentSlot.value));

const nextPendingSlot = computed(() => activePrizeSlots.value.find((s) => s.winner === null) || null);

const filteredList = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return allParticipants.value;
    return allParticipants.value.filter(
        (p) =>
            p.label.toLowerCase().includes(q) ||
            (p.basket_number || '').toLowerCase().includes(q) ||
            (p.phone || '').toLowerCase().includes(q),
    );
});

const activeParticipants = computed(() => {
    const selectedSet = new Set(selectedKeys.value);
    const excludedSet = excludePreviousWinners.value ? new Set(excludedWinnerKeys.value) : new Set<string>();
    return allParticipants.value.filter((p) => selectedSet.has(p.key) && !excludedSet.has(p.key));
});

const allSelected = computed(() => {
    if (!filteredList.value.length) return false;
    const set = new Set(selectedKeys.value);
    return filteredList.value.every((p) => set.has(p.key));
});

function formatMoney(val: string | number, curr?: string): string {
    return amount(String(val ?? 0), curr || currency.value || 'USD');
}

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

function triggerPointerKick() {
    pointerKick.value = true;
    if (pointerKickTimer) clearTimeout(pointerKickTimer);
    pointerKickTimer = setTimeout(() => {
        pointerKick.value = false;
    }, 65);
}

function playTick(speedFactor = 1) {
    if (!soundEnabled.value) return;
    try {
        const AudioCtor = window.AudioContext || (window as any).webkitAudioContext;
        if (!AudioCtor) return;
        if (!audioCtx) audioCtx = new AudioCtor();
        if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
        const now = audioCtx.currentTime;
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.type = 'triangle';
        const baseFreq = 720 + Math.min(360, speedFactor * 240);
        osc.frequency.setValueAtTime(baseFreq, now);
        osc.frequency.exponentialRampToValueAtTime(240, now + 0.032);
        gain.gain.setValueAtTime(0.11, now);
        gain.gain.exponentialRampToValueAtTime(0.001, now + 0.038);
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.start(now);
        osc.stop(now + 0.042);
    } catch {
        // Ignore audio errors
    }
}

function playWinFanfare() {
    if (!soundEnabled.value) return;
    try {
        const AudioCtor = window.AudioContext || (window as any).webkitAudioContext;
        if (!AudioCtor) return;
        if (!audioCtx) audioCtx = new AudioCtor();
        if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
        const now = audioCtx.currentTime;
        const melody = [
            { f: 523.25, t: 0.0, d: 0.22 },
            { f: 659.25, t: 0.08, d: 0.22 },
            { f: 783.99, t: 0.16, d: 0.26 },
            { f: 1046.5, t: 0.26, d: 0.55 },
            { f: 1318.5, t: 0.36, d: 0.65 },
        ];
        melody.forEach((n) => {
            if (!audioCtx) return;
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(n.f, now + n.t);
            gain.gain.setValueAtTime(0.001, now + n.t);
            gain.gain.linearRampToValueAtTime(0.14, now + n.t + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.001, now + n.t + n.d);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(now + n.t);
            osc.stop(now + n.t + n.d + 0.04);
        });
    } catch {
        // Ignore audio errors
    }
}

// High-FPS multi-burst Canvas Confetti + Sparkles
function launchFireworksConfetti() {
    nextTick(() => {
        const canvas = confettiCanvasRef.value;
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        if (!ctx) return;

        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const w = window.innerWidth;
        const h = window.innerHeight;
        canvas.width = w * dpr;
        canvas.height = h * dpr;
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

        const colors = ['#f59e0b', '#ec4899', '#8b5cf6', '#10b981', '#38bdf8', '#fde047', '#fb7185', '#ffffff'];
        type Particle = {
            x: number;
            y: number;
            vx: number;
            vy: number;
            size: number;
            color: string;
            rot: number;
            vrot: number;
            shape: 'rect' | 'circle' | 'ribbon';
            alpha: number;
        };

        const particles: Particle[] = [];
        const origins = [
            { x: w * 0.2, y: h * 0.35 },
            { x: w * 0.5, y: h * 0.28 },
            { x: w * 0.8, y: h * 0.35 },
        ];

        origins.forEach((origin) => {
            for (let i = 0; i < 42; i++) {
                const angle = Math.random() * Math.PI * 2;
                const speed = 3 + Math.random() * 9.5;
                particles.push({
                    x: origin.x,
                    y: origin.y,
                    vx: Math.cos(angle) * speed,
                    vy: Math.sin(angle) * speed - 4,
                    size: 5 + Math.random() * 7,
                    color: colors[Math.floor(Math.random() * colors.length)],
                    rot: Math.random() * Math.PI * 2,
                    vrot: (Math.random() - 0.5) * 0.28,
                    shape: i % 5 === 0 ? 'circle' : i % 3 === 0 ? 'ribbon' : 'rect',
                    alpha: 1,
                });
            }
        });

        if (confettiRafId !== null) cancelAnimationFrame(confettiRafId);
        const start = performance.now();

        const animate = (now: number) => {
            const elapsed = now - start;
            ctx.clearRect(0, 0, w, h);
            let alive = 0;

            for (const p of particles) {
                p.x += p.vx;
                p.y += p.vy;
                p.vy += 0.22; // gravity
                p.vx *= 0.988; // air drag
                p.rot += p.vrot;
                if (elapsed > 1900) {
                    p.alpha = Math.max(0, p.alpha - 0.022);
                }
                if (p.alpha > 0.02 && p.y < h + 40) {
                    alive++;
                    ctx.save();
                    ctx.globalAlpha = p.alpha;
                    ctx.translate(p.x, p.y);
                    ctx.rotate(p.rot);
                    ctx.fillStyle = p.color;
                    if (p.shape === 'circle') {
                        ctx.beginPath();
                        ctx.arc(0, 0, p.size * 0.45, 0, Math.PI * 2);
                        ctx.fill();
                    } else if (p.shape === 'ribbon') {
                        ctx.fillRect(-p.size * 0.8, -p.size * 0.2, p.size * 1.6, p.size * 0.4);
                    } else {
                        ctx.fillRect(-p.size / 2, -p.size / 3, p.size, p.size * 0.65);
                    }
                    ctx.restore();
                }
            }

            if (alive > 0 && elapsed < 4200) {
                confettiRafId = requestAnimationFrame(animate);
            } else {
                ctx.clearRect(0, 0, w, h);
                confettiRafId = null;
            }
        };

        confettiRafId = requestAnimationFrame(animate);
    });
}

function drawWheel() {
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const displaySize = canvas.clientWidth || 460;
    const targetPx = Math.round(displaySize * dpr);
    if (canvas.width !== targetPx || canvas.height !== targetPx) {
        canvas.width = targetPx;
        canvas.height = targetPx;
    }

    ctx.save();
    ctx.scale(dpr, dpr);
    const size = displaySize;
    const cx = size / 2;
    const cy = size / 2;
    const outerR = size / 2 - 10;
    const wheelR = outerR - 14;

    ctx.clearRect(0, 0, size, size);

    // Outer luxury gold-to-violet rim
    const rimGrad = ctx.createLinearGradient(0, 0, size, size);
    rimGrad.addColorStop(0, '#4c1d95');
    rimGrad.addColorStop(0.35, '#7c3aed');
    rimGrad.addColorStop(0.7, '#db2777');
    rimGrad.addColorStop(1, '#312e81');
    ctx.beginPath();
    ctx.arc(cx, cy, outerR, 0, Math.PI * 2);
    ctx.fillStyle = rimGrad;
    ctx.fill();

    // Inner gold ring border
    ctx.beginPath();
    ctx.arc(cx, cy, wheelR + 3, 0, Math.PI * 2);
    ctx.strokeStyle = '#fde68a';
    ctx.lineWidth = 2.5;
    ctx.stroke();

    const list = activeParticipants.value;
    const count = list.length;

    if (count === 0) {
        ctx.beginPath();
        ctx.arc(cx, cy, wheelR, 0, Math.PI * 2);
        ctx.fillStyle = '#f5f2ff';
        ctx.fill();
        ctx.fillStyle = '#5b537a';
        ctx.font = '700 16px system-ui, -apple-system, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('Sin participantes activos', cx, cy - 12);
        ctx.font = '400 13px system-ui, -apple-system, sans-serif';
        ctx.fillText('Abre Configuración para elegir participantes', cx, cy + 14);
        ctx.restore();
        return;
    }

    const sliceAngle = (Math.PI * 2) / count;
    const startOffset = rotation.value - Math.PI / 2;

    for (let i = 0; i < count; i++) {
        const a0 = startOffset + i * sliceAngle;
        const a1 = a0 + sliceAngle;
        const [cLight, cDark] = PALETTE[i % PALETTE.length];

        // Radial gradient per slice for depth
        const sliceGrad = ctx.createRadialGradient(cx, cy, wheelR * 0.12, cx, cy, wheelR);
        sliceGrad.addColorStop(0, cLight);
        sliceGrad.addColorStop(1, cDark);

        ctx.beginPath();
        ctx.moveTo(cx, cy);
        ctx.arc(cx, cy, wheelR, a0, a1);
        ctx.closePath();
        ctx.fillStyle = sliceGrad;
        ctx.fill();

        ctx.strokeStyle = 'rgba(255,255,255,0.45)';
        ctx.lineWidth = count > 24 ? 1 : 2;
        ctx.stroke();

        // Crisp slice label
        ctx.save();
        ctx.translate(cx, cy);
        ctx.rotate(a0 + sliceAngle / 2);
        ctx.textAlign = 'right';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = '#ffffff';
        const fontSize = count <= 8 ? 15 : count <= 14 ? 13 : count <= 24 ? 11 : 9.5;
        ctx.font = `700 ${fontSize}px system-ui, -apple-system, sans-serif`;
        ctx.shadowColor = 'rgba(15, 10, 40, 0.55)';
        ctx.shadowBlur = 4;

        const maxLen = count <= 10 ? 20 : count <= 20 ? 15 : 12;
        const rawText = list[i].short_label || list[i].label;
        const text = rawText.length > maxLen ? `${rawText.slice(0, maxLen - 1)}…` : rawText;
        ctx.fillText(text, wheelR - 16, 0);
        ctx.restore();
    }

    // Subtle glossy glass sheen on top half of wheel
    const sheen = ctx.createRadialGradient(cx - wheelR * 0.25, cy - wheelR * 0.35, 10, cx, cy, wheelR);
    sheen.addColorStop(0, 'rgba(255,255,255,0.22)');
    sheen.addColorStop(0.55, 'rgba(255,255,255,0.03)');
    sheen.addColorStop(1, 'rgba(0,0,0,0.08)');
    ctx.beginPath();
    ctx.arc(cx, cy, wheelR, 0, Math.PI * 2);
    ctx.fillStyle = sheen;
    ctx.fill();

    // Animated marquee LED bulbs around outer rim
    const bulbCount = 24;
    for (let b = 0; b < bulbCount; b++) {
        const ba = (b * Math.PI * 2) / bulbCount - Math.PI / 2;
        const bx = cx + Math.cos(ba) * (outerR - 7);
        const by = cy + Math.sin(ba) * (outerR - 7);
        const isLit = (b + ledTick.value) % 2 === 0;
        ctx.beginPath();
        ctx.arc(bx, by, isLit ? 3.8 : 2.7, 0, Math.PI * 2);
        ctx.fillStyle = isLit ? '#fef08a' : 'rgba(255,255,255,0.38)';
        if (isLit) {
            ctx.shadowColor = '#facc15';
            ctx.shadowBlur = 8;
        } else {
            ctx.shadowBlur = 0;
        }
        ctx.fill();
    }
    ctx.shadowBlur = 0;

    // Inner hub shadow ring
    ctx.beginPath();
    ctx.arc(cx, cy, 43, 0, Math.PI * 2);
    ctx.fillStyle = 'rgba(15, 10, 40, 0.32)';
    ctx.fill();

    ctx.restore();
}

function cryptoRandomFloat(): number {
    const arr = new Uint32Array(1);
    window.crypto.getRandomValues(arr);
    return arr[0] / (0xffffffff + 1);
}

function advanceToNextPendingSlot() {
    const slots = activePrizeSlots.value;
    const nextIdx = slots.findIndex((s) => s.winner === null);
    if (nextIdx !== -1) {
        currentPlaceIndex.value = nextIdx;
    }
}

function spinWheel() {
    if (spinning.value) return;
    if (roundCompleted.value) {
        error.value = 'Ya se sortearon todos los premios de esta ronda. Pulsa "Nueva ronda" para volver a sortear.';
        return;
    }
    const list = activeParticipants.value;
    if (list.length < 2) {
        error.value = 'Necesitas al menos 2 participantes activos para girar la ruleta. Revisa la pestaña Configuración.';
        return;
    }

    // Ensure current slot isn't already won
    if (currentSlot.value.winner !== null) {
        advanceToNextPendingSlot();
    }

    const activeSlot = currentSlot.value;
    const slotTitle = formatSlotTitle(activeSlot);
    const slotPlace = activeSlot.place;
    const slotDesc = activeSlot.description;

    error.value = '';
    notice.value = '';
    showWinnerModal.value = false;
    copiedWinner.value = false;
    spinning.value = true;

    const count = list.length;
    const sliceAngle = (Math.PI * 2) / count;
    const winnerIndex = Math.floor(cryptoRandomFloat() * count);
    const chosen = list[winnerIndex];

    const offsetInsideSlice = (0.2 + cryptoRandomFloat() * 0.6) * sliceAngle;
    const targetMod = (Math.PI * 2 - ((winnerIndex * sliceAngle + offsetInsideSlice) % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
    const currentMod = ((rotation.value % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
    const deltaMod = (targetMod - currentMod + Math.PI * 2) % (Math.PI * 2);
    const fullTurns = (7 + Math.floor(cryptoRandomFloat() * 3)) * Math.PI * 2;
    const startRotation = rotation.value;
    const targetRotation = startRotation + fullTurns + deltaMod;

    const duration = 6200;
    const startTime = performance.now();
    lastTickIndex = -1;

    const step = (now: number) => {
        const elapsed = now - startTime;
        const t = Math.min(elapsed / duration, 1);
        // Smooth quintic ease-out for long, exciting suspense at the end
        const eased = 1 - Math.pow(1 - t, 4.5);
        rotation.value = startRotation + (targetRotation - startRotation) * eased;

        if (Math.floor(elapsed / 90) !== ledTick.value) {
            ledTick.value = Math.floor(elapsed / 90);
        }
        drawWheel();

        const normalized = (((-rotation.value) % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
        const currentSlice = Math.floor(normalized / sliceAngle) % count;
        currentTickerName.value = list[currentSlice]?.label || '';

        if (currentSlice !== lastTickIndex) {
            lastTickIndex = currentSlice;
            triggerPointerKick();
            playTick(1 - t);
        }

        if (t < 1) {
            rafId = requestAnimationFrame(step);
        } else {
            rafId = null;
            spinning.value = false;
            currentTickerName.value = chosen.label;

            // Record winner on this prize slot
            activeSlot.winner = chosen;
            lastWonPlace.value = slotPlace;
            lastWonPrizeTitle.value = slotTitle;
            lastWonPrizeDescription.value = slotDesc;
            winner.value = chosen;

            // Automatically exclude winner from next spins if enabled
            if (excludePreviousWinners.value && !excludedWinnerKeys.value.includes(chosen.key)) {
                excludedWinnerKeys.value = [...excludedWinnerKeys.value, chosen.key];
            }

            // Automatically advance to 2nd / 3rd place!
            advanceToNextPendingSlot();

            showWinnerModal.value = true;
            playWinFanfare();
            launchFireworksConfetti();

            void persistDraw(chosen, list, activeSlot, slotTitle);
        }
    };

    rafId = requestAnimationFrame(step);
}

async function loadCatalog() {
    if (!props.store?.id) return;
    loadingCatalog.value = true;
    try {
        const res = await api.get(`/business/stores/${props.store.id}/roulette/catalog`);
        const payload = res.data.data || {};
        const rows: any[] = Array.isArray(payload) ? payload : (payload.items || []);
        catalogCategories.value = Array.isArray(payload.categories) ? payload.categories : [];
        catalogBrands.value = Array.isArray(payload.brands) ? payload.brands : [];
        brokenThumbs.value = {};
        catalogOptions.value = rows.map((r) => ({
            variantId: Number(r.variant_id),
            productId: Number(r.product_id),
            productName: String(r.product_name || 'Producto'),
            categoryId: r.category_id ? Number(r.category_id) : null,
            categoryName: String(r.category_name || ''),
            brandId: r.brand_id ? Number(r.brand_id) : null,
            brandName: String(r.brand_name || ''),
            variantLabel: String(r.variant_label || ''),
            sku: String(r.sku || ''),
            price: String(r.price || '0'),
            thumb: r.thumb || null,
            available: r.available !== null && r.available !== undefined ? String(r.available) : null,
            trackStock: Boolean(r.track_stock),
        }));
    } catch {
        // Non-blocking
    } finally {
        loadingCatalog.value = false;
    }
}

const CATALOG_PAGE_SIZE = 16; // 4x4 mini-catalog

function filteredCatalogForSlot(slot: PrizeSlot): CatalogPrizeOption[] {
    const q = slot.catalogQuery.trim().toLowerCase();
    let list = catalogOptions.value.filter((c) => {
        if (slot.catalogCategoryId !== '' && c.categoryId !== Number(slot.catalogCategoryId)) return false;
        if (slot.catalogBrandId !== '' && c.brandId !== Number(slot.catalogBrandId)) return false;
        if (slot.catalogInStock && c.trackStock && Number(c.available || 0) <= 0) return false;
        if (q) {
            return (
                c.productName.toLowerCase().includes(q) ||
                c.variantLabel.toLowerCase().includes(q) ||
                c.sku.toLowerCase().includes(q) ||
                c.categoryName.toLowerCase().includes(q) ||
                c.brandName.toLowerCase().includes(q)
            );
        }
        return true;
    });

    if (slot.catalogSort === 'name') {
        list = [...list].sort((a, b) => a.productName.localeCompare(b.productName, 'es'));
    } else if (slot.catalogSort === 'price_asc') {
        list = [...list].sort((a, b) => Number(a.price) - Number(b.price));
    } else if (slot.catalogSort === 'price_desc') {
        list = [...list].sort((a, b) => Number(b.price) - Number(a.price));
    }

    return list;
}

function catalogTotalPages(slot: PrizeSlot): number {
    return Math.max(1, Math.ceil(filteredCatalogForSlot(slot).length / CATALOG_PAGE_SIZE));
}

function pagedCatalogForSlot(slot: PrizeSlot): CatalogPrizeOption[] {
    const all = filteredCatalogForSlot(slot);
    const total = Math.max(1, Math.ceil(all.length / CATALOG_PAGE_SIZE));
    const page = Math.min(Math.max(1, slot.catalogPage), total);
    const start = (page - 1) * CATALOG_PAGE_SIZE;
    return all.slice(start, start + CATALOG_PAGE_SIZE);
}

function selectCatalogPrize(slot: PrizeSlot, opt: CatalogPrizeOption) {
    slot.variantId = opt.variantId;
    slot.physicalTitle = opt.productName;
    slot.variantLabel = opt.variantLabel;
    slot.variantThumb = opt.thumb;
    slot.catalogQuery = '';
}

function clearCatalogPrize(slot: PrizeSlot) {
    slot.variantId = null;
    slot.physicalTitle = '';
    slot.variantLabel = '';
    slot.variantThumb = null;
}

async function persistDraw(
    chosen: RouletteParticipant,
    pool: RouletteParticipant[],
    slot: PrizeSlot,
    slotTitle: string,
) {
    if (!props.store?.id) return;
    savingDraw.value = true;
    lastAssignedBasketMsg.value = '';
    const placePrefix = prizeCount.value > 1 ? `${PLACE_META[slot.place].medal} ${PLACE_META[slot.place].label} · ` : '';
    try {
        const res = await api.post(`/business/stores/${props.store.id}/roulette/draws`, {
            mode: mode.value,
            period_type: period.value,
            period_label: periodLabel.value || null,
            prize_type: slot.type,
            prize_title: `${placePrefix}${slotTitle}`,
            prize_value: slotPrizeValue(slot),
            prize_description: slot.description.trim() || null,
            prize_variant_id: slot.type === 'physical_gift' ? slot.variantId : null,
            winner_type: chosen.type,
            winner_order_id: chosen.order_id,
            winner_customer_id: chosen.customer_id,
            winner_label: chosen.label,
            winner_amount: Number(chosen.amount || 0),
            winner_meta: {
                place: slot.place,
                basket_number: chosen.basket_number,
                customer_name: chosen.customer_name,
                phone: chosen.phone,
                orders_count: chosen.orders_count,
                currency: chosen.currency,
                is_paid: chosen.is_paid,
                rank: chosen.rank ?? null,
            },
            participants_count: pool.length,
            participants_snapshot: pool.slice(0, 60).map((p) => ({
                key: p.key,
                label: p.label,
                amount: p.amount,
            })),
        });
        const saved: RouletteDraw = res.data.data;
        draws.value = [saved, ...draws.value].slice(0, 40);
        const meta = saved.winner_meta || {};
        if (meta.assigned_basket_number) {
            lastAssignedBasketMsg.value = meta.assigned_order_created
                ? `Nuevo apartado #${meta.assigned_basket_number} creado automáticamente con el premio (US$ 0.00).`
                : `Premio agregado automáticamente al apartado #${meta.assigned_basket_number} (US$ 0.00).`;
        }
    } catch (e) {
        error.value = `El ganador salió, pero no se pudo guardar en historial: ${errorMessage(e)}`;
    } finally {
        savingDraw.value = false;
    }
}

async function loadParticipants() {
    if (!props.store?.id) return;
    loading.value = true;
    error.value = '';
    try {
        const params: Record<string, any> = {
            mode: mode.value,
            period: period.value,
        };
        if (period.value === 'month') params.month = selectedMonth.value;
        if (period.value === 'year') params.year = selectedYear.value;
        if (period.value === 'custom') {
            params.from = customFrom.value;
            params.to = customTo.value;
        }
        if (mode.value === 'baskets') {
            params.basket_filter = basketFilter.value;
            params.limit = 80;
        } else {
            params.limit = topLimit.value;
        }

        const res = await api.get(`/business/stores/${props.store.id}/roulette/participants`, { params });
        const payload = res.data.data;
        currency.value = payload.currency || props.business.default_currency || 'USD';
        periodLabel.value = payload.period_label || '';
        allParticipants.value = payload.participants || [];
        selectedKeys.value = allParticipants.value.map((p) => p.key);
        await nextTick();
        drawWheel();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function loadDraws() {
    if (!props.store?.id) return;
    loadingDraws.value = true;
    try {
        const res = await api.get(`/business/stores/${props.store.id}/roulette/draws`);
        draws.value = res.data.data || [];
    } catch {
        // Non-blocking
    } finally {
        loadingDraws.value = false;
    }
}

async function deleteDraw(draw: RouletteDraw) {
    if (!props.store?.id) return;
    try {
        await api.delete(`/business/stores/${props.store.id}/roulette/draws/${draw.id}`);
        draws.value = draws.value.filter((d) => d.id !== draw.id);
    } catch (e) {
        error.value = errorMessage(e);
    }
}

function toggleParticipant(key: string) {
    if (spinning.value) return;
    if (selectedKeys.value.includes(key)) {
        selectedKeys.value = selectedKeys.value.filter((k) => k !== key);
    } else {
        selectedKeys.value = [...selectedKeys.value, key];
    }
}

function toggleAll() {
    if (spinning.value) return;
    const visibleKeys = filteredList.value.map((p) => p.key);
    if (allSelected.value) {
        const remove = new Set(visibleKeys);
        selectedKeys.value = selectedKeys.value.filter((k) => !remove.has(k));
    } else {
        const merged = new Set([...selectedKeys.value, ...visibleKeys]);
        selectedKeys.value = Array.from(merged);
    }
}

function selectPlace(index: number) {
    if (spinning.value) return;
    if (index >= 0 && index < activePrizeSlots.value.length && activePrizeSlots.value[index].winner === null) {
        currentPlaceIndex.value = index;
    }
}

function resetRound() {
    if (spinning.value) return;
    prizeSlots.value.forEach((s) => {
        s.winner = null;
    });
    currentPlaceIndex.value = 0;
    excludedWinnerKeys.value = [];
    currentTickerName.value = '';
    showWinnerModal.value = false;
    error.value = '';
}

async function copyWinnerText() {
    if (!winner.value) return;
    const placeTxt = prizeCount.value > 1 ? `${PLACE_META[lastWonPlace.value].medal} ${PLACE_META[lastWonPlace.value].label} — ` : '';
    const text = `🎉 ¡Ganador(a) en ${props.business.name || 'KeylaShop'}!\n${placeTxt}🏆 Premio: ${lastWonPrizeTitle.value}\n✨ Ganador(a): ${winner.value.label}${winner.value.phone ? `\n📱 Tel: ${winner.value.phone}` : ''}`;
    try {
        await navigator.clipboard.writeText(text);
        copiedWinner.value = true;
        setTimeout(() => { copiedWinner.value = false; }, 2500);
    } catch {
        // Ignore
    }
}

async function copyFullPodium() {
    const lines = [`🎉 ¡Ganadores del sorteo en ${props.business.name || 'KeylaShop'}!`];
    activePrizeSlots.value.forEach((slot) => {
        if (slot.winner) {
            lines.push(`${PLACE_META[slot.place].medal} ${PLACE_META[slot.place].label} (${formatSlotTitle(slot)}): ${slot.winner.label}`);
        }
    });
    try {
        await navigator.clipboard.writeText(lines.join('\n'));
        copiedPodium.value = true;
        setTimeout(() => { copiedPodium.value = false; }, 2500);
    } catch {
        // Ignore
    }
}

function handleResize() {
    drawWheel();
}

watch([activeParticipants, liveMode, activeTab], async () => {
    await nextTick();
    drawWheel();
});

watch(prizeCount, (count) => {
    if (currentPlaceIndex.value >= count) {
        currentPlaceIndex.value = Math.max(0, count - 1);
    }
    advanceToNextPendingSlot();
});

watch([mode, period, selectedMonth, selectedYear, customFrom, customTo, basketFilter, topLimit], () => {
    if (spinning.value) return;
    void loadParticipants();
});

watch(() => props.store?.id, () => {
    void loadParticipants();
    void loadDraws();
    void loadCatalog();
});

onMounted(() => {
    window.addEventListener('resize', handleResize);
    // Idle twinkling marquee lights
    ledInterval = setInterval(() => {
        if (!spinning.value && activeTab.value === 'wheel') {
            ledTick.value = (ledTick.value + 1) % 2;
            drawWheel();
        }
    }, 650);
    void loadParticipants();
    void loadDraws();
    void loadCatalog();
});

onUnmounted(() => {
    window.removeEventListener('resize', handleResize);
    if (rafId !== null) cancelAnimationFrame(rafId);
    if (confettiRafId !== null) cancelAnimationFrame(confettiRafId);
    if (ledInterval) clearInterval(ledInterval);
    if (pointerKickTimer) clearTimeout(pointerKickTimer);
    if (audioCtx) audioCtx.close().catch(() => {});
});
</script>

<template>
    <div class="roulette-root" :class="{ 'live-mode': liveMode }">
        <!-- Top Navigation Bar: Ruleta vs Configuración -->
        <section class="panel roulette-topbar">
            <div class="roulette-topbar-row">
                <div class="view-tabs" role="tablist" aria-label="Secciones de la ruleta">
                    <button
                        type="button"
                        class="view-tab"
                        :class="{ active: activeTab === 'wheel' }"
                        :disabled="spinning"
                        @click="activeTab = 'wheel'"
                    >
                        🎡 Ruleta y ganadores
                    </button>
                    <button
                        v-if="!liveMode"
                        type="button"
                        class="view-tab"
                        :class="{ active: activeTab === 'config' }"
                        :disabled="spinning"
                        @click="activeTab = 'config'"
                    >
                        ⚙️ Configuración ({{ activeParticipants.length }})
                    </button>
                </div>

                <div class="roulette-quick-actions">
                    <button
                        type="button"
                        class="button secondary compact-btn"
                        @click="soundEnabled = !soundEnabled"
                    >
                        {{ soundEnabled ? '🔊 Sonido' : '🔇 Silencio' }}
                    </button>
                    <button
                        v-if="activeTab === 'wheel'"
                        type="button"
                        class="button secondary compact-btn"
                        @click="liveMode = !liveMode"
                    >
                        {{ liveMode ? '✕ Salir Modo Live' : '📺 Modo Live' }}
                    </button>
                </div>
            </div>

            <p v-if="error" class="notice error" role="alert">{{ error }}</p>
            <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
        </section>

        <!-- ==================== TAB 1: RULETA + HISTORIAL ==================== -->
        <template v-if="activeTab === 'wheel'">
            <section class="panel wheel-stage">
                <!-- Podium Stepper for 1st / 2nd / 3rd Place -->
                <div v-if="prizeCount > 1" class="podium-stepper" role="list" aria-label="Premios por lugar">
                    <button
                        v-for="(slot, idx) in activePrizeSlots"
                        :key="slot.place"
                        type="button"
                        class="podium-step"
                        :class="{
                            active: !roundCompleted && idx === currentPlaceIndex && !slot.winner,
                            won: slot.winner !== null,
                        }"
                        :disabled="spinning || slot.winner !== null"
                        @click="selectPlace(idx)"
                    >
                        <div class="podium-step-head">
                            <span class="podium-medal">{{ PLACE_META[slot.place].medal }}</span>
                            <strong>{{ PLACE_META[slot.place].label }}</strong>
                            <span v-if="slot.winner" class="step-state won">Ganado</span>
                            <span v-else-if="!roundCompleted && idx === currentPlaceIndex" class="step-state active">En juego</span>
                            <span v-else class="step-state pending">Siguiente</span>
                        </div>
                        <span class="podium-prize-name">{{ formatSlotTitle(slot) }}</span>
                        <span v-if="slot.winner" class="podium-winner-chip">🏆 {{ slot.winner.label }}</span>
                    </button>
                </div>

                <!-- Active Prize Banner -->
                <div v-if="!roundCompleted" class="prize-showcase">
                    <span class="prize-kicker">
                        {{ prizeCount > 1 ? `${PLACE_META[currentSlot.place].medal} SORTEANDO ${PLACE_META[currentSlot.place].label.toUpperCase()}` : 'PREMIO DEL SORTEO' }}
                    </span>
                    <strong class="prize-headline">🎁 {{ currentPrizeTitle }}</strong>
                    <span v-if="currentSlot.description.trim()" class="prize-sub">{{ currentSlot.description }}</span>
                    <span class="prize-meta">
                        {{ mode === 'baskets' ? 'Apartados' : 'Top clientes' }}
                        <template v-if="periodLabel"> · {{ periodLabel }}</template>
                        · <strong>{{ activeParticipants.length }}</strong> en la ruleta
                    </span>
                </div>

                <!-- Round Completed Podium Banner -->
                <div v-else class="prize-showcase completed-banner">
                    <span class="prize-kicker">🎉 ¡SORTEO COMPLETADO!</span>
                    <strong class="prize-headline">Todos los premios fueron entregados</strong>
                    <div class="completed-actions">
                        <button type="button" class="button secondary compact-btn" @click="copyFullPodium">
                            {{ copiedPodium ? '✓ Podio copiado' : '📋 Copiar podio completo' }}
                        </button>
                        <button type="button" class="button primary compact-btn" @click="resetRound">
                            🔄 Nueva ronda
                        </button>
                    </div>
                </div>

                <!-- Live Ticker (shows passing name during spin) -->
                <div class="live-ticker" :class="{ spinning }">
                    <span v-if="currentTickerName">{{ spinning ? '⚡ ' : '🏆 ' }}{{ currentTickerName }}</span>
                    <span v-else class="ticker-idle">
                        {{ activeParticipants.length >= 2 ? 'Pulsa GIRAR para descubrir al ganador' : 'Configura al menos 2 participantes para girar' }}
                    </span>
                </div>

                <!-- Wheel Stage -->
                <div class="wheel-wrapper" :class="{ 'is-spinning': spinning }">
                    <div class="wheel-glow" aria-hidden="true"></div>
                    <div class="wheel-pointer" :class="{ kick: pointerKick }" aria-hidden="true">
                        <svg width="38" height="44" viewBox="0 0 38 44" fill="none">
                            <path d="M19 42L4 12C2.5 8.5 5 4 9 4H29C33 4 35.5 8.5 34 12L19 42Z" fill="url(#ptrGrad)" stroke="#ffffff" stroke-width="3" />
                            <circle cx="19" cy="13" r="4" fill="#ffffff" />
                            <defs>
                                <linearGradient id="ptrGrad" x1="19" y1="4" x2="19" y2="42" gradientUnits="userSpaceOnUse">
                                    <stop stop-color="#fde047" />
                                    <stop offset="1" stop-color="#f59e0b" />
                                </linearGradient>
                            </defs>
                        </svg>
                    </div>
                    <canvas
                        ref="canvasRef"
                        class="wheel-canvas"
                        aria-label="Ruleta de sorteos"
                    ></canvas>
                    <button
                        type="button"
                        class="wheel-hub-btn"
                        :class="{ pulse: !spinning && !roundCompleted && activeParticipants.length >= 2 }"
                        :disabled="spinning || roundCompleted || activeParticipants.length < 2"
                        @click="spinWheel"
                    >
                        {{ spinning ? '•••' : 'GIRAR' }}
                    </button>
                </div>

                <!-- Action Buttons -->
                <div class="wheel-cta-row">
                    <button
                        type="button"
                        class="button primary spin-main-btn"
                        :disabled="spinning || roundCompleted || activeParticipants.length < 2"
                        @click="spinWheel"
                    >
                        <template v-if="spinning">🎡 Girando la ruleta…</template>
                        <template v-else-if="roundCompleted">🎉 Ronda finalizada</template>
                        <template v-else>
                            🎡 Girar {{ prizeCount > 1 ? PLACE_META[currentSlot.place].label : 'ruleta' }} ({{ activeParticipants.length }})
                        </template>
                    </button>
                    <button
                        v-if="!liveMode"
                        type="button"
                        class="button secondary"
                        :disabled="spinning"
                        @click="activeTab = 'config'"
                    >
                        ⚙️ Configurar premios y participantes
                    </button>
                    <button
                        v-if="excludedWinnerKeys.length > 0 && !roundCompleted"
                        type="button"
                        class="button secondary"
                        :disabled="spinning"
                        @click="resetRound"
                    >
                        🔄 Reiniciar ronda
                    </button>
                </div>
            </section>

            <!-- Draw History -->
            <section v-if="!liveMode" class="panel history-panel">
                <div class="config-head">
                    <h2>🏆 Historial de ganadores</h2>
                    <span class="muted small-text">{{ draws.length }} sorteo{{ draws.length === 1 ? '' : 's' }} registrado{{ draws.length === 1 ? '' : 's' }}</span>
                </div>

                <div v-if="loadingDraws" class="empty-box">Cargando historial…</div>
                <div v-else-if="draws.length === 0" class="empty-box">
                    Todavía no hay sorteos guardados. Gira la ruleta y cada ganador quedará registrado aquí automáticamente.
                </div>
                <div v-else class="draws-grid">
                    <article v-for="draw in draws" :key="draw.id" class="draw-card">
                        <div class="draw-card-top">
                            <span class="draw-prize-badge">🎁 {{ draw.prize_title }}</span>
                            <button
                                type="button"
                                class="icon-delete-btn"
                                title="Eliminar del historial"
                                @click="deleteDraw(draw)"
                            >
                                ×
                            </button>
                        </div>
                        <strong class="draw-winner-name">🏆 {{ draw.winner_label }}</strong>
                        <div class="draw-meta-row">
                            <span class="draw-amount">{{ formatMoney(draw.winner_amount, draw.winner_meta?.currency) }}</span>
                            <span class="muted small-text">
                                {{ draw.mode === 'baskets' ? 'Apartados' : 'Top clientes' }}
                                <template v-if="draw.period_label"> · {{ draw.period_label }}</template>
                            </span>
                        </div>
                        <div class="draw-footer muted small-text">
                            <span>{{ draw.participants_count }} participantes</span>
                            <span>{{ formatDateTime(draw.drawn_at) }}</span>
                        </div>
                    </article>
                </div>
            </section>
        </template>

        <!-- ==================== TAB 2: CONFIGURACIÓN ==================== -->
        <div v-else class="config-grid">
            <!-- Left Column: Prizes 1st, 2nd, 3rd Place -->
            <section class="panel config-card">
                <div class="config-head">
                    <div>
                        <h2>1. Premios por lugar</h2>
                        <p class="muted small-text" style="margin: 2px 0 0;">Al ganar un lugar, la ruleta cambia automáticamente al siguiente premio.</p>
                    </div>
                </div>

                <div class="prize-count-bar">
                    <span class="field-label-inline">¿Cuántos premios vas a sortear?</span>
                    <div class="sub-filter-pills">
                        <button type="button" class="mini-pill" :class="{ active: prizeCount === 1 }" @click="prizeCount = 1">1 premio</button>
                        <button type="button" class="mini-pill" :class="{ active: prizeCount === 2 }" @click="prizeCount = 2">2 lugares (1º y 2º)</button>
                        <button type="button" class="mini-pill" :class="{ active: prizeCount === 3 }" @click="prizeCount = 3">3 lugares (1º, 2º y 3º)</button>
                    </div>
                </div>

                <div class="slots-stack">
                    <div v-for="slot in activePrizeSlots" :key="slot.place" class="prize-slot-card">
                        <div class="prize-slot-header">
                            <strong>{{ PLACE_META[slot.place].medal }} {{ PLACE_META[slot.place].label }}</strong>
                            <span class="slot-preview-pill">{{ formatSlotTitle(slot) }}</span>
                        </div>

                        <div class="prize-type-grid">
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'full_basket' }" @click="slot.type = 'full_basket'">💳 Pago completo</button>
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'free_shipping' }" @click="slot.type = 'free_shipping'">🚚 Envío gratis</button>
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'physical_gift' }" @click="slot.type = 'physical_gift'">🎁 Premio físico</button>
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'coupon_amount' }" @click="slot.type = 'coupon_amount'">🎟️ Cupón US$</button>
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'coupon_percent' }" @click="slot.type = 'coupon_percent'">🏷️ Cupón %</button>
                            <button type="button" class="pill-choice" :class="{ active: slot.type === 'custom' }" @click="slot.type = 'custom'">✨ Personalizado</button>
                        </div>

                        <div class="prize-fields">
                            <div v-if="slot.type === 'physical_gift'" class="catalog-prize-picker">
                                <span class="field-label-inline">Producto del catálogo ({{ PLACE_META[slot.place].label }})</span>
                                <div v-if="slot.variantId" class="selected-catalog-prize">
                                    <img v-if="slot.variantThumb" :src="slot.variantThumb" :alt="slot.physicalTitle" class="catalog-thumb" />
                                    <div v-else class="catalog-thumb placeholder">🎁</div>
                                    <div class="catalog-selected-info">
                                        <strong>{{ slot.physicalTitle }}</strong>
                                        <span v-if="slot.variantLabel" class="muted small-text">{{ slot.variantLabel }}</span>
                                        <span class="auto-attach-note">✓ Se agregará gratis (US$ 0.00) al apartado del ganador o creará uno nuevo</span>
                                    </div>
                                    <button type="button" class="text-button" @click="clearCatalogPrize(slot)">Cambiar</button>
                                </div>
                                <template v-else>
                                    <input
                                        v-model="slot.catalogQuery"
                                        type="search"
                                        placeholder="Buscar por nombre, SKU, categoría o marca..."
                                        class="catalog-search-input"
                                        @input="slot.catalogPage = 1"
                                    />
                                    <div class="catalog-filters-bar">
                                        <select v-model="slot.catalogCategoryId" class="catalog-filter-select" @change="slot.catalogPage = 1">
                                            <option value="">Todas las categorías</option>
                                            <option v-for="cat in catalogCategories" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                                        </select>
                                        <select v-model="slot.catalogBrandId" class="catalog-filter-select" @change="slot.catalogPage = 1">
                                            <option value="">Todas las marcas</option>
                                            <option v-for="br in catalogBrands" :key="br.id" :value="br.id">{{ br.name }}</option>
                                        </select>
                                        <select v-model="slot.catalogSort" class="catalog-filter-select" @change="slot.catalogPage = 1">
                                            <option value="newest">Más recientes</option>
                                            <option value="name">Nombre A–Z</option>
                                            <option value="price_asc">Menor precio</option>
                                            <option value="price_desc">Mayor precio</option>
                                        </select>
                                        <label class="catalog-stock-check">
                                            <input v-model="slot.catalogInStock" type="checkbox" @change="slot.catalogPage = 1" />
                                            <span>Con stock</span>
                                        </label>
                                    </div>
                                    <div v-if="loadingCatalog" class="muted small-text">Cargando catálogo…</div>
                                    <div v-else-if="filteredCatalogForSlot(slot).length === 0" class="muted small-text">
                                        No se encontraron productos con estos filtros.
                                    </div>
                                    <template v-else>
                                        <div class="catalog-mini-grid">
                                            <button
                                                v-for="opt in pagedCatalogForSlot(slot)"
                                                :key="opt.variantId"
                                                type="button"
                                                class="catalog-mini-card"
                                                @click="selectCatalogPrize(slot, opt)"
                                            >
                                                <div class="catalog-mini-media">
                                                    <img
                                                        v-if="opt.thumb && !brokenThumbs[opt.variantId]"
                                                        :src="opt.thumb"
                                                        :alt="opt.productName"
                                                        class="catalog-mini-img"
                                                        loading="lazy"
                                                        @error="brokenThumbs[opt.variantId] = true"
                                                    />
                                                    <span v-else class="catalog-mini-placeholder">📦</span>
                                                    <span v-if="opt.available !== null" class="catalog-stock-pill">
                                                        {{ Number(opt.available) }}
                                                    </span>
                                                </div>
                                                <div class="catalog-mini-body">
                                                    <strong class="catalog-mini-name">{{ opt.productName }}</strong>
                                                    <small v-if="opt.variantLabel" class="catalog-mini-var">{{ opt.variantLabel }}</small>
                                                    <span class="catalog-mini-price">{{ formatMoney(opt.price) }}</span>
                                                </div>
                                            </button>
                                        </div>
                                        <div v-if="catalogTotalPages(slot) > 1" class="catalog-pager">
                                            <button
                                                type="button"
                                                class="mini-pill"
                                                :disabled="slot.catalogPage <= 1"
                                                @click="slot.catalogPage = Math.max(1, slot.catalogPage - 1)"
                                            >
                                                ← Anterior
                                            </button>
                                            <span class="muted small-text">
                                                {{ Math.min(slot.catalogPage, catalogTotalPages(slot)) }} / {{ catalogTotalPages(slot) }}
                                                ({{ filteredCatalogForSlot(slot).length }})
                                            </span>
                                            <button
                                                type="button"
                                                class="mini-pill"
                                                :disabled="slot.catalogPage >= catalogTotalPages(slot)"
                                                @click="slot.catalogPage = Math.min(catalogTotalPages(slot), slot.catalogPage + 1)"
                                            >
                                                Siguiente →
                                            </button>
                                        </div>
                                    </template>
                                </template>
                            </div>
                            <label v-else-if="slot.type === 'coupon_amount'" class="field-block">
                                <span>Monto del cupón ({{ currency }})</span>
                                <input v-model="slot.amount" type="number" min="1" step="0.5" placeholder="25" />
                            </label>
                            <label v-else-if="slot.type === 'coupon_percent'" class="field-block">
                                <span>Porcentaje de descuento (%)</span>
                                <input v-model="slot.percent" type="number" min="1" max="100" step="1" placeholder="20" />
                            </label>
                            <label v-else-if="slot.type === 'custom'" class="field-block">
                                <span>Nombre del premio</span>
                                <input v-model="slot.customTitle" type="text" maxlength="160" placeholder="Ej. Regalo sorpresa..." />
                            </label>
                            <label class="field-block">
                                <span>Nota o condición (opcional)</span>
                                <input v-model="slot.description" type="text" maxlength="250" placeholder="Ej. Válido esta semana en KeylaShop" />
                            </label>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Right Column: Source, Period & Participants -->
            <section class="panel config-card">
                <div class="config-head">
                    <h2>2. Participantes y período</h2>
                    <button type="button" class="text-button" :disabled="loading" @click="loadParticipants">
                        {{ loading ? 'Cargando…' : '↻ Actualizar' }}
                    </button>
                </div>

                <!-- Source Mode Switcher -->
                <div class="roulette-mode-tabs">
                    <button
                        type="button"
                        class="mode-tab"
                        :class="{ active: mode === 'baskets' }"
                        @click="mode = 'baskets'"
                    >
                        🛍️ Apartados
                    </button>
                    <button
                        type="button"
                        class="mode-tab"
                        :class="{ active: mode === 'top_customers' }"
                        @click="mode = 'top_customers'"
                    >
                        👑 Top Clientes Compradores
                    </button>
                </div>

                <!-- Period Pills -->
                <div class="period-pills">
                    <button type="button" class="pill-choice" :class="{ active: period === 'week' }" @click="period = 'week'">Esta semana</button>
                    <button type="button" class="pill-choice" :class="{ active: period === 'prev_week' }" @click="period = 'prev_week'">Sem. anterior</button>
                    <button type="button" class="pill-choice" :class="{ active: period === 'month' }" @click="period = 'month'">Por mes</button>
                    <button type="button" class="pill-choice" :class="{ active: period === 'year' }" @click="period = 'year'">Por año</button>
                    <button type="button" class="pill-choice" :class="{ active: period === 'custom' }" @click="period = 'custom'">Fechas</button>
                    <button type="button" class="pill-choice" :class="{ active: period === 'all' }" @click="period = 'all'">Todo</button>
                </div>

                <div v-if="period === 'month'" class="inline-filter-row">
                    <label class="field-block">
                        <span>Mes</span>
                        <input v-model="selectedMonth" type="month" />
                    </label>
                </div>
                <div v-else-if="period === 'year'" class="inline-filter-row">
                    <label class="field-block">
                        <span>Año</span>
                        <select v-model.number="selectedYear">
                            <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
                        </select>
                    </label>
                </div>
                <div v-else-if="period === 'custom'" class="inline-filter-row two-cols">
                    <label class="field-block">
                        <span>Desde</span>
                        <input v-model="customFrom" type="date" />
                    </label>
                    <label class="field-block">
                        <span>Hasta</span>
                        <input v-model="customTo" type="date" />
                    </label>
                </div>

                <div v-if="mode === 'baskets'" class="inline-filter-row">
                    <div class="sub-filter-pills">
                        <button type="button" class="mini-pill" :class="{ active: basketFilter === 'all' }" @click="basketFilter = 'all'">Todos</button>
                        <button type="button" class="mini-pill" :class="{ active: basketFilter === 'paid' }" @click="basketFilter = 'paid'">Solo pagados</button>
                        <button type="button" class="mini-pill" :class="{ active: basketFilter === 'pending' }" @click="basketFilter = 'pending'">Con saldo</button>
                    </div>
                </div>
                <div v-else class="inline-filter-row">
                    <label class="field-block">
                        <span>Cantidad de Top Compradores</span>
                        <select v-model.number="topLimit">
                            <option :value="5">Top 5 clientes</option>
                            <option :value="10">Top 10 clientes</option>
                            <option :value="15">Top 15 clientes</option>
                            <option :value="20">Top 20 clientes</option>
                            <option :value="50">Top 50 clientes</option>
                        </select>
                    </label>
                </div>

                <div class="list-toolbar">
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Buscar cliente o # apartado..."
                        class="list-search"
                    />
                    <button type="button" class="text-button" @click="toggleAll">
                        {{ allSelected ? 'Desmarcar' : 'Marcar todos' }} ({{ filteredList.length }})
                    </button>
                </div>

                <label class="exclude-toggle">
                    <input v-model="excludePreviousWinners" type="checkbox" />
                    <span>Excluir automáticamente al ganador para el siguiente premio</span>
                </label>

                <div v-if="loading" class="empty-box">Cargando participantes…</div>
                <div v-else-if="filteredList.length === 0" class="empty-box">
                    No hay {{ mode === 'baskets' ? 'apartados' : 'clientes compradores' }} en este período. Prueba cambiando a <strong>Por mes</strong>, <strong>Por año</strong> o <strong>Todo</strong>.
                </div>
                <ul v-else class="participant-list">
                    <li
                        v-for="(item, idx) in filteredList"
                        :key="item.key"
                        class="participant-row"
                        :class="{
                            checked: selectedKeys.includes(item.key),
                            excluded: excludePreviousWinners && excludedWinnerKeys.includes(item.key),
                        }"
                        @click="toggleParticipant(item.key)"
                    >
                        <input
                            type="checkbox"
                            :checked="selectedKeys.includes(item.key)"
                            @click.stop="toggleParticipant(item.key)"
                        />
                        <span
                            class="color-dot"
                            :style="{ backgroundColor: PALETTE[idx % PALETTE.length][0] }"
                        ></span>
                        <div class="participant-info">
                            <strong class="participant-name">
                                <span v-if="item.rank" class="rank-chip">
                                    {{ item.rank === 1 ? '🥇' : item.rank === 2 ? '🥈' : item.rank === 3 ? '🥉' : `#${item.rank}` }}
                                </span>
                                {{ item.label }}
                            </strong>
                            <span class="participant-meta">
                                <template v-if="item.type === 'basket'">
                                    <span class="status-tag" :class="item.is_paid ? 'paid' : 'pending'">
                                        {{ item.is_paid ? 'Pagado' : 'Pendiente' }}
                                    </span>
                                </template>
                                <template v-else>
                                    {{ item.orders_count }} compra{{ item.orders_count === 1 ? '' : 's' }}
                                </template>
                                <span v-if="excludePreviousWinners && excludedWinnerKeys.includes(item.key)" class="won-tag">
                                    Ya ganó
                                </span>
                            </span>
                        </div>
                        <span class="participant-amount">{{ formatMoney(item.amount, item.currency) }}</span>
                    </li>
                </ul>

                <div class="config-footer-cta">
                    <button type="button" class="button primary full" @click="activeTab = 'wheel'">
                        🎡 Listo · Ir a la Ruleta ({{ activeParticipants.length }}) →
                    </button>
                </div>
            </section>
        </div>

        <!-- Winner Celebration Modal with Canvas Fireworks -->
        <div v-if="showWinnerModal && winner" class="winner-backdrop" role="dialog" aria-modal="true" aria-label="Ganador de la ruleta">
            <canvas ref="confettiCanvasRef" class="confetti-canvas" aria-hidden="true"></canvas>

            <div class="winner-modal">
                <div class="winner-medal-ring">
                    <span>{{ prizeCount > 1 ? PLACE_META[lastWonPlace].medal : '🏆' }}</span>
                </div>
                <span class="winner-eyebrow">
                    {{ prizeCount > 1 ? `¡GANADOR(A) DEL ${PLACE_META[lastWonPlace].label.toUpperCase()}!` : '¡TENEMOS GANADOR(A)!' }}
                </span>
                <h2 class="winner-title">{{ winner.label }}</h2>

                <div class="winner-prize-box">
                    <span class="winner-prize-label">PREMIO GANADO</span>
                    <strong class="winner-prize-value">🎁 {{ lastWonPrizeTitle }}</strong>
                    <p v-if="lastWonPrizeDescription.trim()" class="winner-prize-note">{{ lastWonPrizeDescription }}</p>
                </div>

                <div class="winner-stats">
                    <div class="winner-stat-item">
                        <span>{{ winner.type === 'basket' ? 'Monto del apartado' : 'Total comprado' }}</span>
                        <strong class="tabular-money">{{ formatMoney(winner.amount, winner.currency) }}</strong>
                    </div>
                    <div v-if="winner.type === 'customer'" class="winner-stat-item">
                        <span>Compras en período</span>
                        <strong>{{ winner.orders_count }}</strong>
                    </div>
                    <div v-if="winner.phone" class="winner-stat-item">
                        <span>Teléfono</span>
                        <strong>{{ winner.phone }}</strong>
                    </div>
                </div>

                <div v-if="lastAssignedBasketMsg" class="assigned-basket-banner">
                    ✅ {{ lastAssignedBasketMsg }}
                </div>

                <div v-if="nextPendingSlot" class="next-prize-hint">
                    Siguiente en juego: <strong>{{ PLACE_META[nextPendingSlot.place].medal }} {{ PLACE_META[nextPendingSlot.place].label }} — {{ formatSlotTitle(nextPendingSlot) }}</strong>
                </div>

                <div class="winner-actions">
                    <button type="button" class="button secondary full" @click="copyWinnerText">
                        {{ copiedWinner ? '✓ Texto copiado' : '📋 Copiar anuncio del ganador' }}
                    </button>
                    <button
                        v-if="nextPendingSlot"
                        type="button"
                        class="button primary full"
                        @click="showWinnerModal = false"
                    >
                        Continuar al {{ PLACE_META[nextPendingSlot.place].label }} →
                    </button>
                    <button
                        v-else
                        type="button"
                        class="button primary full"
                        @click="showWinnerModal = false"
                    >
                        Ver resumen del podio
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.roulette-root {
    display: grid;
    gap: 16px;
    max-inline-size: 100%;
    overflow-x: hidden;
}

.roulette-root.live-mode {
    position: fixed;
    inset: 0;
    z-index: 60;
    background: radial-gradient(circle at 50% 15%, #2b1866 0%, #120b2e 55%, #090517 100%);
    padding: 16px;
    overflow-y: auto;
    align-content: start;
}

.roulette-root.live-mode .panel {
    background: rgba(255, 255, 255, 0.06);
    border-color: rgba(255, 255, 255, 0.14);
    color: #fff;
}

.roulette-root.live-mode .prize-showcase {
    background: linear-gradient(135deg, rgba(124, 58, 237, 0.36), rgba(236, 72, 153, 0.3));
    border-color: rgba(255, 255, 255, 0.22);
}

.roulette-root.live-mode .prize-headline,
.roulette-root.live-mode .prize-kicker,
.roulette-root.live-mode .prize-meta,
.roulette-root.live-mode .prize-sub,
.roulette-root.live-mode .live-ticker,
.roulette-root.live-mode .podium-step {
    color: #ffffff;
}

.roulette-root.live-mode .podium-step {
    background: rgba(255, 255, 255, 0.08);
    border-color: rgba(255, 255, 255, 0.18);
}

.roulette-root.live-mode .live-ticker {
    background: rgba(255, 255, 255, 0.1);
    border-color: rgba(255, 255, 255, 0.22);
}

.roulette-topbar {
    display: grid;
    gap: 10px;
    padding: 12px 16px;
}

.roulette-topbar-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.view-tabs,
.roulette-mode-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.view-tab,
.mode-tab {
    border: 1px solid #e2dcf5;
    background: #fff;
    color: #241d42;
    padding: 9px 15px;
    border-radius: 999px;
    font-weight: 700;
    font-size: 0.9rem;
    cursor: pointer;
    transition: all 0.18s ease;
}

.view-tab.active,
.mode-tab.active {
    background: linear-gradient(135deg, #6c3bf4, #9333ea);
    color: #fff;
    border-color: transparent;
    box-shadow: 0 6px 18px rgba(108, 59, 244, 0.26);
}

.roulette-quick-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.compact-btn {
    padding: 8px 12px;
    font-size: 0.85rem;
}

/* ==================== WHEEL STAGE (CLEAN & CENTERED) ==================== */
.wheel-stage {
    display: grid;
    gap: 16px;
    justify-items: center;
    padding: 20px 16px 24px;
}

.podium-stepper {
    inline-size: min(760px, 100%);
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 10px;
}

.podium-step {
    text-align: left;
    border: 1.5px solid #e5dff7;
    background: #fbfaff;
    border-radius: 14px;
    padding: 10px 12px;
    display: grid;
    gap: 4px;
    cursor: pointer;
    transition: all 0.2s ease;
}

.podium-step.active {
    border-color: #7c3aed;
    background: linear-gradient(135deg, #f3eeff, #fdf2f8);
    box-shadow: 0 6px 18px rgba(124, 58, 237, 0.16);
    transform: translateY(-1px);
}

.podium-step.won {
    border-color: #86efac;
    background: #f0fdf4;
    cursor: default;
}

.podium-step-head {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.85rem;
}

.podium-medal {
    font-size: 1.05rem;
}

.step-state {
    margin-inline-start: auto;
    font-size: 0.7rem;
    font-weight: 800;
    padding: 2px 7px;
    border-radius: 999px;
}

.step-state.active {
    background: #7c3aed;
    color: #fff;
}

.step-state.won {
    background: #16a34a;
    color: #fff;
}

.step-state.pending {
    background: #ede9fe;
    color: #5b21b6;
}

.podium-prize-name {
    font-size: 0.82rem;
    font-weight: 600;
    color: #4b436b;
}

.roulette-root.live-mode .podium-prize-name {
    color: #e9e4ff;
}

.podium-winner-chip {
    font-size: 0.78rem;
    font-weight: 700;
    color: #15803d;
}

.prize-showcase {
    inline-size: min(760px, 100%);
    text-align: center;
    padding: 14px 18px;
    border-radius: 16px;
    background: linear-gradient(135deg, #f5f1ff 0%, #fdf2f8 100%);
    border: 1px solid #e4d8ff;
    display: grid;
    gap: 4px;
}

.prize-showcase.completed-banner {
    background: linear-gradient(135deg, #ecfdf5 0%, #fef9c3 100%);
    border-color: #bbf7d0;
}

.completed-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
    margin-top: 6px;
}

.prize-kicker {
    font-size: 0.74rem;
    letter-spacing: 0.1em;
    font-weight: 800;
    color: #6c3bf4;
}

.prize-headline {
    font-size: clamp(1.15rem, 2.4vw, 1.55rem);
    color: #1f1937;
    line-height: 1.25;
}

.prize-sub {
    font-size: 0.88rem;
    color: #5b537a;
}

.prize-meta {
    font-size: 0.82rem;
    color: #6d648a;
}

.live-ticker {
    inline-size: min(460px, 100%);
    text-align: center;
    padding: 8px 14px;
    border-radius: 999px;
    background: #f6f4ff;
    border: 1px solid #e4ddfa;
    font-size: 0.92rem;
    font-weight: 700;
    color: #2c2350;
    min-block-size: 38px;
    display: grid;
    place-items: center;
    transition: all 0.2s ease;
}

.live-ticker.spinning {
    background: linear-gradient(90deg, #ede9fe, #fce7f3, #ede9fe);
    border-color: #c4b5fd;
    color: #4c1d95;
    box-shadow: 0 4px 14px rgba(124, 58, 237, 0.18);
}

.ticker-idle {
    font-weight: 500;
    font-size: 0.85rem;
    opacity: 0.8;
}

.wheel-wrapper {
    position: relative;
    inline-size: min(470px, 100%);
    aspect-ratio: 1 / 1;
    display: grid;
    place-items: center;
}

.roulette-root.live-mode .wheel-wrapper {
    inline-size: min(540px, 86vw);
}

.wheel-glow {
    position: absolute;
    inset: -14px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(124, 58, 237, 0.25) 0%, rgba(236, 72, 153, 0.14) 55%, transparent 72%);
    filter: blur(12px);
    opacity: 0.65;
    transition: opacity 0.3s ease, transform 0.3s ease;
    pointer-events: none;
}

.wheel-wrapper.is-spinning .wheel-glow {
    opacity: 1;
    transform: scale(1.04);
}

.wheel-pointer {
    position: absolute;
    top: -12px;
    left: 50%;
    transform: translateX(-50%) rotate(0deg);
    transform-origin: 50% 8px;
    z-index: 5;
    filter: drop-shadow(0 5px 8px rgba(15, 10, 40, 0.45));
    pointer-events: none;
    transition: transform 0.06s ease-out;
}

.wheel-pointer.kick {
    transform: translateX(-50%) rotate(-18deg);
}

.wheel-canvas {
    position: relative;
    z-index: 2;
    inline-size: 100%;
    block-size: 100%;
    display: block;
    border-radius: 50%;
    filter: drop-shadow(0 14px 28px rgba(31, 25, 55, 0.22));
}

.wheel-hub-btn {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    z-index: 4;
    margin: 0;
    padding: 0;
    display: grid;
    place-items: center;
    inline-size: 80px;
    block-size: 80px;
    border-radius: 50%;
    border: 4px solid #ffffff;
    background: linear-gradient(135deg, #6c3bf4, #ec4899);
    color: #ffffff;
    font-weight: 800;
    font-size: 0.88rem;
    letter-spacing: 0.05em;
    line-height: 1;
    cursor: pointer;
    box-shadow: 0 8px 22px rgba(108, 59, 244, 0.5);
    transition: transform 0.15s ease;
}

.wheel-hub-btn.pulse {
    animation: hubPulse 2.2s ease-in-out infinite;
}

@keyframes hubPulse {
    0%, 100% {
        box-shadow: 0 8px 22px rgba(108, 59, 244, 0.5), 0 0 0 0 rgba(236, 72, 153, 0.45);
    }
    50% {
        box-shadow: 0 8px 26px rgba(108, 59, 244, 0.65), 0 0 0 12px rgba(236, 72, 153, 0);
    }
}

.wheel-hub-btn:hover:not(:disabled) {
    transform: translate(-50%, -50%) scale(1.07);
}

.wheel-hub-btn:disabled {
    opacity: 0.58;
    cursor: not-allowed;
    animation: none;
}

.wheel-cta-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px;
    inline-size: 100%;
}

.spin-main-btn {
    min-inline-size: 240px;
    padding: 12px 26px;
    font-size: 1rem;
    font-weight: 700;
}

/* ==================== CONFIG TAB ==================== */
.config-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
    align-items: start;
}

.config-card {
    display: grid;
    gap: 14px;
    padding: 16px;
    min-inline-size: 0;
}

.config-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.config-head h2 {
    margin: 0;
    font-size: 1.02rem;
}

.prize-count-bar {
    display: grid;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 12px;
    background: #f7f5ff;
    border: 1px solid #e7e1fa;
}

.field-label-inline {
    font-size: 0.84rem;
    font-weight: 700;
    color: #3a325c;
}

.slots-stack {
    display: grid;
    gap: 12px;
}

.prize-slot-card {
    border: 1px solid #e6e0f8;
    border-radius: 14px;
    padding: 12px;
    display: grid;
    gap: 10px;
    background: #fcfbff;
}

.prize-slot-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.slot-preview-pill {
    font-size: 0.78rem;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 999px;
    background: #ede9fe;
    color: #5b21b6;
}

.prize-type-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 6px;
}

.period-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.pill-choice {
    border: 1px solid #e2dcf5;
    background: #fff;
    color: #2f284b;
    padding: 7px 9px;
    border-radius: 10px;
    font-size: 0.8rem;
    font-weight: 600;
    cursor: pointer;
    text-align: center;
    transition: all 0.15s ease;
}

.pill-choice.active {
    background: #6c3bf4;
    border-color: #6c3bf4;
    color: #fff;
}

.prize-fields,
.inline-filter-row {
    display: grid;
    gap: 10px;
}

.inline-filter-row.two-cols {
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.field-block {
    display: grid;
    gap: 4px;
    font-size: 0.82rem;
    font-weight: 600;
    color: #463e66;
}

.field-block input,
.field-block select {
    inline-size: 100%;
    min-inline-size: 0;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid #dcd6f2;
    background: #fff;
    font-size: 0.88rem;
}

.sub-filter-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.mini-pill {
    border: 1px solid #e2dcf5;
    background: #fff;
    color: #463e66;
    padding: 5px 10px;
    border-radius: 999px;
    font-size: 0.8rem;
    font-weight: 600;
    cursor: pointer;
}

.mini-pill.active {
    background: #ede9fe;
    border-color: #6c3bf4;
    color: #5b21b6;
}

.list-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.list-search {
    flex: 1 1 160px;
    min-inline-size: 0;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid #dcd6f2;
    font-size: 0.88rem;
}

.exclude-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.83rem;
    color: #534b74;
    cursor: pointer;
}

.empty-box {
    padding: 18px 12px;
    text-align: center;
    border-radius: 12px;
    background: #f8f7fc;
    color: #645c82;
    font-size: 0.88rem;
}

.participant-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 6px;
    max-block-size: 360px;
    overflow-y: auto;
}

.participant-row {
    display: grid;
    grid-template-columns: auto auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid #ebe7f7;
    background: #fff;
    cursor: pointer;
}

.participant-row.checked {
    border-color: #c8b6ff;
    background: #faf8ff;
}

.participant-row.excluded {
    opacity: 0.52;
}

.color-dot {
    inline-size: 10px;
    block-size: 10px;
    border-radius: 50%;
    flex-shrink: 0;
}

.participant-info {
    display: grid;
    gap: 2px;
    min-inline-size: 0;
}

.participant-name {
    font-size: 0.88rem;
    color: #1f1937;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.rank-chip {
    margin-inline-end: 4px;
    font-weight: 700;
}

.participant-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    font-size: 0.76rem;
    color: #6d648a;
}

.status-tag {
    padding: 1px 6px;
    border-radius: 999px;
    font-weight: 600;
    font-size: 0.72rem;
}

.status-tag.paid {
    background: #dcfce7;
    color: #166534;
}

.status-tag.pending {
    background: #fef3c7;
    color: #92400e;
}

.won-tag {
    padding: 1px 6px;
    border-radius: 999px;
    background: #fce7f3;
    color: #9d174d;
    font-weight: 700;
    font-size: 0.72rem;
}

.participant-amount {
    font-size: 0.86rem;
    font-weight: 700;
    color: #2f284b;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.config-footer-cta {
    margin-top: 4px;
}

/* ==================== HISTORY ==================== */
.history-panel {
    display: grid;
    gap: 12px;
    padding: 16px;
}

.draws-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    gap: 10px;
}

.draw-card {
    border: 1px solid #ebe7f7;
    border-radius: 12px;
    padding: 12px;
    display: grid;
    gap: 6px;
    background: #fcfbff;
}

.draw-card-top {
    display: flex;
    align-items: start;
    justify-content: space-between;
    gap: 8px;
}

.draw-prize-badge {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 999px;
    background: #ede9fe;
    color: #5b21b6;
    font-size: 0.78rem;
    font-weight: 700;
}

.icon-delete-btn {
    border: none;
    background: transparent;
    color: #8a82a6;
    font-size: 1.15rem;
    line-height: 1;
    cursor: pointer;
    padding: 2px 6px;
    border-radius: 6px;
}

.icon-delete-btn:hover {
    background: #fee2e2;
    color: #b91c1c;
}

.draw-winner-name {
    font-size: 0.96rem;
    color: #1f1937;
}

.draw-meta-row,
.draw-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.draw-amount {
    font-weight: 700;
    font-size: 0.88rem;
    color: #15803d;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

/* ==================== WINNER MODAL + FIREWORKS ==================== */
.winner-backdrop {
    position: fixed;
    inset: 0;
    z-index: 90;
    background: rgba(15, 10, 35, 0.78);
    backdrop-filter: blur(5px);
    display: grid;
    place-items: center;
    padding: 16px;
    overflow-y: auto;
}

.confetti-canvas {
    position: fixed;
    inset: 0;
    inline-size: 100vw;
    block-size: 100vh;
    pointer-events: none;
    z-index: 1;
}

.winner-modal {
    position: relative;
    z-index: 2;
    inline-size: min(450px, 100%);
    max-block-size: calc(100dvh - 32px);
    overflow-y: auto;
    background: #ffffff;
    border-radius: 24px;
    padding: 26px 22px;
    text-align: center;
    display: grid;
    gap: 12px;
    box-shadow: 0 28px 70px rgba(15, 10, 40, 0.55), 0 0 0 2px rgba(253, 224, 71, 0.45);
    animation: popIn 0.34s cubic-bezier(0.22, 1, 0.36, 1);
}

@keyframes popIn {
    0% {
        transform: scale(0.78) translateY(20px);
        opacity: 0;
    }
    100% {
        transform: scale(1) translateY(0);
        opacity: 1;
    }
}

.winner-medal-ring {
    inline-size: 76px;
    block-size: 76px;
    margin-inline: auto;
    border-radius: 50%;
    background: linear-gradient(135deg, #fef08a, #f59e0b);
    display: grid;
    place-items: center;
    font-size: 2.6rem;
    box-shadow: 0 10px 26px rgba(245, 158, 11, 0.4);
    animation: medalBounce 0.7s ease-out;
}

@keyframes medalBounce {
    0% { transform: scale(0.4) rotate(-18deg); }
    60% { transform: scale(1.14) rotate(6deg); }
    100% { transform: scale(1) rotate(0deg); }
}

.winner-eyebrow {
    font-size: 0.76rem;
    font-weight: 800;
    letter-spacing: 0.12em;
    color: #6c3bf4;
}

.winner-title {
    margin: 0;
    font-size: 1.5rem;
    color: #1f1937;
    line-height: 1.2;
}

.winner-prize-box {
    background: linear-gradient(135deg, #f5f1ff, #fdf2f8);
    border: 1px solid #e4d8ff;
    border-radius: 14px;
    padding: 12px 14px;
    display: grid;
    gap: 4px;
}

.winner-prize-label {
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.08em;
    color: #7c3aed;
}

.winner-prize-value {
    font-size: 1.12rem;
    color: #1f1937;
}

.winner-prize-note {
    margin: 0;
    font-size: 0.84rem;
    color: #5b537a;
}

.winner-stats {
    display: grid;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 12px;
    background: #f8f7fc;
}

.winner-stat-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 0.88rem;
    color: #5b537a;
}

.winner-stat-item strong {
    color: #1f1937;
}

.tabular-money {
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.next-prize-hint {
    font-size: 0.82rem;
    padding: 8px 12px;
    border-radius: 10px;
    background: #f3eeff;
    color: #4c1d95;
}

.assigned-basket-banner {
    font-size: 0.84rem;
    font-weight: 700;
    padding: 10px 12px;
    border-radius: 12px;
    background: #dcfce7;
    border: 1px solid #86efac;
    color: #166534;
}

.catalog-prize-picker {
    display: grid;
    gap: 8px;
}

.catalog-search-input {
    inline-size: 100%;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid #dcd6f2;
    font-size: 0.86rem;
    background: #fff;
}

.catalog-filters-bar {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
    align-items: center;
}

.catalog-filter-select {
    inline-size: 100%;
    min-inline-size: 0;
    padding: 6px 8px;
    border-radius: 9px;
    border: 1px solid #dcd6f2;
    background: #fff;
    font-size: 0.78rem;
    color: #2f284b;
}

.catalog-stock-check {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.78rem;
    font-weight: 600;
    color: #463e66;
    cursor: pointer;
    padding: 4px 6px;
}

.selected-catalog-prize {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px;
    border-radius: 12px;
    border: 1.5px solid #c4b5fd;
    background: #f5f1ff;
}

.catalog-selected-info {
    flex: 1 1 auto;
    min-inline-size: 0;
    display: grid;
    gap: 2px;
}

.auto-attach-note {
    font-size: 0.75rem;
    font-weight: 700;
    color: #15803d;
}

.catalog-thumb {
    inline-size: 44px;
    block-size: 44px;
    border-radius: 8px;
    object-fit: cover;
    flex-shrink: 0;
    background: #ede9fe;
}

.catalog-thumb.sm {
    inline-size: 34px;
    block-size: 34px;
}

.catalog-thumb.placeholder {
    display: grid;
    place-items: center;
    font-size: 1.1rem;
}

.catalog-mini-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
}

.catalog-mini-card {
    border: 1px solid #e7e1fa;
    border-radius: 11px;
    background: #ffffff;
    padding: 0;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    text-align: left;
    cursor: pointer;
    transition: transform 0.14s ease, border-color 0.14s ease, box-shadow 0.14s ease;
}

.catalog-mini-card:hover {
    border-color: #7c3aed;
    transform: translateY(-2px);
    box-shadow: 0 6px 14px rgba(108, 59, 244, 0.14);
}

.catalog-mini-media {
    position: relative;
    inline-size: 100%;
    aspect-ratio: 1 / 1;
    background: #f4f1ff;
    display: grid;
    place-items: center;
    overflow: hidden;
}

.catalog-mini-img {
    inline-size: 100%;
    block-size: 100%;
    object-fit: cover;
    display: block;
}

.catalog-mini-placeholder {
    font-size: 1.5rem;
    opacity: 0.7;
}

.catalog-stock-pill {
    position: absolute;
    top: 5px;
    right: 5px;
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(24, 18, 48, 0.76);
    color: #fff;
    font-size: 0.68rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.catalog-mini-body {
    padding: 7px 7px 8px;
    display: grid;
    gap: 2px;
}

.catalog-mini-name {
    font-size: 0.76rem;
    line-height: 1.2;
    color: #1f1937;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.catalog-mini-var {
    font-size: 0.68rem;
    color: #6d648a;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.catalog-mini-price {
    font-size: 0.74rem;
    font-weight: 700;
    color: #6c3bf4;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
    margin-top: 2px;
}

.catalog-pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: 2px;
}

@media (max-width: 1180px) {
    .catalog-mini-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 520px) {
    .catalog-mini-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

.winner-actions {
    display: grid;
    gap: 8px;
    margin-top: 4px;
}

@media (max-width: 960px) {
    .config-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}

@media (max-width: 600px) {
    .prize-type-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .inline-filter-row.two-cols {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
