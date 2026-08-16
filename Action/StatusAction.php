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
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Request\GetStatusInterface;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 */
class StatusAction implements ActionInterface
{
    /**
     * @param GetStatusInterface $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        $state = $details['state'] ?? null;
        $paymentState = $details['paymentState'] ?? null;

        if (Api::PAYMENT_STATE_FAIL === $paymentState || Api::PAYMENT_STATE_FAIL === $state) {
            $request->markFailed();

            return;
        }

        // Повне повернення: сумуємо всі записи `refunds` зі стану банку — порівняння
        // лише першого запису пропускало б кілька часткових повернень, а сама наявність
        // ключа (зокрема порожній список) ще нічого не означає.
        $refunded = 0.0;
        foreach ((array) ($details['refunds'] ?? []) as $refund) {
            $refunded += (float) ($refund['Amount'] ?? 0);
        }
        if ($refunded > 0 && $refunded >= (float) ($details['amount'] ?? 0)) {
            $request->markRefunded();

            return;
        }

        if (Api::PAYMENT_STATE_LOCKED === $paymentState) {
            $request->markAuthorized();

            return;
        }
        if (Api::PAYMENT_STATE_SUCCESS === $paymentState) {
            $request->markCaptured();

            return;
        }
        if (Api::PAYMENT_STATE_CANCELED === $paymentState) {
            $request->markCanceled();

            return;
        }

        if (!empty($details['orderId'])
            || Api::PAYMENT_STATE_CLIENT_WAIT === $paymentState
            || Api::PAYMENT_STATE_OTP_WAITING === $paymentState
            || Api::PAYMENT_STATE_PP_CREATION === $paymentState
        ) {
            $request->markPending();

            return;
        }

        if (null === $paymentState || Api::PAYMENT_STATE_CREATED === $paymentState) {
            $request->markNew();

            return;
        }

        $request->markUnknown();
    }

    public function supports($request)
    {
        return
            $request instanceof GetStatusInterface
            && $request->getModel() instanceof \ArrayAccess;
    }
}
