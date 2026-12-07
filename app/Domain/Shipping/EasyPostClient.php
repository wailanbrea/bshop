<?php

namespace App\Domain\Shipping;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class EasyPostClient
{
    private const BASE_URL = 'https://api.easypost.com/v2';

    private function client(string $apiKey): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withBasicAuth($apiKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout(25);
    }

    private function unwrap(Response $response, string $fallbackMessage): array
    {
        $json = $response->json();
        if ($response->successful()) {
            return is_array($json) ? $json : [];
        }

        $message = $json['error']['message'] ?? null;
        if (! is_string($message) || trim($message) === '') {
            $message = $fallbackMessage.' (HTTP '.$response->status().')';
        }

        $code = $json['error']['code'] ?? null;
        throw new EasyPostRejected($message, $response->status(), is_string($code) ? $code : null);
    }

    public function testConnection(string $apiKey): array
    {
        $response = $this->client($apiKey)->get('/shipments', ['page_size' => 1]);
        $data = $this->unwrap($response, 'No se pudo autenticar con EasyPost');

        return [
            'ok' => true,
            'shipments_sample' => count($data['shipments'] ?? []),
        ];
    }

    public function verifyAddress(string $apiKey, array $address): array
    {
        $payload = [
            'address' => array_filter([
                'name' => $address['name'] ?? null,
                'company' => $address['company'] ?? null,
                'street1' => $address['street1'] ?? ($address['line1'] ?? null),
                'street2' => $address['street2'] ?? ($address['line2'] ?? null),
                'city' => $address['city'] ?? null,
                'state' => $address['state'] ?? null,
                'zip' => $address['zip'] ?? ($address['postal_code'] ?? null),
                'country' => $address['country'] ?? 'US',
                'phone' => $address['phone'] ?? null,
                'email' => $address['email'] ?? null,
            ], fn ($v) => $v !== null && trim((string) $v) !== ''),
            'verify' => ['delivery'],
        ];

        $response = $this->client($apiKey)->post('/addresses', $payload);

        return $this->unwrap($response, 'No se pudo verificar la dirección en EasyPost');
    }

    public function createShipment(string $apiKey, array $fromAddress, array $toAddress, array $parcel, array $options = []): array
    {
        $payload = [
            'shipment' => [
                'from_address' => array_filter([
                    'name' => $fromAddress['name'] ?? null,
                    'company' => $fromAddress['company'] ?? null,
                    'street1' => $fromAddress['street1'] ?? ($fromAddress['line1'] ?? null),
                    'street2' => $fromAddress['street2'] ?? ($fromAddress['line2'] ?? null),
                    'city' => $fromAddress['city'] ?? null,
                    'state' => $fromAddress['state'] ?? null,
                    'zip' => $fromAddress['zip'] ?? ($fromAddress['postal_code'] ?? null),
                    'country' => $fromAddress['country'] ?? 'US',
                    'phone' => $fromAddress['phone'] ?? null,
                    'email' => $fromAddress['email'] ?? null,
                ], fn ($v) => $v !== null && trim((string) $v) !== ''),
                'to_address' => array_filter([
                    'name' => $toAddress['name'] ?? null,
                    'company' => $toAddress['company'] ?? null,
                    'street1' => $toAddress['street1'] ?? ($toAddress['line1'] ?? null),
                    'street2' => $toAddress['street2'] ?? ($toAddress['line2'] ?? null),
                    'city' => $toAddress['city'] ?? null,
                    'state' => $toAddress['state'] ?? null,
                    'zip' => $toAddress['zip'] ?? ($toAddress['postal_code'] ?? null),
                    'country' => $toAddress['country'] ?? 'US',
                    'phone' => $toAddress['phone'] ?? null,
                    'email' => $toAddress['email'] ?? null,
                ], fn ($v) => $v !== null && trim((string) $v) !== ''),
                'parcel' => array_filter([
                    'length' => isset($parcel['length']) && $parcel['length'] !== '' ? (float) $parcel['length'] : null,
                    'width' => isset($parcel['width']) && $parcel['width'] !== '' ? (float) $parcel['width'] : null,
                    'height' => isset($parcel['height']) && $parcel['height'] !== '' ? (float) $parcel['height'] : null,
                    'weight' => isset($parcel['weight']) ? (float) $parcel['weight'] : null,
                ], fn ($v) => $v !== null && $v > 0),
                'options' => array_filter([
                    'label_format' => $options['label_format'] ?? 'PDF',
                    'label_size' => $options['label_size'] ?? '4x6',
                ], fn ($v) => $v !== null && $v !== ''),
            ],
        ];

        $response = $this->client($apiKey)->post('/shipments', $payload);

        return $this->unwrap($response, 'No se pudieron cotizar tarifas en EasyPost');
    }

