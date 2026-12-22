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

    // A card sale without an answer: for the customer the gateway is asked for it by the order
    // number (a gateway notification brings the id of its sale itself)
    if (!$isCallback) {
        $handler->resolveLostSale($order);
    }

    $handler->setCallback($isCallback);
    $receive = $handler->receive($order);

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
    // waits on a page that asks again in a few seconds, instead of a failure page
    // that could make them pay a second time. The page counts its refreshes in the
    // address and stops after 60 of them (about 5 minutes).
    if (!$receive && $handler->isResultPending()) {
        // The 3-D Secure form of the sale is ready and this session may show it
        $challenge = $handler->getChallengeAttempt();
        if ($challenge !== '' && $handler->hasDirectPage((int) $orderId, $challenge)) {
            $modx->sendRedirect($handler->getDirectPageUrl((int) $orderId, false));
            exit;
        }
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
            . '<meta http-equiv="refresh" content="5;url=' . htmlspecialchars($self, ENT_QUOTES, 'UTF-8') . '"></head><body><p>'
            . htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_processing_message'), ENT_QUOTES, 'UTF-8')
            . '</p></body></html>';
        exit;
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
    $handler->logger->error(sprintf(
        'Request return page > PaynetEasy Exception: %s; Order id: %s',
        $e->getMessage(),
        $orderId ?: ''
    ));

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