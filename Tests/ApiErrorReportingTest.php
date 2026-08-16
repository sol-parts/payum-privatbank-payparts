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
use Nyholm\Psr7\Response;
use Payum\Core\Exception\LogicException;
use Payum\Core\HttpClientInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * Що саме потрапляє в текст винятку, коли payparts відповів помилкою.
 *
 * Ціна питання — не краса повідомлення, а можливість діагностувати прод. Виняток звідси
 * доходить до менеджера в історії дій замовлення і до крос-інстансного логу помилок; якщо
 * в ньому немає ні коду відповіді, ні тіла, інцидент нерозв'язний без доступу до банку.
 *
 * Дзеркалить однойменний тест шлюзу monobank: там та сама помилка порядку (`json_decode`
 * перед перевіркою статусу) на реальному інциденті вироджувала будь-яку не-JSON відповідь
 * шлюзу в «Syntax error for <url>» — без коду, без тіла, без різниці між throttling, 5xx
 * і зламаним контрактом. Порядок перевірок і закріплює цей тест.
 *
 * @cmd vendor/bin/phpunit Tests/ApiErrorReportingTest.php
 */
#[CoversClass(Api::class)]
final class ApiErrorReportingTest extends TestCase
{
    /**
     * Не-JSON тіло на помилковому статусі більше не ховає код: рішення «це throttling,
     * а не поломка інтеграції» ухвалюється саме за ним.
     */
    public function testNonJsonErrorResponseReportsStatusCode(): void
    {
        $exception = $this->capturePaymentStateFailure(
            new Response(429, [], '<html><head><title>429 Too Many Requests</title></head></html>'),
        );

        self::assertStringContainsString('with code "429"', $exception->getMessage());
        self::assertStringContainsString('429 Too Many Requests', $exception->getMessage());
    }

    /**
     * Помилковий JSON банку має доходити ЦІЛИМ: `state`/`message` — єдине, з чого менеджер
     * зрозуміє причину відмови (для payparts це, зокрема, «orderId вже зайнято», після якої
     * замовлення через цей шлюз більше не оплатити).
     */
    public function testErrorJsonSurvivesIntact(): void
    {
        $body = '{"state":"FAIL","message":"bad value: Payment with sent orderId already exists"}';

        $exception = $this->capturePaymentStateFailure(new Response(400, [], $body));

        self::assertStringContainsString($body, $exception->getMessage());
    }

    /**
     * 2xx з не-JSON тілом — окремий випадок від помилкового статусу: контракт зламано на
     * успішній відповіді. Код усе одно називаємо, інакше не відрізнити його від 5xx.
     */
    public function testBrokenJsonOnSuccessStatusStillReportsBody(): void
    {
        $exception = $this->capturePaymentStateFailure(new Response(200, [], 'not a json at all'));

        self::assertStringContainsString('Syntax error', $exception->getMessage());
        self::assertStringContainsString('with code "200"', $exception->getMessage());
        self::assertStringContainsString('not a json at all', $exception->getMessage());
    }

    /**
     * HTML-сторінка 5xx буває на десятки кілобайт — у лог помилок і в `details` транзакції
     * такий текст їхати не повинен.
     */
    public function testHugeBodyIsTruncated(): void
    {
        $exception = $this->capturePaymentStateFailure(
            new Response(502, [], \str_repeat('x', 50_000)),
        );

        self::assertLessThan(1500, \mb_strlen($exception->getMessage()));
        self::assertStringContainsString('…', $exception->getMessage());
    }

    /** Порожнє тіло теж має нести код: інакше «empty» не відрізнити від обриву з'єднання. */
    public function testEmptyBodyReportsStatusCode(): void
    {
        $exception = $this->capturePaymentStateFailure(new Response(503, [], ''));

        self::assertStringContainsString('with code "503"', $exception->getMessage());
    }

    /**
     * Поріг помилки тут — «більше за 201», а не «не 200». Перевірка статусу поїхала вище за
     * парсинг, тож тримаємо межу під наглядом — інакше успішна відповідь 201 почала б падати
     * як помилка.
     */
    public function testCreatedStatusIsNotAnError(): void
    {
        $psr17 = new Psr17Factory();

        $api = new Api(
            ['storeId' => 'TEST0000STORE0000ID0', 'password' => 'test-password', 'partsCount' => 4],
            $this->clientReturning(new Response(201, [], '{"state":"SUCCESS"}')),
            $psr17,
            $psr17,
        );

        self::assertSame(['state' => Api::RESPONSE_STATE_SUCCESS], $api->paymentState('27606'));
    }

    private function capturePaymentStateFailure(ResponseInterface $response): LogicException
    {
        $psr17 = new Psr17Factory();

        $api = new Api(
            ['storeId' => 'TEST0000STORE0000ID0', 'password' => 'test-password', 'partsCount' => 4],
            $this->clientReturning($response),
            $psr17,
            $psr17,
        );

        try {
            $api->paymentState('27606');
        } catch (LogicException $e) {
            return $e;
        }

        self::fail('Очікували LogicException від Api::paymentState()');
    }

    private function clientReturning(ResponseInterface $response): HttpClientInterface
    {
        return new class($response) implements HttpClientInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function send(RequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }
}
