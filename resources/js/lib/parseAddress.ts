export interface ParsedAddressBlock {
    name?: string;
    phone?: string;
    email?: string;
    line1?: string;
    line2?: string;
    city?: string;
    state?: string;
    postal_code?: string;
    country?: string;
    formatted?: string;
}

const US_STATES = new Set([
    'AL','AK','AZ','AR','CA','CO','CT','DE','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD',
    'MA','MI','MN','MS','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD',
    'TN','TX','UT','VT','VA','WA','WV','WI','WY','DC','PR','VI','GU','AS','MP',
]);

const CA_PROVINCES = new Set(['AB','BC','MB','NB','NL','NS','NT','NU','ON','PE','QC','SK','YT']);

const APT_REGEX = /\b(?:apt|apartment|unit|ste|suite|fl|floor|bldg|building|lot|lote|bsmt|basement|ph|room|rm|#)\s*[a-z0-9\-]+$/i;

export async function readClipboardText(promptLabel = 'Pega aquí la dirección o datos del cliente:'): Promise<string | null> {
    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.readText === 'function') {
        try {
            const text = await navigator.clipboard.readText();
            if (text && text.trim()) return text;
        } catch {
            // Permission denied or Safari/iPadOS gesture restriction — fall back to prompt below
        }
    }
    const manual = window.prompt(promptLabel);
    return manual && manual.trim() ? manual : null;
}

export function extractCleanPhone(raw: string, defaultCountry = '+1'): string {
    const text = raw.trim();
    if (!text) return '';

    // 1. Look for explicit international +... phone sequence first
    const intlMatch = text.match(/\+\d[\d\s().-]{7,18}\d/);
    if (intlMatch) {
        const digits = intlMatch[0].replace(/\D+/g, '');
        if (digits.length >= 8 && digits.length <= 15) {
            return `+${digits}`;
        }
    }

    // 2. Look for a phone-like sequence of 10-15 digits
    const seqMatches = text.matchAll(/(?:\(\d|\d)[\d\s().-]{8,18}\d/g);
    for (const m of seqMatches) {
        const digits = m[0].replace(/\D+/g, '');
        if (digits.length === 10 && defaultCountry) {
            return `${defaultCountry}${digits}`;
        }
        if (digits.length === 11 && digits.startsWith('1') && defaultCountry === '+1') {
            return `+${digits}`;
        }
        if (digits.length >= 10 && digits.length <= 15) {
            return `+${digits}`;
        }
    }

    // 3. Fallback: strip all non-digits if total length is a plausible phone number
    const allDigits = text.replace(/\D+/g, '');
    if (allDigits.length === 10 && defaultCountry) {
        return `${defaultCountry}${allDigits}`;
    }
    if (allDigits.length === 11 && allDigits.startsWith('1') && defaultCountry === '+1') {
        return `+${allDigits}`;
    }
    if (allDigits.length >= 7 && allDigits.length <= 15) {
        return text.startsWith('+') ? `+${allDigits}` : allDigits;
    }

    return text;
}

export async function pasteCleanPhone(defaultCountry = '+1'): Promise<string | null> {
    const raw = await readClipboardText('Pega aquí el número de teléfono:');
    if (!raw) return null;
    const cleaned = extractCleanPhone(raw, defaultCountry);
    return cleaned || null;
}

export async function copyTextToClipboard(text: string): Promise<boolean> {
    const value = text.trim();
    if (!value) return false;
    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        try {
            await navigator.clipboard.writeText(value);
            return true;
        } catch {
            // fallback below
        }
    }
    try {
        const textarea = document.createElement('textarea');
        textarea.value = value;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(textarea);
        return ok;
    } catch {
        return false;
    }
}

export function looksLikeFullAddress(raw: string): boolean {
    const text = raw.trim();
    if (!text) return false;
    if (text.includes('\n')) return true;
    if (/\b\d{5}(?:-\d{4})?\b/.test(text) && text.includes(',')) return true;
    if ((text.match(/,/g) || []).length >= 2) return true;
    return false;
}

