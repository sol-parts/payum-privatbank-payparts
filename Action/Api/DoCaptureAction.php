<?php

/*
 * This file is part of Sol.parts
 *
 * (c) SOLPARTS LLC (EDRPOU 46143031) <mail@sol.parts>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace SolParts\PayumPrivatbankPayparts\Action\Api;

use Payum\Core\Action\ActionInterface;
use Payum\Core\ApiAwareInterface;
use Payum\Core\ApiAwareTrait;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\GatewayAwareInterface;
use Payum\Core\GatewayAwareTrait;
use Payum\Core\Request\Sync;
use SolParts\PayumContracts\Request\Api\DoCapture;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * Фіналізація (confirm) захолдженого платежу за запитом DoCapture.
 *
 * Стандартний Payum `Capture` для LOCKED-платежу свідомо лише синхронізує стан
 * (див. PurchaseAction) — списання коштів запускається окремим запитом DoCapture,
 * який диспатчить хост-застосунок.
 *
 * @author Andrii Didenko <andrii@didenko.dev>
 */
class DoCaptureAction implements ActionInterface, ApiAwareInterface, GatewayAwareInterface
{
    use ApiAwareTrait;
    use GatewayAwareTrait;

    /** @var Api */
    protected $api;

    public function __construct()
    {
        $this->apiClass = Api::class;
    }

    public function execute($request): void
    {
        /** @var DoCapture $request */
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        $details->validateNotEmpty(['orderId']);

        $this->api->paymentConfirm($details);

        $this->gateway->execute(new Sync($details));
    }

    public function supports($request)
    {
        return
            $request instanceof DoCapture
            && $request->getModel() instanceof \ArrayAccess;
    }
}
