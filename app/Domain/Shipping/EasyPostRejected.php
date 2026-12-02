<?php

namespace App\Domain\Shipping;

use RuntimeException;

final class EasyPostRejected extends RuntimeException
{
    public function __construct(string $message, int $status, public readonly ?string $providerCode)
    {
        parent::__construct($message, $status);
    }

    public function confirmsNoPurchase(): bool
    {
        return in_array($this->getCode(), [400, 401, 402, 403, 422], true)
            && $this->providerCode !== null
            && ! in_array($this->providerCode, ['SHIPMENT.POSTAGE.EXISTS', 'SHIPMENT.POSTAGE.NO_RESPONSE', 'SHIPMENT.POSTAGE.FAILURE', 'INTERNAL_SERVER_ERROR'], true)
            && ($this->providerCode !== 'SHIPMENT.PURCHASE.FAILURE' || str_contains(strtolower($this->getMessage()), 'daily postage limit'));
    }
}