export function parseAddressText(raw: string): ParsedAddressBlock {
    const out: ParsedAddressBlock = {};
    let text = raw.replace(/\r\n/g, '\n').replace(/\r/g, '\n').trim();
    if (!text) return out;

    // Extract email
    const emailMatch = text.match(/\b[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+\b/);
    if (emailMatch) {
        out.email = emailMatch[0].trim();
        text = text.replace(emailMatch[0], ' ');
    }

    // Keep phone matches on one line so a ZIP cannot become part of a phone.
    const phoneMatches = text.matchAll(/(?:\+\d|\(\d|\d)[\d \t().-]{8,}\d/g);
    for (const phoneMatch of phoneMatches) {
        const digits = phoneMatch[0].replace(/\D+/g, '');
        if (digits.length >= 10 && digits.length <= 15) {
            out.phone = phoneMatch[0].trim();
            text = text.replace(phoneMatch[0], ' ');
            break;
        }
    }

    // Split into clean lines / comma segments
    const rawLines = text
        .split('\n')
        .map(l => l.trim().replace(/^[,;\-•]+|[,;\-•]+$/g, '').trim())
        .filter(Boolean);

    // Try matching "City, ST 12345" or "City ST 12345-6789" or Canadian "City, AB T2X 0M3"
    const remainingLines: string[] = [];
    for (const line of rawLines) {
        // Strip trailing country tokens
        let cleanLine = line;
        const countryTail = cleanLine.match(/(?:,\s*|\s+)(US|USA|United States|Estados Unidos|PR|Puerto Rico|CA|Canada|DO|RD|Rep[uú]blica Dominicana)$/i);
        if (countryTail) {
            const c = countryTail[1].toUpperCase();
            if (c === 'USA' || c === 'UNITED STATES' || c === 'ESTADOS UNIDOS' || c === 'US') out.country = 'US';
            else if (c === 'PR' || c === 'PUERTO RICO') { out.country = 'US'; out.state = out.state || 'PR'; }
            else if (c === 'CA' || c === 'CANADA') out.country = 'CA';
            else if (c === 'DO' || c === 'RD' || c.startsWith('REP')) out.country = 'DO';
            cleanLine = cleanLine.slice(0, countryTail.index).trim().replace(/,+$/, '').trim();
        }

        if (!cleanLine) continue;

        // Match US City, ST ZIP (with or without comma before city, e.g. single-line "123 Main St, Bronx, NY 10457")
        const usCityStateZip = cleanLine.match(/^(.*?)(?:,\s*)?([A-Za-zÀ-ÿ.\s'-]{2,40})[,\s]+([A-Za-z]{2})\s+(\d{5}(?:-\d{4})?)$/);
        if (usCityStateZip && US_STATES.has(usCityStateZip[3].toUpperCase())) {
            const before = usCityStateZip[1].trim().replace(/,+$/, '').trim();
            out.city = usCityStateZip[2].trim();
            out.state = usCityStateZip[3].toUpperCase();
            out.postal_code = usCityStateZip[4].trim();
            out.country = out.country || 'US';
            if (before) remainingLines.push(before);
            continue;
        }

        // Match Canadian City, PR A1A 1A1
        const caCityProvZip = cleanLine.match(/^(.*?)(?:,\s*)?([A-Za-zÀ-ÿ.\s'-]{2,40})[,\s]+([A-Za-z]{2})\s+([A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d)$/);
        if (caCityProvZip && CA_PROVINCES.has(caCityProvZip[3].toUpperCase())) {
            const before = caCityProvZip[1].trim().replace(/,+$/, '').trim();
            out.city = caCityProvZip[2].trim();
            out.state = caCityProvZip[3].toUpperCase();
            out.postal_code = caCityProvZip[4].toUpperCase().trim();
            out.country = 'CA';
            if (before) remainingLines.push(before);
            continue;
        }

        remainingLines.push(cleanLine);
    }

    // Flatten comma-separated street parts if single line remained
    const parts: string[] = [];
    for (const rl of remainingLines) {
        const sub = rl.split(',').map(s => s.trim()).filter(Boolean);
        parts.push(...sub);
    }

    // Find the street before classifying text that precedes it as contact data.
    const isStreet = (part: string) => /^\d+\s+\S/.test(part) || /\b(?:po\s*box|p\.o\.\s*box|calle|ave|avenue|st|street|rd|road|dr|drive|blvd|ln|lane|ct|court|pl|place|way|ter|terrace|pkwy|hwy|cir|circle)\b/i.test(part);
    const streetIndex = parts.findIndex(isStreet);
    if (streetIndex > 0) {
        const contact = parts[streetIndex - 1];
        if (/^[\p{L}.'’-]+(?:[ \t]+[\p{L}.'’-]+){1,4}$/u.test(contact) && !/^(?:hola|hello|hi|buen[oa]s?)\b/i.test(contact)) {
            out.name = contact;
        }
    }

    // When no street pattern is recognized, retain the original free-form fallback.
    for (const part of parts.slice(Math.max(streetIndex, 0))) {
        const looksLikeApt = /^(?:apt|apartment|unit|ste|suite|fl|floor|bldg|lot|lote|bsmt|ph|#)\b/i.test(part);

        if (!out.line1 && isStreet(part)) {
            const aptInLine = part.match(APT_REGEX);
            if (aptInLine && aptInLine.index && aptInLine.index > 3) {
                out.line1 = part.slice(0, aptInLine.index).trim().replace(/,+$/, '');
                out.line2 = out.line2 || aptInLine[0].trim();
            } else {
                out.line1 = part;
            }
        } else if (looksLikeApt && !out.line2) {
            out.line2 = part;
        } else if (!out.name && !out.line1 && !/\d/.test(part) && part.length <= 60) {
            out.name = part;
        } else if (!out.line1) {
            out.line1 = part;
        } else if (!out.line2 && part.length <= 40) {
            out.line2 = part;
        } else if (!out.city && !/\d/.test(part)) {
            out.city = part;
        }
    }

    const stateZip = [out.state, out.postal_code].filter(Boolean).join(' ').trim();
    out.formatted = [out.line1, out.line2, out.city, stateZip, out.country]
        .filter((v): v is string => Boolean(v && v.trim()))
        .join(', ');

    return out;
}
