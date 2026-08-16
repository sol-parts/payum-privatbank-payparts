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
use Payum\Core\Request\Sync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SolParts\PayumPrivatbankPayparts\Action\SyncAction;
use SolParts\PayumPrivatbankPayparts\Api;

#[CoversClass(SyncAction::class)]
final class SyncActionTest extends TestCase
{
    /**
     * Регресія втраченої оплати при збитому paymentCreate.
     *
     * Сценарій із прода: перший paymentCreate дійшов до банку, а відповідь із токеном до нас —
     * ні (обрив / гонка паралельних capture, чий flush затер details без токена). Клієнт, чий
     * браузер устиг піти на checkout за першим редіректом, може завершити оплату — і банк шле
     * notify. Старий гейт `empty($details['token'])` мовчки пропускав такий notify, тож SUCCESS
     * ніколи не потрапляв у транзакцію: гроші прийшли, а замовлення виглядало неоплаченим.
     * Стан банк віддає за orderId — токен для синхронізації не потрібен.
     */
    public function testSyncsByOrderIdWhenCreateResponseWithTokenWasLost(): void
    {
        $api = $this->createMock(Api::class);
        $api->expects(self::once())
            ->method('paymentState')
            ->with('27606')
            ->willReturn(['state' => Api::RESPONSE_STATE_SUCCESS, 'paymentState' => Api::PAYMENT_STATE_SUCCESS]);

        $action = new SyncAction();
        $action->setApi($api);
        $action->setGateway($this->createMock(GatewayInterface::class));

        $details = new ArrayObject(['orderId' => '27606', 'Error' => 'bad value: Payment with sent orderId already exists']);

        $action->execute(new Sync($details));

        self::assertSame(Api::PAYMENT_STATE_SUCCESS, $details['paymentState']);
    }

    /**
     * Без orderId платежу в банку ще точно немає (ConvertPayment не виконувався) — питати стан
     * нема про що, запит у банк не йде.
     */
    public function testSkipsSyncWhenPaymentWasNeverConverted(): void
    {
        $api = $this->createMock(Api::class);
        $api->expects(self::never())->method('paymentState');

        $action = new SyncAction();
        $action->setApi($api);
        $action->setGateway($this->createMock(GatewayInterface::class));

        $action->execute(new Sync(new ArrayObject([])));
    }
}
