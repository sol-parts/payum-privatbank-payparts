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
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\GetHttpRequest;
use Payum\Core\Request\Sync;
use Payum\Core\Security\GenericTokenFactoryAwareInterface;
use Payum\Core\Security\GenericTokenFactoryAwareTrait;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 * @author Oleksandr Nechyporuk <oleksandr@nechyporuk.name>
 */
abstract class PurchaseAction implements ActionInterface, ApiAwareInterface, GatewayAwareInterface, GenericTokenFactoryAwareInterface
{
    use ApiAwareTrait;
    use GatewayAwareTrait;
    use GenericTokenFactoryAwareTrait;

    /**
     * Ендпоінт створення платежу для цієї дії; Authorize-нащадок перевизначає на `hold`.
     * У details пишеться примусово, без `??=`: залишок `hold` від попередньої спроби
     * не повинен перетворювати повторний Capture на новий холд.
     */
    protected const PAYMENT_ACTION = Api::PAYMENT_ACTION_CREATE;

    /** @var Api */
    protected $api;

    public function __construct()
    {
        $this->apiClass = Api::class;
    }

    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        // Перехідна сумісність: платежі, створені до переїзду redirectUrl на `done`-токен,
        // несуть return-URL на capture-токен із `back=1`. Оновити його через API ПриватБанку не
        // можна (redirectUrl зашитий у платіж при paymentCreate). Нові сюди не заходять — вони
        // повертаються прямо на `done`.
        $this->gateway->execute($getHttpRequest = new GetHttpRequest());
        if (isset($getHttpRequest->query['back'])) {
            $this->gateway->execute(new Sync($details));

            return;
        }

        // Платіж уже у LOCKED — повторно нічого не створюємо й не редіректимо, просто синхронізуємо
        if (!empty($details['orderId']) && Api::PAYMENT_STATE_LOCKED === ($details['paymentState'] ?? null)) {
            $this->gateway->execute(new Sync($details));

            return;
        }

        if (empty($details['redirectUrl']) && $request->getToken()) {
            // Спільний контракт наших шлюзів: return-URL вішаємо на `done`-токен (afterUrl,
            // який capture-токен і так носить), а не на сам одноразовий capture-токен —
            // ПриватБанк зашиває redirectUrl у платіж назавжди, а capture-токен інвалідується
            // на першому ж поверненні, тож повторне повернення падало б 404. `done`-токен
            // Payum лишає повторно-запитуваним, а done-ендпоінт хоста на кожному
            // відкритті сам робить Sync.
            // Так само зроблено в NovaPay / Monobank / Hutko / WayForPay.
            $details['redirectUrl'] = $request->getToken()->getAfterUrl();
        }

        if (empty($details['responseUrl']) && $request->getToken()) {
            $notifyToken = $this->tokenFactory->createNotifyToken(
                $request->getToken()->getGatewayName(),
                $request->getToken()->getDetails(),
            );

            $details['responseUrl'] = $notifyToken->getTargetUrl();
        }

        if (empty($details['token'])) {
            $details['action'] = static::PAYMENT_ACTION;

            // Відома відмова тут — «bad value: Payment with sent orderId already exists»:
            // ПриватБанк тримає `orderId` зайнятим назавжди, а токен checkout-у віддає лише у
            // відповіді paymentCreate. Тож якщо відповідь першої спроби до нас не дійшла, платіж
            // у банку недосяжний, і замовлення через цей шлюз більше не оплатити. Свідомо не
            // ретраїмо під зміненим orderId — замовлення лишається з помилкою оплати, яку хост
            // кладе у власне діагностичне поле details, нова спроба = нове замовлення. Авто-редірект
            // на capture після такої помилки глушить сторінка замовлення, інакше вона циклила б
            // невдалі спроби.
            // Оплату, що встигла пройти в банку без токена в нас, підбирає notify → Sync за orderId.
            $result = $this->api->paymentCreate((array) $details);

            $details->replace($result);
        }

        throw new HttpRedirect($this->api->getApiEndpoint() . '/ipp/v2/payment?token=' . $details['token']);
    }
}
