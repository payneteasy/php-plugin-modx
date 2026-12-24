<?php

/** @var xPDOSimpleObject $object */
if ($object->xpdo) {
    /* @var modX $modx */
    $modx = $object->xpdo;

    /** @var array $options */
    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:

            $sql = "CREATE TABLE IF NOT EXISTS payneteasy_payments (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, paynet_order_id bigint unsigned NOT NULL, merchant_order_id int NOT NULL, created int unsigned NOT NULL DEFAULT 0)";
            $modx->query($sql);
            // Gateway ids do not fit into int: widen the column of tables created by older versions
            $modx->query("ALTER TABLE payneteasy_payments MODIFY paynet_order_id bigint unsigned NOT NULL");
            // The time of the mark of a card sale without an answer (tables of versions before 1.1.14)
            $createdColumn = $modx->query("SHOW COLUMNS FROM payneteasy_payments LIKE 'created'");
            if ($createdColumn && !$createdColumn->fetch(PDO::FETCH_ASSOC)) {
                $modx->query("ALTER TABLE payneteasy_payments ADD created int unsigned NOT NULL DEFAULT 0");
            }

            $payment = $modx->getObject(msPayment::class, ['class' => 'PaynetEasy']);

            if (!$payment) {
                $q = $modx->newObject(msPayment::class);
                $q->fromArray([
                    'name' => 'PaynetEasy Payment',
                    'rank' => 0,
                    'active' => 1,
                    'class' => 'PaynetEasy',
                    'logo' => '/mspPaynetEasy/logo.png',
                    'description' => 'PaynetEasy Payment'
                ]);
                $save = $q->save();
            }

            /* @var miniShop2 $miniShop2 */
            $miniShop2 = $modx->getService('minishop2');

            if ($miniShop2) {
                $miniShop2->addService(
                    'payment',
                    'PaynetEasy',
                    '{core_path}components/minishop2/custom/payment/payneteasy.class.php'
                );
            }

            // Card fields of the direct payment form must not be kept in the miniShop2
            // order storage (session, usually stored in the database). The plugin is
            // created here, at install and upgrade, and recreated with the current code.
            $cardPluginName = 'PaynetEasyCardFields';
            if ($existingCardPlugin = $modx->getObject('modPlugin', ['name' => $cardPluginName])) {
                $modx->removeCollection('modPluginEvent', ['pluginid' => $existingCardPlugin->get('id')]);
                $existingCardPlugin->remove();
            }
            $cardPlugin = $modx->newObject('modPlugin');
            $cardPlugin->set('name', $cardPluginName);
            $cardPlugin->set('description', 'PaynetEasy: keeps card data out of the order storage');
            $cardPlugin->set('plugincode', '
    $cardFields = ["credit_card_number", "card_printed_name", "expire_month", "expire_year", "cvv2", "payneteasy_card_token"];
    // The card form token of this session (32 hex characters), or null
    $sessionToken = isset($_SESSION["payneteasy_card_token"]) && is_string($_SESSION["payneteasy_card_token"]) && strlen($_SESSION["payneteasy_card_token"]) === 32
        ? $_SESSION["payneteasy_card_token"] : null;
    switch ($modx->event->name) {
        case "OnWebPagePrerender":
            // A page with the card fields gets a hidden token of this session after the card number
            // field: the order form is taken with a card only with it
            $output = $modx->resource ? $modx->resource->_output : "";
            if (is_string($output) && stripos($output, "credit_card_number") !== false
                    && preg_match("/<input\b[^>]*(?<![\w-])name\s*=\s*[\x22\x27]?credit_card_number(?![\w-])[^>]*>/i", $output, $match, PREG_OFFSET_CAPTURE)) {
                if ($sessionToken === null) {
                    $sessionToken = bin2hex(random_bytes(16));
                    $_SESSION["payneteasy_card_token"] = $sessionToken;
                }
                $end = $match[0][1] + strlen($match[0][0]);
                $modx->resource->_output = substr($output, 0, $end)
                    . "<input type=\x22hidden\x22 name=\x22payneteasy_card_token\x22 value=\x22" . $sessionToken . "\x22>"
                    . substr($output, $end);
            }
            break;
        case "msOnBeforeAddToOrder":
            if (in_array($key, $cardFields, true)) {
                $modx->event->returnedValues["value"] = "";
            }
            break;
        case "msOnSubmitOrder":
            // An order with the direct card payment is taken only from the order form of this session
            // (with its token): otherwise no order is created and the customer keeps the cart. A session
            // without a token (no page of it got one) is taken as before; the payment handler logs it.
            $paymentId = is_array($data) && isset($data["payment"]) && is_scalar($data["payment"]) ? (int) $data["payment"] : 0;
            if ($paymentId <= 0 && isset($order) && is_object($order) && method_exists($order, "get")) {
                $stored = $order->get();
                $paymentId = is_array($stored) && isset($stored["payment"]) && is_scalar($stored["payment"]) ? (int) $stored["payment"] : 0;
            }
            if ($sessionToken !== null && $paymentId > 0 && (string) $modx->getOption("ms2_payment_payneteasy_payment_method") === "direct") {
                $payment = $modx->getObject("msPayment", ["id" => $paymentId]);
                $given = $_POST["payneteasy_card_token"] ?? null;
                if ($payment && $payment->get("class") === "PaynetEasy"
                        && !(is_string($given) && hash_equals($sessionToken, $given))) {
                    $modx->lexicon->load("minishop2:default");
                    $text = $modx->lexicon("ms2_payment_payneteasy_unsuccessful_payment_message");
                    $modx->event->output($text !== "ms2_payment_payneteasy_unsuccessful_payment_message" ? $text : "Unsuccessful payment");
                    break;
                }
            }
            if (is_array($data)) {
                foreach ($cardFields as $field) {
                    unset($data[$field]);
                }
                $modx->event->returnedValues["data"] = $data;
            }
            break;
    }
');
            $cardPlugin->set('disabled', 0);
            if ($cardPlugin->save()) {
                foreach (['msOnBeforeAddToOrder', 'msOnSubmitOrder', 'OnWebPagePrerender'] as $cardEvent) {
                    $pluginEvent = $modx->newObject('modPluginEvent');
                    $pluginEvent->set('pluginid', $cardPlugin->get('id'));
                    $pluginEvent->set('event', $cardEvent);
                    $pluginEvent->save();
                }
                $modx->cacheManager->refresh();
            } else {
                $modx->log(modX::LOG_LEVEL_ERROR, 'Could not save plugin ' . $cardPluginName);
            }
            break;

        case xPDOTransport::ACTION_UNINSTALL:

            $sql = "DROP TABLE `payneteasy_payments`";
            $modx->query($sql);

            $miniShop2 = $modx->getService('minishop2');
            $miniShop2->removeService(
                'payment',
                'PaynetEasy'
            );
            $payment = $modx->getObject(msPayment::class, ['class' => 'PaynetEasy']);
            if ($payment) {
                $payment->remove();
            }
            // Only the settings of this module
            $modx->removeCollection(modSystemSetting::class, ['key:LIKE' => 'ms2\_payment\_payneteasy\_%']);
            break;
    }
}
return true;