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

namespace SolParts\PayumPrivatbankPayparts\Action;

use Payum\Core\Action\ActionInterface;
use Payum\Core\ApiAwareInterface;
use Payum\Core\ApiAwareTrait;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\GatewayAwareInterface;
use Payum\Core\GatewayAwareTrait;
use Payum\Core\Request\Cancel;
use Payum\Core\Request\GetHumanStatus;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 */
class CancelAction implements ActionInterface, GatewayAwareInterface, ApiAwareInterface
{
    use ApiAwareTrait;
    use GatewayAwareTrait;

    /** @var Api */
    protected $api;

    public function __construct()
    {
        $this->apiClass = Api::class;
    }

    /**
     * @param Cancel $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        // Гейт по orderId, а не по token: cancel працює за storeId+orderId, а токена
        // checkout-у може легітимно не бути — відповідь paymentCreate загубилась,
        // і LOCKED-холд підхопив notify → Sync (той самий сценарій, що в SyncAction).
        if (empty($details['orderId'])) {
            return;
        }

        $result = $this->api->paymentCancel($details);

        $details->replace($result);

        $this->gateway->execute(new GetHumanStatus($details));
    }

    public function supports($request)
    {
        return
            $request instanceof Cancel
            && $request->getModel() instanceof \ArrayAccess;
    }
}
