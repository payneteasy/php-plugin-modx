<?php

$newBasePaymentHandler = dirname(__FILE__, 3) . '/handlers/mspaymenthandler.class.php';
$oldBasePaymentHandler = dirname(__FILE__, 3) . '/model/minishop2/mspaymenthandler.class.php';

if (!class_exists('msPaymentInterface')) {
    if (file_exists($newBasePaymentHandler)) {
        require_once $newBasePaymentHandler;
    } else {
        require_once $oldBasePaymentHandler;
    }
}

require_once realpath($_SERVER["DOCUMENT_ROOT"]) . '/mspPaynetEasy/vendor/autoload.php';

use \Payneteasy\Classes\Api\PaynetApi,
    \Payneteasy\Classes\Common\PaynetEasyLogger,
    \Payneteasy\Classes\Exception\PaynetEasyException;

class PaynetEasy extends msPaymentHandler implements msPaymentInterface
{

    private msOrder $order;
    public PaynetEasyLogger $logger;
    // The last receive() got no final result (see isResultPending())
    private bool $resultPending = false;

    // True when the last receive() found a card sale whose answer was lost
    private bool $resultUnknown = false;

    // True when the last receive() did not finish its work (the order was locked by another
    // request, the gateway or the database failed): a gateway notification must come again
    private bool $retryCallback = false;

    // True when the last receive() left the order unchanged because another payment attempt of
    // the order has no final result yet: the customer waits, the notification is processed
    private bool $otherAttemptOpen = false;

    // Deadline (microtime) and count of the gateway status requests of one check of an order
    private ?float $statusDeadline = null;
    private int $statusRequests = 0;

    // The paying attempt recorded by this request, the attempts of an order with several of them
    // whose approval is applied, and the extra approvals noted once it is recorded
    private string $recordedPaidAttempt = '';
    private array $payingAttemptIds = [];
    private array $extraPayments = [];

    // Gateway id of a processing sale of the last receive() whose status carries the 3-D Secure form
    private string $challengeAttempt = '';

    // The request is a gateway notification (callback=1), and the last receive() found that it
    // does not name a payment attempt of the order
    private bool $isCallback = false;
    private bool $foreignCallback = false;

    /**
     * PaynetEasy constructor.
     *
     * This method initiates the PaynetEasy object by merging the default configuration with the user defined configurations.
     *
     * @param xPDOObject $object The xPDOObject from the modx system.
     * @param array $config User defined configuration array.
     */
    public function __construct(xPDOObject $object, $config = [])
    {
        parent::__construct($object, $config);

        $resultConfig  = [];
        $settings = [
            'live_url',
            'sandbox_url',
            'login',
            'control_key',
            'endpoint_id',
            'payment_method',
            'sandbox',
            'logging',
            'three_d_secure',
            'default_country',
            'currency',
            'success_id',
            'failure_id'
        ];

        foreach ($settings as $setting) {
            $resultConfig[$setting] = $this->modx->getOption('ms2_payment_payneteasy_' . $setting);
        }

        $this->config = array_merge($resultConfig, $config);

        $this->setPayneteasyLogger();

        // Card fields must not stay in the order storage of the session
        // (values stored before the card fields plugin was installed).
        // The plugin itself is created by the installer, not here.
        foreach (['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2', 'payneteasy_card_token'] as $field) {
            if (isset($_SESSION['minishop2']['order'][$field])) {
                unset($_SESSION['minishop2']['order'][$field]);
            }
        }
    }


    /**
     * Name of a database lock of this shop: database locks are shared by all
     * sites of the database server.
     */
    private function getLockName(string $suffix): string
    {
        return 'payneteasy_' . $this->shopHash() . '_' . $suffix;
    }


    /**
     * Short hash of this shop (database and table prefix): names of locks and cache entries that
     * may be shared by several sites.
     */
    private function shopHash(): string
    {
        $shop = $this->modx->getOption('dbname') . '|' . $this->modx->getOption('table_prefix');

        return substr(sha1($shop), 0, 16);
    }


    private function getLock(string $name, int $timeout): bool
    {
        $stmt = $this->modx->query('SELECT GET_LOCK(' . $this->modx->quote($name) . ', ' . $timeout . ')');
        if (!$stmt) {
            return false;
        }
        $locked = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();

        return $locked;
    }


    private function releaseLock(string $name): void
    {
        $stmt = $this->modx->query('SELECT RELEASE_LOCK(' . $this->modx->quote($name) . ')');
        if ($stmt) {
            $stmt->closeCursor();
        }
    }


    /**
     * Send method.
     *
     * This method is used to create a new order and send it to the payment gateway.
     * It then logs the response and returns the payment URL to the user.
     *
     * @param msOrder $order An instance of the order that needs to be sent to the gateway.
     * @return array|string Either the URL of the payment gateway or an error message.
     */
    public function send(msOrder $order)
    {
        $this->order = $order;

        $this->logger->setOption('additionalCommonText', 'payment-' . rand(1111, 9999));

        // Two requests for one order (a repeated submit, the return page, the gateway
        // notification) do not check and start its payment at the same time
        $lockName = $this->getLockName('order_' . (int) $this->order->get('id'));
        $locked = false;

        try {
            $returnUrl = $this->getReturnUrl((int) $this->order->get('id'));

            $locked = $this->getLock($lockName, 10);
            if (!$locked) {
                // Another request works with the payment of the order: no new sale
                $this->logger->error(__FUNCTION__ . ' > the order is being processed by another request; Order id: ' . $this->order->get('id'));
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $returnUrl
                ]);
            }

