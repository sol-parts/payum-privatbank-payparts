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

use Payum\Core\Request\Authorize;
use SolParts\PayumPrivatbankPayparts\Api;

/**
 * @author Andrii Didenko <andrii@didenko.dev>
 * @author Oleksandr Nechyporuk <oleksandr@nechyporuk.name>
 */
class AuthorizeAction extends PurchaseAction
{
    protected const PAYMENT_ACTION = Api::PAYMENT_ACTION_HOLD;

    public function supports($request)
    {
        return
            $request instanceof Authorize
            && $request->getModel() instanceof \ArrayAccess;
    }
}
