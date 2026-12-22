<?php

namespace Src\Classes\Api;

// Preventing direct access to the script, because it must be included by the "include" directive.
defined('BOOTSTRAP') or die('Access denied');

use \Src\Classes\Common\Request,
    \Src\Classes\Exception\PaynetException;

/**
 * The PaynetApi class provides methods for the PAYNET API.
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

    /** Seconds a request may take at most (0: the usual timeouts) */
    protected $time_limit = 0.0;

    public function __construct($login, $password, $endpoint, $integration_method, $type) {
        $this->login = $login;
        $this->password = $password;
        $this->endpoint = $endpoint;
        $this->integration_method = $integration_method;
        $this->type = $type;
    }

    /**
     * Bounds the next requests to the given seconds (0: the usual timeouts).
     */
    public function setTimeLimit(float $seconds): self
    {
        $this->time_limit = $seconds;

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
        $curl = curl_init($action_url.$this->url.$action);
        if ($curl === false) {
            throw new PaynetException('Cannot start the request', [
                'response' => 0,
                'request_sent' => false,
            ]);
        }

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

        // The usual timeouts, shortened to the time limit of the caller
        if ($this->time_limit > 0) {
            $limit_ms = max(1000, (int) ($this->time_limit * 1000));
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, min(10000, $limit_ms));
            curl_setopt($curl, CURLOPT_TIMEOUT_MS, min(60000, $limit_ms));
        }

        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));

        $response = curl_exec($curl);

        $error_message = '';
        $error_code = 0;
        $http_code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        // Whether the request could have reached the gateway: only https is allowed, so
        // nothing leaves before the TLS handshake is finished (a proxy refusing the
        // tunnel sends bytes but never gets there). A refusal by the gateway or a
        // permanent redirect (the sale API was not reached) means that it was not accepted.
        $sent = curl_getinfo($curl, CURLINFO_APPCONNECT_TIME) > 0;

        if(curl_errno($curl))
        {
            $error_message  = 'Error occurred: ' . curl_error($curl);
            $error_code     = curl_errno($curl);
        }
        elseif($http_code != 200)
        {
            $error_code     = $http_code;
            $error_message  = "Error occurred. HTTP code: '{$error_code}'";
            if (in_array($http_code, [301, 307, 308, 401, 403, 404, 405, 411, 413, 414, 429], true)) {
                $sent = false;
            }
        }

        // curl_close() does nothing since PHP 8.0 and is deprecated since 8.5
        if (PHP_VERSION_ID < 80000) {
            curl_close($curl);
        }

        if (!empty($error_message))
        {
            throw new PaynetException($error_message, [
                'response' => $error_code,
                'request_sent' => $sent,
            ]);
        }

        if(empty($response))
        {
            throw new PaynetException('Host response is empty', [
                'response' => $response,
                'request_sent' => $sent,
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
            throw new PaynetException('JSON Error: ', [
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
