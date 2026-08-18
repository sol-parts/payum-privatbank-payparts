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

namespace SolParts\PayumPrivatbankPayparts;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\LogicException;
use Payum\Core\HttpClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 * @author Oleksandr Nechyporuk <oleksandr@nechyporuk.name>
 *
 * @see https://payparts2.privatbank.ua/ipp/admin/login
 */
class Api
{
    public const MIN_PARTS_COUNT = 2;
    public const MAX_PARTS_COUNT = 6;
    public const PAYMENT_ACTION_CREATE = 'create';
    public const PAYMENT_ACTION_HOLD = 'hold';

    /**
     * Платіж створено.
     */
    public const PAYMENT_STATE_CREATED = 'CREATED';
    /**
     * Платіж скасовано (клієнтом).
     */
    public const PAYMENT_STATE_CANCELED = 'CANCELED';
    /**
     * Платіж здійснено успішно.
     */
    public const PAYMENT_STATE_SUCCESS = 'SUCCESS';
    /**
     * Помилка під час створення платежу.
     */
    public const PAYMENT_STATE_FAIL = 'FAIL';
    /**
     * Очікування оплати клієнта.
     */
    public const PAYMENT_STATE_CLIENT_WAIT = 'CLIENT_WAIT';
    /**
     * Підтвердження клієнтом ОТП-пароля.
     */
    public const PAYMENT_STATE_OTP_WAITING = 'OTP_WAITING';
    /**
     * Створення контракту для платежу.
     */
    public const PAYMENT_STATE_PP_CREATION = 'PP_CREATION';
    /**
     * Платіж підтверджений клієнтом і чекає на підтвердження магазином.
     */
    public const PAYMENT_STATE_LOCKED = 'LOCKED';
    public const RESPONSE_STATE_SUCCESS = 'SUCCESS';

    /**
     * Поля тіла запиту `create`/`hold` за протоколом payparts v2. `details` транзакції — сховище
     * хост-застосунку: крім полів протоколу там живуть його службові ключі (вибір ендпоінта,
     * діагностика невдалих спроб) і залишки попередніх відповідей банку. Payload збираємо білим
     * списком, щоб пакету не доводилося знати чужі ключі поіменно.
     */
    private const CREATE_PAYLOAD_FIELDS = [
        'orderId',
        'amount',
        'partsCount',
        'merchantType',
        'products',
        'responseUrl',
        'redirectUrl',
    ];

    /**
     * Скільки символів тіла відповіді лишати в тексті винятку.
     * З запасом покриває помилкову відповідь банку — див. {@see contentSnippet()}.
     */
    private const CONTENT_SNIPPET_LENGTH = 500;

    /**
     * @var HttpClientInterface
     */
    protected $client;

    /**
     * @var array<mixed>
     */
    protected $options = [];

    /**
     * @param array<mixed> $options
     *
     * @throws \Payum\Core\Exception\InvalidArgumentException if an option is invalid
     */
    public function __construct(
        array $options,
        HttpClientInterface $client,
        protected RequestFactoryInterface $requestFactory,
        protected StreamFactoryInterface $streamFactory,
    ) {
        $this->options = $options;
        $this->client = $client;
    }

    /**
     * @param array<mixed> $details
     *
     * @return array<mixed>
     */
    public function paymentCreate(array $details): array
    {
        if (self::PAYMENT_ACTION_HOLD === $details['action']) {
            $url = $this->getApiEndpoint() . '/ipp/v2/payment/hold';
        } else {
            $url = $this->getApiEndpoint() . '/ipp/v2/payment/create';
        }
        $payload = \array_intersect_key($details, \array_flip(self::CREATE_PAYLOAD_FIELDS));

        $payload['storeId'] = $this->options['storeId'];

        if (empty($payload['partsCount'])) {
            $payload['partsCount'] = $this->options['partsCount'];
        }

        $payload['signature'] = $this->getSignature($payload);

        $request = $this->createRequest($url, $payload);

        $result = $this->doRequest($request);

        if (empty($result['token'])) {
            throw self::failError($url, $result);
        }

        return $result;
    }

    /** @return array<mixed> */
    public function paymentState(string $orderId): array
    {
        $url = $this->getApiEndpoint() . '/ipp/v2/payment/state';

        $data = [
            'storeId' => $this->options['storeId'],
            'orderId' => $orderId,
            'description' => true,
            'showRefund' => true,
            'showInfo' => true,
        ];
        $data['signature'] = $this->getSignature($data);

        $request = $this->createRequest($url, $data);

        return $this->doRequest($request);
    }

    /**
     * Повернення платежу.
     *
     * @return array<mixed>
     */
    public function paymentDecline(ArrayObject $details): array
    {
        $url = $this->getApiEndpoint() . '/ipp/v2/payment/decline';

        $data = [
            'storeId' => $this->options['storeId'],
            'orderId' => $details['orderId'],
            'amount' => $details['amount'],
        ];
        $data['signature'] = $this->getSignature($data);

        $request = $this->createRequest($url, $data);

        $result = $this->doRequest($request);

        if (self::RESPONSE_STATE_SUCCESS !== ($result['state'] ?? null)) {
            throw self::failError($url, $result);
        }

        return $result;
    }

    /**
     * Скасування платежу (холду).
     *
     * @return array<mixed>
     */
    public function paymentCancel(ArrayObject $details): array
    {
        $url = $this->getApiEndpoint() . '/ipp/v2/payment/cancel';

        $data = [
            'storeId' => $this->options['storeId'],
            'orderId' => $details['orderId'],
        ];
        $data['signature'] = $this->getSignature($data);

        $request = $this->createRequest($url, $data);

        $result = $this->doRequest($request);

        if (self::RESPONSE_STATE_SUCCESS !== ($result['state'] ?? null)) {
            throw self::failError($url, $result);
        }

        $result['paymentState'] = self::PAYMENT_STATE_CANCELED;

        return $result;
    }

