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
use Payum\Core\Request\Refund;
use Payum\Core\Request\Sync;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 */
class RefundAction implements ActionInterface, GatewayAwareInterface, ApiAwareInterface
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
     * @param Refund $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        // Гейт по orderId, а не по token: decline працює за orderId+amount, а токена
        // checkout-у може легітимно не бути — відповідь paymentCreate загубилась,
        // і оплату підхопив notify → Sync (той самий сценарій, що в SyncAction).
        if (empty($details['orderId'])) {
            return;
        }

        // Ідемпотентність за сумою повернень, а не за наявністю ключа `refunds`:
        // банк віддає його у відповіді стану (showRefund) і без повних повернень,
        // а часткове повернення з кабінету банку не дорівнює повному.
        $refunded = 0.0;
        foreach ((array) ($details['refunds'] ?? []) as $refund) {
            $refunded += (float) ($refund['Amount'] ?? 0);
        }
        if ($refunded > 0 && $refunded >= (float) ($details['amount'] ?? 0)) {
            return;
        }

        $result = $this->api->paymentDecline($details);

        $details->replace($result);

        $this->gateway->execute(new Sync($details));
    }

    public function supports($request)
    {
        return
            $request instanceof Refund
            && $request->getModel() instanceof \ArrayAccess;
    }
}
