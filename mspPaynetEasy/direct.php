<?php

// Shows the 3-D Secure page of a direct payment. Runs inside MODX, shows the form once,
// only in the session the payment was started in, while the permission is not expired.
const MODX_API_MODE = true;

require dirname(__DIR__) . '/index.php';

/** @var modX $modx */
$modx->getService('error', 'error.modError');
$miniShop2 = $modx->getService('minishop2');
$miniShop2->loadCustomClasses('payment');
// The texts of the payment module are in the miniShop2 lexicon
$modx->lexicon->load('minishop2:default');

$orderId = (string) ($_GET['orderId'] ?? '');

try {
    $handler = new PaynetEasy($modx->newObject(msPayment::class));
} catch (\Throwable $e) {
    $modx->log(modX::LOG_LEVEL_ERROR, 'PaynetEasy: the payment handler was not created (' . get_class($e) . ')');
    header('Cache-Control: no-store');
    die(htmlspecialchars($modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message'), ENT_QUOTES, 'UTF-8'));
}

// The permission names the sale it was given for: only the challenge of that sale is shown
$attemptId = ctype_digit($orderId) ? $handler->getDirectPageAttempt((int) $orderId) : '';
if ($attemptId === '') {
    http_response_code(404);
    exit;
}

// A page that asks the browser to come back in a few seconds: the form is not ready yet. After
// 20 checks (about a minute) the return page takes over with its own limited wait.
$checks = isset($_GET['checks']) && is_scalar($_GET['checks']) && ctype_digit((string) $_GET['checks'])
    ? min((int) $_GET['checks'], 20) : 0;
$waitPage = function () use ($orderId, $checks, $handler, $modx) {
    if ($checks >= 20) {
        $modx->sendRedirect($handler->getReturnUrl((int) $orderId));
        return;
    }
    $self = '/mspPaynetEasy/direct.php?orderId=' . (int) $orderId . '&checks=' . ($checks + 1);
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="3;url='
        . htmlspecialchars($self, ENT_QUOTES, 'UTF-8') . '"></head><body><p>Please wait, the payment is being processed...</p></body></html>';
};

// The gateway is asked at most once per window for the order (this page, the return page and its
// refresh together): within it the page asks the browser to come back
if (!$handler->claimWindow('o:' . (int) $orderId)) {
    $waitPage();
    exit;
}

try {
    $paymentStatus = $handler->getPaymentStatus($orderId, $attemptId);
} catch (\Throwable $e) {
    // The permission is kept: the page asks the gateway again
    $handler->logger->error('direct page > ' . $e->getMessage() . '; Order id: ' . $orderId);
    $waitPage();
    exit;
}

$html = (string) ($paymentStatus['html'] ?? '');
$status = trim((string) ($paymentStatus['status'] ?? ''));

if ($html !== '' && !$handler->mayShowChallenge((int) $orderId, $paymentStatus)) {
    // The order is paid, closed, changed, or another payment covers it (or this cannot be read
    // now): the form is not shown, the return page shows the result
    $handler->forgetDirectPage((int) $orderId);
    $modx->sendRedirect($handler->getReturnUrl((int) $orderId));
} elseif ($html !== '') {
    // The 3-D Secure form comes from the gateway as HTML; it is shown once
    $handler->forgetDirectPage((int) $orderId);
    echo $html;
} elseif ($status === 'processing') {
    // The gateway has not prepared the form yet
    $waitPage();
} else {
    // A final result without a form: the return page records it and opens the result page
    $handler->forgetDirectPage((int) $orderId);
    if ($status === '') {
        // The gateway error text goes to the log only
        $handler->logger->error('direct page > ' . ($paymentStatus['error-message'] ?? 'no form') . '; Order id: ' . $orderId);
    }
    $modx->sendRedirect($handler->getReturnUrl((int) $orderId));
}
