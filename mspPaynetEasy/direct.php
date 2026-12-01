<?php

// Shows the 3-D Secure page of a direct payment. Runs inside MODX, once, and only
// in the session the payment was started in, while the permission is not expired.
const MODX_API_MODE = true;

require dirname(__DIR__) . '/index.php';

/** @var modX $modx */
$modx->getService('error', 'error.modError');
$miniShop2 = $modx->getService('minishop2');
$miniShop2->loadCustomClasses('payment');
// The texts of the payment module are in the miniShop2 lexicon
$modx->lexicon->load('minishop2:default');

$orderId = (string) ($_GET['orderId'] ?? '');

$handler = new PaynetEasy($modx->newObject(msPayment::class));

if (!ctype_digit($orderId) || !$handler->useDirectPage((int) $orderId)) {
    http_response_code(404);
    exit;
}

$neutralMessage = $modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message');

try {
    $paymentStatus = $handler->getPaymentStatus($orderId);
} catch (\Throwable $e) {
    $handler->logger->error('direct page > ' . $e->getMessage() . '; Order id: ' . $orderId);
    echo htmlspecialchars($neutralMessage, ENT_QUOTES, 'UTF-8');
    exit;
}

// The 3-D Secure form comes from the gateway as HTML.
if (isset($paymentStatus['html'])) {
    echo $paymentStatus['html'];
} else {
    // The gateway error text goes to the log only
    $handler->logger->error('direct page > ' . ($paymentStatus['error-message'] ?? 'no form') . '; Order id: ' . $orderId);
    echo htmlspecialchars($neutralMessage, ENT_QUOTES, 'UTF-8');
}
