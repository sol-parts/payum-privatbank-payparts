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

use Http\Discovery\Psr17FactoryDiscovery;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\GatewayFactory;
use SolParts\PayumPrivatbankPayparts\Action\Api\DoCaptureAction;
use SolParts\PayumPrivatbankPayparts\Action\AuthorizeAction;
use SolParts\PayumPrivatbankPayparts\Action\CancelAction;
use SolParts\PayumPrivatbankPayparts\Action\CaptureAction;
use SolParts\PayumPrivatbankPayparts\Action\ConvertPaymentAction;
use SolParts\PayumPrivatbankPayparts\Action\NotifyAction;
use SolParts\PayumPrivatbankPayparts\Action\RefundAction;
use SolParts\PayumPrivatbankPayparts\Action\StatusAction;
use SolParts\PayumPrivatbankPayparts\Action\SyncAction;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 * @author Oleksandr Nechyporuk <oleksandr@nechyporuk.name>
 */
class PrivatbankPaypartsGatewayFactory extends GatewayFactory
{
    protected function populateConfig(ArrayObject $config): void
    {
        $config->defaults([
            'payum.factory_name' => 'privatbank_payparts',
            'payum.factory_title' => 'PrivatBank PayParts',
            'payum.action.authorize' => new AuthorizeAction(),
            'payum.action.capture' => new CaptureAction(),
            'payum.action.refund' => new RefundAction(),
            'payum.action.cancel' => new CancelAction(),
            'payum.action.notify' => new NotifyAction(),
            'payum.action.status' => new StatusAction(),
            'payum.action.sync' => new SyncAction(),
            'payum.action.convert_payment' => new ConvertPaymentAction(),
            'payum.action.api.do_capture' => new DoCaptureAction(),
        ]);

        if (!$config['payum.api']) {
            $config['payum.default_options'] = [
                'partsCount' => Api::MIN_PARTS_COUNT,
            ];
            $config->defaults($config['payum.default_options']);
            $config['payum.required_options'] = ['storeId', 'password'];

            $config['payum.api'] = static function (ArrayObject $config) {
                $config->validateNotEmpty($config['payum.required_options']);

                return new Api(
                    (array) $config,
                    $config['payum.http_client'],
                    // Хост може передати власні PSR-17 фабрики цими опціями; без них —
                    // discovery, щоб конфіг із коробки працював з будь-якою PSR-17
                    // реалізацією (у payum/core таких опцій немає).
                    $config['payum.http_message_factory'] ?? Psr17FactoryDiscovery::findRequestFactory(),
                    $config['payum.http_stream_factory'] ?? Psr17FactoryDiscovery::findStreamFactory(),
                );
            };
        }
    }
}
