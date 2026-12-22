<?php

namespace Payneteasy\Classes\Api;

use \Payneteasy\Classes\Common\Request,
    \Payneteasy\Classes\Exception\PaynetEasyException;

/**
 * The PaynetApi class provides methods for the PAYNETEASY API.
 */
class PaynetApi extends Request
{
    protected $url = 'paynet/api/v2/';
    protected $live_url = '';
    protected $sandbox_url = '';
    protected $login = '';
    protected $password = '';
    protected $endpoint = '';
    protected $integration_method = ''; // direct & form
    protected $type = ''; // live & sandbox
    protected int $timeout = 60; // seconds for one request

    public function __construct($login, $password, $endpoint, $integration_method, $type) {
        $this->login = $login;
        $this->password = $password;
        $this->endpoint = $endpoint;
        $this->integration_method = $integration_method;
        $this->type = $type;
    }

    /**
     * Shorter time for the requests of this client (a check with a deadline)
     */
    public function setTimeout(int $seconds)
    {
        $this->timeout = max(1, min(60, $seconds));
        return $this;
    }

    public function saleDirect($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('sale/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function return($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('return/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function status($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('status/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    public function saleForm($data, $integration_method, $type, $action_url, $endpoint)
    {
        return $this->execute('sale-form/' . $endpoint, $data, 'POST', $integration_method, $type, $action_url);
    }

    protected function execute($action, $data, $method, $integration_method, $type, $action_url) {
        return $this->curlRequestHandler($action, $data, $method, $integration_method, $type, $action_url);
    }

    protected function curlRequestHandler($action, $data, $method, $integration_method, $type, $action_url)
    {
        // A gateway address saved without the final slash still names the right host
        $action_url = rtrim((string) $action_url, '/') . '/';
        $curl = curl_init($action_url.$this->url.$action);

        curl_setopt_array($curl, array
        (
            CURLOPT_HEADER         => 0,
            CURLOPT_USERAGENT      => 'Payneteasy-Client/1.0',
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_POST           => 1,
            CURLOPT_RETURNTRANSFER => 1
        ));

        // A shorter time set for this client (a check with a deadline)
        if ($this->timeout < 60) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, min(10, $this->timeout));
            curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
        }

        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));

        $error_message = '';
        $error_code    = 0;

        $response = curl_exec($curl);

        // The request left if the TLS connection was ready or request data was sent
        $sent = curl_getinfo($curl, CURLINFO_APPCONNECT_TIME) > 0
             || curl_getinfo($curl, CURLINFO_REQUEST_SIZE) > 0;

        if(curl_errno($curl))
        {
            $error_message  = 'Error occurred: ' . curl_error($curl);
            $error_code     = curl_errno($curl);
        }
        elseif(curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200)
        {
            $error_code     = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error_message  = "Error occurred. HTTP code: '{$error_code}'";
            // A 4xx answer: the gateway did not accept the request, there is no payment
            $sent           = $sent && !($error_code >= 400 && $error_code < 500);
        }

        // Since PHP 8.0 the handle is closed by itself; curl_close() is deprecated since 8.5
        if (PHP_VERSION_ID < 80000)
        {
            curl_close($curl);
        }

        if (!empty($error_message))
        {
            throw new PayneteasyException($error_message, [
                'response' => $error_code,
                // False: the request never left, there is no payment
                'request_sent' => $sent
            ]);
        }

        if(empty($response))
        {
            throw new PayneteasyException('Host response is empty', [
                'response' => $response
            ]);
        }

        $responseFields = array();

        parse_str($response, $responseFields);

        // The gateway separates fields with "\n&", so every value ends with a line break
        return array_map(function ($value) {
            return is_string($value) ? trim($value) : $value;
        }, $responseFields);

    }

    protected function parseHeadersToArray($rawHeaders)
    {
        $lines = explode("\r\n", $rawHeaders);
        $headers = [];
        foreach($lines as $line) {
            if (strpos($line, ':') === false ){
                continue;
            }
            list($key, $value) = explode(': ', $line);
            $headers[$key] = $value;
        }
        return $headers;
    }

    protected function encode($data)
    {
        if (is_string($data)) {
            return $data;
        }
        $result = json_encode($data);
        $error = json_last_error();
        if ($error != JSON_ERROR_NONE) {
            throw new PayneteasyException('JSON Error: ', [
                'response' => json_last_error_msg()
            ]);
        }
        return $result;
    }

    public static function prepareOrderId($orderId, $forUrl = false)
    {
        $orderId = str_replace(['/','#','?','|',' '], ['-'], $orderId);
        if ($forUrl) {
            $orderId = urlencode($orderId);
        }
        return $orderId;
    }
}