    /**
     * Підтвердження (списання) захолдженого платежу.
     *
     * @return array<mixed>
     */
    public function paymentConfirm(ArrayObject $details): array
    {
        $url = $this->getApiEndpoint() . '/ipp/v2/payment/confirm';

        $data = [
            'storeId' => $this->options['storeId'],
            'orderId' => $details['orderId'],
        ];
        $data['signature'] = $this->getSignature($data);

        $request = $this->createRequest($url, $data);

        $result = $this->doRequest($request);

        if (self::RESPONSE_STATE_SUCCESS !== ($result['state'] ?? null)) {
            throw self::failError($url, $result);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(string $url, array $body): RequestInterface
    {
        return $this->requestFactory
            ->createRequest('POST', $url)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept-Encoding', 'UTF-8')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream(
                \json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ));
    }

    /**
     * Помилка виклику, яку шлюз віддає як HTTP 200 + FAIL-стан у тілі відповіді.
     * Message — у родинному форматі (текст шлюзу + url + стан), а не голий
     * `$result['message']`: без url і стану в лозі помилок не видно, який
     * ендпоінт і чим саме відмовив.
     *
     * @param array<mixed> $result
     */
    private static function failError(string $url, array $result): LogicException
    {
        return new LogicException(\sprintf(
            '%s for "%s" with state "%s".',
            (string) ($result['message'] ?? 'unknown error'),
            $url,
            (string) ($result['state'] ?? 'unknown'),
        ));
    }

    /** @return array<mixed> */
    protected function doRequest(RequestInterface $request): array
    {
        $response = $this->client->send($request);
        $content = $response->getBody()->getContents();

        if ('' === $content) {
            throw new LogicException(\sprintf(
                'Response body is empty for "%s" with code "%s".',
                $request->getUri(),
                $response->getStatusCode(),
            ));
        }

        // Статус — ДО парсингу. Помилку банк віддає не тільки як JSON: на 429/5xx
        // приходить HTML балансувальника, і json_decode падав першим — діагностика
        // вироджувалась у «Syntax error» без коду відповіді й без тіла, хоча реальна
        // причина (throttling, недоступність) стоїть саме в статусі.
        if ($response->getStatusCode() > 201) {
            throw new LogicException(\sprintf(
                '%s for "%s" with code "%s". Content: %s.',
                $response->getReasonPhrase(),
                $request->getUri(),
                $response->getStatusCode(),
                self::contentSnippet($content),
            ));
        }

        try {
            $result = \json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // 200/201 з не-JSON тілом: віддаємо його фрагмент, інакше причину не відновити.
            throw new LogicException(\sprintf(
                '%s for "%s" with code "%s". Content: %s.',
                $e->getMessage(),
                $request->getUri(),
                $response->getStatusCode(),
                self::contentSnippet($content),
            ));
        }

        if (!\is_array($result)) {
            throw new LogicException(\sprintf('JSON content was expected to decode to an array, "%s" returned for "%s".', \get_debug_type($content), $request->getUri()));
        }

        return $result;
    }

    /**
     * Тіло відповіді для тексту винятку. Обрізаємо, бо на 5xx це буває HTML-сторінка на
     * десятки кілобайт, яка розпирає і лог помилок, і `details` транзакції.
     *
     * Ліміт розрахований так, щоб цілим лишався помилковий JSON банку (`state`/`message`):
     * саме з цього тексту хост-застосунок формує причину відмови в історії дій замовлення.
     */
    private static function contentSnippet(string $content): string
    {
        return \mb_strlen($content) > self::CONTENT_SNIPPET_LENGTH
            ? \mb_substr($content, 0, self::CONTENT_SNIPPET_LENGTH) . '…'
            : $content;
    }

    /** @param array<mixed> $details */
    private function getSignature(array $details): string
    {
        $products_string = '';
        if (isset($details['products'])) {
            // За протоколом фрагмент продукту — рівно name+count+price: конкатенація за
            // фіксованими ключами, а не за порядком вставки масиву, інакше зайве поле
            // чи інший порядок ключів у сховищі хоста непомітно ламали б підпис.
            foreach ($details['products'] as $p) {
                $products_string .= ($p['name'] ?? '') . ($p['count'] ?? '') . self::signatureAmount($p['price'] ?? null);
            }
        }

        $map = [
            'password' => $this->options['password'],
            'storeId' => $details['storeId'],
            'orderId' => $details['orderId'],
            'amount' => self::signatureAmount($details['amount'] ?? null),
            'partsCount' => $details['partsCount'] ?? '',
            'merchantType' => $details['merchantType'] ?? '',
            'responseUrl' => $details['responseUrl'] ?? '',
            'redirectUrl' => $details['redirectUrl'] ?? '',
            'products_string' => $products_string,
            'password2' => $this->options['password'],
        ];

        return \base64_encode(\sha1(\implode('', $map), true));
    }

    /**
     * Сума в підписі — копійки без роздільника, канонічно з двох знаків після крапки.
     * Нормалізуємо самі: значення може прийти і строкою хоста, і числом з JSON-відповіді
     * банку, і не обов'язково з двома знаками ('300.5' має підписатись як '30050').
     */
    private static function signatureAmount(mixed $amount): string
    {
        if (null === $amount || '' === $amount) {
            return '';
        }

        return \number_format((float) $amount, 2, '', '');
    }

    public function getApiEndpoint(): string
    {
        return 'https://payparts2.privatbank.ua';
    }
}