    public function buyShipment(string $apiKey, string $shipmentId, string $rateId, string $labelFormat = 'PDF'): array
    {
        $response = $this->client($apiKey)->post('/shipments/'.rawurlencode($shipmentId).'/buy', [
            'rate' => ['id' => $rateId],
        ]);
        $bought = $this->unwrap($response, 'No se pudo comprar la etiqueta en EasyPost');

        $format = strtoupper($labelFormat);
        $labelUrl = $bought['postage_label']['label_pdf_url']
            ?? $bought['postage_label']['label_zpl_url']
            ?? $bought['postage_label']['label_url']
            ?? null;

        if ($format === 'PDF' && empty($bought['postage_label']['label_pdf_url'])) {
            $converted = $this->client($apiKey)->get('/shipments/'.rawurlencode($shipmentId).'/label', ['file_format' => 'PDF']);
            if ($converted->successful()) {
                $bought = $converted->json() ?: $bought;
            }
        } elseif ($format === 'ZPL' && empty($bought['postage_label']['label_zpl_url'])) {
            $converted = $this->client($apiKey)->get('/shipments/'.rawurlencode($shipmentId).'/label', ['file_format' => 'ZPL']);
            if ($converted->successful()) {
                $bought = $converted->json() ?: $bought;
            }
        } elseif ($labelUrl === null) {
            $bought['postage_label'] = $bought['postage_label'] ?? [];
        }

        return $bought;
    }

    public function getShipment(string $apiKey, string $shipmentId): array
    {
        return $this->unwrap($this->client($apiKey)->get('/shipments/'.rawurlencode($shipmentId)), 'No se pudo consultar la etiqueta en EasyPost');
    }

    public function refundShipment(string $apiKey, string $shipmentId): array
    {
        $response = $this->client($apiKey)->post('/shipments/'.rawurlencode($shipmentId).'/refund');

        return $this->unwrap($response, 'No se pudo solicitar el reembolso en EasyPost');
    }

    public function getTracker(string $apiKey, string $trackerId): array
    {
        $response = $this->client($apiKey)->get('/trackers/'.rawurlencode($trackerId));

        return $this->unwrap($response, 'No se pudo consultar el rastreo en EasyPost');
    }

    public function getLabelPngUrl(string $apiKey, string $shipmentId): ?string
    {
        $response = $this->client($apiKey)->get('/shipments/'.rawurlencode($shipmentId).'/label', ['file_format' => 'PNG']);
        if (! $response->successful()) {
            return null;
        }
        $json = $response->json();

        return $json['postage_label']['label_url'] ?? null;
    }

    public function createBatch(string $apiKey, array $easypostShipmentIds): array
    {
        $shipments = array_map(fn (string $id) => ['id' => $id], array_values($easypostShipmentIds));
        $response = $this->client($apiKey)->post('/batches', [
            'batch' => ['shipments' => $shipments],
        ]);

        return $this->unwrap($response, 'No se pudo agrupar el lote de etiquetas en EasyPost');
    }

    public function createPickup(string $apiKey, array $pickupPayload): array
    {
        $response = $this->client($apiKey)->post('/pickups', [
            'pickup' => $pickupPayload,
        ]);

        return $this->unwrap($response, 'No se pudo cotizar la recogida (Pickup) en EasyPost');
    }

    public function buyPickup(string $apiKey, string $pickupId, string $carrier, string $service): array
    {
        $response = $this->client($apiKey)->post('/pickups/'.rawurlencode($pickupId).'/buy', [
            'carrier' => $carrier,
            'service' => $service,
        ]);

        return $this->unwrap($response, 'No se pudo confirmar la recogida (Pickup) en EasyPost');
    }

    public function cancelPickup(string $apiKey, string $pickupId): array
    {
        $response = $this->client($apiKey)->post('/pickups/'.rawurlencode($pickupId).'/cancel');

        return $this->unwrap($response, 'No se pudo cancelar la recogida (Pickup) en EasyPost');
    }

    /**
     * Create a USPS SCAN Form (Manifest) for 1+ purchased shipments.
     * EasyPost automatically creates the underlying Batch and returns form_url.
     */
    public function createScanForm(string $apiKey, array $easypostShipmentIds): array
    {
        $shipments = array_map(fn (string $id) => ['id' => $id], array_values($easypostShipmentIds));
        $response = $this->client($apiKey)->post('/scan_forms', [
            'shipments' => $shipments,
        ]);

        return $this->unwrap($response, 'No se pudo generar el SCAN Form (Lote) en EasyPost');
    }

    public function getScanForm(string $apiKey, string $scanFormId): array
    {
        $response = $this->client($apiKey)->get('/scan_forms/'.rawurlencode($scanFormId));

        return $this->unwrap($response, 'No se pudo consultar el estado del SCAN Form en EasyPost');
    }
}
