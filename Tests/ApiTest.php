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

namespace SolParts\PayumPrivatbankPayparts\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Payum\Core\Exception\LogicException;
use Payum\Core\HttpClientInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * Межа API payparts v2: збирання тіла create-запиту і прокидання відмов банку.
 */
#[CoversClass(Api::class)]
final class ApiTest extends TestCase
{
    /**
     * `details` транзакції — сховище хост-застосунку, а не payload банку: крім полів payparts там
     * живуть службові ключі (вибір ендпоінта `action`, діагностика збитої спроби `Error`) і
     * залишки попередніх відповідей банку (`state`, `token`, ...). Тіло запиту збирається білим
     * списком полів протоколу — інакше повторна спроба після збою несла б у банк наш текст
     * помилки й чужі для create-запиту поля.
     */
    public function testPaymentCreateSendsOnlyProtocolFieldsToBank(): void
    {
        $sentBody = null;

        $api = $this->createApi(
            ['state' => Api::RESPONSE_STATE_SUCCESS, 'token' => 'pb-payment-token'],
            $sentBody,
        );

        $api->paymentCreate([
            'orderId' => '27606',
            'amount' => '29005.00',
            'products' => [['name' => 'Амортизатор', 'count' => 1, 'price' => '29005.00']],
            'merchantType' => 'PP',
            // Службові ключі платформи й залишки відповіді банку від попередньої (збитої) спроби.
            'action' => Api::PAYMENT_ACTION_CREATE,
            'Error' => 'bad value: Payment with sent orderId already exists',
            'state' => 'FAIL',
            'message' => 'bad value: Payment with sent orderId already exists',
        ]);

        self::assertIsString($sentBody);

        /** @var array<string, mixed> $payload */
        $payload = \json_decode($sentBody, true, 512, \JSON_THROW_ON_ERROR);

        self::assertEqualsCanonicalizing(
            // Поля протоколу з details + те, що Api додає сам: storeId, дефолтний partsCount
            // з опцій шлюзу, підпис.
            ['orderId', 'amount', 'products', 'merchantType', 'storeId', 'partsCount', 'signature'],
            \array_keys($payload),
        );
        self::assertSame('27606', $payload['orderId']);
        self::assertSame(4, $payload['partsCount']);
    }

    /**
     * Відмова банку без токена в відповіді — виняток із текстом `message` банку. Фіксуємо на
     * реальній відповіді прода «Payment with sent orderId already exists»: ПриватБанк тримає
     * orderId зайнятим назавжди, тож замовлення з платежем, що застряг у банку без токена на
     * нашому боці, через payparts більше не оплатити. Ретраїв немає свідомо — помилка осідає в
     * діагностичному полі details хоста, замовлення лишається з помилкою оплати, а сторінка замовлення після
     * неї не робить авто-редірект на capture (інакше циклила б невдалі спроби).
     */
    public function testPaymentCreateThrowsWithBankMessageOnFailure(): void
    {
        $api = $this->createApi([
            'state' => 'FAIL',
            'message' => 'bad value: Payment with sent orderId already exists',
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('bad value: Payment with sent orderId already exists');

        $api->paymentCreate(['orderId' => '27606', 'amount' => '29005.00', 'action' => Api::PAYMENT_ACTION_CREATE]);
    }

    /** @param array<string, mixed> $responseBody */
    private function createApi(array $responseBody, ?string &$sentBody = null): Api
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn((string) \json_encode($responseBody));

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);
        $response->method('getStatusCode')->willReturn(200);

        $client = $this->createMock(HttpClientInterface::class);
        $client->method('send')->willReturnCallback(
            static function (RequestInterface $request) use ($response, &$sentBody): ResponseInterface {
                $sentBody = (string) $request->getBody();

                return $response;
            },
        );

        return new Api(
            ['storeId' => 'TEST0000STORE0000ID0', 'password' => 'test-password', 'partsCount' => 4],
            $client,
            new Psr17Factory(),
            new Psr17Factory(),
        );
    }
}
