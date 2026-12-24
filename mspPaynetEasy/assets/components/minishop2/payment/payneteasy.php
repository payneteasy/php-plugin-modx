<?php

// Constant declaration
const MODX_API_MODE = true;

// Require main project file
require dirname(__FILE__, 5) . '/index.php';

/**
 * @var modX $modx
 *
 * The ModX service, responsible for error handling and logging.
 */
$modx->getService('error', 'error.modError');

/**
 * @var miniShop2 $miniShop2
 *
 * The miniShop2 service, responsible for payment classes loading.
 */
$miniShop2 = $modx->getService('minishop2');
$miniShop2->loadCustomClasses('payment');
// The texts of the payment module are in the miniShop2 lexicon
$modx->lexicon->load('minishop2:default');

/**
 * @var msPaymentInterface|PaynetEasy $handler
 *
 * Initialize the payment handler.
 */
try {
    $handler = new PaynetEasy($modx->newObject(msPayment::class));
} catch (\Throwable $e) {
    // The module cannot work now (settings, database): the gateway sends its notification
    // again, the visitor gets a neutral text
    $modx->log(modX::LOG_LEVEL_ERROR, 'PaynetEasy: the payment handler was not created (' . get_class($e) . ')');
    header('Cache-Control: no-store');
    if (isset($_GET['callback']) && is_scalar($_GET['callback']) && (string) $_GET['callback'] === '1') {
        http_response_code(503);
        header('Retry-After: 60');
        exit('RETRY');
    }
    die(htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message'), ENT_QUOTES, 'UTF-8') . ' <a href="/">Go Home</a>');
}

// Text for the visitors. The details of an error go to the log only.
$neutralMessage = $modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message');

// Get orderId and log the request data
$orderId = '';
$mode = $_REQUEST['mode'] ?? '';
$requestData = [];
// The gateway notification comes to the return address with callback=1 (orders paid
// before 1.1.12 get it without the flag and are answered like a customer return)
$isCallback = false;
// True once the request carries the token of an existing order of this payment method
$authorized = false;
// False when the gateway is not asked now (another request of the customer of the order asked it
// a moment ago): the order is shown as it is
$mayAsk = true;
// True once the request carries the token of its order (requests of outsiders are logged only
// with the debug log on)
$hasToken = false;
// Only the return address is served: the customer return and the gateway
// notification both come to it (mode=return) with the token of the order.
if ($mode === 'return') {
    $handler->logger->setOption('additionalCommonText', $mode . '-' . rand(1111, 9999));
    $requestData = $_REQUEST;
    // Only gateway fields and the order id are logged: no cookies, no card data
    $handler->logger->debug(
        $mode . ': ',
        ['request_data' => PaynetEasy::gatewayLogFields($requestData)]
    );

    $isCallback = isset($_GET['callback']) && is_scalar($_GET['callback']) && (string) $_GET['callback'] === '1';

    $orderId = (string) ($_REQUEST['client_orderid'] ?? $requestData['client_orderid'] ?? '');
    if (!ctype_digit($orderId)) {
        $orderId = '';
    }
}

// The page of an order whose payment is in progress (or whose result is not read now): it asks
// again in a few seconds instead of a failure page that could make the customer pay a second time.
// The page counts its refreshes in the address and stops after 60 of them (about 5 minutes).
// $seconds: the delay of the refresh.
$waitPage = function (int $seconds = 5) use ($handler, $modx, &$orderId) {
    header('Cache-Control: no-store');
    $wait = isset($_GET['wait']) && is_scalar($_GET['wait']) && ctype_digit((string) $_GET['wait'])
        ? min((int) $_GET['wait'], 60) : 0;
    if ($wait >= 60) {
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"></head><body><p>'
            . htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), ENT_QUOTES, 'UTF-8')
            . '</p></body></html>';
        exit;
    }
    $self = $handler->getReturnUrl((int) $orderId) . '&wait=' . ($wait + 1);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
        . '<meta http-equiv="refresh" content="' . $seconds . ';url=' . htmlspecialchars($self, ENT_QUOTES, 'UTF-8') . '"></head><body><p>'
        . htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_processing_message'), ENT_QUOTES, 'UTF-8')
        . '</p></body></html>';
    exit;
};

