export interface BasketShipping {
    id: number | null;
    carrier: string | null;
    service: string | null;
    tracking_code: string | null;
    tracking_status: string | null;
    printed_at: string | null;
    purchased_at: string | null;
    source: 'manual' | 'carrier' | null;
    unverified: boolean;
    address_ready: boolean;
}

export interface BasketHistory extends BasketShipping {
    paid: boolean;
    paid_at: string | null;
    issued_at: string | null;
    sent: boolean;
    sent_at: string | null;
    tracker_public_url: string | null;
    label_url: string | null;
    events: {status: string; at: string}[];
}

export const trackingNames: Record<string, string> = {
    in_transit: 'En tránsito', out_for_delivery: 'En reparto', available_for_pickup: 'Disponible para recoger',
    delivered: 'Entregado', return_to_sender: 'Incidencia · devolución al remitente',
    failure: 'Incidencia de entrega', error: 'Incidencia de rastreo', cancelled: 'Incidencia · envío cancelado',
    exception: 'Incidencia de transporte',
};

export function shippingState(s: BasketShipping) {
    const status = trackingNames[s.tracking_status || ''];
    if (status) return status;
    if (s.source === 'manual') return 'Enviado · manual';
    if (s.unverified) return 'Despacho por verificar';
    if (!s.id) return s.address_ready ? 'Pendiente de etiqueta' : 'Esperando dirección';
    return s.printed_at ? 'Pendiente de despacho' : 'Pendiente de impresión';
}
