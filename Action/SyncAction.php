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
use Payum\Core\Request\Sync;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 * @author Oleksandr Nechyporuk <oleksandr@nechyporuk.name>
 */
class SyncAction implements ActionInterface, ApiAwareInterface, GatewayAwareInterface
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
        /** @var Sync $request */
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        // Стан запитується за orderId, тож синхронізуємо, щойно платіж міг існувати в банку.
        // Гейт саме по orderId, а не по token: коли відповідь paymentCreate до нас не дійшла
        // (обрив, гонка паралельних capture), платіж у банку є, а токена в details немає —
        // гейт по token мовчки пропускав би notify по такому платежу, і його оплата ніколи
        // не потрапила б у транзакцію.
        if (empty($details['orderId'])) {
            return;
        }

        $result = $this->api->paymentState((string) $details['orderId']);

        $details->replace($result);
    }

    public function supports($request)
    {
        return
            $request instanceof Sync
            && $request->getModel() instanceof \ArrayAccess;
    }
}
