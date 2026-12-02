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
$handler = new PaynetEasy($modx->newObject(msPayment::class));

// Text for the visitors. The details of an error go to the log only.
$neutralMessage = $modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message');

// Get orderId and log the request data
$orderId = '';
$mode = $_REQUEST['mode'] ?? '';
$requestData = [];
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

    $receive = $handler->receive($order);

    // The payment is still in progress (or the gateway did not answer): the customer
    // waits on a page that asks again in a few seconds, instead of a failure page
    // that could make them pay a second time
    if (!$receive && $handler->isResultPending()) {
        header('Cache-Control: no-store');
        $self = $handler->getReturnUrl((int) $orderId);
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

} catch (\Exception $e) {

    // Handle exception and log the details
    $handler->logger->error(sprintf(
        'Request return page > PaynetEasy Exception: %s; Order id: %s',
        $e->getMessage(),
        $orderId ?: ''
    ));

    // The visitor sees a neutral page only
    die(htmlspecialchars($neutralMessage, ENT_QUOTES, 'UTF-8') . ' <a href="/">Go Home</a>');
}