try {
    // Check if orderId is set and not empty
    if (empty($orderId)) {
        throw new \Exception('Order ID is empty.');
    }

    // Without the token of this order nothing is read or changed
    $returnToken = (string) ($_REQUEST['return_token'] ?? '');
    if (!$handler->isReturnAuthorized(['client_orderid' => $orderId, 'return_token' => $returnToken])) {
        throw new \Exception('Return request without a valid token; the order is left unchanged. Order id: ' . $orderId);
    }
    $hasToken = true;

    /**
     * @var msOrder $order
     *
     * Retrieve the order by id from the modX object.
     */
    $order = $modx->getObject(msOrder::class, ['id' => (int)$orderId]);

    // If order exists
    if (empty($order)) {
        // Log the error if order could not be retrieved
        throw new \Exception('Order not found.');
    }

    // Only orders paid with this payment method
    $payment = $order->getOne('Payment');
    if (empty($payment) || $payment->get('class') !== 'PaynetEasy') {
        throw new \Exception('Order not found.');
    }
    $authorized = true;

    // A gateway notification without a valid gateway signature for this order is refused before
    // anything is locked or asked (receive() refuses it the same way)
    $signed = $handler->isGatewaySigned((int) $orderId, $_REQUEST);
    if ($isCallback && !$signed) {
        $handler->logger->debug('Request return page > a notification without a valid signature is refused; Order id: ' . $orderId);
        header('Cache-Control: no-store');
        http_response_code(400);
        exit('ERROR');
    }

    // Frequency of the gateway requests. The same signed notification is processed at most once in
    // the window: a repeat is asked to come later. A signed customer return has a window of its own
    // (the same control code as the notification of that status, so another prefix). The customer
    // of the order (return page, its refresh) asks the gateway at most once per window for the
    // order: within it the order is shown as it is, without a request to the gateway.
    $control = isset($_REQUEST['control']) && is_scalar($_REQUEST['control']) ? strtolower(trim((string) $_REQUEST['control'])) : '';
    if ($isCallback) {
        if (!$handler->claimWindow('n:' . sha1($control))) {
            $handler->logger->debug('Request return page > the same notification was processed a moment ago, the gateway is asked to repeat it; Order id: ' . $orderId);
            header('Cache-Control: no-store');
            http_response_code(503);
            header('Retry-After: 3');
            exit('RETRY');
        }
    } elseif (!$handler->claimWindow($signed ? 'r:' . sha1($control) : 'o:' . (int) $orderId)) {
        // A paid order shows its result (below); any other order the page that asks again once
        // the window is over (e.g. the 3-D Secure page has just asked and sent the customer here)
        $paidStatus = (int) $modx->getOption('ms2_status_paid', null, 2) ?: 2;
        if ((int) $order->get('status') !== $paidStatus) {
            $waitPage(3);
        }
        $mayAsk = false;
    }

    // A card sale without an answer: for the customer the gateway is asked for it by the order
    // number (a gateway notification brings the id of its sale itself)
    if (!$isCallback && $mayAsk) {
        $handler->resolveLostSale($order);
    }

    if (!$mayAsk) {
        // Within the window: the order is paid, it shows its result
        $receive = true;
    } else {
        $handler->setCallback($isCallback);
        $receive = $handler->receive($order);
    }

    // The gateway stops sending a notification only after HTTP 200: it gets 200 when the
    // result is applied, and an error when it was not (the order is being processed by
    // another request, the gateway could not be asked), so that it sends it again. A decline
    // that waits for another attempt of the order is processed: that attempt brings its own result.
    if ($isCallback) {
        header('Cache-Control: no-store');
        // A notification that does not name a payment of this order (or is not signed) is refused
        if ($handler->isForeignCallback()) {
            http_response_code(400);
            exit('ERROR');
        }
        if ($handler->shouldRetryCallback() || (!$receive && $handler->isResultPending() && !$handler->isWaitingForOtherAttempt())) {
            http_response_code(503);
            header('Retry-After: 60');
            exit('RETRY');
        }
        exit('OK');
    }

    // A card sale whose answer was lost: the card may have been charged. The customer is
    // told not to pay again; the result comes with the gateway notification
    if (!$receive && $handler->isResultUnknown()) {
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"></head><body><p>'
            . htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), ENT_QUOTES, 'UTF-8')
            . '</p></body></html>';
        exit;
    }

    // The payment is still in progress (or the gateway did not answer): the customer
    // waits on the page that asks again in a few seconds
    if (!$receive && $handler->isResultPending()) {
        // The 3-D Secure form of the sale is ready and this session may show it
        $challenge = $handler->getChallengeAttempt();
        if ($challenge !== '' && $handler->hasDirectPage((int) $orderId, $challenge)) {
            $modx->sendRedirect($handler->getDirectPageUrl((int) $orderId, false));
            exit;
        }
        $waitPage();
    }

    // Set parameters and context
    $params['msorder'] = (int)$orderId;
    $orderContext = $order->get('context');

    // Set default success and failure URLs
    $success = $failure = $modx->getOption('site_url');

    // If success page id is set, make URL for it
    if ($id = $modx->getOption('ms2_payment_payneteasy_success_id', null, 0)) {
        $success = $modx->makeUrl($id, $orderContext, $params, 'full');
    }
    // If failure page id is set, make URL for it
    if ($id = $modx->getOption('ms2_payment_payneteasy_failure_id', null, 0)) {
        $failure = $modx->makeUrl($id, $orderContext, $params, 'full');
    }

    // Redirect to the determined URL
    $modx->sendRedirect($receive ? $success : $failure);

} catch (\Throwable $e) {

    // Handle exception and log the details
    $logMessage = sprintf(
        'Request return page > PaynetEasy Exception: %s; Order id: %s',
        $e->getMessage(),
        $orderId ?: ''
    );
    if ($hasToken) {
        $handler->logger->error($logMessage);
    } else {
        $handler->logger->debug($logMessage);
    }

    // A notification for an order of this payment method that failed here is sent again
    // by the gateway; a request without the token of an order is refused
    if ($isCallback) {
        http_response_code($authorized ? 503 : 400);
        if ($authorized) {
            header('Retry-After: 60');
        }
        exit($authorized ? 'RETRY' : 'ERROR');
    }

    // The visitor sees a neutral page only
    die(htmlspecialchars($neutralMessage, ENT_QUOTES, 'UTF-8') . ' <a href="/">Go Home</a>');
}