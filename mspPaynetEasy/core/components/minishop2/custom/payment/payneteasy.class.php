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
        foreach (['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2'] as $field) {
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
        $shop = $this->modx->getOption('dbname') . '|' . $this->modx->getOption('table_prefix');

        return 'payneteasy_' . substr(sha1($shop), 0, 16) . '_' . $suffix;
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

        try {
            $statusNew = $this->modx->getOption('ms2_status_new', null, 1) ?: 1;
            if ($this->order->get('status') > $statusNew) {
                throw new \Exception($this->modx->lexicon('ms2_err_status_wrong'));
            }

            $returnUrl = $this->getReturnUrl((int) $this->order->get('id'));

            // A card sale of the order got no answer: it may have been made, no new sale
            // (the gateway is asked for it by the order number first). A sale found there is the
            // payment of the order: the return page shows its result, no new sale is sent.
            // A parallel request may have attached it meanwhile: a mark that is gone while an attempt
            // with a gateway id exists is a found sale too.
            if ($this->hasUnknownAttempt((int) $this->order->get('id'))
                    && ($this->resolveLostSale($this->order)
                        || (!$this->hasUnknownAttempt((int) $this->order->get('id')) && $this->hasAttemptWithGatewayId((int) $this->order->get('id'))))) {
                return $this->success('', [
                    'redirect' => $returnUrl,
                    'msorder' => $this->order->get('id')
                ]);
            }
            if ($this->hasUnknownAttempt((int) $this->order->get('id'))) {
                throw new \Exception($this->modx->lexicon('ms2_payment_payneteasy_unsuccessful_payment_message'));
            }

            if (empty($payUrl = $this->getPayUrl())) {
                throw new \Exception($this->modx->lexicon('ms2_payment_payneteasy_url_fetch_error'));
            }

            // The sale is started: an unusable status answer sends the customer to the
            // return page, which asks the gateway again
            $statusFailed = false;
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
                $this->setOrderProperty('payment_link', $payUrl['redirect-url']);
                return $this->success('', [
                    'redirect' => $payUrl['redirect-url'],
                    'msorder' => $this->order->get('id')
                ]);
            }

            if (trim($paymentStatus['status'] ?? '') == 'processing') {
                if ($this->config['payment_method'] == 'form') {
                    $this->setOrderProperty('payment_link', $payUrl['redirect-url']);
                    return $this->success('', [
                        'redirect' => $payUrl['redirect-url'],
                        'msorder' => $this->order->get('id')
                    ]);
                }
                elseif ($this->config['payment_method'] == 'direct') {
                    if ($this->config['three_d_secure']) {
                        return $this->success('', [
                            'redirect' => $this->getDirectPageUrl((int) $this->order->get('id')),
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
     */
    private function setOrderProperty($name, $value = null)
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
        $this->order->save();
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

            // A signed notification may bring the gateway id of a card sale whose answer was lost
            try {
                $this->adoptCallbackAttempt((int) $this->order->get('id'), $_REQUEST);
            } catch (\Throwable $e) {
                // The gateway could not be asked now: the sale may be approved, the customer waits
                $this->resultPending = true;
                throw $e;
            }

            try {
                $paymentStatus = $this->getPaymentStatus($this->order->get('id'));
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
     * Whether the order has the paid status in the database now.
     */
    private function isOrderPaid(): bool
    {
        $paidStatus = (int) $this->modx->getOption('ms2_status_paid', null, 2) ?: 2;
        $order = $this->modx->getObject(msOrder::class, ['id' => (int) $this->order->get('id')], false);

        return $order && (int) $order->get('status') === $paidStatus;
    }

    /**
     * Gets the order status from the PAYNETEASY API.
     *
     */
    public function getPaymentStatus($id_order): array
    {
        $modx = $this->modx;
        $this->ensurePaymentsTable();

        // The last payment attempt of the order
        $paynet_order_id = [];
        $sql = "SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id ORDER BY id DESC LIMIT 1";
        $statement = $modx->prepare($sql);
        if ($statement->execute(['merchant_order_id' => $id_order]))
            $paynet_order_id = $statement->fetchAll(PDO::FETCH_ASSOC);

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

        $response = $this->getPaynetApi()->status(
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

        // The gateway answers for any transaction id: only an answer that names this
        // order and its payment attempt is used, otherwise the order is left as it is
        if (trim((string) ($response['merchant-order-id'] ?? '')) !== (string) $id_order
            || trim((string) ($response['paynet-order-id'] ?? '')) !== (string) $paynet_order_id[0]['paynet_order_id']) {
            throw new \Exception('The gateway status does not name this order and payment');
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
            return;
        }

        $result = in_array($currentOrderStatus, $fromStatuses, true)
            ? $this->ms2->changeOrderStatus($this->order->get('id'), $targetStatus)
            : 'the order has the status ' . $currentOrderStatus . ', which the module does not change';

        if ($result !== true) {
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
                if (in_array($currentOrderStatus, $fromStatuses, true)) {
                    $this->resultUnknown = true;
                    throw new \RuntimeException('The approved payment was not recorded in the order');
                }
            }
        }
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
        $statement->execute(['merchant_order_id' => $orderId]);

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
        $statement->execute(['merchant_order_id' => $orderId, 'paynet_order_id' => $paynetOrderId]);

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
     */
    public function resolveLostSale(msOrder $order): bool
    {
        $attached = false;
        $orderId = (int) $order->get('id');
        if ($orderId <= 0 || !$this->hasCreatedColumn() || !$this->hasMarkerRow($orderId)) {
            return false;
        }

        $lockName = $this->getLockName('order_' . $orderId);
        if (!$this->getLock($lockName, 30)) {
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
            $this->releaseLock($lockName);
        }

        return $attached;
    }

    /**
     * TRUE when the order has an attempt with a gateway id
     */
    private function hasAttemptWithGatewayId(int $orderId): bool
    {
        $statement = $this->modx->prepare("SELECT id FROM payneteasy_payments WHERE merchant_order_id = :merchant_order_id AND paynet_order_id > 0 LIMIT 1");
        $statement->execute(['merchant_order_id' => $orderId]);

        return (bool) $statement->fetch(PDO::FETCH_ASSOC);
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
     */
    private function adoptCallbackAttempt(int $orderId, array $params): void
    {
        $field = function (string $name) use ($params): string {
            return isset($params[$name]) && is_scalar($params[$name]) ? trim((string) $params[$name]) : '';
        };
        $paynetOrderId = $field('orderid');
        $key = trim((string) $this->config['control_key']);
        if (!$this->hasMarkerRow($orderId) || $this->hasAttemptWithId($orderId, $paynetOrderId) || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)
            || $key === '' || $field('status') === '' || $field('client_orderid') !== (string) $orderId
            || !hash_equals(sha1($field('status') . $paynetOrderId . $field('client_orderid') . $key), strtolower($field('control')))) {
            return;
        }

        $data = ['login' => $this->config['login'], 'client_orderid' => (string) $orderId, 'orderid' => $paynetOrderId];
        $data['control'] = $this->signStatusRequest($data, $this->config['login'], $key);
        $response = $this->getPaynetApi()->status(
            $data,
            $this->config['payment_method'],
            $this->config['sandbox'],
            $this->config['sandbox'] ? $this->config['sandbox_url'] : $this->config['live_url'],
            $this->config['endpoint_id']
        );
        if (trim((string) ($response['merchant-order-id'] ?? '')) === (string) $orderId
            && trim((string) ($response['paynet-order-id'] ?? '')) === $paynetOrderId) {
            // The newest mark of the order takes the id; a mark that is not the one of this sale
            // is released by a later notification of its own sale
            $this->modx->prepare("UPDATE payneteasy_payments SET paynet_order_id = :paynet_order_id WHERE merchant_order_id = :merchant_order_id AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1")
                ->execute(['paynet_order_id' => $paynetOrderId, 'merchant_order_id' => $orderId]);
        }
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
     */
    public function getDirectPageUrl(int $orderId): string
    {
        $_SESSION['payneteasy_direct_page'][$orderId] = time();

        return '/mspPaynetEasy/direct.php?orderId=' . $orderId;
    }

    /**
     * True, if this session may open the 3-D Secure page of the order now.
     * The permission stays until the form is shown (forgetDirectPage) or expires.
     */
    public function hasDirectPage(int $orderId): bool
    {
        $issued = $_SESSION['payneteasy_direct_page'][$orderId] ?? null;
        if ($orderId <= 0 || !is_int($issued)) {
            return false;
        }

        $age = time() - $issued;
        if ($age < 0 || $age > self::DIRECT_PAGE_TTL) {
            unset($_SESSION['payneteasy_direct_page'][$orderId]);
            return false;
        }

        return true;
    }

    /**
     * Uses up the permission: the 3-D Secure form is not shown a second time.
     */
    public function forgetDirectPage(int $orderId): void
    {
        unset($_SESSION['payneteasy_direct_page'][$orderId]);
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
