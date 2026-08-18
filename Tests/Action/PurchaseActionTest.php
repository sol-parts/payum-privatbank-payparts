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

namespace SolParts\PayumPrivatbankPayparts\Tests\Action;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\GatewayInterface;
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\Capture;
use Payum\Core\Security\GenericTokenFactoryInterface;
use Payum\Core\Security\TokenInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SolParts\PayumPrivatbankPayparts\Action\CaptureAction;
use SolParts\PayumPrivatbankPayparts\Action\PurchaseAction;
use SolParts\PayumPrivatbankPayparts\Api;

#[CoversClass(PurchaseAction::class)]
final class PurchaseActionTest extends TestCase
{
    /**
     * Регресія контракту return-URL.
     *
     * redirectUrl зашивається у платіж ПриватБанку при paymentCreate назавжди (оновити через
     * API не можна) і мусить вести на повторно-запитуваний `done`-токен (afterUrl
     * capture-токена), а не на сам одноразовий capture-токен з `back=1`: той інвалідується на
     * першому ж поверненні, і повторне повернення зі сторінки Оплати частинами (browser-back,
     * retry після відмови) падало 404 «A token with hash ... could not be found».
     */
    public function testRedirectUrlPointsToReusableDoneTokenNotToOneOffCaptureToken(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getTargetUrl')->willReturn('https://skeleton.test/payment/capture/one-off-hash');
        $token->method('getAfterUrl')->willReturn('https://skeleton.test/payment/done?payum_token=reusable-done-hash');
        $token->method('getGatewayName')->willReturn('privatbank_payparts');
        $token->method('getDetails')->willReturn(new \Payum\Core\Model\Identity(1, \stdClass::class));

        $notifyToken = $this->createMock(TokenInterface::class);
        $notifyToken->method('getTargetUrl')->willReturn('https://skeleton.test/payment/notify/notify-hash');

        $tokenFactory = $this->createMock(GenericTokenFactoryInterface::class);
        $tokenFactory->method('createNotifyToken')->willReturn($notifyToken);

        // paymentCreate у цьому флоу — зовнішній HTTP-виклик; повертаємо мінімум, потрібний
        // execute() для фінального редіректу на checkout (token платежу).
        $api = $this->createMock(Api::class);
        $api->method('paymentCreate')->willReturn(['token' => 'pb-payment-token']);
        $api->method('getApiEndpoint')->willReturn('https://payparts2.privatbank.ua');

        // Gateway тут не викликається (details порожні — LOCKED-гілка не активується),
        // мок потрібен лише для повного wiring дії.
        $gateway = $this->createMock(GatewayInterface::class);

        $action = new CaptureAction();
        $action->setApi($api);
        $action->setGateway($gateway);
        $action->setGenericTokenFactory($tokenFactory);

        $details = new ArrayObject([]);
        $request = new Capture($token);
        $request->setModel($details);

        // Успішний прохід завжди завершується редіректом на checkout ПриватБанку — це
        // очікуваний reply, а не помилка тесту.
        try {
            $action->execute($request);
            self::fail('Очікували HttpRedirect на checkout ПриватБанку.');
        } catch (HttpRedirect $redirect) {
            self::assertSame(
                'https://payparts2.privatbank.ua/ipp/v2/payment?token=pb-payment-token',
                $redirect->getUrl(),
            );
        }

        self::assertSame(
            'https://skeleton.test/payment/done?payum_token=reusable-done-hash',
            $details['redirectUrl'],
        );
    }
}