            // The order may have been changed while waiting for the lock: read it again. Without
            // a fresh order nothing is decided: no sale
            $freshOrder = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);
            if (!$freshOrder) {
                $this->logger->error(__FUNCTION__ . ' > the order was not read again; no sale is sent; Order id: ' . $this->order->get('id'));
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $returnUrl
                ]);
            }
            $this->order = $freshOrder;

            // An order that is or was paid (also recorded meanwhile by a concurrent request) gets no
            // new sale: the return page shows its result. An order whose payment is in progress is
            // not paid a second time.
            $statusNew = $this->modx->getOption('ms2_status_new', null, 1) ?: 1;
            $processingObject = $this->modx->getObject('msOrderStatus', ['rank' => 7777]);
            $processingStatus = $processingObject ? (int) $processingObject->get('id') : 0;
            try {
                $wasPaid = $this->wasOrderPaid();
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $this->order->get('id'));
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $returnUrl
                ]);
            }
            if ($wasPaid) {
                return $this->success('', [
                    'redirect' => $returnUrl,
                    'msorder' => $this->order->get('id')
                ]);
            }
            $inProgress = $processingStatus > 0 && (int) $this->order->get('status') === $processingStatus;
            if ($this->order->get('status') > $statusNew && !$inProgress) {
                throw new \Exception($this->modx->lexicon('ms2_err_status_wrong'));
            }

            // A card sale of the order got no answer: it may have been made, no new sale
            // (the gateway is asked for it by the order number first). A sale found there is the
            // payment of the order: the return page shows its result, no new sale is sent.
            // A parallel request may have attached it meanwhile: a mark that is gone while an attempt
            // with a gateway id exists is a found sale too.
            // A mark that stays, or that cannot be read, means that the result is not known.
            try {
                if ($this->hasUnknownAttempt((int) $this->order->get('id'))
                        && ($this->resolveLostSale($this->order, true)
                            || (!$this->hasUnknownAttempt((int) $this->order->get('id')) && $this->hasAttemptWithGatewayId((int) $this->order->get('id'))))) {
                    return $this->success('', [
                        'redirect' => $returnUrl,
                        'msorder' => $this->order->get('id')
                    ]);
                }
                $markStays = $this->hasUnknownAttempt((int) $this->order->get('id'));
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $this->order->get('id'));
                $markStays = true;
            }
            if ($markStays) {
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $returnUrl
                ]);
            }

            // The order has a payment already: the status of every attempt decides. A new sale is
            // sent only when each attempt is a confirmed decline of its sale.
            try {
                $attemptIds = $this->getAttemptIds((int) $this->order->get('id'));
            } catch (\Throwable $e) {
                // The attempts could not be read: no sale, the result is not known
                $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $this->order->get('id'));
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $returnUrl
                ]);
            }
            if ($attemptIds) {
                $statuses = $this->readAttemptStatuses((int) $this->order->get('id'), $attemptIds);
                $open = [];
                $processing = false;
                foreach ($statuses as $attemptId => $attempt) {
                    $attemptStatus = $attempt === null ? '' : trim((string) ($attempt['status'] ?? ''));
                    if ($attemptStatus === 'approved') {
                        // The return page records the payment and shows the result
                        return $this->success('', [
                            'redirect' => $returnUrl,
                            'msorder' => $this->order->get('id')
                        ]);
                    }
                    if (!in_array($attemptStatus, ['declined', 'filtered', 'error'], true)) {
                        $open[] = (string) $attemptId;
                        $processing = $processing || $attemptStatus === 'processing';
                    }
                }

                // Only the newest attempt is processing: the customer goes back to the payment form
                // of that sale or to its 3-D Secure page while this session may still open it once.
                // A sale whose status names another amount or currency than the order has now is
                // not continued (an answer without them is not a mismatch).
                $newestId = (string) $attemptIds[0];
                $newest = $statuses[$newestId] ?? null;
                if ($open === [$newestId] && $processing) {
                    $previousAmount = trim((string) ($newest['amount'] ?? ''));
                    $previousCurrency = trim((string) ($newest['currency'] ?? ''));
                    if (($previousAmount !== '' && !$this->isPaidInFull(['amount' => $previousAmount, 'currency' => (string) ($this->config['currency'] ?: 'EUR')]))
                            || ($previousCurrency !== '' && strcasecmp($previousCurrency, (string) ($this->config['currency'] ?: 'EUR')) !== 0)) {
                        $this->logger->error(__FUNCTION__ . ' > the payment in progress is not for the amount or currency of the order; it is not continued; Order id: ' . $this->order->get('id'));
                        return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                            'redirect' => $returnUrl
                        ]);
                    }
                    // Only the form of the sale whose status was just read is opened again
                    $link = '';
                    if ($this->config['payment_method'] == 'form'
                            && (string) $this->getOrderProperty($this->order, 'payment_link_id', '') === $newestId) {
                        $link = (string) $this->getPaymentLink($this->order);
                    } elseif ($this->config['payment_method'] == 'direct' && $this->config['three_d_secure']
                            && $this->hasDirectPage((int) $this->order->get('id'), $newestId)) {
                        $link = $this->getDirectPageUrl((int) $this->order->get('id'), false);
                    }
                    return $this->success('', [
                        'redirect' => $link !== '' ? $link : $returnUrl,
                        'msorder' => $this->order->get('id')
                    ]);
                }
                if ($open) {
                    // A payment in progress: the return page says that it is being processed; any
                    // other open, unreadable or refunded attempt: the result is not known
                    if ($processing) {
                        return $this->success('', [
                            'redirect' => $returnUrl,
                            'msorder' => $this->order->get('id')
                        ]);
                    }
                    return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                        'redirect' => $returnUrl
                    ]);
                }
            }

            // An order in the processing status is not paid again: the return page reads its result
            if ($inProgress) {
                return $this->success('', [
                    'redirect' => $returnUrl,
                    'msorder' => $this->order->get('id')
                ]);
            }

            if (empty($payUrl = $this->getPayUrl())) {
                throw new \Exception($this->modx->lexicon('ms2_payment_payneteasy_url_fetch_error'));
            }

            // The sale is started: an unusable status answer sends the customer to the
            // return page, which asks the gateway again (the request is bounded in time)
            $statusFailed = false;
            $this->statusDeadline = microtime(true) + self::STATUS_CHECK_SECONDS;
            $this->statusRequests = 0;
            try {
                $paymentStatus = $this->getPaymentStatus($this->order->get('id'));
            } catch (\Exception $e) {
                $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $this->order->get('id'));
                $paymentStatus = [];
                $statusFailed = true;
            }

            // The payment form is created: when its status cannot be read now, the
            // customer still goes to the form (the return page checks the result later)
            if ($statusFailed && $this->config['payment_method'] == 'form' && !empty($payUrl['redirect-url'])) {
                // The link is kept with the gateway id of its sale
                if (!$this->setOrderProperty(['payment_link' => $payUrl['redirect-url'], 'payment_link_id' => trim((string) ($payUrl['paynet-order-id'] ?? ''))])) {
                    // Not stored: the form is not reopened from the order later
                    $this->logger->error(__FUNCTION__ . ' > the payment link was not stored; Order id: ' . $this->order->get('id'));
                }
                return $this->success('', [
                    'redirect' => $payUrl['redirect-url'],
                    'msorder' => $this->order->get('id')
                ]);
            }

            // A direct sale with 3-D Secure whose status cannot be read now: this session may open
            // the 3-D Secure page of that sale (it asks the gateway again), no new sale is needed.
            // Only a sale stored with the order; otherwise the return page finds it by the order number.
            $saleId = trim((string) ($payUrl['paynet-order-id'] ?? ''));
            $saleStored = false;
            if ($statusFailed && $this->config['payment_method'] == 'direct' && $this->config['three_d_secure'] && $saleId !== '') {
                try {
                    $saleStored = $this->hasAttemptWithId((int) $this->order->get('id'), $saleId);
                } catch (\Throwable $e) {
                    // The sale is started and cannot be checked now: the result is not known
                    $this->logger->error(__FUNCTION__ . ' > ' . $e->getMessage() . '; Order id: ' . $this->order->get('id'));
                    return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                        'redirect' => $returnUrl
                    ]);
                }
            }
            if ($saleStored) {
                return $this->success('', [
                    'redirect' => $this->getDirectPageUrl((int) $this->order->get('id'), true, $saleId),
                    'msorder' => $this->order->get('id')
                ]);
            }

            if (trim($paymentStatus['status'] ?? '') == 'processing') {
                if ($this->config['payment_method'] == 'form') {
                    if (!$this->setOrderProperty(['payment_link' => $payUrl['redirect-url'], 'payment_link_id' => trim((string) ($payUrl['paynet-order-id'] ?? ''))])) {
                        // Not stored: the form is not reopened from the order later
                        $this->logger->error(__FUNCTION__ . ' > the payment link was not stored; Order id: ' . $this->order->get('id'));
                    }
                    return $this->success('', [
                        'redirect' => $payUrl['redirect-url'],
                        'msorder' => $this->order->get('id')
                    ]);
                }
                elseif ($this->config['payment_method'] == 'direct') {
                    if ($this->config['three_d_secure']) {
                        return $this->success('', [
                            'redirect' => $this->getDirectPageUrl((int) $this->order->get('id'), true, trim((string) ($payUrl['paynet-order-id'] ?? ''))),
                            'msorder' => $this->order->get('id')
                        ]);
                    }
                }
            }

            // Any other outcome (approved or declined at once, direct payment
            // without 3-D Secure): the return page reads the status from the
            // gateway, updates the order and shows the result
            return $this->success('', [
                'redirect' => $returnUrl,
                'msorder' => $this->order->get('id')
            ]);
        } catch (\Throwable $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            // Handle exception and log error
            $this->logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $this->order->get('id') ?: ''
            ), $context);

            // Set parameters and context
            $params['msorder'] = (int) $this->order->get('id');

            // A card sale of the order may have been made (its answer was lost): the customer
            // goes to the return page, which says that the result is not known yet,
            // instead of a failure page that could make them pay a second time
            $unknown = false;
            try {
                $unknown = $params['msorder'] > 0 && $this->hasUnknownAttempt($params['msorder']);
            } catch (\Throwable $markError) {
                $this->logger->error(__FUNCTION__ . ' > the mark of the sale could not be read: ' . $markError->getMessage() . '; Order id: ' . $params['msorder']);
            }
            if ($unknown) {
                return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unknown_result_message'), [
                    'redirect' => $this->getReturnUrl($params['msorder'])
                ]);
            }

            // Get failure url page (the site start page when none is set)
            $failure = $this->modx->getOption('site_url');
            if ($id = $this->modx->getOption('ms2_payment_payneteasy_failure_id', null, 0)) {
                $failure = $this->modx->makeUrl(
                    $id,
                    $this->order->get('context'),
                    $params,
                    'full'
                );
            }

            return $this->error($this->modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message'), [
                'redirect' => $failure
            ]);
        } finally {
            $this->statusDeadline = null;
            if ($locked) {
                $this->releaseLock($lockName);
            }
        }
    }

    private function getCountries(): array
    {
        $countries = [
            ['AF', 'Afghanistan'],
            ['AX', 'Aland Islands'],
            ['AL', 'Albania'],
            ['DZ', 'Algeria'],
            ['AS', 'American Samoa'],
            ['AD', 'Andorra'],
            ['AO', 'Angola'],
            ['AI', 'Anguilla'],
            ['AQ', 'Antarctica'],
            ['AG', 'Antigua And Barbuda'],
            ['AR', 'Argentina'],
            ['AM', 'Armenia'],
            ['AW', 'Aruba'],
            ['AU', 'Australia'],
            ['AT', 'Austria'],
            ['AZ', 'Azerbaijan'],
            ['BS', 'Bahamas'],
            ['BH', 'Bahrain'],
            ['BD', 'Bangladesh'],
            ['BB', 'Barbados'],
            ['BY', 'Belarus'],
            ['BE', 'Belgium'],
            ['BZ', 'Belize'],
            ['BJ', 'Benin'],
            ['BM', 'Bermuda'],
            ['BT', 'Bhutan'],
            ['BO', 'Bolivia'],
            ['BA', 'Bosnia And Herzegovina'],
            ['BW', 'Botswana'],
            ['BV', 'Bouvet Island'],
            ['BR', 'Brazil'],
            ['IO', 'British Indian Ocean Territory'],
            ['BN', 'Brunei Darussalam'],
            ['BG', 'Bulgaria'],
            ['BF', 'Burkina Faso'],
            ['BI', 'Burundi'],
            ['KH', 'Cambodia'],
            ['CM', 'Cameroon'],
            ['CA', 'Canada'],
            ['CV', 'Cape Verde'],
            ['KY', 'Cayman Islands'],
            ['CF', 'Central African Republic'],
            ['TD', 'Chad'],
            ['CL', 'Chile'],
            ['CN', 'China'],
            ['CX', 'Christmas Island'],
            ['CC', 'Cocos (Keeling) Islands'],
            ['CO', 'Colombia'],
            ['KM', 'Comoros'],
            ['CG', 'Congo'],
            ['CD', 'Congo, Democratic Republic'],
            ['CK', 'Cook Islands'],
            ['CR', 'Costa Rica'],
            ['CI', 'Cote DIvoire'],
            ['HR', 'Croatia'],
            ['CU', 'Cuba'],
            ['CY', 'Cyprus'],
            ['CZ', 'Czech Republic'],
            ['DK', 'Denmark'],
            ['DJ', 'Djibouti'],
            ['DM', 'Dominica'],
            ['DO', 'Dominican Republic'],
            ['EC', 'Ecuador'],
            ['EG', 'Egypt'],
            ['SV', 'El Salvador'],
            ['GQ', 'Equatorial Guinea'],
            ['ER', 'Eritrea'],
            ['EE', 'Estonia'],
            ['ET', 'Ethiopia'],
            ['FK', 'Falkland Islands (Malvinas)'],
            ['FO', 'Faroe Islands'],
            ['FJ', 'Fiji'],
            ['FI', 'Finland'],
            ['FR', 'France'],
            ['GF', 'French Guiana'],
            ['PF', 'French Polynesia'],
            ['TF', 'French Southern Territories'],
            ['GA', 'Gabon'],
            ['GM', 'Gambia'],
            ['GE', 'Georgia'],
            ['DE', 'Germany'],
            ['GH', 'Ghana'],
            ['GI', 'Gibraltar'],
            ['GR', 'Greece'],
            ['GL', 'Greenland'],
            ['GD', 'Grenada'],
            ['GP', 'Guadeloupe'],
            ['GU', 'Guam'],
            ['GT', 'Guatemala'],
            ['GG', 'Guernsey'],
            ['GN', 'Guinea'],
            ['GW', 'Guinea-Bissau'],
            ['GY', 'Guyana'],
            ['HT', 'Haiti'],
            ['HM', 'Heard Island & Mcdonald Islands'],
            ['VA', 'Holy See (Vatican City State)'],
            ['HN', 'Honduras'],
            ['HK', 'Hong Kong'],
            ['HU', 'Hungary'],
            ['IS', 'Iceland'],
            ['IN', 'India'],
            ['ID', 'Indonesia'],
            ['IR', 'Iran, Islamic Republic Of'],
            ['IQ', 'Iraq'],
            ['IE', 'Ireland'],
            ['IM', 'Isle Of Man'],
            ['IL', 'Israel'],
            ['IT', 'Italy'],
            ['JM', 'Jamaica'],
            ['JP', 'Japan'],
            ['JE', 'Jersey'],
            ['JO', 'Jordan'],
            ['KZ', 'Kazakhstan'],
            ['KE', 'Kenya'],
            ['KI', 'Kiribati'],
            ['KR', 'Korea'],
            ['KW', 'Kuwait'],
            ['KG', 'Kyrgyzstan'],
            ['LA', 'Lao Peoples Democratic Republic'],
            ['LV', 'Latvia'],
            ['LB', 'Lebanon'],
            ['LS', 'Lesotho'],
            ['LR', 'Liberia'],
            ['LY', 'Libyan Arab Jamahiriya'],
            ['LI', 'Liechtenstein'],
            ['LT', 'Lithuania'],
            ['LU', 'Luxembourg'],
            ['MO', 'Macao'],
            ['MK', 'Macedonia'],
            ['MG', 'Madagascar'],
            ['MW', 'Malawi'],
            ['MY', 'Malaysia'],
            ['MV', 'Maldives'],
            ['ML', 'Mali'],
            ['MT', 'Malta'],
            ['MH', 'Marshall Islands'],
            ['MQ', 'Martinique'],
            ['MR', 'Mauritania'],
            ['MU', 'Mauritius'],
            ['YT', 'Mayotte'],
            ['MX', 'Mexico'],
            ['FM', 'Micronesia, Federated States Of'],
            ['MD', 'Moldova'],
            ['MC', 'Monaco'],
            ['MN', 'Mongolia'],
            ['ME', 'Montenegro'],
            ['MS', 'Montserrat'],
            ['MA', 'Morocco'],
            ['MZ', 'Mozambique'],
            ['MM', 'Myanmar'],
            ['NA', 'Namibia'],
            ['NR', 'Nauru'],
            ['NP', 'Nepal'],
            ['NL', 'Netherlands'],
            ['AN', 'Netherlands Antilles'],
            ['NC', 'New Caledonia'],
            ['NZ', 'New Zealand'],
            ['NI', 'Nicaragua'],
            ['NE', 'Niger'],
            ['NG', 'Nigeria'],
            ['NU', 'Niue'],
            ['NF', 'Norfolk Island'],
            ['MP', 'Northern Mariana Islands'],
            ['NO', 'Norway'],
            ['OM', 'Oman'],
            ['PK', 'Pakistan'],
            ['PW', 'Palau'],
            ['PS', 'Palestinian Territory, Occupied'],
            ['PA', 'Panama'],
            ['PG', 'Papua New Guinea'],
            ['PY', 'Paraguay'],
            ['PE', 'Peru'],
            ['PH', 'Philippines'],
            ['PN', 'Pitcairn'],
            ['PL', 'Poland'],
            ['PT', 'Portugal'],
            ['PR', 'Puerto Rico'],
            ['QA', 'Qatar'],
            ['RE', 'Reunion'],
            ['RO', 'Romania'],
            ['RU', 'Russian Federation'],
            ['RU', 'Russia'],
            ['RW', 'Rwanda'],
            ['BL', 'Saint Barthelemy'],
            ['SH', 'Saint Helena'],
            ['KN', 'Saint Kitts And Nevis'],
            ['LC', 'Saint Lucia'],
            ['MF', 'Saint Martin'],
            ['PM', 'Saint Pierre And Miquelon'],
            ['VC', 'Saint Vincent And Grenadines'],
            ['WS', 'Samoa'],
            ['SM', 'San Marino'],
            ['ST', 'Sao Tome And Principe'],
            ['SA', 'Saudi Arabia'],
            ['SN', 'Senegal'],
            ['RS', 'Serbia'],
            ['SC', 'Seychelles'],
            ['SL', 'Sierra Leone'],
            ['SG', 'Singapore'],
            ['SK', 'Slovakia'],
            ['SI', 'Slovenia'],
            ['SB', 'Solomon Islands'],
            ['SO', 'Somalia'],
            ['ZA', 'South Africa'],
            ['GS', 'South Georgia And Sandwich Isl.'],
            ['ES', 'Spain'],
            ['LK', 'Sri Lanka'],
            ['SD', 'Sudan'],
            ['SR', 'Suriname'],
            ['SJ', 'Svalbard And Jan Mayen'],
            ['SZ', 'Swaziland'],
            ['SE', 'Sweden'],
            ['CH', 'Switzerland'],
            ['SY', 'Syrian Arab Republic'],
            ['TW', 'Taiwan'],
            ['TJ', 'Tajikistan'],
            ['TZ', 'Tanzania'],
            ['TH', 'Thailand'],
            ['TL', 'Timor-Leste'],
            ['TG', 'Togo'],
            ['TK', 'Tokelau'],
            ['TO', 'Tonga'],
            ['TT', 'Trinidad And Tobago'],
            ['TN', 'Tunisia'],
            ['TR', 'Turkey'],
            ['TM', 'Turkmenistan'],
            ['TC', 'Turks And Caicos Islands'],
            ['TV', 'Tuvalu'],
            ['UG', 'Uganda'],
            ['UA', 'Ukraine'],
            ['AE', 'United Arab Emirates'],
            ['GB', 'United Kingdom'],
            ['US', 'United States'],
            ['UM', 'United States Outlying Islands'],
            ['UY', 'Uruguay'],
            ['UZ', 'Uzbekistan'],
            ['VU', 'Vanuatu'],
            ['VE', 'Venezuela'],
            ['VN', 'Viet Nam'],
            ['VG', 'Virgin Islands, British'],
            ['VI', 'Virgin Islands, U.S.'],
            ['WF', 'Wallis And Futuna'],
            ['EH', 'Western Sahara'],
            ['YE', 'Yemen'],
            ['ZM', 'Zambia'],
            ['ZW', 'Zimbabwe']
        ];
        return $countries;
    }


    /**
     * Gets the payment URL for the redirect.
     *
     * @return string Payment URL.
     */
    private function getPayUrl(): array
    {
        $profile = $this->order->getOne('UserProfile');
        $contacts = $this->order->Address;
        $customerEmail = $profile->get('email')?:$contacts->email;
        $profilePhone = $profile->get('phone')?:$profile->get('mobilephone');
        $customerPhone = $profilePhone?:$contacts->phone;
        $customerFullName = $profile->get('fullname')?:$contacts->receiver;
        $customerFullName = explode(' ', $customerFullName);
        $customerFirstname = $customerFullName[0];
        $customerLastname = $customerFullName[1] ?? '';
        $customerAddress1 = $contacts->street . ' ' . $contacts->building . ', ' . $contacts->room;
        $customerCity = $profile->get('city')?:$contacts->city;
        $customerZip = $profile->get('zip')?:$contacts->index;
        $customerCountry = $contacts->country??$profile->get('country');
        $cost = $this->getOrderAmount();

        $countries = $this->getCountries();

        foreach ($countries as $country) {
            if (isset($customerCountry) && mb_strtolower($customerCountry) == mb_strtolower($country[1])) {
                $country_iso = $country[0];
            }
        }

        // Return url: the gateway and the customer come back to it with the order id and the token
        $returnUrl = $this->getReturnUrl((int) $this->order->get('id'));

        // The card is taken only from a request over https: it is never sent on in clear text
        if ($this->config['payment_method'] == 'direct' && !$this->isHttpsRequest()) {
            throw new \Exception('The card form was sent without https; no sale is sent');
        }

        // The card is taken only from the order form of this session: the form carries the token the
        // card fields plugin put into it (another site cannot send a card on behalf of the customer).
        // A session without a token (the plugin did not run in it: files copied without the package
        // installer, card fields not in the page output, a full-page cache) is taken as before.
        if ($this->config['payment_method'] == 'direct') {
            if ($this->getSessionCardToken() === null) {
                $this->logger->debug(__FUNCTION__ . ' > the card fields plugin did not run in this session, the card form is taken without its token; Order id: ' . $this->order->get('id'));
            } elseif (!$this->hasCardFormToken()) {
                throw new \Exception('The card form was sent without the token of this session; no sale is sent');
            }
        }

        $payneteasy_card_number       = $_POST['credit_card_number']??'';
        $payneteasy_card_expiry_month = $_POST['expire_month']??'';
        $payneteasy_card_expiry_year  = $_POST['expire_year']??'';
        $payneteasy_card_name         = $_POST['card_printed_name']??'';
        $payneteasy_card_cvv          = $_POST['cvv2']??'';

        $card_data = [
            'credit_card_number' => $payneteasy_card_number??'',
            'card_printed_name' => $payneteasy_card_name??'',
            'expire_month' => $payneteasy_card_expiry_month??'',
            'expire_year' => $payneteasy_card_expiry_year??'',
            'cvv2' => $payneteasy_card_cvv??'',
        ];

        $data = [
            'client_orderid' => (string)$this->order->get('id'),
            'order_desc' => 'Order # ' . $this->order->get('id'),
            'amount' => $cost,
            // ISO 4217 code from the plugin settings. The miniShop2 lexicon holds a
            // display label (e.g. "руб."), or its key when the lexicon is not loaded.
            'currency' => strtoupper($this->config['currency'] ?: 'EUR'),
            'address1' => $customerAddress1?:$profile->get('address'),
            'city' => $customerCity,
            'zip_code' => $customerZip,
            'country' => $country_iso??$this->config['default_country'],
            'phone'      => $customerPhone,
            'email'      => $customerEmail,
            'ipaddress' => $_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $customerFirstname,
            'last_name'  => $customerLastname,
            'redirect_success_url' => $returnUrl,
            'redirect_fail_url' => $returnUrl,
            'redirect_url' => $returnUrl,
            // The notification of the gateway is told apart from the customer return by this flag
            'server_callback_url' => $returnUrl . '&callback=1',
        ];
        $data['control'] = $this->signPaymentRequest($data, $this->config['endpoint_id'], $this->config['control_key']);

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - INPUT: ', [
            'arguments' => [
                'orderId' => $this->order->get('id'),
                'time' => time(),
                'cost' => $cost
            ]
        ]);

        $action_url = $this->config['live_url'];
        if ($this->config['sandbox'])
            $action_url = $this->config['sandbox_url'];


        $markerId = 0;

        if ($this->config['payment_method'] == 'form') {
            $response = $this->getPaynetApi()->saleForm(
                $data,
                $this->config['payment_method'],
                $this->config['sandbox'],
                $action_url,
                $this->config['endpoint_id']
            );
        } elseif ($this->config['payment_method'] == 'direct') {
            // The sale is marked before its request leaves: if the answer is lost, the order is
            // not paid again, and a signed gateway notification can still bring the id
            $this->ensurePaymentsTable();
            // Without the column of the mark time the mark is written as before
            $inserted = $this->hasCreatedColumn()
                ? $this->modx->prepare("INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id, created) VALUES (0, :merchant_order_id, :created)")
                    ->execute(['merchant_order_id' => (int) $this->order->get('id'), 'created' => time()])
                : $this->modx->prepare("INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id) VALUES (0, :merchant_order_id)")
                    ->execute(['merchant_order_id' => (int) $this->order->get('id')]);
            $markerId = (int) $this->modx->lastInsertId();
            if (!$inserted || $markerId <= 0) {
                // No mark, no sale: the answer could not be tied to the order
                throw new \Exception('The mark of the sale was not stored');
            }

            try {
                $response = $this->getPaynetApi()->saleDirect(
                    $data,
                    $this->config['payment_method'],
                    $this->config['sandbox'],
                    $action_url,
                    $this->config['endpoint_id']
                );
            } catch (\Throwable $e) {
                $context = method_exists($e, 'getContext') ? $e->getContext() : [];
                if (($context['request_sent'] ?? true) === false) {
                    // The request never left: there is no payment, the order can be paid again
                    $this->modx->exec("DELETE FROM payneteasy_payments WHERE id = " . $markerId . " AND paynet_order_id = 0");
                } else {
                    // No answer to the card sale: the card may have been charged. The mark stays,
                    // so no new sale is sent for the order; a signed gateway notification can
                    // still bring the id. The merchant sees a note in the order.
                    $this->setOrderProperty('payneteasy_unknown_result', 'No answer to the card payment request at ' . date('Y-m-d H:i:s') . '. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.');
                    $this->modx->log(modX::LOG_LEVEL_ERROR, 'PaynetEasy: no answer to the card payment request of order ' . (int) $this->order->get('id') . ', the result is not known');
                }
                throw $e;
            }
        }

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - OUTPUT: ', [
            'response' => self::gatewayLogFields((array) $response)
        ]);

        // A refused sale has no payment id: nothing to pay and nothing to track. The gateway
        // answered with an error of its own: the mark of the sale is removed; any other answer
        // without an id keeps it (the sale may exist).
        if (empty($response['paynet-order-id'])) {
            if ($markerId && in_array(trim((string) ($response['type'] ?? '')), ['validation-error', 'error'], true)) {
                $this->modx->exec("DELETE FROM payneteasy_payments WHERE id = " . $markerId . " AND paynet_order_id = 0");
            } elseif ($markerId) {
                $this->setOrderProperty('payneteasy_unknown_result', 'The gateway answered the card payment request without a payment id at ' . date('Y-m-d H:i:s') . '. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.');
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'PaynetEasy: an answer without a payment id for order ' . (int) $this->order->get('id'));
            }
            throw new \Exception($this->modx->lexicon('ms2_payment_payneteasy_url_fetch_error'));
        }

        $this->ensurePaymentsTable();
        if ($markerId) {
            // The mark of the sale gets its gateway id
            $updated = $this->modx->prepare("UPDATE payneteasy_payments SET paynet_order_id = :paynet_order_id WHERE id = :id AND paynet_order_id = 0");
            if (!$updated || !$updated->execute(['paynet_order_id' => $response['paynet-order-id'], 'id' => $markerId])) {
                // The sale exists, its id is not stored: the merchant can find it here
                $this->setOrderProperty('payneteasy_unrecorded_payment', 'The gateway payment id ' . preg_replace('/\D+/', '', (string) $response['paynet-order-id']) . ' was not stored.');
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'PaynetEasy: the gateway payment id of order ' . (int) $this->order->get('id') . ' was not stored');
            }
        } else {
            $sql = "INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id) VALUES (:paynet_order_id, :merchant_order_id)";
            // The order is the one this sale was sent for, not a value of the answer
            $stored = $this->modx->prepare($sql);
            if (!$stored || !$stored->execute(['paynet_order_id' => $response['paynet-order-id'], 'merchant_order_id' => (int) $this->order->get('id')])) {
                // The payment form exists but the sale could not be tied to the order: nobody is sent to pay it
                throw new \Exception('The payment of the order was not stored');
            }
        }

        return $response;
    }


    /**
     * Get order property.
     *
     * This method is used to retrieve a specific property of an order.
     *
     * @param msOrder    $order The order for which the property needs to be fetched.
     * @param string     $name Name of the property to be fetched.
     * @param mixed|null $default The default value to return if the property doesn't exist.
     * @return mixed|null The property value if found, else the default value.
     */
    /**
     * Gateway ids do not fit into int: widen the column of tables created by older versions.
     */
    private function ensurePaymentsTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $stmt = $this->modx->query("SHOW COLUMNS FROM payneteasy_payments LIKE 'paynet_order_id'");
        $column = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if ($column && stripos($column['Type'], 'bigint') !== 0) {
            $this->modx->exec("ALTER TABLE payneteasy_payments MODIFY paynet_order_id bigint unsigned NOT NULL");
        }

        // The attempts of an order are read in the order they were made
        $stmt = $this->modx->query("SHOW COLUMNS FROM payneteasy_payments LIKE 'id'");
        if ($stmt && !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->modx->exec("ALTER TABLE payneteasy_payments ADD id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY");
        }

        // The time of the mark of a card sale without an answer (0: a mark of an earlier version)
        $stmt = $this->modx->query("SHOW COLUMNS FROM payneteasy_payments LIKE 'created'");
        if ($stmt && !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->modx->exec("ALTER TABLE payneteasy_payments ADD created int unsigned NOT NULL DEFAULT 0");
        }
    }

    /**
     * Order total as it is sent to the gateway: two decimals, dot separator.
     */
    private function getOrderAmount(): string
    {
        return number_format((float) str_replace(',', '.', (string) $this->order->get('cost')), 2, '.', '');
    }

    /**
     * True, if the approved payment has the amount and the currency of the order.
     * The order may have been changed after the payment was started.
     */
    private function isPaidInFull(array $paymentStatus): bool
    {
        $amount   = trim((string) ($paymentStatus['amount'] ?? ''));
        $currency = trim((string) ($paymentStatus['currency'] ?? ''));

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
            return false;
        }

        return strcasecmp($currency, (string) ($this->config['currency'] ?: 'EUR')) === 0
            && (int) round((float) $amount * 100) === (int) round((float) $this->getOrderAmount() * 100);
    }


    private function getOrderProperty(msOrder $order, $name, $default = null)
    {
        $props = $order->get('properties');

        return isset($props['payments']['payneteasy'][$name]) ? $props['payments']['payneteasy'][$name] : $default;
    }


    /**
     * Set order property.
     *
     * This method is used to set a property for an order.
     * It handles both single and multiple property setting.
     *
     * @param string|array $name The name of the property or an array of properties to be set.
     * @param mixed|null   $value The value to be set for the property.
     * @return bool Whether the order was saved.
     */
    private function setOrderProperty($name, $value = null): bool
    {
        $newProperties = [];
        if (is_array($name)) {
            $newProperties = $name;
        } else {
            $newProperties[$name] = $value;
        }

        $orderProperties = $this->order->get('properties');

        if (isset($orderProperties['payments']['payneteasy'])) {
            $orderProperties['payments']['payneteasy'] = array_merge(
                $orderProperties['payments']['payneteasy'],
                $newProperties
            );
        }
        else {
            if (!is_array($orderProperties)) {
                $orderProperties = [];
            }
            $orderProperties['payments']['payneteasy'] = $newProperties;
        }

        $this->order->set('properties', $orderProperties);

        return (bool) $this->order->save();
    }


    /**
     * Get payment link.
     *
     * This method is used to retrieve the payment link for an order.
     * Returns a direct link for continue payment process of existing order
     *
     * @param msOrder $order The order for which the payment link needs to be fetched.
     * @return string The URL of the payment gateway.
     */
    public function getPaymentLink(msOrder $order)
    {
        return $this->getOrderProperty($order, 'payment_link');
    }


    /**
     * Receive method.
     *
     * This method is used to receive the status of a payment from the payment gateway.
     * Depending on the response, it changes the status of the order accordingly.
     *
     * @param msOrder $order The order for which the payment status needs to be fetched.
     * @param array $params Any additional parameters needed.
     *
     * @return bool True if the payment status is 'PAID', False otherwise.
     */
    public function receive(msOrder $order)
    {
        $this->order = $order;
        $this->resultPending = false;
        $this->resultUnknown = false;
        $this->retryCallback = false;
        $this->otherAttemptOpen = false;
        $this->recordedPaidAttempt = '';
        $this->payingAttemptIds = [];
        $this->extraPayments = [];
        $this->challengeAttempt = '';
        $this->foreignCallback = false;

        // The customer return and the gateway callback come at the same time:
        // one request at a time checks and changes an order.
        $lockName = $this->getLockName('order_' . (int) $this->order->get('id'));
        $locked = false;

        try {
            $locked = $this->getLock($lockName, 30);
            if (!$locked) {
                // The other request sets the status; answer with what the order has now
                $this->logger->error(__FUNCTION__ . ' > the order is being processed by another request; Order id: ' . $this->order->get('id'));

                $paid = $this->isOrderPaid();
                $this->resultPending = !$paid;
                $this->retryCallback = true;

                return $paid;
            }

            // The order may have been changed while waiting for the lock: read it again
            $freshOrder = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);
            if ($freshOrder) {
                $this->order = $freshOrder;
            }

            // One time budget and request count for every gateway status request of this check
            // (under the order lock)
            $this->statusDeadline = microtime(true) + self::STATUS_CHECK_SECONDS;
            $this->statusRequests = 0;

            // A signed notification may bring the gateway id of a card sale whose answer was lost
            try {
                $adopted = $this->adoptCallbackAttempt((int) $this->order->get('id'), $_REQUEST);
            } catch (\Throwable $e) {
                // The gateway could not be asked now: the sale may be approved, the customer waits
                $this->resultPending = true;
                throw $e;
            }

            try {
                // A request signed by the gateway names its payment: when it is a known attempt of
                // the order, the status of that attempt is used, otherwise the status of the last one
                $orderId = (int) $this->order->get('id');
                $namedId = $this->signedAttemptId($orderId, $_REQUEST);
                if ($namedId !== '' && !$this->hasAttemptWithId($orderId, $namedId)) {
                    $namedId = '';
                }
                // A gateway notification without a valid signature, or for a payment that is not an
                // attempt of the order (also after the lost-sale adoption), is refused: nothing is checked
                if ($this->isCallback && $namedId === '') {
                    $this->foreignCallback = true;
                    return false;
                }

                // Several attempts of the order: only two clear cases change it. The attempt a signed
                // request names must be readable; for a customer return every attempt is read.
                $attemptIds = $this->getAttemptIds($orderId);
                // The answer that confirmed a sale taken from the notification is not asked again
                $named = null;
                if ($namedId !== '') {
                    $named = $adopted !== null && trim((string) ($adopted['paynet-order-id'] ?? '')) === $namedId
                        ? $adopted : $this->getPaymentStatus($orderId, $namedId);
                }
                if (count($attemptIds) > 1) {
                    $paymentStatus = $this->severalAttempts($orderId, $named, $attemptIds);
                    if ($paymentStatus === null) {
                        // An order paid and moved on by the shop shows the paid result; a refunded
                        // or cancelled one does not
                        return !$this->isOrderClosed() && $this->wasOrderPaid();
                    }
                } else {
                    $paymentStatus = $named ?? $this->getPaymentStatus($orderId, '');
                }
            } catch (\Throwable $e) {
                // No usable answer from the gateway: the result is not known yet
                $this->resultPending = !$e instanceof \DomainException;
                throw $e;
            }
            $status = trim((string) ($paymentStatus['status'] ?? ''));

            // An outcome that is not decided yet (the bank or the gateway has no result): the
            // customer waits, the result comes with the next request or the notification
            if ($status === 'processing' || $status === 'unknown') {
                $this->resultPending = true;
            }
            if ($status === 'processing' && trim((string) ($paymentStatus['html'] ?? '')) !== '' && $this->mayResumeChallenge($paymentStatus)) {
                $this->challengeAttempt = trim((string) ($paymentStatus['paynet-order-id'] ?? ''));
            }

            // A sale without an answer has no result to apply
            if ($status === 'unknown') {
                $this->resultUnknown = true;
                return false;
            }

            // The last operation of the payment is a refund or a chargeback: a final answer that
            // leaves the order as it is; the merchant gets a note in the order
            if ($status === 'reversed') {
                $this->setOrderProperty('payneteasy_reversal', 'The last operation of the payment ' . preg_replace('/\D+/', '', (string) ($paymentStatus['paynet-order-id'] ?? '')) . ' is a refund or a chargeback. The order status was not changed: check the payment in the PaynetEasy merchant interface.');
                return $this->isOrderPaid();
            }

            if ($status === 'approved' && !$this->isPaidInFull($paymentStatus)) {
                $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;

                // An already paid order stays paid; an unpaid one is not marked paid
                if ((int) $this->order->get('status') === $paidStatus) return true;

                // The money is taken for another amount or currency: the merchant checks it
                $this->setOrderProperty('payneteasy_amount_mismatch', 'The payment ' . preg_replace('/\D+/', '', (string) ($paymentStatus['paynet-order-id'] ?? '')) . ' was approved for '
                    . preg_replace('/[^0-9.]/', '', (string) ($paymentStatus['amount'] ?? '')) . ' ' . preg_replace('/[^A-Za-z]/', '', (string) ($paymentStatus['currency'] ?? ''))
                    . ', which is not the total of the order. The order was not marked as paid: check the payment.');

                // The money is taken: the customer is told not to pay again
                $this->resultUnknown = true;

                // A final answer of the gateway: asking again does not change it
                throw new \DomainException('The approved payment does not match the order amount or currency');
            }

            $this->changePaymentStatus($status, $paymentStatus);

            // Several attempts: other approvals of the order total are extra payments once this one
            // is recorded. An order that could not be marked paid (e.g. closed by the shop) gets a
            // warning for every approval of the order total.
            if ($this->payingAttemptIds) {
                $payingId = preg_replace('/\D+/', '', (string) ($paymentStatus['paynet-order-id'] ?? ''));
                if ($this->recordedPaidAttempt !== '' && $this->recordedPaidAttempt === $payingId) {
                    foreach ($this->extraPayments as [$attemptId, $attempt, $attemptIds, $possibleWith]) {
                        if ($possibleWith === '') {
                            $this->noteExtraPayment($attemptId, $attempt, $attemptIds);
                        } else {
                            $this->notePossibleDuplicate($attemptId, $attempt, $attemptIds, $possibleWith);
                        }
                    }
                } elseif ($this->isOrderPaid()) {
                    // Paid meanwhile by another recorded approval: this one is an extra payment too
                    $recorded = (string) $this->getOrderProperty($this->order, 'paid_attempt', '');
                    if ($recorded !== '' && $recorded !== $payingId) {
                        $this->noteExtraPayment($payingId, $paymentStatus, $this->payingAttemptIds);
                        foreach ($this->extraPayments as [$attemptId, $attempt, $attemptIds, $possibleWith]) {
                            if ($possibleWith === '') {
                                $this->noteExtraPayment($attemptId, $attempt, $attemptIds);
                            } else {
                                $this->notePossibleDuplicate($attemptId, $attempt, $attemptIds, $recorded);
                            }
                        }
                    }
                } else {
                    foreach (array_merge([[$payingId, $paymentStatus, $this->payingAttemptIds, '']], $this->extraPayments) as [$attemptId, $attempt, $attemptIds, $possibleWith]) {
                        // Approvals confirmed in this request only
                        if ($possibleWith === '') {
                            $this->noteAttempt($attemptId, $attempt, $attemptIds, 'The payment ' . $attemptId . ' was approved, but the order could not be marked as paid: check the order and refund the payment if needed.');
                        }
                    }
                    // Not applied: the customer is told that the result is not known yet
                    $this->resultUnknown = true;
                    return false;
                }
            }

            if ($status === 'approved') return true;

        } catch (\Throwable $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            // Handle exception and log error
            $this->logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $this->order->get('id') ?: ''
            ), $context);

            // An error (network, gateway, unknown status) says nothing about the
            // payment: leave the order status unchanged.
            if (!$e instanceof \DomainException) {
                $this->retryCallback = true;
            }
        } finally {
            $this->statusDeadline = null;
            if ($locked) {
                $this->releaseLock($lockName);
            }
        }

        return false;
    }


    /**
     * True when the last receive() did not get a final result: the payment is in
     * progress or the gateway could not be asked. The customer waits, the result
     * comes with the next request or the gateway callback.
     */
    public function isResultPending(): bool
    {
        return $this->resultPending;
    }

    /**
     * True when the last receive() found a card sale of the order whose answer was lost:
     * the card may have been charged, the result comes only with the gateway notification.
     */
    public function isResultUnknown(): bool
    {
        return $this->resultUnknown;
    }

    /**
     * True when the last receive() did not finish: a gateway notification is answered so
     * that the gateway sends it again.
     */
    public function shouldRetryCallback(): bool
    {
        return $this->retryCallback;
    }

    /**
     * Marks the next receive() as one for a gateway notification (callback=1).
     */
    public function setCallback(bool $isCallback): void
    {
        $this->isCallback = $isCallback;
    }

    /**
     * True when the last receive() refused a gateway notification that does not name a payment
     * attempt of the order (or has no valid signature): it is answered with 400.
     */
    public function isForeignCallback(): bool
    {
        return $this->foreignCallback;
    }

    /**
     * Whether the 3-D Secure form of this processing sale may be shown again: as in send(), the
     * sale is for the amount and currency of the order (an answer without them is not a mismatch),
     * and the order is not paid, was not paid and is not closed (cancelled, refunded).
     */
    private function mayResumeChallenge(array $sale): bool
    {
        $amount = trim((string) ($sale['amount'] ?? ''));
        $currency = trim((string) ($sale['currency'] ?? ''));
        if (($amount !== '' && !$this->isPaidInFull(['amount' => $amount, 'currency' => (string) ($this->config['currency'] ?: 'EUR')]))
                || ($currency !== '' && strcasecmp($currency, (string) ($this->config['currency'] ?: 'EUR')) !== 0)) {
            return false;
        }
        try {
            return !$this->wasOrderPaid() && !$this->isOrderClosed();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * For the 3-D Secure page: whether the form of this processing sale may be shown (see
     * mayResumeChallenge(); also no stored approval of another attempt covers the order). Anything
     * that cannot be read means no.
     */
    public function mayShowChallenge(int $orderId, array $sale): bool
    {
        try {
            $order = $this->modx->getObject(msOrder::class, ['id' => $orderId], false);
            if (!$order) {
                return false;
            }
            $this->order = $order;
            if (!$this->mayResumeChallenge($sale)) {
                return false;
            }
            $saleId = trim((string) ($sale['paynet-order-id'] ?? ''));
            foreach ((array) $this->getOrderProperty($this->order, 'attempt_results', []) as $attemptId => $result) {
                if ((string) $attemptId !== $saleId && trim((string) ($result['status'] ?? '')) === 'approved' && $this->isPaidInFull((array) $result)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the order has the cancelled status or the refunded status of the module now.
     */
    private function isOrderClosed(): bool
    {
        $canceledStatus = (int) $this->modx->getOption('ms2_status_canceled', null, 4) ?: 4;
        $refundedObject = $this->modx->getObject('msOrderStatus', ['rank' => 8888]);
        $order = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);

        return $order && in_array((int) $order->get('status'), [$canceledStatus, $refundedObject ? (int) $refundedObject->get('id') : 0], true);
    }

    /**
     * Gateway id of a processing sale of the last receive() whose 3-D Secure form is ready
     * ('' without one): the return page opens it when this session may show it.
     */
    public function getChallengeAttempt(): string
    {
        return $this->challengeAttempt;
    }

    /**
     * True when the last receive() waits for the result of another payment attempt of the order:
     * the notification of the attempt it names is processed and is not sent again.
     */
    public function isWaitingForOtherAttempt(): bool
    {
        return $this->otherAttemptOpen;
    }

    /**
     * Whether the order has the paid status in the database now.
     */
    private function isOrderPaid(): bool
    {
        $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;
        $order = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);

        return $order && (int) $order->get('status') === $paidStatus;
    }

    /**
     * Whether the order has the paid status in the database now; a failed read is an error,
     * not "not paid" (the notification comes again).
     */
    private function readOrderPaid(): bool
    {
        $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;
        $order = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);
        if (!$order) {
            throw new \RuntimeException('The order was not read');
        }

        return (int) $order->get('status') === $paidStatus;
    }

    /**
     * Gets the order status from the PAYNETEASY API.
     *
     * $paynetOrderId: a known attempt of the order to check ('' for its last attempt).
     */
    public function getPaymentStatus($id_order, string $paynetOrderId = ''): array
    {
        $modx = $this->modx;
        $this->ensurePaymentsTable();

        // The given payment attempt of the order, or its last one
        $paynet_order_id = [];
        if ($paynetOrderId !== '') {
            if (!$this->hasAttemptWithId((int) $id_order, $paynetOrderId)) {
                throw new \Exception('The payment is not an attempt of the order');
            }
            $paynet_order_id = [['paynet_order_id' => $paynetOrderId]];
        } else {
            $sql = "SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id ORDER BY id DESC LIMIT 1";
            $statement = $modx->prepare($sql);
            // A failed read is not "no payment": it is asked again later
            if (!$statement || !$statement->execute(['merchant_order_id' => $id_order])) {
                throw new \Exception('The payment attempts of the order were not read');
            }
            $paynet_order_id = $statement->fetchAll(PDO::FETCH_ASSOC);
        }

        if (!isset($paynet_order_id[0]['paynet_order_id'])) {
            // Not a gateway problem: nothing to wait for
            throw new \DomainException('No payment was started for the order');
        }
        if ((string) $paynet_order_id[0]['paynet_order_id'] === '0') {
            // A card sale without an answer: its result is not known yet
            $this->resultUnknown = true;
            throw new \Exception('The result of the card sale is not known yet');
        }

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderInfo - INPUT: ', [
            'arguments' => [
                'orderId' => $id_order,
                'paynet_order_id' => $paynet_order_id[0]['paynet_order_id']
            ]
        ]);

        $data = [
            'login' => $this->config['login']??$modx->getConfig()['ms2_payment_payneteasy_login'],
            'client_orderid' => (string)$id_order,
            'orderid' => $paynet_order_id[0]['paynet_order_id'],
        ];
        $data['control'] = $this->signStatusRequest($data, $this->config['login']??$modx->getConfig()['ms2_payment_payneteasy_login'], $this->config['control_key']??$modx->getConfig()['ms2_payment_payneteasy_control_key']);

        $action_url = $this->config['live_url']??$modx->getConfig()['ms2_payment_payneteasy_live_url'];
        if ($this->config['sandbox']??$modx->getConfig()['ms2_payment_payneteasy_sandbox'])
            $action_url = $this->config['sandbox_url']??$modx->getConfig()['ms2_payment_payneteasy_sandbox_url'];

        $response = $this->statusApi()->status(
            $data,
            $this->config['payment_method']??$modx->getConfig()['ms2_payment_payneteasy_payment_method'],
            $this->config['sandbox']??$modx->getConfig()['ms2_payment_payneteasy_sandbox'],
            $action_url,
            $this->config['endpoint_id']??$modx->getConfig()['ms2_payment_payneteasy_endpoint_id']
        );

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderInfo - OUTPUT: ', [
            'response' => self::gatewayLogFields((array) $response)
        ]);

        return $this->checkStatusAnswer((array) $response, (string) $id_order, (string) $paynet_order_id[0]['paynet_order_id']);
    }

    /**
     * Client for a status request. Within a check with a deadline the request gets only the time
     * that is left of it and is counted against the requests of the check.
     */
    private function statusApi(): PaynetApi
    {
        $api = $this->getPaynetApi();
        if ($this->statusDeadline !== null) {
            $left = $this->statusDeadline - microtime(true);
            if ($left < 1) {
                throw new \Exception('The time of the status check is used up');
            }
            $api->setTimeout((int) ceil($left));
            $this->statusRequests++;
        }

        return $api;
    }

    /**
     * The status answer of a sale of the order, checked and read as the module uses it.
     */
    private function checkStatusAnswer(array $response, string $orderId, string $paynetOrderId): array
    {
        // An error answer to the status request says nothing about the sale (its own exception
        // class: such an attempt cannot be verified, unlike a request that got no answer)
        if (in_array(strtolower(trim((string) ($response['type'] ?? ''))), ['error', 'validation-error'], true)) {
            throw new \UnexpectedValueException('The gateway answered the status request with an error');
        }

        // The gateway answers for any transaction id: only an answer that names this
        // order and its payment attempt is used, otherwise the order is left as it is
        if (trim((string) ($response['merchant-order-id'] ?? '')) !== $orderId
            || trim((string) ($response['paynet-order-id'] ?? '')) !== $paynetOrderId) {
            throw new \UnexpectedValueException('The gateway status does not name this order and payment');
        }

        // A failed lookup (the codes the lost-sale lookup knows) is not a decline of the sale:
        // its result is not known
        if (trim((string) ($response['status'] ?? '')) === 'error'
                && in_array(trim((string) ($response['error-message'] ?? '')), ['ORDER_NOT_FOUND', 'AMBIGUOUS_CLIENT_ORDER_ID'], true)) {
            throw new \Exception('The gateway did not find the payment');
        }

        // Without a request serial number the gateway answers with the last operation of the
        // payment: a refund or a chargeback is not the sale, whatever its own status (an explicit
        // refunded status keeps its own meaning)
        $type = strtolower(trim((string) ($response['transaction-type'] ?? '')));
        if ($type !== '' && $type !== 'sale' && trim((string) ($response['status'] ?? '')) !== 'refunded') {
            $response['status'] = 'reversed';
        }

        return $response;
    }


    /**
     * Sets the order status
     *
     * @param string $paymentStatus Payment status.
     *
     * @return void
     */
    private function changePaymentStatus(string $paymentStatus, array $paymentData = []): void
    {
        $currentOrderStatus = (int) $this->order->get('status');
        $newStatus = (int) $this->modx->getOption('ms2_status_new', null, 1) ?: 1;
        $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;
        $canceledStatus = (int) $this->modx->getOption('ms2_status_canceled', null, 4) ?: 4;
        $processingObject = $this->modx->getObject('msOrderStatus', ['rank' => 7777]);
        $refundedObject = $this->modx->getObject('msOrderStatus', ['rank' => 8888]);
        $processingStatus = $processingObject ? (int) $processingObject->get('id') : 0;
        $refundedStatus = $refundedObject ? (int) $refundedObject->get('id') : 0;

        // The status each payment result sets, and the statuses it may replace: the new
        // order and the statuses of the module. A status the shop has moved the order
        // to (shipped, returned, its own ones) is not changed by a repeated return.
        $transitions = [
            'approved'   => [$paidStatus, [$newStatus, $processingStatus]],
            'processing' => [$processingStatus, [$newStatus]],
            'declined'   => [$canceledStatus, [$newStatus, $processingStatus]],
            'error'      => [$canceledStatus, [$newStatus, $processingStatus]],
            'filtered'   => [$canceledStatus, [$newStatus, $processingStatus]],
            'refunded'   => [$refundedStatus, [$paidStatus]],
        ];

        if (!isset($transitions[$paymentStatus])) {
            throw new \Exception($this->modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message'));
        }

        [$targetStatus, $fromStatuses] = $transitions[$paymentStatus];
        if ($targetStatus === 0 || $currentOrderStatus === $targetStatus) {
            // A paid order without the recorded attempt that paid it (its record failed before,
            // or it was paid by an earlier version) gets it with this approval
            if ($paymentStatus === 'approved' && $currentOrderStatus === $targetStatus
                    && (string) $this->getOrderProperty($this->order, 'paid_attempt', '') === '') {
                $this->recordPaidAttempt($paymentData);
            }
            return;
        }

        $allowed = in_array($currentOrderStatus, $fromStatuses, true);
        $result = $allowed
            ? $this->ms2->changeOrderStatus($this->order->get('id'), $targetStatus)
            : 'the order has the status ' . $currentOrderStatus . ', which the module does not change';

        if ($result === true && $paymentStatus === 'approved') {
            // The attempt that paid the order: a later approval of another attempt is noted as an
            // extra payment (the order is read again after its status change). The order is paid:
            // a failure here only makes the notification come again.
            $freshOrder = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);
            if ($freshOrder) {
                $this->order = $freshOrder;
                $this->recordPaidAttempt($paymentData);
            } else {
                $this->logger->error(__FUNCTION__ . ' > the paid order was not read again; Order id: ' . $this->order->get('id'));
                $this->retryCallback = true;
            }
        }

        if ($result !== true) {
            // The order may have got this status meanwhile (the shop, another request): then
            // nothing failed
            if ($allowed) {
                $freshOrder = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);
                if ($freshOrder && (int) $freshOrder->get('status') === $targetStatus) {
                    // An approval of an order paid meanwhile: its paying attempt is recorded when it
                    // is not yet (a failure makes the notification come again); the warnings of the
                    // other approvals follow in receive()
                    if ($paymentStatus === 'approved') {
                        $this->order = $freshOrder;
                        $recorded = (string) $this->getOrderProperty($this->order, 'paid_attempt', '');
                        if ($recorded === '') {
                            $this->recordPaidAttempt($paymentData);
                        } elseif ($recorded === preg_replace('/\D+/', '', (string) ($paymentData['paynet-order-id'] ?? ''))) {
                            $this->recordedPaidAttempt = $recorded;
                        }
                    }
                    return;
                }
            }

            $this->logger->error(sprintf(
                __FUNCTION__ . ' > the order status is not changed for the payment status %s: %s; Order id: %s;',
                $paymentStatus,
                is_scalar($result) ? $result : 'error',
                $this->order->get('id')
            ));

            // Money taken for an order the shop has closed before it was paid: the
            // merchant must see it. An order paid earlier and moved on by the shop
            // (sent, completed) is not reported again.
            $wasPaid = $this->modx->getCount('msOrderLog', [
                'order_id' => (int) $this->order->get('id'),
                'action' => 'status',
                'entry' => $paidStatus,
            ]) > 0;
            if ($paymentStatus === 'approved' && !$wasPaid) {
                $paynetId = trim((string) ($paymentData['paynet-order-id'] ?? ''));
                $this->setOrderProperty('payneteasy_unrecorded_payment', $paynetId);
                $this->modx->log(\modX::LOG_LEVEL_ERROR, sprintf(
                    'PaynetEasy: the payment %s of order %s is approved, but the order status could not be set to paid. Check the order and refund the payment if needed.',
                    $paynetId,
                    $this->order->get('id')
                ));

                // The order waits for this payment and the shop did not record it: the gateway
                // notification is answered with an error and comes again, the customer is told
                // that the result is not known yet
                if ($allowed) {
                    $this->resultUnknown = true;
                    throw new \RuntimeException('The approved payment was not recorded in the order');
                }
            }

            // A final result that the order waits for was not written: the gateway notification
            // is answered with an error and comes again
            if ($allowed && in_array($paymentStatus, ['declined', 'error', 'filtered', 'refunded'], true)) {
                $this->retryCallback = true;
            }
        }
    }


    /**
     * Stores the gateway id of the attempt that paid the order. When it cannot be stored, the
     * gateway notification is answered with an error and comes again.
     */
    private function recordPaidAttempt(array $paymentData): void
    {
        $paidAttempt = preg_replace('/\D+/', '', (string) ($paymentData['paynet-order-id'] ?? ''));
        try {
            $saved = $this->setOrderProperty('paid_attempt', $paidAttempt);
        } catch (\Throwable $e) {
            $saved = false;
        }
        if (!$saved) {
            $this->logger->error('recordPaidAttempt > the payment attempt that paid the order was not stored; Order id: ' . $this->order->get('id'));
            $this->retryCallback = true;
            return;
        }
        $this->recordedPaidAttempt = $paidAttempt;
    }


    /**
     * Whether the request came over https: the TLS state of the server, the scheme MODX itself
     * found for this request, or the https address of the site set by the merchant (a site
     * behind a proxy that ends TLS). A header of the request alone is not trusted.
     */
    private function isHttpsRequest(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off')
            || (defined('MODX_URL_SCHEME') && MODX_URL_SCHEME === 'https://')
            || stripos((string) $this->modx->getOption('site_url'), 'https://') === 0;
    }


    /**
     * Create and return an instance of the PaynetApi
     *
     * @return PaynetApi An instance of the PaynetApi class.
     */
    private function getPaynetApi(): PaynetApi
    {
        return new PaynetApi(
            trim($this->config['login']),
            trim($this->config['control_key']),
            trim($this->config['endpoint_id']),
            trim($this->config['payment_method']),
            (bool) $this->config['sandbox']

        );
    }


    /**
     * Creates and configures the PaynetEasyLogger object.
     *
     * This function sets up the logger the PaynetEasy plugin writes its log with.
     *
     * @return void
     */
    private function setPayneteasyLogger(): void
    {
        $modx = $this->modx;
        $target = [
            'target' => 'FILE',
            'options' => [
                // The name is not guessable: the log folder may be open to the web
                'filename' => 'payneteasy-' . date('d-m-Y') . '-' . substr(hash('sha256', 'payneteasy-log|' . $modx->site_id . '|' . MODX_CORE_PATH), 0, 16) . '.log'
            ]
        ];

        // The module writes to its own file: the log target and level of MODX for the
        // rest of the request are left as they were
        $write = function (int $type, string $message) use ($modx, $target) {
            $level = $modx->getLogLevel();
            $modx->setLogLevel($type);
            $modx->log($type, '[miniShop2:PaynetEasy] ' . $message, $target);
            $modx->setLogLevel($level);
        };

        $logging = $this->config['logging'];

        $this->logger = PaynetEasyLogger::getInstance()
            ->setOption('showCurrentDate', false)
            ->setOption('showLogLevel', false)
            ->setCustomRecording(function($message) use ($write) {
                $write(modX::LOG_LEVEL_ERROR, $message);
            }, PaynetEasyLogger::LOG_LEVEL_ERROR)
            ->setCustomRecording(function($message) use ($write, $logging) {
                if ($logging) $write(modX::LOG_LEVEL_INFO, $message);
            }, PaynetEasyLogger::LOG_LEVEL_DEBUG);
    }

    /**
     * TRUE when the latest payment attempt of the order is a card sale without an answer.
     */
    /**
     * True if the order has a mark of a card sale without an answer, whatever its age and
     * whatever attempts came after it: a late approval of that sale must still be recorded
     */
    private function hasMarkerRow(int $orderId): bool
    {
        $this->ensurePaymentsTable();
        $statement = $this->modx->prepare("SELECT id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = 0 LIMIT 1");
        // A failed read is not "no mark": no new sale is sent on it
        if (!$statement || !$statement->execute(['merchant_order_id' => $orderId])) {
            throw new \Exception('The payment attempts of the order were not read');
        }

        return (bool) $statement->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * True if the order already has an attempt with this gateway id (its notification has
     * nothing to adopt: a mark belongs to another sale)
     */
    private function hasAttemptWithId(int $orderId, string $paynetOrderId): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return false;
        }
        $statement = $this->modx->prepare("SELECT id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = :paynet_order_id LIMIT 1");
        if (!$statement || !$statement->execute(['merchant_order_id' => $orderId, 'paynet_order_id' => $paynetOrderId])) {
            throw new \Exception('The payment attempts of the order were not read');
        }

        return (bool) $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function hasUnknownAttempt(int $orderId): bool
    {
        // The mark of a card sale without an answer blocks a new sale of the order until a
        // signed gateway notification brings its id: miniShop2 sends an order once, so a
        // second sale could only charge the customer twice
        return $this->hasMarkerRow($orderId);
    }

    /**
     * A card sale of the order without an answer (a mark without a gateway id): the gateway is
     * asked for the sale by the order number (a status request without the gateway id), under
     * the lock of the order. Called for the customer; a signed gateway notification brings the
     * id of its sale itself.
     * - A sale of this order that the order does not know yet, of the order amount and currency,
     *   created around the time of the mark, gets the mark; its result is applied as usual.
     * - When the gateway has no other sale of the order and the mark is at least 30 minutes old,
     *   the marks are removed.
     * - Any other answer (several sales with this number, no answer) leaves the mark.
     * The merchant gets a note in the order properties.
     * $lockHeld: the caller holds the lock of the order already.
     */
    public function resolveLostSale(msOrder $order, bool $lockHeld = false): bool
    {
        $attached = false;
        $orderId = (int) $order->get('id');
        if ($orderId <= 0 || !$this->hasCreatedColumn() || !$this->hasMarkerRow($orderId)) {
            return false;
        }

        $lockName = $this->getLockName('order_' . $orderId);
        if (!$lockHeld && !$this->getLock($lockName, 30)) {
            return false;
        }

        // The order of the request may not be set yet (the return page asks before receive())
        $previous = isset($this->order) ? $this->order : null;
        $this->order = $order;
        try {
            $statement = $this->modx->prepare("SELECT id, created FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1");
            $statement->execute(['merchant_order_id' => $orderId]);
            $mark = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$mark) {
                return $attached;
            }

            // A mark of an earlier version has no time (0). At its first lookup it gets the time of that
            // lookup, stored minus 10^9 seconds so that it stays known as an old mark: the time of its
            // lost request is not known, so no sale is attached to it, and the 30 minutes run from the
            // first lookup. A real time is always above 10^9 (2001).
            $since = (int) $mark['created'];
            $legacy = $since < 1000000000;
            if ($since <= 0) {
                $since = time();
                $this->modx->prepare("UPDATE payneteasy_payments SET created = :created WHERE id = :id")->execute(['created' => $since - 1000000000, 'id' => (int) $mark['id']]);
            } elseif ($legacy) {
                $since += 1000000000;
            }

            $login = (string) $this->config['login'];
            $data = ['login' => $login, 'client_orderid' => (string) $orderId];
            $data['control'] = $this->signString($login . $orderId, $this->config['control_key']);
            try {
                $response = $this->getPaynetApi()->status(
                    $data,
                    $this->config['payment_method'],
                    $this->config['sandbox'],
                    $this->config['sandbox'] ? $this->config['sandbox_url'] : $this->config['live_url'],
                    $this->config['endpoint_id']
                );
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not looked up (' . get_class($e) . '); Order id: ' . $orderId);
                return $attached;
            }

            $field = function (string $name) use ($response): string {
                return isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
            };
            if ($field('merchant-order-id') !== (string) $orderId) {
                return $attached;
            }

            $paynetOrderId = $field('paynet-order-id');
            $known = preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId) && $this->hasAttemptWithId($orderId, $paynetOrderId);

            if (preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId) && !$known) {
                // The same order number may belong to another shop on the endpoint or to an old
                // database: only the sale of the amount and currency of this order, created around
                // the time of its mark, is taken (the gateway gives the time with its zone)
                $created = strtotime($field('transaction-date'));
                if ($legacy || strtolower($field('transaction-type')) !== 'sale' || !$this->isPaidInFull((array) $response)
                    || !$created || $created < $since - 600 || $created > $since + 3600) {
                    $this->setOrderProperty('payneteasy_lookup', 'The payment ' . $paynetOrderId . ' with the number of this order was found in the gateway, but it is not the sale of the request of this order (operation, amount, currency or time). It was not attached: check the payments in the PaynetEasy merchant interface.');
                    return $attached;
                }

                $update = $this->modx->prepare("UPDATE payneteasy_payments SET paynet_order_id = :paynet_order_id WHERE id = :id AND paynet_order_id = 0");
                // Another request may have taken the mark meanwhile: then it is not this one's
                if (!$update || !$update->execute(['paynet_order_id' => $paynetOrderId, 'id' => (int) $mark['id']]) || $update->rowCount() < 1) {
                    return $attached;
                }
                $this->setOrderProperty('payneteasy_lookup', 'The card payment ' . $paynetOrderId . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
                $attached = true;
                return $attached;
            }

            // The only sale of this number is an attempt the order knows (several sales are
            // answered without an id), or the gateway has no sale of the order
            $none = $known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND');
            if (!$none) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not found by the order number: '
                    . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)) . '; Order id: ' . $orderId);
                return $attached;
            }
            if (time() - $since < 1800) {
                return $attached;
            }

            // The checked mark and older ones: a mark written meanwhile stays
            $this->modx->prepare("DELETE FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = 0 AND id <= :id")
                ->execute(['merchant_order_id' => $orderId, 'id' => (int) $mark['id']]);
            $this->setOrderProperty('payneteasy_lookup', 'The card payment request of this order got no answer, and the gateway has no payment of it.');
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > ' . get_class($e) . '; Order id: ' . $orderId);
        } finally {
            if ($previous !== null) {
                $this->order = $previous;
            }
            if (!$lockHeld) {
                $this->releaseLock($lockName);
            }
        }

        return $attached;
    }

    /**
     * TRUE when the order has an attempt with a gateway id
     */
    private function hasAttemptWithGatewayId(int $orderId): bool
    {
        $statement = $this->modx->prepare("SELECT id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id > 0 LIMIT 1");
        // A failed read is not "no attempt": no new sale is sent on it
        if (!$statement || !$statement->execute(['merchant_order_id' => $orderId])) {
            throw new \Exception('The payment attempts of the order were not read');
        }

        return (bool) $statement->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * An order with several payment attempts is changed only in two clear cases:
     * - an unpaid order gets an approved sale of the order total and currency, confirmed by the
     *   gateway in this request (the oldest one wins);
     * - every attempt is a confirmed decline of its sale: the order is cancelled.
     * Returns the status answer to apply, or null when the order is left as it is. A definite
     * unclear result (another approval of an order that is or was paid, a refund or a chargeback,
     * an approval for another amount or currency, a status the gateway answers with an error) is
     * left to the merchant with a note and the customer is told that the result is not known yet.
     * A payment in progress, or an attempt not answered now, keeps the customer waiting.
     * The other attempts come with their own notifications and customer returns: the notification
     * of this request is repeated only when its own attempt has no final result.
     * $checked: the status of the attempt a signed request names (null for a customer return).
     */
    private function severalAttempts(int $orderId, ?array $checked, array $attemptIds): ?array
    {
        $checkedId = $checked === null ? '' : trim((string) ($checked['paynet-order-id'] ?? ''));
        $checkedStatus = $checked === null ? '' : trim((string) ($checked['status'] ?? ''));
        $declines = ['declined', 'filtered', 'error'];
        $isCovering = function (?array $attempt): bool {
            return $attempt !== null && trim((string) ($attempt['status'] ?? '')) === 'approved' && $this->isPaidInFull($attempt);
        };
        $paidAttempt = (string) $this->getOrderProperty($this->order, 'paid_attempt', '');

        // The named attempt: a status the module does not know is not a result; one without a
        // final result yet makes its notification come again
        if ($checked !== null && !in_array($checkedStatus, array_merge($declines, ['approved', 'processing', 'unknown', 'refunded', 'reversed']), true)) {
            throw new \Exception('The status of the payment is not supported');
        }
        if (in_array($checkedStatus, ['processing', 'unknown'], true)) {
            $this->retryCallback = true;
        }

        if ($this->wasOrderPaid()) {
            if ($paidAttempt === '' || $checked === null || $checkedId === $paidAttempt) {
                // The attempt that paid the order, when it was not recorded: the oldest approval of
                // the order total and currency. Any other such approval is an extra payment, any
                // other definite unclear result (also of the paying attempt, e.g. refunded later)
                // gets its note. An attempt not answered now is left for a later request.
                $statuses = $this->readAttemptStatuses($orderId, $attemptIds, $checked === null ? [] : [$checkedId => $checked]);
                // An older attempt without a known result: the paying attempt is not chosen now
                $olderOpen = false;
                foreach (array_reverse($statuses, true) as $attemptId => $attempt) {
                    $status = $attempt === null ? '' : trim((string) ($attempt['status'] ?? ''));
                    $isPaying = (string) $attemptId === $paidAttempt;
                    if ($attempt === null || $status === 'processing' || $status === 'unknown') {
                        $olderOpen = true;
                    }
                    if ($attempt === null || ($isPaying && $isCovering($attempt))
                            || (!$isPaying && in_array($status, array_merge($declines, ['processing', 'unknown']), true))) {
                        continue;
                    }
                    if (!$isCovering($attempt)) {
                        // A refund, a chargeback, an approval for another amount, an unverifiable status
                        $this->noteAttempt((string) $attemptId, $attempt, $attemptIds);
                    } elseif (!empty($attempt['cached'])) {
                        // A stored approval not confirmed again now: never the paying attempt (it is
                        // asked again later), at most a possible second payment
                        if ($paidAttempt === '') {
                            $olderOpen = true;
                        } else {
                            $this->notePossibleDuplicate((string) $attemptId, $attempt, $attemptIds, $paidAttempt);
                        }
                    } elseif ($paidAttempt === '' && $olderOpen) {
                        // Completed by a later check (bookkeeping only: the notification is processed)
                        continue;
                    } elseif ($paidAttempt === '') {
                        $paidAttempt = (string) $attemptId;
                        if (!$this->setOrderProperty('paid_attempt', $paidAttempt)) {
                            $this->retryCallback = true;
                        }
                    } else {
                        $this->noteExtraPayment((string) $attemptId, $attempt, $attemptIds);
                    }
                }
                if ($paidAttempt === '' && !$olderOpen) {
                    $this->noteAttempt('0', null, $attemptIds, 'The payment that paid the order could not be determined.');
                }
            } elseif ($isCovering($checked) && $paidAttempt !== $checkedId) {
                $this->noteExtraPayment($checkedId, $checked, $attemptIds);
            } elseif (!$isCovering($checked) && !in_array($checkedStatus, array_merge($declines, ['processing', 'unknown']), true)) {
                $this->noteAttempt($checkedId, $checked, $attemptIds);
            }
            return null;
        }

        // The oldest approval of the order total and currency confirmed in this request pays the
        // order; a stored one only keeps the order waiting (it is asked again later)
        $statuses = $this->readAttemptStatuses($orderId, $attemptIds, $checked === null ? [] : [$checkedId => $checked]);
        $paying = null;
        $waiting = false;
        $unclear = [];
        $possible = [];
        foreach (array_reverse($statuses, true) as $attemptId => $attempt) {
            $status = $attempt === null ? '' : trim((string) ($attempt['status'] ?? ''));
            if ($attempt === null || $status === 'processing' || $status === 'unknown') {
                $waiting = true;
            } elseif ($isCovering($attempt)) {
                if (!empty($attempt['cached'])) {
                    $waiting = true;
                    $possible[(string) $attemptId] = $attempt;
                } elseif ($paying === null) {
                    $paying = $attempt;
                } else {
                    $unclear[(string) $attemptId] = $attempt;
                }
            } elseif (!in_array($status, $declines, true)) {
                $unclear[(string) $attemptId] = $attempt;
            }
        }

        foreach ($unclear as $attemptId => $attempt) {
            if (!$isCovering($attempt)) {
                $this->noteAttempt((string) $attemptId, $attempt, $attemptIds);
            } elseif ($paying !== null) {
                // Noted once the paying approval is recorded (see receive())
                $this->extraPayments[] = [(string) $attemptId, $attempt, $attemptIds, ''];
            }
        }
        if ($paying !== null) {
            // A stored approval of another attempt (not confirmed again now): a possible second
            // payment, noted once the paying approval is recorded
            $payingId = preg_replace('/\D+/', '', (string) ($paying['paynet-order-id'] ?? ''));
            foreach ($possible as $attemptId => $attempt) {
                $this->extraPayments[] = [(string) $attemptId, $attempt, $attemptIds, $payingId];
            }
            $this->payingAttemptIds = $attemptIds;
            return $paying;
        }
        if ($waiting) {
            // A payment in progress or an attempt not answered now: the customer waits (also next
            // to an unclear result, until nothing is left to check); the notification of a final
            // result of its own attempt is processed. The newest sale with a ready 3-D Secure form
            // may be opened by the return page.
            foreach ($possible ? [] : $statuses as $attemptId => $attempt) {
                if ($attempt !== null && empty($attempt['cached']) && trim((string) ($attempt['status'] ?? '')) === 'processing'
                        && trim((string) ($attempt['html'] ?? '')) !== '') {
                    if ($this->mayResumeChallenge($attempt)) {
                        $this->challengeAttempt = (string) $attemptId;
                    }
                    break;
                }
            }
            $this->resultPending = true;
            $this->otherAttemptOpen = $checked !== null && !in_array($checkedStatus, ['processing', 'unknown'], true);
            return null;
        }
        if ($unclear) {
            $this->resultUnknown = true;
            return null;
        }

        // Every attempt is a confirmed decline of its sale: the order is cancelled
        return $checked ?? $statuses[$attemptIds[0]];
    }

    /**
     * Note of a stored approval (not confirmed again now) next to the approval that pays the order.
     */
    private function notePossibleDuplicate(string $attemptId, array $attempt, array $attemptIds, string $payingId): void
    {
        $id = preg_replace('/\D+/', '', $attemptId);
        $this->noteAttempt($attemptId, ['status' => 'possible-duplicate'] + $attempt, $attemptIds, 'The payment ' . $id
            . ' may be a second payment of the order (its approval was not confirmed again now): re-check the payments ' . $id . ' and ' . preg_replace('/\D+/', '', $payingId) . ' in the PaynetEasy merchant interface.');
    }

    /**
     * Note of an approval of the order total and currency when the order is paid by another one.
     */
    private function noteExtraPayment(string $attemptId, array $attempt, array $attemptIds): void
    {
        $this->noteAttempt($attemptId, $attempt, $attemptIds, 'The payment ' . preg_replace('/\D+/', '', $attemptId) . ' was approved, but the order is paid by another payment: refund the extra payment if needed.');
    }

    /**
     * Whether the order is or was paid: its status now, the recorded attempt that paid it, or the
     * paid status in its history (an order moved on by the shop). A failed read is an error.
     */
    private function wasOrderPaid(): bool
    {
        if ($this->readOrderPaid() || (string) $this->getOrderProperty($this->order, 'paid_attempt', '') !== '') {
            return true;
        }
        $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;

        return $this->modx->getCount('msOrderLog', [
            'order_id' => (int) $this->order->get('id'),
            'action' => 'status',
            'entry' => $paidStatus,
        ]) > 0;
    }

    /**
     * One private note of the merchant per payment, operation and status, naming the payment
     * attempts of the order (whose status is left as it is).
     */
    private function noteAttempt(string $attemptId, ?array $attempt, array $attemptIds, string $text = ''): void
    {
        $operation = $attempt === null ? 'status' : (strtolower(trim((string) ($attempt['transaction-type'] ?? ''))) ?: 'sale');
        $status = $attempt === null ? 'unreadable' : strtolower(trim((string) ($attempt['status'] ?? '')));
        $key = 'payneteasy_note_' . preg_replace('/\D+/', '', $attemptId) . '_' . preg_replace('/[^a-z_-]/', '', $operation) . '_' . preg_replace('/[^a-z_-]/', '', $status);
        if ($this->getOrderProperty($this->order, $key) !== null) {
            return;
        }

        $ids = [];
        foreach ($attemptIds as $id) {
            $ids[] = (string) $id === '0' ? 'a request without an answer' : preg_replace('/\D+/', '', (string) $id);
        }
        if ($text === '') {
            $text = 'The payment ' . preg_replace('/\D+/', '', $attemptId) . ' (' . preg_replace('/[^a-z_-]/', '', $operation) . ', ' . preg_replace('/[^a-z_-]/', '', $status) . ') was not applied to the order automatically.';
        }
        if (!$this->setOrderProperty($key, $text . ' Payment attempts of the order: ' . implode(', ', $ids) . '. The order status was not changed: check the payments in the PaynetEasy merchant interface.')) {
            $this->logger->error(__FUNCTION__ . ' > the note was not stored; Order id: ' . $this->order->get('id'));
            $this->retryCallback = true;
        }
    }

    /**
     * Gateway ids of the payment attempts of the order, newest first ('0' for a mark of a sale
     * without an answer). A failed read is an error, not "no attempts".
     */
    private function getAttemptIds(int $orderId): array
    {
        $this->ensurePaymentsTable();
        $statement = $this->modx->prepare("SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id ORDER BY id DESC");
        if (!$statement || !$statement->execute(['merchant_order_id' => $orderId])) {
            throw new \Exception('The payment attempts of the order were not read');
        }

        return array_values(array_unique(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Status answers of the given attempts of the order by gateway id, newest first ($known:
     * answers read already). A mark of a sale without an answer is an open result ("unknown"); an
     * attempt the gateway answers with an error is "unverifiable"; a stored final result not asked
     * again in this check is marked "cached"; an attempt without an answer in this check and
     * without a stored final result is null.
     * The work under the order lock is bounded (STATUS_REQUESTS_PER_CHECK requests within
     * STATUS_CHECK_SECONDS, shared with the other status requests of the check). Every final
     * result (approved, refunded, reversed, declined) is stored in the order with its time: a
     * decline is never asked again, the other ones are asked again when the bounds allow. The
     * attempts are asked least recently checked first, so repeated checks reach every attempt.
     */
    private function readAttemptStatuses(int $orderId, array $attemptIds, array $known = []): array
    {
        $declines = ['declined', 'filtered', 'error'];
        $finals = array_merge($declines, ['approved', 'refunded', 'reversed']);
        $stored = (array) $this->getOrderProperty($this->order, 'attempt_results', []);
        $checkedAt = (array) $this->getOrderProperty($this->order, 'attempt_checked', []);
        $ownDeadline = $this->statusDeadline === null;
        if ($ownDeadline) {
            $this->statusDeadline = microtime(true) + self::STATUS_CHECK_SECONDS;
            $this->statusRequests = 0;
        }

        // The attempts to ask: least recently checked first, then the oldest
        $toAsk = [];
        foreach (array_reverse(array_map('strval', $attemptIds)) as $position => $attemptId) {
            $storedStatus = (string) ($stored[$attemptId]['status'] ?? '');
            if (!isset($known[$attemptId]) && $attemptId !== '0' && !in_array($storedStatus, $declines, true)) {
                $toAsk[$attemptId] = [(int) ($checkedAt[$attemptId] ?? 0), $position];
            }
        }
        asort($toAsk);

        $answers = $known;
        $changed = false;
        foreach (array_keys($toAsk) as $attemptId) {
            $attemptId = (string) $attemptId;
            if ($this->statusRequests >= self::STATUS_REQUESTS_PER_CHECK || microtime(true) >= $this->statusDeadline - 1) {
                break;
            }
            $checkedAt[$attemptId] = time();
            $changed = true;
            try {
                $answers[$attemptId] = $this->getPaymentStatus($orderId, $attemptId);
            } catch (\UnexpectedValueException $e) {
                // The gateway answered, but the attempt cannot be verified
                $this->logger->error(__FUNCTION__ . ' > the status of the payment attempt ' . $attemptId . ' cannot be verified: ' . $e->getMessage() . '; Order id: ' . $orderId);
                $answers[$attemptId] = ['status' => 'unverifiable', 'paynet-order-id' => $attemptId];
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the status of the payment attempt ' . $attemptId . ' was not read: ' . $e->getMessage() . '; Order id: ' . $orderId);
            }
        }
        if ($ownDeadline) {
            $this->statusDeadline = null;
        }

        // Final results are kept with their time
        foreach ($answers as $attemptId => $answer) {
            $status = trim((string) ($answer['status'] ?? ''));
            if (in_array($status, $finals, true)) {
                $stored[(string) $attemptId] = [
                    'paynet-order-id' => (string) $attemptId,
                    'status' => $status,
                    'transaction-type' => trim((string) ($answer['transaction-type'] ?? '')),
                    'amount' => trim((string) ($answer['amount'] ?? '')),
                    'currency' => trim((string) ($answer['currency'] ?? '')),
                    'checked' => time(),
                ];
                $changed = true;
            }
        }
        if ($changed && !$this->setOrderProperty(['attempt_results' => $stored, 'attempt_checked' => $checkedAt])) {
            $this->logger->error(__FUNCTION__ . ' > the checked attempts were not stored; Order id: ' . $orderId);
        }

        $statuses = [];
        foreach ($attemptIds as $attemptId) {
            $attemptId = (string) $attemptId;
            if ($attemptId === '0') {
                $statuses[$attemptId] = ['status' => 'unknown'];
            } else {
                // A stored result is marked: it was not confirmed in this request
                $statuses[$attemptId] = $answers[$attemptId] ?? (isset($stored[$attemptId]) ? ['cached' => true] + (array) $stored[$attemptId] : null);
            }
        }

        return $statuses;
    }

    /**
     * Gateway id of the payment that a request signed by the gateway names for this order
     * ('' for a request without a valid signature)
     */
    private function signedAttemptId(int $orderId, array $params): string
    {
        $field = function (string $name) use ($params): string {
            return isset($params[$name]) && is_scalar($params[$name]) ? trim((string) $params[$name]) : '';
        };
        $paynetOrderId = $field('orderid');
        $key = trim((string) $this->config['control_key']);
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)
            || $key === '' || $field('status') === '' || $field('client_orderid') !== (string) $orderId
            || !hash_equals(sha1($field('status') . $paynetOrderId . $field('client_orderid') . $key), strtolower($field('control')))) {
            return '';
        }

        return $paynetOrderId;
    }

    /**
     * TRUE when the attempts table has the column of the mark time (added by the update or here)
     */
    private function hasCreatedColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            $this->ensurePaymentsTable();
            $stmt = $this->modx->query("SHOW COLUMNS FROM payneteasy_payments LIKE 'created'");
            $has = $stmt && (bool) $stmt->fetch(PDO::FETCH_ASSOC);
        }

        return $has;
    }

    /**
     * Takes the gateway id from a signed gateway notification for a card sale of the
     * order whose answer was lost, after a status request confirms it belongs to the order.
     * Returns the checked status answer of that sale (null when there is nothing to take). An
     * answer that does not confirm the sale, or a failed write, is an error: the notification
     * comes again.
     */
    private function adoptCallbackAttempt(int $orderId, array $params): ?array
    {
        $paynetOrderId = $this->signedAttemptId($orderId, $params);
        if ($paynetOrderId === '' || !$this->hasMarkerRow($orderId) || $this->hasAttemptWithId($orderId, $paynetOrderId)) {
            return null;
        }
        $key = trim((string) $this->config['control_key']);

        $data = ['login' => $this->config['login'], 'client_orderid' => (string) $orderId, 'orderid' => $paynetOrderId];
        $data['control'] = $this->signStatusRequest($data, $this->config['login'], $key);
        $response = $this->checkStatusAnswer((array) $this->statusApi()->status(
            $data,
            $this->config['payment_method'],
            $this->config['sandbox'],
            $this->config['sandbox'] ? $this->config['sandbox_url'] : $this->config['live_url'],
            $this->config['endpoint_id']
        ), (string) $orderId, $paynetOrderId);

        // The newest mark of the order takes the id; a mark that is not the one of this sale
        // is released by a later notification of its own sale
        $update = $this->modx->prepare("UPDATE payneteasy_payments SET paynet_order_id = :paynet_order_id WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1");
        if (!$update || !$update->execute(['paynet_order_id' => $paynetOrderId, 'merchant_order_id' => $orderId]) || $update->rowCount() < 1) {
            throw new \Exception('The sale of the notification was not stored with the order');
        }

        return $response;
    }

    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }


    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        $base .= (int) round((float) $data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }


    /**
     * Bounds of one check of the attempts of an order (under the order lock): gateway status
     * requests and seconds (the named attempt of a request is part of the same time).
     */
    private const STATUS_REQUESTS_PER_CHECK = 5;
    private const STATUS_CHECK_SECONDS = 20;

    /**
     * Window of the gateway status requests of the customer of an order, and of the repeats of one
     * signed gateway request, seconds.
     */
    private const STATUS_WINDOW_SECONDS = 3;

    /**
     * Lifetime of the 3-D Secure page link, seconds.
     */
    private const DIRECT_PAGE_TTL = 1800;

    /**
     * Return url of the payment. The token binds the request to this order:
     * a return request without a valid token changes nothing.
     */
    public function getReturnUrl(int $orderId): string
    {
        $siteUrl = $this->modx->getOption('site_url');
        $assetsUrl = $this->modx->getOption('assets_url') . 'components/minishop2/';

        return $siteUrl . substr($assetsUrl, 1) . 'payment/payneteasy.php?mode=return'
            . '&client_orderid=' . $orderId
            . '&return_token=' . $this->returnToken($orderId);
    }

    /**
     * Token of the return url, bound to the order id.
     */
    public function returnToken(int $orderId): string
    {
        return hash_hmac('sha256', 'return:' . $orderId, trim((string) $this->config['control_key']));
    }

    /**
     * True, if the return request carries the token of its order.
     */
    public function isReturnAuthorized(array $params): bool
    {
        $orderId = (int) ($params['client_orderid'] ?? 0);
        $token = (string) ($params['return_token'] ?? '');

        return $orderId > 0 && $token !== '' && hash_equals($this->returnToken($orderId), $token);
    }

    /**
     * Url of the 3-D Secure page. The link carries no secret: the page is shown
     * once, to the session the payment was started in, within DIRECT_PAGE_TTL seconds.
     * $grant: false only builds the link of a permission given before (its time is kept).
     */
    public function getDirectPageUrl(int $orderId, bool $grant = true, string $attemptId = ''): string
    {
        if ($grant) {
            // The permission is bound to the gateway id of the sale it is given for
            $_SESSION['payneteasy_direct_page'][$orderId] = ['time' => time(), 'attempt' => $attemptId];
        }

        return '/mspPaynetEasy/direct.php?orderId=' . $orderId;
    }

    /**
     * True, if this session may open the 3-D Secure page of the order now (for the given
     * gateway attempt, when one is given). The permission stays until the form is shown
     * (forgetDirectPage) or expires.
     */
    public function hasDirectPage(int $orderId, string $attemptId = ''): bool
    {
        $issued = $_SESSION['payneteasy_direct_page'][$orderId] ?? null;
        // A permission without its attempt (given by an earlier version) is not used
        if ($orderId <= 0 || !is_array($issued) || !is_int($issued['time'] ?? null)
            || !is_string($issued['attempt'] ?? null) || $issued['attempt'] === '') {
            return false;
        }

        $age = time() - $issued['time'];
        if ($age < 0 || $age > self::DIRECT_PAGE_TTL) {
            unset($_SESSION['payneteasy_direct_page'][$orderId]);
            return false;
        }

        return $attemptId === '' || $issued['attempt'] === $attemptId;
    }

    /**
     * Gateway id of the sale the 3-D Secure page of the order may be shown for in this session
     * ('' without a valid permission).
     */
    public function getDirectPageAttempt(int $orderId): string
    {
        return $this->hasDirectPage($orderId) ? (string) $_SESSION['payneteasy_direct_page'][$orderId]['attempt'] : '';
    }

    /**
     * Uses up the permission: the 3-D Secure form is not shown a second time.
     */
    public function forgetDirectPage(int $orderId): void
    {
        unset($_SESSION['payneteasy_direct_page'][$orderId]);
    }

    /**
     * The card form token of this session (null when the PaynetEasyCardFields plugin has not put
     * one into a page of this session). The plugin puts it into the form, after the card number
     * field, when the page is shown, and keeps it in the session.
     */
    private function getSessionCardToken(): ?string
    {
        $token = $_SESSION['payneteasy_card_token'] ?? null;

        return is_string($token) && strlen($token) === 32 ? $token : null;
    }

    /**
     * True when the order form was sent with the card form token of this session.
     */
    private function hasCardFormToken(): bool
    {
        $expected = $this->getSessionCardToken();
        $given = $_POST['payneteasy_card_token'] ?? null;

        return $expected !== null && is_string($given) && hash_equals($expected, $given);
    }

    /**
     * True when the request carries a valid gateway signature that names a payment for this order
     * (the payment is not checked against the attempts of the order here).
     */
    public function isGatewaySigned(int $orderId, array $params): bool
    {
        return $this->signedAttemptId($orderId, $params) !== '';
    }

    /**
     * At most one request per STATUS_WINDOW_SECONDS for a key: 'o:<order id>' for the customer of
     * an order (return page, its refresh, 3-D Secure page), 'n:' / 'r:' with the hash of the control
     * code for one signed gateway notification / signed customer return. True: the request may go
     * on, its window starts now. False: within the window, or another request holds the lock of the
     * same key right now (the lock is busy). A database or lock error, or a window that cannot be
     * read or stored, does not limit the request.
     */
    public function claimWindow(string $key): bool
    {
        $hash = sha1($key);
        // The read and the write of the window are made under a lock of the key. GET_LOCK gives
        // 1 (taken), 0 (busy: another request of the same key) or NULL (error).
        $lockName = $this->getLockName('w' . substr($hash, 0, 24));
        try {
            $stmt = $this->modx->query('SELECT GET_LOCK(' . $this->modx->quote($lockName) . ', 2)');
            $lock = $stmt ? $stmt->fetchColumn() : null;
            if ($stmt) {
                $stmt->closeCursor();
            }
        } catch (\Throwable $e) {
            $lock = null;
        }
        if ($lock === null || $lock === false) {
            $this->logger->error(__FUNCTION__ . ' > the lock of the window is not available, the request is not limited');

            return true;
        }
        if ((string) $lock !== '1') {
            return false;
        }

        try {
            $cache = $this->modx->getCacheManager();
            if (!$cache) {
                return true;
            }
            // xPDO::OPT_CACHE_KEY: a cache partition of its own. The key names the shop too: the
            // cache may be shared by several sites.
            $options = ['cache_key' => 'payneteasy'];
            $cacheKey = 'w_' . $this->shopHash() . '_' . $hash;
            $now = microtime(true);
            $last = $cache->get($cacheKey, $options);
            if (is_numeric($last) && $now >= (float) $last && $now - (float) $last < self::STATUS_WINDOW_SECONDS) {
                return false;
            }
            if (!$cache->set($cacheKey, $now, 60, $options)) {
                $this->logger->error(__FUNCTION__ . ' > the window was not stored, the request is not limited');
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the window is not available, the request is not limited (' . get_class($e) . ')');

            return true;
        } finally {
            try {
                $this->releaseLock($lockName);
            } catch (\Throwable $e) {
                // The lock ends with the database connection
            }
        }
    }

    /**
     * Only gateway fields go to the log: never cookies, card data or the request as a whole.
     */
    public static function gatewayLogFields(array $params): array
    {
        $allowed = [
            'client_orderid', 'orderid', 'paynet-order-id', 'merchant-order-id',
            'status', 'amount', 'currency', 'type', 'error-code', 'error-message',
        ];

        return array_intersect_key($params, array_flip($allowed));
    }


    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }
}
