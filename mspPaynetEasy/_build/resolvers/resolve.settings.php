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
    $cardFields = ["credit_card_number", "card_printed_name", "expire_month", "expire_year", "cvv2"];
    switch ($modx->event->name) {
        case "msOnBeforeAddToOrder":
            if (in_array($key, $cardFields, true)) {
                $modx->event->returnedValues["value"] = "";
            }
            break;
        case "msOnSubmitOrder":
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
                foreach (['msOnBeforeAddToOrder', 'msOnSubmitOrder'] as $cardEvent) {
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