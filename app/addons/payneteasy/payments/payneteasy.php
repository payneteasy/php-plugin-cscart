<?php
// Preventing direct access to the script, because it must be included by the "include" directive.
defined('BOOTSTRAP') or die('Access denied');

use Tygh\Enum\OrderStatuses,
    Tygh\Registry,
    Src\Classes\Api\PaynetApi,
    Src\Classes\Common\PaynetLogger,
    Src\Classes\Exception\PaynetException;


class Payneteasy
{
    /** TRUE when the attempts table has the column of the mark time */
    private static $hasCreated = false;

    /** TRUE when the attempts table has the columns of the time of the last status request and of a stored approval */
    private static $hasChecked = false;

    /** TRUE when the attempts table has the columns of the form address, amount and currency of an attempt */
    private static $hasForm = false;

    // Seconds during which the payment form of a processing attempt is opened again instead of a new form
    private const OPEN_FORM_SECONDS = 900;

    // Seconds a request waits for another request of the same order that is making the payment
    // form: enough for its status check and sale-form request, below a 60 s proxy timeout
    private const FORM_LOCK_WAIT_SECONDS = 30;

    /** Name of the lock held while the attempts are checked and a new payment form is made ('' when not held) */
    private string $formLock = '';

    private string $order_id;
    private array $order_info;
    private array $processor_params;
    public string $mode;
    private PaynetLogger $logger;

    /** Card from the card form of this request: kept in memory only */
    private ?array $card = null;

    /** Row id of the mark written before a card sale (0: none) */
    private int $markerId = 0;

    /** True once a card sale has a stored gateway id */
    private bool $attemptStored = false;

    /** Seconds during which the card form can be sent */
    private const CARD_FORM_TTL = 3600;

    /**
     * Final statuses of a payment attempt that is not paid
     */
    private const FINAL_DECLINED = ['declined', 'filtered', 'error'];

    // Status of a card sale without an answer from the gateway: it may have been made
    private const STATUS_UNKNOWN = 'unknown';

    /**
     * True when the last status check gave no usable result for an attempt of the order
     */
    private $status_unknown = false;

    /** Status of each attempt (by gateway id) in the last check of the order ('unknown' when it could not be read, 'conflict' for a pending signed approval) */
    private $attempt_statuses = [];

    /** Gateway ids of attempts read from the gateway in the last check of the order (not a stored result) */
    private $fresh_ids = [];

    /** Gateway id of the attempt a signed notification names: it is checked first */
    private $notified_id = '';

    /** Status the signed notification reports */
    private $notified_status = '';

    /** Gateway ids of pending signed approvals that the gateway reports as a confirmed decline */
    private $conflict_declines = [];

    /** Gateway id of the attempt a signed notification reports approved: a decline of it is not stored */
    private $approval_notified_id = '';

    // Work of one check of the order: status requests for attempts without a stored result, and seconds
    private const STATUS_REQUESTS_PER_CHECK = 5;
    private const STATUS_CHECK_SECONDS = 20;

    /** Time by which the status requests of a notification end (0: each check has its own) */
    private $deadline = 0.0;

    /** Status of the gateway found by the last status check of the order (under its lock) */
    private $checked_status = '';

    /** Status answer of the last status check of the order (under its lock) */
    private $checked_data = [];

    /** True when the last status check had a final status for the order but the order did not take it */
    private $status_not_applied = false;

    // Customer texts used when the language variables cannot be read
    private const TEXT_UNKNOWN = 'The result of your payment is not known yet. Please do not pay again: contact the store, which will check the payment.';
    private const TEXT_NOT_STARTED = 'The payment could not be started. Please try again later or choose another payment method.';

    /** True once an earlier sale of the order was found approved or processing before a new one */
    private bool $priorSale = false;

    /** True once the earlier attempts of the order were checked and none may be paid */
    private bool $noPriorSale = false;

    // Final statuses a gateway notification can report
    private const NOTIFIED_FINAL = ['approved', 'declined', 'filtered', 'error'];

    // Milliseconds: a customer request asks the gateway about an order at most once in this
    // window, and the same signed notification is processed at most once in it
    private const STATUS_WINDOW_MS = 3000;

    // Kind of a result request, found before the order is read
    public const REQUEST_GATEWAY = 'gateway';
    public const REQUEST_OWNER = 'owner';
    public const REQUEST_OTHER = 'other';

    /** Kind of this result request (REQUEST_*), '' for the other entry points */
    private string $requestClass = '';

    /** Whether the request comes from the customer of the order (null: not checked yet) */
    private ?bool $resultOwner = null;


    public function __construct(
        string $order_id,
        array $order_info,
        array $processor_data,
        string $mode,
        string $request_class = ''
    ) {
        $this->mode = $mode ?: '';
        $this->requestClass = $request_class;

        $this->setPaynetLogger();

        $this->initProperties(
            $order_id,
            $order_info,
            $processor_data
        );
    }


    /**
     * Initializes the properties required to process the payment
     *
     * @param string  $order_id        The order ID.
     * @param array   $order_info      Order information, including order details.
     * @param array   $processor_data  Processor data, including payment parameters.
     *
     * @return void
     */
    private function initProperties(
        string $order_id,
        array $order_info,
        array $processor_data
    ) {
        try {

            // Set order_id
            $this->setOrderId($order_id, $order_info);

            $this->setOrderInfo($order_info);

            $this->setProcessorParams($processor_data);

            // Logging request data
            if (in_array($this->mode, ['return', 'webhook'])) $this->logger->debug(
                __FUNCTION__ . ' > ' . $this->mode . ': ',
                ($this->mode === 'return') ? ['request_data' => $this->getLoggedRequestFields()] : ['php_input' => json_decode(file_get_contents('php://input'))]
            );

        } catch (\Throwable $e) {
            // Handle exception and log error
            $this->logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s;',
                $e->getMessage()
            ));

            throw $e;

        }
    }


    /**
     * The fields of the return request that are written to the log.
     * The rest of the request (customer data, card fields) is not logged.
     *
     * @return array
     */
    private function getLoggedRequestFields(): array
    {
        $fields = [];
        foreach (['payment', 'merchant_order', 'client_orderid', 'orderid', 'status', 'type'] as $name) {
            if (isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name])) {
                $fields[$name] = substr((string) $_REQUEST[$name], 0, 64);
            }
        }

        return $fields;
    }


    /**
     * Gets and sets the order_id property.
     *
     * @param string  $order_id    The order ID.
     * @param array   $order_info  Order information, including order details.
     *
     * @return void
     */
    private function setOrderId(string $order_id, array $order_info): void
    {
        $this->order_id = $order_id ?: '';
        if (empty($this->order_id)) {
            $this->order_id = (string) ($_REQUEST['merchant_order'] ?? $_REQUEST['client_orderid'] ?? '');
            if (!empty($order_info)) {
                $this->order_id = (string) ($order_info['order_id'] ?? '');
            }
        }

        if (!ctype_digit($this->order_id)) {
            $this->order_id = '';
        }

        if (empty($this->order_id)) {
            throw new PaynetException(__('payneteasy_order_id_not_found'), ['invalid_request' => true]);
        }
    }


    /**
     * Gets and sets the order_info property.
     *
     * @param array $order_info  Order information, including order details.
     *
     * @return void
     * @throws Exception
     */
    private function setOrderInfo(array $order_info): void
    {
        $this->order_info = $order_info ?: fn_get_order_info($this->order_id);

        // Retrieve order information based on the order ID.
        if (empty($this->order_info)) {
            throw new PaynetException(__('payneteasy_order_not_found'), ['invalid_request' => true]);
        }
    }


    /**
     * Gets and sets the processor_params property.
     *
     * @param array $processor_data  Processor data, including payment parameters.
     *
     * @return void
     * @throws Exception
     */
    private function setProcessorParams(array $processor_data): void
    {
        $payment_id = db_get_field("SELECT payment_id FROM ?:orders WHERE order_id = ?i", $this->order_id);

        // Notifications name the order themselves: only accept orders paid with this processor.
        $processor_script = db_get_field(
            'SELECT p.processor_script FROM ?:payments AS m'
            . ' INNER JOIN ?:payment_processors AS p ON p.processor_id = m.processor_id'
            . ' WHERE m.payment_id = ?i',
            $payment_id
        );
        if ($processor_script !== 'payneteasy.php') {
            throw new PaynetException(__('payneteasy_empty_processor_params'), ['invalid_request' => true]);
        }

        if (empty($this->processor_params) && !empty($payment_id) && $payment_method_data = fn_get_payment_method_data($payment_id)) {
            $this->processor_params = $payment_method_data['processor_params'];
        }

        if (empty($this->processor_params)) {
            throw new PaynetException(__('payneteasy_empty_processor_params'), ['invalid_request' => true]);
        }
    }


    /**
     * Handle the payment response.
     *
     * Handle the payment response logic, including error handling.
     * This function checks and processes the payment response based on the provided $mode.
     * If an error occurs during response handling, an exception is thrown with an error message.
     *
     * @return void
     * @throws Exception If an error occurs during response handling, an exception is thrown with an error message.
     */
    public function handleResponse(): void
    {
        if ($this->mode === 'card') {
            try {
                $this->handleCardForm();
            } catch (\Throwable $e) {
                $this->failSafe($e);
            }
            exit;
        }

        // Only the result addresses come here (the entry point answers the others), each
        // classified before the order was read. The kind is checked again with the key of the
        // payment method of this order: a request that does not pass gets the same answer as
        // any other request of an outsider.
        if (!in_array($this->mode, ['return', 'webhook'], true)
            || (string) (int) $this->order_id !== (string) (int) self::requestOrderId()
            || ($this->mode === 'webhook' && ($this->requestClass !== self::REQUEST_GATEWAY || !$this->isSignedCallback()))
            || ($this->mode === 'return' && (!in_array($this->requestClass, [self::REQUEST_GATEWAY, self::REQUEST_OWNER], true)
                || !$this->isResultOwner()))) {
            self::answerOutsider($this->mode);
        }

        try {
            // A signed notification is not limited by the window of the order, but the same
            // notification is processed at most once in the window: a repeat is asked to come later.
            // A customer request asks the gateway at most once per window for the order: within
            // it the order is shown as it is.
            if ($this->mode === 'webhook') {
                if (!$this->claimWindow('n:' . sha1(strtolower(self::requestField('control'))))) {
                    $this->logger->debug(__FUNCTION__ . ' > the same notification was processed a moment ago, the gateway is asked to repeat it: ', [
                        'order_id' => $this->order_id
                    ]);
                    $this->answerRetry('busy', 3);
                }
                $may_ask = true;
            } else {
                $may_ask = $this->claimWindow('o:' . (int) $this->order_id);
            }

            // A signed notification may bring the gateway id of a card sale whose
            // answer was lost
            $notified_attempt = ['id' => '', 'status' => '', 'data' => [], 'known' => false];
            if ($this->mode === 'webhook') {
                $notified_attempt = $this->adoptCallbackAttempt();
            }

            // A card sale without an answer: for the customer the gateway is asked for it by
            // the order number (a signed notification brings its id itself)
            if ($may_ask && $this->mode === 'return') {
                $this->resolveLostSale();
            }

            // One request at a time changes the order. A request that cannot get
            // the lock changes nothing: the customer sees the order as it is,
            // the gateway is asked to repeat the notification.
            $checked = $may_ask && $this->changePaymentStatusLocked();
            if ($may_ask && !$checked && $this->mode === 'webhook') {
                $this->answerRetry('busy');
            }

            if ($this->mode === 'return') {
                // Another customer request asked the gateway about the order a moment ago: the
                // order as it is, without a request to the gateway. A paid order, and an order
                // already in the failed (or refunded) status, as usual below; otherwise the order
                // page with the processing text
                $current_order_status = $this->getCurrentOrderStatus();
                $final_now = in_array($current_order_status, [(string) ($this->processor_params['statuses']['failed'] ?? ''), 'E'], true);
                if (!$may_ask && !$this->isOrderPaid() && !$final_now) {
                    fn_set_notification('W', __('warning'), $this->processingText());
                    fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
                    return;
                }

                // The gateway gave no usable result for an attempt of the order, or it was not
                // asked now (the order busy): it may be paid. The order page, not a
                // decline or the placement routines (they offer to pay again)
                if ($may_ask && (!$checked || $this->status_unknown) && !$this->isOrderPaid()) {
                    if ($this->isResultOwner()) {
                        fn_set_notification('W', __('warning'), $this->unknownResultText());
                    }
                    fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
                    return;
                }

                // On an error or refund status
                // clear the cart and redirect to the home page
                // A refund and a decline may share the order status (settings): the stored
                // fixed text of the order tells them apart
                $refunded_text = $this->text('payneteasy_payment_refunded', 'Payment refunded');
                $stored_reason = (string) ($this->order_info['payment_info']['reason_text'] ?? '');
                switch ($current_order_status) {
                  case $this->processor_params['statuses']['failed']:
                  case 'E':
                      $this->unpleasantEnding($stored_reason === $refunded_text || ($current_order_status === 'E' && $current_order_status !== $this->processor_params['statuses']['failed'])
                          ? $refunded_text : $this->declinedText());
                      break;
                  default:
                      // The placement routines put the order into the cart of the
                      // current session: only the customer of the order gets them.
                      // Anyone else is sent to the order page, which asks to sign in.
                      if ($this->isOrderOfCurrentCustomer()) {
                          fn_order_placement_routines('route', $this->order_id, false);
                      } else {
                          fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
                      }
                      break;
                }
            }
            elseif ($this->mode === 'webhook') {
                // 200 means the notification is processed (also when it is left to the merchant
                // with a note). A notification of a sale still in progress is answered 200.
                $notified = isset($_REQUEST['status']) && is_scalar($_REQUEST['status']) ? trim((string) $_REQUEST['status']) : '';
                if (in_array($notified, self::NOTIFIED_FINAL, true) && $this->isSignedCallback()) {
                    $this->answerNotification($notified_attempt, $notified);
                }
                die('ok');
            }

        } catch (\Throwable $e) {
            try {
                $this->executeErrorScenario($e);
            } catch (\Throwable $e) {
                $this->failSafe($e);
            }
        }
    }


    /**
     * Answers a signed gateway notification that could not be processed now: the gateway repeats it.
     *
     * @param string $body
     *
     * @return void
     */
    private function answerRetry(string $body, int $seconds = 60): void
    {
        http_response_code(503);
        header('Retry-After: ' . $seconds);
        die($body);
    }


    /**
     * The answer to a result request of an outsider (no valid signature, no valid return token,
     * not the customer of the order in the session): the same for any order number, given
     * without reading the order. A notification gets 400, a browser goes to the home page
     * with no message.
     *
     * @param string $mode
     *
     * @return void
     */
    public static function answerOutsider(string $mode): void
    {
        if ($mode === 'webhook') {
            http_response_code(400);
            die('error');
        }
        fn_redirect(fn_url('', 'C', 'current'));
        exit;
    }


    /**
     * Finds the kind of a result request before the order is read: a notification signed with
     * the key of a PaynetEasy payment method; the customer of the order (a valid return token,
     * a signed return, or the order allowed to the session); anyone else. The handler checks the
     * kind again with the key of the payment method of the order.
     *
     * @param string $mode 'return' or 'webhook'
     *
     * @return string One of REQUEST_*
     */
    public static function classifyResultRequest(string $mode): string
    {
        $order_id = self::requestOrderId();
        if ($order_id === '') {
            return self::REQUEST_OTHER;
        }

        $keys = self::controlKeys();
        foreach ($keys as $key) {
            if (self::isSignedFor($order_id, $key)) {
                return self::REQUEST_GATEWAY;
            }
        }
        if ($mode !== 'return') {
            return self::REQUEST_OTHER;
        }

        $token = self::requestField('rt');
        foreach ($keys as $key) {
            if (self::isReturnTokenValid($order_id, $token, $key)) {
                return self::REQUEST_OWNER;
            }
        }

        // Orders started before the return token: the customer of the order in the session
        $auth = Tygh::$app['session']['auth'] ?? [];
        if (is_array($auth) && !empty($auth) && fn_is_order_allowed((int) $order_id, $auth)) {
            return self::REQUEST_OWNER;
        }

        return self::REQUEST_OTHER;
    }


    /**
     * The gateway returns the customer with a cross-site POST, which carries no SameSite=Lax
     * session cookie. Answering it would replace the customer's session with an empty one and
     * send them to the login page. The request is re-issued as a same-site GET without a new
     * session cookie, before the order is read: the answer is the same for any order number.
     * A valid return token is kept; a return signed by the gateway gets one.
     *
     * @return void
     */
    public static function redirectReturnPost(): void
    {
        $target = 'payment_notification.return?payment=payneteasy';
        $order_id = self::requestOrderId();
        if ($order_id !== '') {
            $target .= '&merchant_order=' . (int) $order_id;
            $token = '';
            $sent = self::requestField('rt');
            foreach (self::controlKeys() as $key) {
                if (self::isReturnTokenValid($order_id, $sent, $key)) {
                    $token = $sent;
                    break;
                }
                if (self::isSignedFor($order_id, $key)) {
                    $token = self::returnToken($order_id, $key);
                    break;
                }
            }
            if ($token !== '') {
                $target .= '&rt=' . $token;
            }
        }

        header_remove('Set-Cookie');
        header('Location: ' . fn_url($target, 'C', 'current'), true, 303);
        exit;
    }


    /**
     * The order number a result request names (merchant_order or client_orderid), '' when it is
     * missing or not a number.
     *
     * @return string
     */
    private static function requestOrderId(): string
    {
        $value = $_REQUEST['merchant_order'] ?? $_REQUEST['client_orderid'] ?? '';
        if (!is_scalar($value)) {
            return '';
        }
        $value = (string) $value;

        return ctype_digit($value) && strlen($value) <= 10 ? $value : '';
    }


    /**
     * A scalar field of the request, trimmed ('' when missing).
     *
     * @param string $name
     *
     * @return string
     */
    private static function requestField(string $name): string
    {
        return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
    }


    /**
     * Control keys of the PaynetEasy payment methods of the shop (the settings, not the order).
     *
     * @return string[]
     */
    private static function controlKeys(): array
    {
        $keys = [];
        $rows = db_get_fields(
            'SELECT m.processor_params FROM ?:payments AS m'
            . ' INNER JOIN ?:payment_processors AS p ON p.processor_id = m.processor_id'
            . ' WHERE p.processor_script = ?s',
            'payneteasy.php'
        );
        foreach ($rows ?: [] as $raw) {
            $params = $raw ? @unserialize((string) $raw, ['allowed_classes' => false]) : [];
            $key = is_array($params) ? (string) ($params['control_key'] ?? '') : '';
            if ($key !== '') {
                $keys[$key] = true;
            }
        }

        return array_map('strval', array_keys($keys));
    }


    /**
     * TRUE for a gateway request about the order signed with the key:
     * sha1(status + orderid + client_orderid + key).
     *
     * @param string $order_id
     * @param string $key
     *
     * @return bool
     */
    private static function isSignedFor(string $order_id, string $key): bool
    {
        $status = self::requestField('status');
        $paynet_order_id = self::requestField('orderid');
        $client_order_id = self::requestField('client_orderid');

        return $key !== '' && $status !== '' && $paynet_order_id !== ''
            && $client_order_id === $order_id
            && hash_equals(sha1($status . $paynet_order_id . $client_order_id . $key), strtolower(self::requestField('control')));
    }


    /**
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order number)
     * with the control key. Nothing is stored; a new control key makes old tokens invalid.
     *
     * @param string $order_id
     * @param string $key
     *
     * @return string
     */
    private static function returnToken(string $order_id, string $key): string
    {
        return substr(hash_hmac('sha256', 'return:' . (int) $order_id, $key), 0, 32);
    }


    /**
     * @param string $order_id
     * @param string $token
     * @param string $key
     *
     * @return bool
     */
    private static function isReturnTokenValid(string $order_id, string $token, string $key): bool
    {
        return $key !== '' && preg_match('/^[0-9a-f]{32}$/', $token) === 1
            && hash_equals(self::returnToken($order_id, $key), $token);
    }


    /**
     * Whether this return request comes from the customer of the order: a valid return token
     * for the key of its payment method, a return signed by the gateway, or the order allowed to
     * the session.
     *
     * @return bool
     */
    private function isResultOwner(): bool
    {
        if ($this->resultOwner === null) {
            $this->resultOwner = self::isReturnTokenValid($this->order_id, self::requestField('rt'), (string) ($this->processor_params['control_key'] ?? ''))
                || $this->isSignedCallback()
                || $this->isOrderOfCurrentCustomer();
        }

        return $this->resultOwner;
    }


    /**
     * Takes the window of a key (an order for customer requests, a notification): FALSE when the
     * key was taken less than STATUS_WINDOW_MS ago, or when the window cannot be read in time.
     * When the table cannot be used the request is not limited.
     *
     * @param string $key
     *
     * @return bool
     */
    private function claimWindow(string $key): bool
    {
        // Per request: false once the table could not be used (the request is not limited)
        static $usable = true;
        if (!$usable) {
            return true;
        }

        // The read and the write of the window are made under a lock of the key
        $shop = Registry::get('config.db_name') . '|' . Registry::get('config.table_prefix');
        $lock_name = 'payneteasy_' . substr(sha1($shop), 0, 16) . '_w' . substr(sha1($key), 0, 24);
        if ((int) db_get_field('SELECT GET_LOCK(?s, ?i)', $lock_name, 2) !== 1) {
            return false;
        }

        try {
            $now = (int) floor(microtime(true) * 1000);
            try {
                $last = (int) db_get_field('SELECT asked FROM ?:payneteasy_status_window WHERE wkey = ?s', $key);
            } catch (\Throwable $e) {
                // The table is created only when it is missing (installs of earlier versions)
                if (!$this->createWindowTable()) {
                    throw $e;
                }
                $last = (int) db_get_field('SELECT asked FROM ?:payneteasy_status_window WHERE wkey = ?s', $key);
            }
            if ($last > 0 && $now - $last < self::STATUS_WINDOW_MS && $now >= $last) {
                return false;
            }
            db_query('REPLACE INTO ?:payneteasy_status_window (wkey, asked) VALUES (?s, ?i)', $key, $now);
            // Old windows are removed now and then
            if (mt_rand(1, 100) === 1) {
                db_query('DELETE FROM ?:payneteasy_status_window WHERE asked < ?i', $now - 3600000);
            }
        } catch (\Throwable $e) {
            $usable = false;
            $this->logger->error(__FUNCTION__ . ' > the window table is not available, the request is not limited (' . get_class($e) . ')');
        } finally {
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        }

        return true;
    }


    /**
     * Creates the window table when it is missing.
     *
     * @return bool True when the table was missing and is created now
     */
    private function createWindowTable(): bool
    {
        try {
            $table = Registry::get('config.table_prefix') . 'payneteasy_status_window';
            if (db_get_field('SHOW TABLES LIKE ?s', $table)) {
                return false;
            }
            db_query('CREATE TABLE IF NOT EXISTS ?:payneteasy_status_window ('
                . 'wkey varchar(64) NOT NULL PRIMARY KEY, asked bigint unsigned NOT NULL)');

            return (bool) db_get_field('SHOW TABLES LIKE ?s', $table);
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Answers a signed notification with a final status. Returns when it is processed (the
     * caller answers 200), including a result left to the merchant with a note. Otherwise
     * answers and ends the request:
     * - an id the order does not know: 503 when it could not be read, else 400;
     * - the check of the order under its lock has no final status of that attempt that agrees
     *   with the notification (not read, still processing, a decline for a notified approval),
     *   or a clear result (paid, failed, or the result of the only attempt) was not recorded: 503.
     *
     * @param array  $attempt  The attempt the notification names, from adoptCallbackAttempt()
     * @param string $notified The status the notification reports
     *
     * @return void
     */
    private function answerNotification(array $attempt, string $notified): void
    {
        $context = ['order_id' => $this->order_id, 'notified' => $notified, 'paynet_order_id' => $attempt['id']];

        // An id the order does not know: the lookup (to attach it to a card sale without an
        // answer) could not read it, or it is not an attempt of the order
        if (!$attempt['known']) {
            if (!in_array((string) $attempt['status'], array_merge(self::NOTIFIED_FINAL, ['refunded']), true)) {
                $this->logger->error(__FUNCTION__ . ' > the attempt of the notification could not be read, the gateway is asked to repeat it: ', $context);
                $this->answerRetry('retry');
            }
            $this->logger->error(__FUNCTION__ . ' > the attempt of the notification is not an attempt of the order: ', $context);
            http_response_code(400);
            die('error');
        }

        // The check under the lock gives the status of the attempt: read from the gateway now, or
        // a stored decline or refund (they do not change). It must be final and agree with the
        // notification (an approval: approved, or refunded for a refund; a decline: a decline).
        // Other attempts do not matter here: they are decided by their own notifications and checks
        // A pending signed approval that the gateway reports as a confirmed decline: the status was
        // read and is final, so the notification (approval or decline) is processed; the attempt
        // stays in conflict (no new sale, the order as it is) and the merchant has a note
        $checked = (string) ($this->attempt_statuses[(string) $attempt['id']] ?? '');
        if (!$this->status_not_applied && $checked === 'conflict' && in_array((string) $attempt['id'], $this->conflict_declines, true)) {
            return;
        }
        // A decline of another operation of a payment whose state is final and known (refunded, or
        // approved as the gateway reports now, e.g. a declined refund) does not change it: processed
        if (!$this->status_not_applied && $notified !== 'approved' && ($checked === 'refunded'
                || ($checked === 'approved' && in_array((string) $attempt['id'], $this->fresh_ids, true)))) {
            $this->addStaffNote('PaynetEasy: a declined operation was reported for the payment ' . $attempt['id']
                . ', which stays ' . $checked . '.');
            return;
        }
        $agrees = $notified === 'approved' ? in_array($checked, ['approved', 'refunded'], true) : in_array($checked, self::FINAL_DECLINED, true);
        $read = in_array((string) $attempt['id'], $this->fresh_ids, true) || $checked !== 'approved';
        if ($this->status_not_applied || !$agrees || !$read) {
            $context['checked'] = $checked;
            $this->logger->error(__FUNCTION__ . ' > the result of the notification is not recorded yet, the gateway is asked to repeat it: ', $context);
            $this->answerRetry('retry');
        }
    }


    /**
     * The last answer of an entry point after an error the usual handling did not cover:
     * no server error page. The gateway is asked to repeat its notification; the customer
     * gets a fixed text, never one that invites to pay again when a sale may exist.
     *
     * @param \Throwable $e
     *
     * @return void
     */
    public function failSafe(\Throwable $e): void
    {
        try {
            $this->logger->error(__FUNCTION__ . ' > ' . get_class($e) . ': ' . $e->getMessage(), [
                'order_id' => $this->order_id
            ]);
        } catch (\Throwable $ignored) {
        }

        if ($this->mode === 'webhook') {
            $this->answerRetry('error');
        }

        // A sale may exist until the check of the earlier attempts found none
        $sale_may_exist = !$this->noPriorSale || $this->mode === 'return' || $this->markerId > 0 || $this->attemptStored
            || $this->priorSale || $this->status_unknown;
        $text = $sale_may_exist ? self::TEXT_UNKNOWN : self::TEXT_NOT_STARTED;
        $order_page = $this->mode === 'return' && $this->order_id !== '';
        try {
            // Translations need the database, which may be the cause of the error
            $text = $sale_may_exist ? $this->unknownResultText() : $this->notStartedText();
            fn_set_notification('E', __('error'), htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
            fn_redirect(fn_url($order_page ? 'orders.details?order_id=' . (int) $this->order_id : '', 'C', 'current'));
        } catch (\Throwable $ignored) {
            header('Content-Type: text/html; charset=utf-8');
            echo htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
        exit;
    }


    /**
     * Changes the order status under a lock of this order.
     *
     * @return bool False when another request holds the lock and nothing was done
     */
    private function changePaymentStatusLocked(): bool
    {
        $this->checked_status = '';
        $this->checked_data = [];
        $lock_name = $this->getOrderLockName();

        // The lock belongs to the database connection, so it is also released
        // when the request ends in any other way.
        if ((int) db_get_field('SELECT GET_LOCK(?s, ?i)', $lock_name, 30) !== 1) {
            $this->logger->error(
                __FUNCTION__ . ' > the order is being processed by another request, order not changed: ', [
                'order_id' => $this->order_id
            ]);
            return false;
        }

        try {
            $this->changePaymentStatus();
        } finally {
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        }

        return true;
    }


    /**
     * Lock name of the order: database locks are shared by all shops of the database server.
     *
     * @return string
     */
    private function getOrderLockName(): string
    {
        $shop = Registry::get('config.db_name') . '|' . Registry::get('config.table_prefix');

        return 'payneteasy_' . substr(sha1($shop), 0, 16) . '_' . (int) $this->order_id;
    }


    /**
     * Gets the data for closing the payment
     *
     * @return void
     */
    private function changePaymentStatus(): void
    {
        $this->status_not_applied = false;

        // Get the current payment status
        $payment_status_data = $this->getPaymentStatusData($this->order_id);
        $payment_status = trim($payment_status_data['status'] ?? '');
        $this->checked_status = $payment_status;
        $this->checked_data = $payment_status_data;
        $payment_id = db_get_field("SELECT payment_id FROM ?:orders WHERE order_id = ?i", $this->order_id);
        if (empty($this->processor_params) && !empty($payment_id) && $payment_method_data = fn_get_payment_method_data($payment_id)) {
            $this->processor_params = $payment_method_data['processor_params'];
        }
        $paid_status = $this->processor_params['statuses']['paid'];
        $failed_status = $this->processor_params['statuses']['failed'];

        $available_statuses = [
            // Still in progress: Open, a standard status the shop sees as placed and
            // not paid; the final answer of the gateway sets the paid or failed status
            'processing' => [
                'order_status' => OrderStatuses::OPEN,
                'reason_text' => __('payneteasy_payment_received_but_not_confirmed')
            ],
            'approved' => [
                'order_status' => $paid_status,
                'reason_text' => __('approved')
            ],
            'error' => [
                'order_status' => $failed_status,
                // The shop shows reason_text to the customer: a fixed text; the reason of the
                // gateway goes to the log only (payment data may be shown on the order page)
                'reason_text' => $this->declinedText()
            ],
            'declined' => [
                'order_status' => $failed_status,
                // The shop shows reason_text to the customer: a fixed text; the reason of the
                // gateway goes to the log only (payment data may be shown on the order page)
                'reason_text' => $this->declinedText()
            ],
            'filtered' => [
                'order_status' => $failed_status,
                // The shop shows reason_text to the customer: a fixed text; the reason of the
                // gateway goes to the log only (payment data may be shown on the order page)
                'reason_text' => $this->declinedText()
            ],
            'refunded' => [
                'order_status' => 'E',
                'reason_text' => __('payneteasy_payment_refunded')
            ]
        ];

        $order_status_data = $available_statuses[$payment_status] ?? [];

        // The reason of a refusal is for the merchant: the log keeps it, the customer gets a fixed text
        if (in_array($payment_status, ['error', 'declined', 'filtered'], true)
            && trim((string) ($payment_status_data['error-message'] ?? '')) !== '') {
            $this->logger->error(__FUNCTION__ . ' > payment refused by the gateway: ', [
                'order_id' => $this->order_id,
                'status' => $payment_status,
                'reason' => trim((string) $payment_status_data['error-message'])
            ]);
        }

        // An approved sale counts only for the amount and currency of this order.
        if ($payment_status === 'approved' && !$this->isPaidInFull($payment_status_data)) {
            $this->logger->error(
                __FUNCTION__ . ' > approved amount does not match the order, order not changed: ', [
                'order_id' => $this->order_id,
                'amount' => $payment_status_data['amount'] ?? '',
                'currency' => $payment_status_data['currency'] ?? ''
            ]);
            // Keep the order visible to the merchant (Open), but not paid.
            $current_order_status = $this->getCurrentOrderStatus();
            if (
                !$this->isSettledStatus($current_order_status) &&
                $current_order_status !== 'O' &&
                $this->getAppliedOrderStatus() !== 'O'
            ) {
                $this->status_not_applied = !$this->setOrUpdateOrderStatus([
                    'order_status' => 'O',
                    'reason_text' => 'Paid amount does not match the order'
                ]);
            }
            return;
        }

        // No final answer from the gateway (transport error, unknown order,
        // unknown status): this is not a decline, leave the order as it is.
        if (empty($order_status_data)) {
            $this->logger->error(
                __FUNCTION__ . ' > no usable payment status, order not changed: ', [
                'order_id' => $this->order_id,
                'status' => $payment_status
            ]);
            return;
        }

//        if (
//            $payment_status !== 'refunded' &&
//            isset($payment_status_data['refund_amount'])
//        ) {
//            // Set the refund status
//            $context['order_status'] = 'E';
//            $context['reason_text'] = __('payneteasy_payment_refunded');
//
//            throw new PaynetException($context['reason_text'], $context);
//        }

        // The order status is read again here, after the gateway has answered
        $current_order_status = $this->getCurrentOrderStatus();
        $applied_order_status = $this->getAppliedOrderStatus();

        // Never downgrade a paid order, except for a refund.
        if (
            ($this->isSettledStatus($current_order_status) || $applied_order_status === $paid_status) &&
            $payment_status !== 'approved' &&
            $payment_status !== 'refunded'
        ) {
            return;
        }

        // An order that is paid, or was moved further by the merchant
        // (completed), is not moved back to the paid status.
        if ($payment_status === 'approved' && $this->isSettledStatus($current_order_status)) {
            return;
        }

        // A final result is applied once: later the merchant may move the order
        // further (complete, cancel), a repeated request must not move it back.
        if (
            in_array($payment_status, ['approved', 'refunded'], true) &&
            $applied_order_status === $order_status_data['order_status'] &&
            !in_array($current_order_status, ['', OrderStatuses::INCOMPLETED, $failed_status], true)
        ) {
            return;
        }

        if (!empty($order_status_data)) {
            if ($current_order_status !== $order_status_data['order_status']) {
                // The status counts as recorded only when the order took it
                $applied = $this->setOrUpdateOrderStatus([
                    'order_status' => $order_status_data['order_status'],
                    'reason_text' => $order_status_data['reason_text']
                ]);

//                if (isset($order_status_data['fnc'])) $order_status_data['fnc']();

                $this->status_not_applied = !$applied;
            }
        } elseif ($current_order_status !== $failed_status) {
            $this->setOrUpdateOrderStatus([
                'order_status' => $failed_status,
                'reason_text' => $this->declinedText()
            ]);

            // Logging unsuccessful payment
            $this->logger->error(
                __FUNCTION__ . ' > getOrderInfo. Payment not paid: ', [
                'order_id' => $this->order_id
            ]);
        }
    }


    /**
     * Gets the order status from the PAYNET API.
     *
     * One attempt: its own status, as before (an approved refund as 'refunded'). Several attempts
     * (a customer may pay again after a decline, or in another tab) give a result only in two
     * clear cases:
     * - an approved sale that covers the order amount and currency: the first such approval
     *   (more of them: a note about an extra payment);
     * - every attempt is a confirmed decline of the sale: the latest decline.
     * A sale still processing next to declined ones gives 'processing'. Anything else (a refund of
     * any attempt, an approval for another amount or currency, an answer that cannot be used, a
     * card sale without an answer) gives 'unknown': the order is left as it is and the merchant
     * gets a note per payment.
     *
     * @return array
     */
    private function getPaymentStatusData($order_id): array
    {
        $order_id = $this->order_id ?? $order_id;

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderInfo - INPUT: ', [
            'arguments' => [
                'order_id' => $order_id,
            ]
        ]);

        $payment_id = db_get_field("SELECT payment_id FROM ?:orders WHERE order_id = ?i", $order_id);
        if (!empty($payment_id) && $payment_method_data = fn_get_payment_method_data($payment_id)) {
            $this->processor_params = $payment_method_data['processor_params'];
        }

        // Every attempt of the order, newest first, each by its own gateway id. Without an attempt
        // there is nothing to ask: a status request without the gateway id is answered by the
        // merchant order number, which may belong to a transaction of another shop or of an
        // earlier database
        $this->ensurePaymentsTable();
        $attempts = db_get_array(
            'SELECT id, paynet_order_id, final_status' . (self::$hasChecked ? ', checked, final_amount' : '') . ' FROM ?:payneteasy_payments WHERE merchant_order_id = ?i ORDER BY id DESC',
            $order_id
        );
        $this->attempt_statuses = [];
        $this->fresh_ids = [];
        $this->conflict_declines = [];
        // Several rows may name the same payment: each gateway id once
        $unique = [];
        foreach ($attempts ?: [] as $row) {
            $paynet_order_id = (string) $row['paynet_order_id'];
            if ($paynet_order_id === '0' || !isset($unique[$paynet_order_id])) {
                $unique[$paynet_order_id === '0' ? 'mark' . $row['id'] : $paynet_order_id] = $row;
            }
        }

        // A stored decline or refund is final: the gateway is not asked again. The others are asked
        // within the bounds of one check (requests, seconds), in this order: the attempt the
        // notification names; one stored approval that covers the order (asked longest ago), so
        // that a known approval is confirmed and can pay the order; the attempts without a stored
        // result (also one in conflict with a signed approval); the other stored approvals (they
        // may have been refunded since). Within each group the one asked longest ago first, so
        // that repeated checks reach them all; a stored approval not asked now keeps its result.
        $to_ask = [];
        $position = 0;
        $covering_asked = false;
        foreach ($unique as $row) {
            $paynet_order_id = (string) $row['paynet_order_id'];
            $final_status = trim((string) ($row['final_status'] ?? ''));
            $position++;
            // A stored decline or refund is not asked again, except for the attempt a notification
            // names when the notification does not agree with it (e.g. a declined refund of a refund)
            $stored_final = in_array($final_status, array_merge(['refunded'], self::FINAL_DECLINED), true);
            if ($paynet_order_id === '0' || ($stored_final && !($paynet_order_id === $this->notified_id
                && !in_array($final_status, $this->notified_status === 'approved' ? ['approved', 'refunded'] : self::FINAL_DECLINED, true)))) {
                continue;
            }
            $group = $final_status === 'approved' ? 3 : 2;
            if ($group === 3 && $this->isPaidInFull($this->storedApproval($row, $order_id))) {
                $group = 1;
            }
            $to_ask[$paynet_order_id] = [$paynet_order_id === $this->notified_id ? 0 : $group, (int) ($row['checked'] ?? 0), $position];
        }
        // Only one stored covering approval goes before the others; the rest wait with the approvals
        asort($to_ask);
        foreach ($to_ask as $paynet_order_id => $priority) {
            if ($priority[0] === 1) {
                if ($covering_asked) {
                    $to_ask[$paynet_order_id][0] = 3;
                }
                $covering_asked = true;
            }
        }
        asort($to_ask);
        $answers = [];
        $requests = 0;
        $deadline = $this->deadline > 0 ? $this->deadline : microtime(true) + self::STATUS_CHECK_SECONDS;
        foreach (array_keys($to_ask) as $paynet_order_id) {
            $paynet_order_id = (string) $paynet_order_id;
            $notified = $paynet_order_id === $this->notified_id;
            $remaining = $deadline - microtime(true);
            if ($remaining < 1 || (!$notified && $requests >= self::STATUS_REQUESTS_PER_CHECK)) {
                // Not asked now: a stored approval keeps its result, any other attempt is not known
                continue;
            }
            $requests += $notified ? 0 : 1;
            try {
                // Each request ends within the time left
                $answers[$paynet_order_id] = $this->readAttemptStatus($paynet_order_id, $remaining);
            } catch (\Throwable $e) {
                // One attempt: the check fails as before. Next to other attempts the others still
                // count; this one is not known now (no note: it is temporary)
                if (count($unique) === 1) {
                    throw $e;
                }
                $this->logger->error(__FUNCTION__ . ' > the status of an attempt was not read (' . get_class($e) . ')', [
                    'order_id' => $order_id,
                    'paynet_order_id' => $paynet_order_id
                ]);
            }
            if (self::$hasChecked) {
                db_query('UPDATE ?:payneteasy_payments SET checked = ?i WHERE merchant_order_id = ?i AND paynet_order_id = ?s', time(), $order_id, $paynet_order_id);
            }
        }

        $results = [];
        foreach ($unique as $row) {
            $paynet_order_id = (string) $row['paynet_order_id'];

            // A card sale without an answer: there is no gateway id to ask about
            if ($paynet_order_id === '0') {
                $results[] = ['id' => '0', 'status' => self::STATUS_UNKNOWN, 'sale' => true, 'data' => []];
                continue;
            }

            // A stored result that was not asked again now
            $final_status = trim((string) ($row['final_status'] ?? ''));
            $attempt = $answers[$paynet_order_id] ?? null;
            if ($attempt === null && in_array($final_status, array_merge(['approved', 'refunded'], self::FINAL_DECLINED), true)) {
                $this->attempt_statuses[$paynet_order_id] = $final_status;
                $results[] = ['id' => $paynet_order_id, 'status' => $final_status, 'sale' => $final_status !== 'refunded', 'cached' => true,
                    'data' => $this->storedApproval($row, $order_id)];
                continue;
            }

            // A decline that contradicts a signed approval (now or before) is not a result, and a
            // pending signed approval stays unresolved (also while the gateway reports processing)
            // until the gateway confirms an approval or a refund: the attempt stays in conflict
            // (asked again by every check, no new sale, no new form), the order is not changed, the
            // merchant gets a note next to other attempts
            if ($attempt !== null && $attempt['confirmed']
                && (($paynet_order_id === $this->approval_notified_id && $attempt['sale'] && in_array($attempt['status'], self::FINAL_DECLINED, true))
                    || ($final_status === 'conflict' && !in_array($attempt['status'], ['approved', 'refunded'], true)))) {
                $this->logger->error(__FUNCTION__ . ' > the gateway does not confirm a signed approval yet: ', [
                    'order_id' => $order_id,
                    'paynet_order_id' => $paynet_order_id,
                    'status' => $attempt['status']
                ]);
                if ($final_status !== 'conflict') {
                    // Never in place of a stored approval or refund: when another request stored one
                    // meanwhile, that stored result is used
                    db_query(
                        "UPDATE ?:payneteasy_payments SET final_status = 'conflict' WHERE merchant_order_id = ?i AND paynet_order_id = ?s AND IFNULL(final_status, '') IN (?a)",
                        $order_id, $paynet_order_id, array_merge([''], self::FINAL_DECLINED)
                    );
                    $stored = db_get_row(
                        'SELECT paynet_order_id, final_status' . (self::$hasChecked ? ', final_amount' : '') . ' FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1',
                        $order_id, $paynet_order_id
                    );
                    $stored_status = trim((string) ($stored['final_status'] ?? ''));
                    if (in_array($stored_status, ['approved', 'refunded'], true)) {
                        $this->attempt_statuses[$paynet_order_id] = $stored_status;
                        $results[] = ['id' => $paynet_order_id, 'status' => $stored_status, 'sale' => $stored_status !== 'refunded', 'cached' => true,
                            'data' => $this->storedApproval($stored, $order_id)];
                        continue;
                    }
                }
                if ($attempt['sale'] && in_array($attempt['status'], self::FINAL_DECLINED, true)) {
                    // A confirmed decline against a signed approval: the merchant checks it
                    $this->conflict_declines[] = $paynet_order_id;
                    $this->addStaffNote('PaynetEasy: a signed approval for the payment ' . $paynet_order_id
                        . ' is contradicted by a confirmed decline. Check the payment in the PaynetEasy account.');
                }
                $this->attempt_statuses[$paynet_order_id] = 'conflict';
                $results[] = ['id' => $paynet_order_id, 'status' => 'conflict', 'sale' => true, 'data' => ['status' => self::STATUS_UNKNOWN]];
                continue;
            }
            if ($attempt === null && $final_status === 'conflict') {
                // A pending signed approval not asked now stays pending
                $this->attempt_statuses[$paynet_order_id] = 'conflict';
                $results[] = ['id' => $paynet_order_id, 'status' => 'conflict', 'sale' => true, 'data' => ['status' => self::STATUS_UNKNOWN]];
                continue;
            }
            if ($attempt === null) {
                $this->attempt_statuses[$paynet_order_id] = self::STATUS_UNKNOWN;
                $results[] = ['id' => $paynet_order_id, 'status' => self::STATUS_UNKNOWN, 'sale' => true, 'data' => [], 'transient' => true];
                continue;
            }
            $this->logger->debug(__FUNCTION__ . ' > getOrderInfo - OUTPUT: ', [
                'paynet_order_id' => $paynet_order_id,
                'response' => $attempt['data']
            ]);

            // The gateway answers for any transaction id: an answer not about this attempt of
            // this order, or with an unknown status, may hide a payment
            $status = $attempt['status'];
            if (!$attempt['confirmed']) {
                $status = self::STATUS_UNKNOWN;
            } elseif (!in_array($status, array_merge(['approved', 'processing', 'refunded'], self::FINAL_DECLINED), true)) {
                $status = self::STATUS_UNKNOWN;
            }

            // A declined refund leaves the sale as it was: its stored approval or refund stays the
            // result of the attempt (the merchant gets a note), the decline answers the notification
            if (!$attempt['sale'] && in_array($status, self::FINAL_DECLINED, true) && in_array($final_status, ['approved', 'refunded'], true)) {
                $this->addStaffNote('PaynetEasy: a refund of the payment ' . $paynet_order_id . ' was declined by the gateway (the payment stays '
                    . $final_status . ').');
                $this->attempt_statuses[$paynet_order_id] = $status;
                $this->fresh_ids[] = $paynet_order_id;
                $results[] = ['id' => $paynet_order_id, 'status' => $final_status, 'sale' => $final_status !== 'refunded', 'cached' => true,
                    'data' => $this->storedApproval($row, $order_id)];
                continue;
            }

            // A final result is stored (a declined refund leaves the sale paid and is not). A write
            // that lost against another request (e.g. a signed approval meanwhile) is not a result
            if ($this->storeFinalResult($paynet_order_id, $attempt) === false) {
                $this->logger->error(__FUNCTION__ . ' > the result of an attempt was not stored, another request changed it: ', [
                    'order_id' => $order_id,
                    'paynet_order_id' => $paynet_order_id,
                    'status' => $status
                ]);
                $this->attempt_statuses[$paynet_order_id] = self::STATUS_UNKNOWN;
                $results[] = ['id' => $paynet_order_id, 'status' => self::STATUS_UNKNOWN, 'sale' => true, 'data' => [], 'transient' => true];
                continue;
            }

            $this->attempt_statuses[$paynet_order_id] = $status;
            $this->fresh_ids[] = $paynet_order_id;
            $results[] = ['id' => $paynet_order_id, 'status' => $status, 'sale' => $attempt['sale'], 'data' => ['status' => $status] + $attempt['data']];
        }

        $this->status_unknown = false;
        if (count($results) <= 1) {
            // One attempt (or none): its own result
            $only = $results[0] ?? ['status' => '', 'data' => []];
            // A stored approval alone never pays the order
            $this->status_unknown = in_array($only['status'], [self::STATUS_UNKNOWN, 'conflict'], true)
                || ($only['status'] === 'approved' && !empty($only['cached']))
                // A declined refund says nothing about the sale
                || (empty($only['sale']) && in_array($only['status'], self::FINAL_DECLINED, true));

            return $this->status_unknown ? ['status' => self::STATUS_UNKNOWN] : $only['data'];
        }

        $ids = implode(', ', array_filter(array_column($results, 'id'), function ($id) {
            return $id !== '0';
        }));
        $covering = [];
        $processing = null;
        $left = [];
        foreach ($results as $result) {
            if ($result['sale'] && $result['status'] === 'approved' && $this->isPaidInFull($result['data'])) {
                $covering[] = $result;
            } elseif ($result['sale'] && $result['status'] === 'processing') {
                $processing = $processing ?? $result['data'];
            } elseif (!$result['sale'] || !in_array($result['status'], self::FINAL_DECLINED, true)) {
                $left[] = $result;
            }
        }

        // Results that are not one of the clear cases are left to the merchant, a note per
        // payment, operation and status (a card sale without an answer has its own note, an
        // attempt not read now has none: it is decided by its own notification or a later check)
        foreach ($left as $result) {
            if ($result['id'] !== '0' && empty($result['transient'])) {
                $operation = $result['sale'] ? 'sale' : strtolower(trim((string) ($result['data']['transaction-type'] ?? '')));
                $key = 'PaynetEasy: the payment ' . $result['id'] . ' (' . $operation . ', ' . $result['status'] . ')';
                $this->addStaffNote($key . ' is not applied to the order automatically: the order has several payments (' . $ids
                    . '). Check them in the PaynetEasy account.', $key);
            }
        }

        if (!empty($covering)) {
            // The first approval read from the gateway now (attempts are read newest first). A stored
            // approval alone never pays the order: it blocks a new sale, the result stays unknown
            $fresh = array_filter($covering, function ($result) {
                return empty($result['cached']);
            });
            // Several approvals read now: one of them is an extra payment. An approval read now next to
            // a stored one not asked now: possibly a second payment, to be checked
            if (count($fresh) > 1) {
                $this->addStaffNote('PaynetEasy: the order has more than one approved payment ('
                    . implode(', ', array_column($fresh, 'id')) . '). Check them in the PaynetEasy account and refund the extra payment.');
            } elseif (!empty($fresh) && count($covering) > 1) {
                $this->addStaffNote('PaynetEasy: possible duplicate payment of the order, re-check the payments '
                    . implode(', ', array_column($covering, 'id')) . ' in the PaynetEasy account.');
            }
            if (!empty($fresh)) {
                return end($fresh)['data'];
            }
            $this->status_unknown = true;
            return ['status' => self::STATUS_UNKNOWN];
        }
        if (!empty($left)) {
            $this->status_unknown = true;
            return ['status' => self::STATUS_UNKNOWN];
        }

        // A sale still in progress, otherwise every attempt is a declined sale: the latest
        return $processing ?? $results[0]['data'];
    }

    /**
     * Takes the attempt a signed gateway notification names (its orderid). A known attempt is
     * not asked here (the check under the lock asks it). An unknown id is asked once: a card sale
     * whose answer was lost takes it after the status request confirms it belongs to this order.
     *
     * @return array 'id': the gateway id, 'status': status of the attempt ('' when not confirmed),
     *               'data': the status answer, 'known': whether it is an attempt of the order
     */
    private function adoptCallbackAttempt(): array
    {
        $result = ['id' => '', 'status' => '', 'data' => [], 'known' => false];
        $field = function (string $name): string {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };
        $paynet_order_id = $field('orderid');
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) || !$this->isSignedCallback()) {
            return $result;
        }
        $this->notified_id = $paynet_order_id;
        $this->notified_status = $field('status');
        if ($field('status') === 'approved') {
            $this->approval_notified_id = $paynet_order_id;
        }
        // The status requests of this notification share one deadline
        $this->deadline = microtime(true) + self::STATUS_CHECK_SECONDS;

        $this->ensurePaymentsTable();
        // The mark of a card sale without an answer, taken first: a mark written later belongs to
        // a newer sale and never takes this id
        $marker_row = db_get_row('SELECT id' . (self::$hasCreated ? ', created' : '') . ' FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1', $this->order_id);
        $marker = (int) ($marker_row['id'] ?? 0);
        // A known attempt is asked only by the check under the lock. A signed approval of an attempt
        // without a stored approval or refund (none, or a decline) makes it pending ('conflict'):
        // every check asks the gateway again, a decline is not taken, no new sale starts, until
        // the gateway confirms an approval or a refund
        if (db_get_field('SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1', $this->order_id, $paynet_order_id)) {
            if ($field('status') === 'approved') {
                db_query(
                    "UPDATE ?:payneteasy_payments SET final_status = 'conflict' WHERE merchant_order_id = ?i AND paynet_order_id = ?s AND IFNULL(final_status, '') IN (?a)",
                    $this->order_id, $paynet_order_id, array_merge([''], self::FINAL_DECLINED)
                );
            }
            return ['id' => $paynet_order_id, 'status' => '', 'data' => [], 'known' => true];
        }

        $remaining = $this->deadline - microtime(true);
        if ($remaining < 1) {
            return ['id' => $paynet_order_id, 'status' => '', 'data' => [], 'known' => false];
        }
        $attempt = $this->readAttemptStatus($paynet_order_id, $remaining);
        if (!$attempt['confirmed']) {
            // Not confirmed (an error answer, another order or id): a mark stays and the
            // notification is answered so that the gateway repeats it
            $this->logger->error(__FUNCTION__ . ' > the id of the notification was not confirmed by the status request: ', [
                'order_id' => $this->order_id,
                'paynet_order_id' => $paynet_order_id,
                'type' => trim((string) ($attempt['data']['type'] ?? '')),
                'status' => trim((string) ($attempt['data']['status'] ?? ''))
            ]);
            return ['id' => $paynet_order_id, 'status' => '', 'data' => $attempt['data'], 'known' => false];
        }

        // Only that mark, only while it is still without an id, and only while no attempt of
        // the order has this id (it may have been stored meanwhile)
        $known = (bool) db_get_field('SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1', $this->order_id, $paynet_order_id);
        // A sale made before the mark is not the sale of the mark (an older callback): the
        // sale time from the gateway must not be earlier than the mark time, less a margin.
        // A mark of an earlier version has no real time (below 10^9) and is taken as before.
        $mark_time = (int) ($marker_row['created'] ?? 0);
        if ($marker > 0 && !$known && $mark_time >= 1000000000) {
            $sale_time = strtotime(trim((string) ($attempt['data']['transaction-date'] ?? '')));
            if (!$sale_time || $sale_time < $mark_time - 120) {
                $this->logger->error(__FUNCTION__ . ' > the sale of the notification is not the sale of the mark (time), not attached: ', [
                    'order_id' => $this->order_id,
                    'paynet_order_id' => $paynet_order_id
                ]);
                $marker = 0;
            }
        }
        if ($marker > 0 && !$known) {
            // With a signed approval the attempt is pending at once, in the same write
            db_query(
                'UPDATE ?:payneteasy_payments SET ?u WHERE id = ?i AND paynet_order_id = 0',
                ['paynet_order_id' => $paynet_order_id] + ($field('status') === 'approved' ? ['final_status' => 'conflict'] : []),
                $marker
            );
        }
        // Read again in any case: a card sale of the order still running may have stored
        // the id meanwhile
        $known = (bool) db_get_field('SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1', $this->order_id, $paynet_order_id);

        return ['id' => $paynet_order_id, 'status' => $attempt['status'], 'data' => $attempt['data'], 'known' => $known];
    }


    /**
     * The stored result of an attempt as a status answer (amount and currency of a stored approval).
     *
     * @param array  $row      Row of the attempt
     * @param string $order_id
     *
     * @return array
     */
    private function storedApproval(array $row, string $order_id): array
    {
        $final_status = trim((string) ($row['final_status'] ?? ''));
        $stored_amount = explode(' ', trim((string) ($row['final_amount'] ?? '')) . ' ');

        return [
            'type' => 'status-response',
            'status' => $final_status,
            'transaction-type' => $final_status === 'refunded' ? 'reversal' : 'sale',
            'paynet-order-id' => (string) $row['paynet_order_id'],
            'merchant-order-id' => $order_id,
            'amount' => $stored_amount[0],
            'currency' => $stored_amount[1],
        ];
    }


    /**
     * Stores a confirmed final result of an attempt, so that a later check does not depend on
     * asking the gateway again: a declined sale, a refund, an approved sale with its amount and
     * currency. A decline that contradicts a notified approval is not stored.
     * Checks also run outside the order lock: a write never replaces a newer state it must not
     * (a decline never replaces a pending signed approval, an approval never replaces a refund).
     *
     * @param string $paynet_order_id Gateway id of the attempt
     * @param array  $attempt         Its answer, from readAttemptStatus()
     *
     * @return bool|null True when it was stored, false when the stored state did not allow it,
     *                   null when there is nothing to store
     */
    private function storeFinalResult(string $paynet_order_id, array $attempt): ?bool
    {
        $status = $attempt['status'];
        $data = $attempt['data'];
        if (!$attempt['confirmed'] || trim((string) ($data['type'] ?? '')) !== 'status-response') {
            return null;
        }
        $values = ['final_status' => $status];
        // The stored states this result may replace
        $replaces = array_merge(['', 'approved', 'conflict'], self::FINAL_DECLINED);
        if ($attempt['sale'] && in_array($status, self::FINAL_DECLINED, true)) {
            if ($paynet_order_id === $this->approval_notified_id) {
                return null;
            }
            $replaces = array_merge([''], self::FINAL_DECLINED);
            // The reason of a refusal is for the merchant: the log keeps it, the customer gets a fixed text
            if (trim((string) ($data['error-message'] ?? '')) !== '') {
                $this->logger->error(__FUNCTION__ . ' > payment refused by the gateway: ', [
                    'order_id' => $this->order_id,
                    'paynet_order_id' => $paynet_order_id,
                    'status' => $status,
                    'reason' => trim((string) $data['error-message'])
                ]);
            }
        } elseif ($attempt['sale'] && $status === 'approved' && self::$hasChecked) {
            $values['final_amount'] = trim((string) ($data['amount'] ?? '')) . ' ' . strtoupper(trim((string) ($data['currency'] ?? '')));
        } elseif ($status === 'refunded') {
            $replaces[] = 'refunded';
        } else {
            return null;
        }
        db_query(
            'UPDATE ?:payneteasy_payments SET ?u WHERE merchant_order_id = ?i AND paynet_order_id = ?s AND IFNULL(final_status, \'\') IN (?a)',
            $values, $this->order_id, $paynet_order_id, $replaces
        );

        // Read back: the write may have lost against another request
        return trim((string) db_get_field(
            'SELECT final_status FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1',
            $this->order_id, $paynet_order_id
        )) === $status;
    }


    /**
     * Asks the gateway for one attempt of the order.
     *
     * @param string $paynet_order_id Gateway id of the attempt
     * @param float  $time_limit      Seconds the request may take at most (0: the usual timeouts)
     *
     * @return array 'confirmed': a status answer that names this order and attempt; 'status': its status
     *               ('' when not confirmed, an approved refund as 'refunded'); 'sale': whether
     *               the operation is a sale; 'data': the answer
     */
    private function readAttemptStatus(string $paynet_order_id, float $time_limit = 0.0): array
    {
        $key = (string) ($this->processor_params['control_key'] ?? '');
        $action_url = $this->processor_params['sandbox'] ? $this->processor_params['sandbox_url'] : $this->processor_params['live_url'];
        $data = [
            'login' => $this->processor_params['login'],
            'client_orderid' => (string) $this->order_id,
            'orderid' => $paynet_order_id,
        ];
        $data['control'] = $this->signStatusRequest($data, $this->processor_params['login'], $key);
        $answer = $this->getPaynetApi()->setTimeLimit($time_limit)->status(
            $data,
            $this->processor_params['payment_method'],
            $this->processor_params['sandbox'],
            $action_url,
            $this->processor_params['endpoint_id']
        );
        $answer = is_array($answer) ? $answer : [];

        // Only a status answer about this attempt of this order is a result (an error answer may
        // name the ids too)
        $confirmed = trim((string) ($answer['type'] ?? '')) === 'status-response'
            && trim((string) ($answer['merchant-order-id'] ?? '')) === (string) $this->order_id
            && trim((string) ($answer['paynet-order-id'] ?? '')) === $paynet_order_id;
        $status = $confirmed ? trim((string) ($answer['status'] ?? '')) : '';
        $is_sale = in_array(strtolower(trim((string) ($answer['transaction-type'] ?? ''))), ['', 'sale'], true);
        // An approved refund (reversal) of the sale is not a payment
        if ($status === 'approved' && !$is_sale) {
            $status = 'refunded';
        }
        if ($confirmed) {
            $answer['status'] = $status;
        }

        return ['confirmed' => $confirmed, 'status' => $status, 'sale' => $is_sale, 'data' => $answer];
    }

    /**
     * TRUE for a gateway notification of this order signed with the merchant key:
     * sha1(status + orderid + client_orderid + key).
     */
    private function isSignedCallback(): bool
    {
        $field = function (string $name): string {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };
        $key = (string) ($this->processor_params['control_key'] ?? '');

        return $key !== '' && $field('status') !== '' && $field('orderid') !== ''
            && $field('client_orderid') === (string) $this->order_id
            && hash_equals(sha1($field('status') . $field('orderid') . $field('client_orderid') . $key), strtolower($field('control')));
    }

    /**
     * The customer message for a card sale whose result is not known.
     */
    private function unknownResultText(): string
    {
        return $this->text('payneteasy_payment_unknown', self::TEXT_UNKNOWN);
    }

    /**
     * Text for the customer of a payment that is still in progress
     */
    private function processingText(): string
    {
        return $this->text('payneteasy_payment_processing', 'The payment is being processed. Please do not pay the order again: its status will be updated when the payment is completed.');
    }

    /**
     * Text for the customer of a payment the gateway declined. The reason of the gateway is
     * for the merchant only (log and payment data of the order).
     */
    private function declinedText(): string
    {
        return $this->text('payneteasy_payment_declined', 'The payment was declined. Please try again or choose another payment method.');
    }

    /**
     * Text for the customer of a payment that could not be started
     */
    private function notStartedText(): string
    {
        return $this->text('payneteasy_not_started', self::TEXT_NOT_STARTED);
    }


    /**
     * Initiate a payment request.
     *
     * Initiate a payment request, including error handling.
     * This function prepares and sends a payment request based on the provided order details and processor parameters.
     * If an error occurs during payment initiation, an exception is thrown with an error message.
     *
     * @return void
     * @throws Exception If an error occurs during payment initiation, an exception is thrown with an error message.
     */
    public function sendForPayment(): void
    {
        // The card is not asked for at checkout: CS-Cart saves the checkout fields with
        // the order. It is entered on the card page of the plugin instead.
        if ($this->processor_params['payment_method'] == 'direct' && $this->card === null) {
            $this->showCardForm(false);
            exit;
        }

        // An earlier payment form may be paid already, with the result not recorded
        // yet: it is recorded and no new form is made. While the earlier attempts
        // cannot be checked, no new form is made either.
        if ($this->processor_params['payment_method'] == 'form') {
            $this->resolveLostSale();

            // The payment opened twice at the same time (two tabs, a double click) must not make
            // two forms the customer could both pay: the check of the attempts and the new form
            // are made under a lock of the order. The second request waits for the first one and
            // then, in the check below, finds its attempt and opens the same form again. Only a
            // wait that ends without the lock gets the processing text.
            $lock_name = $this->getOrderLockName() . '_form';
            $lock_error = '';
            try {
                $locked = db_get_field('SELECT GET_LOCK(?s, ?i)', $lock_name, self::FORM_LOCK_WAIT_SECONDS);
            } catch (\Throwable $e) {
                $locked = null;
                $lock_error = ' (' . get_class($e) . ')';
            }
            if (!is_numeric($locked)) {
                // The lock could not be taken (GET_LOCK returned no number, e.g. NULL on an error, or
                // the database layer threw, e.g. the query was stopped or user locks are not
                // supported): the form is made without it, as before
                $this->logger->error(__FUNCTION__ . ' > the lock of the payment form is not available, the form is made without it' . $lock_error . ': ', [
                    'order_id' => $this->order_id
                ]);
            } elseif ((int) $locked !== 1) {
                $this->logger->error(__FUNCTION__ . ' > another request of the order is still making the payment form, no new form: ', [
                    'order_id' => $this->order_id
                ]);
                $this->priorSale = true;
                $this->showPaymentInProgress();
                return;
            } else {
                // The lock is released before every answer (a redirect ends the request) and once the
                // new attempt is stored; it belongs to the database connection, so it is also released
                // when the request ends in any other way
                $this->formLock = $lock_name;
            }

            try {
                $prior = trim((string) ($this->getPaymentStatusData($this->order_id)['status'] ?? ''));
            } catch (\Throwable $e) {
                $this->releaseFormLock();
                $this->logger->error(__FUNCTION__ . ' > the payment status could not be checked, no new form: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                fn_set_notification('E', __('error'), $this->text('payneteasy_try_later', 'The payment cannot be checked now. Please try again later.'));
                fn_redirect(fn_url('checkout.checkout', 'C', 'current'));
                return;
            }
            if ($prior === 'approved') {
                $this->releaseFormLock();
                $this->priorSale = true;
                $this->changePaymentStatusLocked();
                $this->routeByOrder();
                return;
            }
            if ($prior === self::STATUS_UNKNOWN || $prior === 'refunded') {
                $this->releaseFormLock();
                // An earlier sale of this order has no known result, or was refunded: no new sale now
                $this->unpleasantEnding($this->unknownResultText());
                return;
            }
            if ($prior === 'processing') {
                // A form still in progress: the customer goes to it again, or waits while it is
                // recent; an older form may be replaced by a new one
                try {
                    $open_form = $this->getOpenForm();
                } catch (\Throwable $e) {
                    $this->logger->error(__FUNCTION__ . ' > the open payment form could not be read, no new form (' . get_class($e) . ')', [
                        'order_id' => $this->order_id
                    ]);
                    $open_form = '';
                }
                if ($open_form !== null) {
                    $this->releaseFormLock();
                    $this->priorSale = true;
                    if ($open_form !== '') {
                        $this->logger->debug(__FUNCTION__ . ' > the payment form in progress is opened again: ', [
                            'order_id' => $this->order_id
                        ]);
                        fn_create_payment_form($open_form, [], 'Payneteasy', true, 'GET');
                        return;
                    }
                    $this->showPaymentInProgress();
                    return;
                }
            }
            // The earlier attempts are checked: none may be paid (a processing one still may)
            if ($prior !== 'processing') {
                $this->noPriorSale = true;
            }
        }

        try {
            $pay_url_response = $this->getPayUrl();
            // The new attempt is stored (or the request was refused): the next request sees it
            $this->releaseFormLock();

            // A refused request (validation error, wrong settings) starts no
            // payment: the order fails, there is nothing to wait for.
            if (!ctype_digit(trim((string) ($pay_url_response['paynet-order-id'] ?? '')))) {
                if ($this->processor_params['payment_method'] == 'direct'
                    && !in_array((string) ($pay_url_response['type'] ?? ''), ['validation-error', 'error'], true)) {
                    // Not a clear refusal: the sale may have been made
                    throw new PaynetException('The answer to the card sale is not clear', ['unknown_result' => true]);
                }
                $reason_text = trim((string) ($pay_url_response['error-message'] ?? '')) ?: __('payneteasy_failed_get_payment_url');
                // The reason of the gateway goes to the log (the exception message) only; the shop
                // shows reason_text to the customer
                throw new PaynetException($reason_text, [
                    'order_status' => $this->processor_params['statuses']['failed'] ?? OrderStatuses::FAILED,
                    'reason_text' => $this->notStartedText()
                ]);
            }

            $payment_status_data = $this->getPaymentStatusData($this->order_id);
            // Check if the payment link was successfully retrieved.
            if (empty($pay_url_response)) {
                throw new \Exception(__('payneteasy_failed_get_payment_url'));
            }

            $status = trim($payment_status_data['status'] ?? '');

            // A card sale without a 3-D Secure page is usually finished within seconds:
            // wait for its result, the customer does not come back through the gateway.
            if ($this->processor_params['payment_method'] == 'direct') {
                for ($attempt = 0; $attempt < 10 && $status === 'processing' && empty($payment_status_data['html']); $attempt++) {
                    sleep(1);
                    $payment_status_data = $this->getPaymentStatusData($this->order_id);
                    $status = trim($payment_status_data['status'] ?? '');
                }
            }

            if ($this->processor_params['payment_method'] == 'form'
                && !in_array($status, ['approved', 'declined', 'filtered', 'error'], true)) {
                // An ordinary pending form (the new attempt processing, no approval, refund or pending
                // signed approval of the order, also when an earlier attempt is not known now): the
                // customer goes to it. Otherwise, or without its address, the fixed text
                $redirect_url = trim((string) ($pay_url_response['redirect-url'] ?? ''));
                $new_id = trim((string) ($pay_url_response['paynet-order-id'] ?? ''));
                if ($redirect_url !== '' && ($this->attempt_statuses[$new_id] ?? '') === 'processing'
                    && !array_intersect($this->attempt_statuses, ['approved', 'refunded', 'conflict'])) {
                    fn_create_payment_form($redirect_url, [], 'Payneteasy', true, 'GET');
                } else {
                    $this->unpleasantEnding($this->unknownResultText());
                }
            } elseif ($status === 'processing') {
                if (!empty($payment_status_data['html'])) {
                    // 3-D Secure page from the gateway
                    echo $payment_status_data['html'];
                } else {
                    // Still in progress: the order becomes visible to the merchant as open,
                    // the callback sets the final status.
                    $this->changePaymentStatusLocked();
                    $this->routeByOrder();
                }
            } elseif (in_array($status, ['approved', 'declined', 'filtered', 'error'], true)) {
                // Same rules as for the callback: configured statuses, amount check.
                $this->changePaymentStatusLocked();
                $this->routeByOrder();
            } elseif ($this->processor_params['payment_method'] == 'direct') {
                // No usable status after the sale: the result is not known yet
                throw new PaynetException('The status of the card sale is not usable', ['unknown_result' => true]);
            }

        } catch (\Throwable $e) {
            $this->releaseFormLock();
            // A card sale or a hosted form with a stored gateway id may be paid: a failed check of
            // its status (or of a note) does not fail the order, the result is not known yet
            if (($this->markerId > 0 || $this->attemptStored)
                && empty((method_exists($e, 'getContext') ? $e->getContext() : [])['unknown_result'])) {
                $this->logger->error(__FUNCTION__ . ' > ' . get_class($e) . ' after the payment was created: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                $e = new PaynetException($e->getMessage(), ['unknown_result' => true], 0, $e);
            }
            $this->executeErrorScenario($e);
        }
    }


    /**
     * The customer after a sale whose status was applied under the order lock: the placement
     * routines only for a paid order; a decline (the order failed) with the decline text; otherwise
     * the order page with the processing or the unknown text (the placement routines would show an
     * order that is not paid as a checkout error and offer to pay again).
     *
     * @return void
     */
    private function routeByOrder(): void
    {
        if ($this->isOrderPaid()) {
            fn_order_placement_routines('route', $this->order_id, false);
            return;
        }
        if (in_array($this->checked_status, self::FINAL_DECLINED, true)
            && $this->getCurrentOrderStatus() === (string) ($this->processor_params['statuses']['failed'] ?? '')) {
            $this->unpleasantEnding($this->declinedText());
            return;
        }
        fn_set_notification('W', __('warning'), $this->checked_status === 'processing' ? $this->processingText() : $this->unknownResultText());
        fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
    }


    /**
     * The payment form of the order that is still in progress, after a check of the attempts that
     * found the order processing (attempt_statuses and fresh_ids of that check). The newest
     * processing attempt decides:
     * - younger than OPEN_FORM_SECONDS, the newest attempt of the order, with a stored https form
     *   address and the amount and currency of the order now: its address (opened again);
     * - younger than OPEN_FORM_SECONDS otherwise (no stored address, e.g. an attempt of an earlier
     *   version, or another amount or currency): '' (the customer waits, no new form);
     * - older, without a time (an attempt of an earlier version), or none: null (a new form may
     *   be made, as before).
     *
     * @return string|null
     */
    private function getOpenForm(): ?string
    {
        $this->ensurePaymentsTable();
        if (!self::$hasCreated || !self::$hasForm) {
            // Without the columns the forms are made as before
            return null;
        }

        $rows = db_get_array(
            'SELECT id, paynet_order_id, created, redirect_url, amount, currency FROM ?:payneteasy_payments WHERE merchant_order_id = ?i ORDER BY id DESC',
            $this->order_id
        );
        $newest = true;
        foreach ($rows ?: [] as $row) {
            $paynet_order_id = (string) $row['paynet_order_id'];
            // Processing as the gateway reported it in this check (a stored result is never processing)
            if (($this->attempt_statuses[$paynet_order_id] ?? '') !== 'processing' || !in_array($paynet_order_id, $this->fresh_ids, true)) {
                $newest = false;
                continue;
            }
            $created = (int) $row['created'];
            if ($created <= 0 || time() - $created >= self::OPEN_FORM_SECONDS) {
                return null;
            }
            $url = trim((string) $row['redirect_url']);
            if ($newest && strncasecmp($url, 'https://', 8) === 0
                && (string) $row['amount'] === $this->getAmount()
                && strtoupper((string) $row['currency']) === strtoupper($this->getCurrency())) {
                return $url;
            }

            return '';
        }

        return null;
    }


    /**
     * The customer of an order whose payment is in progress: the order page with the processing
     * text, no new form. The cart is kept.
     *
     * @return void
     */
    private function showPaymentInProgress(): void
    {
        fn_set_notification('W', __('warning'), $this->processingText());
        fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
    }


    /**
     * Releases the lock of the check of the attempts and the new payment form, when it is held.
     *
     * @return void
     */
    private function releaseFormLock(): void
    {
        if ($this->formLock === '') {
            return;
        }
        $lock_name = $this->formLock;
        $this->formLock = '';
        try {
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        } catch (\Throwable $e) {
            // The lock belongs to the database connection: it ends with the request
            $this->logger->error(__FUNCTION__ . ' > the lock of the payment form was not released (' . get_class($e) . ')', [
                'order_id' => $this->order_id
            ]);
        }
    }


    /**
     * Processes the card form: checks it and starts the sale with the card.
     *
     * @return void
     */
    private function handleCardForm(): void
    {
        // Only the form of this order, and only while no sale was started after it was shown
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->isCardFormTokenValid((string) ($_POST['payneteasy_card'] ?? ''))) {
            // Not the form of this order, or a form shown before a sale of the order was started
            // (a second submit, which may be paid): nothing is changed, the cart is kept. The
            // request is not checked yet, so the text says nothing about the order.
            fn_set_notification('E', __('error'), $this->unknownResultText());
            fn_redirect(fn_url('', 'C', 'current'));
            return;
        }

        if ($this->isOrderPaid()) {
            fn_order_placement_routines('route', $this->order_id, false);
            return;
        }

        // A card sent over http is not used
        if (!defined('HTTPS')) {
            $this->showCardForm(false, $this->text('payneteasy_https_required', 'Card payment needs a secure (https) connection.'));
            return;
        }

        $card = $this->getSubmittedCard($_POST);
        if ($card === null) {
            $this->showCardForm(true);
            return;
        }

        // A repeated or parallel submit of the form must not start a second sale
        $lock_name = $this->getOrderLockName() . '_card';
        if ((int) db_get_field('SELECT GET_LOCK(?s, ?i)', $lock_name, 30) !== 1) {
            // The parallel submit is still sending its sale
            $this->routeAfterParallelSubmit(true);
            return;
        }

        try {
            // A parallel submit of the same form may have started a sale while this
            // request waited for the lock: then the form is no longer valid.
            if (!$this->isCardFormTokenValid((string) ($_POST['payneteasy_card'] ?? ''))) {
                $this->routeAfterParallelSubmit();
                return;
            }

            // A card sale without an answer: the gateway is asked for it by the order number
            $this->resolveLostSale();

            // The earlier attempts must be checked before a new sale: if the gateway
            // cannot be asked now, no sale is sent and the customer may try later
            try {
                $payment_status_data = $this->getPaymentStatusData($this->order_id);
                $status = trim((string) ($payment_status_data['status'] ?? ''));
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the payment status could not be checked, no sale sent: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                $this->showCardForm(false, $this->text('payneteasy_try_later', 'The payment cannot be checked now. Please try again later.'));
                return;
            }
            if (in_array($status, ['approved', 'processing'], true)) {
                // An earlier sale of the order (also one just found by the lookup)
                $this->finishWithPriorSale($payment_status_data);
                return;
            }
            // An earlier sale with no known result, or a refunded one: no new sale
            if ($status === self::STATUS_UNKNOWN || $status === 'refunded') {
                $this->unpleasantEnding($this->unknownResultText());
                return;
            }

            // The earlier attempts are checked: none may be paid
            $this->noPriorSale = true;
            $this->card = $card;
            unset($card);
            // Just before the sale: the sale makes the form invalid, so the order is given back
            // once per form, and only with a card actually sent
            $this->allowOrderToGuest();
            $this->sendForPayment();
        } finally {
            $this->card = null;
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        }
    }


    /**
     * Gives the guest of the card form the order again. The core keeps the orders of a guest in
     * the session (auth.order_ids) and shows the order, and the page after payment, only to that
     * session. Another request of the checkout page that ran during the placement of the order
     * may write the session after it and remove the order from it: the guest would be asked to
     * sign in after payment. The card form is signed for this order and is shown only to the
     * customer who placed it, so a valid form sent with a card gives back what the placement
     * gave. Only a guest order and a session without a signed-in customer are changed.
     *
     * @return void
     */
    private function allowOrderToGuest(): void
    {
        try {
            $order_id = (int) $this->order_id;
            if ($order_id <= 0 || !empty($this->order_info['user_id'])) {
                return;
            }
            $session = Tygh::$app['session'];
            if (!isset($session['auth']) || !is_array($session['auth']) || !empty($session['auth']['user_id'])) {
                return;
            }
            $order_ids = $session['auth']['order_ids'] ?? [];
            if (!is_array($order_ids)) {
                $order_ids = [];
            }
            if (!in_array($order_id, array_map('intval', $order_ids), true)) {
                $order_ids[] = $order_id;
                $session['auth']['order_ids'] = $order_ids;
                $this->logger->debug(__FUNCTION__ . ' > the order was given back to the guest session', [
                    'order_id' => $this->order_id
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the order could not be given to the guest session: ' . $e->getMessage(), [
                'order_id' => $this->order_id
            ]);
        }
    }


    /**
     * After a parallel submit of the card form, whose sale may not have a result yet: a paid
     * order gets the placement routines, otherwise the sale is shown as an earlier sale.
     * While the parallel submit still holds the card lock its sale may be charging and may not
     * be stored yet: only a paid order or that sale in progress decides, never a decline of an
     * earlier attempt; anything else gets the order page with the unknown text.
     *
     * @param bool $lock_timeout True when the card lock was not obtained in time
     *
     * @return void
     */
    private function routeAfterParallelSubmit(bool $lock_timeout = false): void
    {
        $this->priorSale = true;
        if ($this->isOrderPaid()) {
            fn_order_placement_routines('route', $this->order_id, false);
            return;
        }
        try {
            $payment_status_data = $this->getPaymentStatusData($this->order_id);
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the payment status could not be checked: ' . $e->getMessage(), [
                'order_id' => $this->order_id
            ]);
            fn_set_notification('W', __('warning'), $this->unknownResultText());
            fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
            return;
        }
        $status = trim((string) ($payment_status_data['status'] ?? ''));
        if (!$lock_timeout || in_array($status, ['approved', 'processing'], true)) {
            $this->finishWithPriorSale($payment_status_data, $lock_timeout);
            return;
        }
        // No cart clearing, no invitation to pay again
        fn_set_notification('W', __('warning'), $this->unknownResultText());
        fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
    }


    /**
     * Shows the customer an earlier sale of the order instead of starting a new one.
     * - Processing with a 3-D Secure page: the page again.
     * - Otherwise its status is applied under the order lock, as after a new sale, and the
     *   result of that check decides: paid: the placement routines; declined: the decline
     *   (the customer may pay again); refunded: the refund; processing: the order page with
     *   the processing text; anything else (unknown, the order busy, an amount that does not
     *   match): the order page with the unknown text. The placement routines are not used for
     *   an order that is not paid: they show it as a checkout error and offer to pay again.
     *
     * @param array $payment_status_data Status of the attempts of the order, read before
     * @param bool  $uncertain           True while a parallel submit may still be charging: a
     *                                   decline or refund is not shown, the unknown text is
     *
     * @return void
     */
    private function finishWithPriorSale(array $payment_status_data, bool $uncertain = false): void
    {
        $this->priorSale = true;
        if (trim((string) ($payment_status_data['status'] ?? '')) === 'processing' && !empty($payment_status_data['html'])) {
            // 3-D Secure page of that sale from the gateway
            echo $payment_status_data['html'];
            return;
        }

        $locked = $this->changePaymentStatusLocked();
        $status = $locked ? $this->checked_status : '';
        if ($status === 'processing' && !empty($this->checked_data['html'])) {
            // 3-D Secure page of the sale, from the check under the lock
            echo $this->checked_data['html'];
            return;
        }
        if ($this->isOrderPaid()) {
            fn_order_placement_routines('route', $this->order_id, false);
            return;
        }
        if (!$uncertain && in_array($status, self::FINAL_DECLINED, true)) {
            $this->unpleasantEnding($this->declinedText());
            return;
        }
        if (!$uncertain && $status === 'refunded') {
            $this->unpleasantEnding($this->text('payneteasy_payment_refunded', 'Payment refunded'));
            return;
        }
        // The cart is kept
        fn_set_notification('W', __('warning'), $status === 'processing' ? $this->processingText() : $this->unknownResultText());
        fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
    }


    /**
     * Shows the card page of a direct payment. The form is sent to the plugin,
     * which sends the card to the gateway at once and never stores it.
     *
     * @param bool $invalid True if the card sent before was not accepted
     *
     * @return void
     */
    private function showCardForm(bool $invalid, string $message = ''): void
    {
        $ts = time();
        // The card goes only to an https address
        $action = fn_url('payment_notification.card?payment=payneteasy&merchant_order=' . (int) $this->order_id, 'C', 'https');
        $token = $ts . '.' . $this->cardFormToken($ts);
        $h = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $h($this->text('payneteasy_card_title', 'Card payment')) . '</title>'
            . '<style>body{font-family:sans-serif;max-width:420px;margin:40px auto;padding:0 16px}'
            . 'label{display:block;margin:12px 0 4px}input{width:100%;padding:8px;box-sizing:border-box;font-size:16px}'
            . '.row{display:flex;gap:12px}.row div{flex:1}button{margin-top:20px;padding:10px 24px;font-size:16px}'
            . '.error{color:#c00}</style></head><body>'
            . '<h2>' . $h($this->text('payneteasy_card_title', 'Card payment')) . '</h2>'
            . '<p>' . $h(__('order')) . ' #' . (int) $this->order_id . '</p>'
            . ($invalid ? '<p class="error">' . $h($this->text('payneteasy_card_invalid', 'Check the card details and try again.')) . '</p>' : '')
            . ($message !== '' ? '<p class="error">' . $h($message) . '</p>' : '')
            . '<form method="post" action="' . $h($action) . '" class="payneteasy-card-form" autocomplete="on">'
            . '<input type="hidden" name="payneteasy_card" value="' . $h($token) . '">'
            . '<label for="pne_card_number">' . $h(__('card_number')) . '</label>'
            . '<input type="text" id="pne_card_number" name="card_number" inputmode="numeric" autocomplete="cc-number" pattern="[0-9 \-]{12,23}" maxlength="23" required>'
            . '<div class="row"><div><label for="pne_card_month">MM</label>'
            . '<input type="text" id="pne_card_month" name="expiry_month" inputmode="numeric" autocomplete="cc-exp-month" placeholder="MM" pattern="[0-9]{1,2}" maxlength="2" required></div>'
            . '<div><label for="pne_card_year">YY</label>'
            . '<input type="text" id="pne_card_year" name="expiry_year" inputmode="numeric" autocomplete="cc-exp-year" placeholder="YY" pattern="[0-9]{2}([0-9]{2})?" maxlength="4" required></div></div>'
            . '<label for="pne_card_name">' . $h(__('cardholder_name')) . '</label>'
            . '<input type="text" id="pne_card_name" name="cardholder_name" autocomplete="cc-name" maxlength="128" required>'
            . '<label for="pne_card_cvv2">' . $h(__('cvv2')) . '</label>'
            . '<input type="password" id="pne_card_cvv2" name="cvv2" inputmode="numeric" autocomplete="cc-csc" pattern="[0-9]{3,4}" maxlength="4" required>'
            . '<button type="submit">' . $h($this->text('payneteasy_pay', 'Pay')) . '</button>'
            . '</form></body></html>';
    }


    /**
     * Signature of the card form of this order, issued at $ts.
     *
     * @param int $ts
     *
     * @return string
     */
    private function cardFormToken(int $ts): string
    {
        // The latest payment attempt is part of the signature: once a sale is
        // started, a form shown before it can no longer be sent.
        $this->ensurePaymentsTable();
        $latest_attempt = (int) db_get_field('SELECT MAX(id) FROM ?:payneteasy_payments WHERE merchant_order_id = ?i', $this->order_id);

        return hash_hmac('sha256', 'card-form:' . (int) $this->order_id . ':' . $ts . ':' . $latest_attempt, (string) ($this->processor_params['control_key'] ?? ''));
    }


    /**
     * True if the token was issued for this order and has not expired.
     *
     * @param string $token
     *
     * @return bool
     */
    private function isCardFormTokenValid(string $token): bool
    {
        if (!preg_match('/^([0-9]{1,12})\.([0-9a-f]{64})$/', $token, $m)) {
            return false;
        }
        $age = time() - (int) $m[1];

        return $age >= 0 && $age <= self::CARD_FORM_TTL && hash_equals($this->cardFormToken((int) $m[1]), $m[2]);
    }


    /**
     * The card sent with the card form, checked and normalized.
     *
     * @param array $data Posted data
     *
     * @return array|null The card for the sale request, null if no valid card was sent
     */
    private function getSubmittedCard(array $data): ?array
    {
        $value = function ($name) use ($data): string {
            return isset($data[$name]) && is_scalar($data[$name]) ? trim((string) $data[$name]) : '';
        };
        $number = preg_replace('/[\s-]+/', '', $value('card_number'));
        $name = preg_replace('/\s+/', ' ', $value('cardholder_name'));
        $month = $value('expiry_month');
        $year = $value('expiry_year');
        $cvv = $value('cvv2');

        if (strlen($year) === 4 && ctype_digit($year)) {
            $year = substr($year, 2);
        }
        if (!preg_match('/^[0-9]{12,19}$/', $number)
            || !preg_match('/^(0?[1-9]|1[0-2])$/', $month)
            || !preg_match('/^[0-9]{2}$/', $year)
            || !preg_match('/^[0-9]{3,4}$/', $cvv)
            || $name === '' || mb_strlen($name) > 128) {
            return null;
        }

        return [
            'credit_card_number' => $number,
            'card_printed_name' => $name,
            'expire_month' => str_pad($month, 2, '0', STR_PAD_LEFT),
            'expire_year' => $year,
            'cvv2' => $cvv,
        ];
    }


    /**
     * Language variable with a fallback for shops where it is not installed yet.
     *
     * @param string $name
     * @param string $fallback
     *
     * @return string
     */
    private function text(string $name, string $fallback): string
    {
        $text = (string) __($name);

        return ($text === '' || $text === $name || $text === '_' . $name) ? $fallback : $text;
    }


    /**
     * Gets the payment URL for the redirect.
     *
     * @return string Payment URL.
     */
    private function getPayUrl()
    {
        // Orders placed before the card page existed may still hold a card from the
        // checkout: the stored copy is masked (last four digits, no CVV).
        $payneteasy_card_number       = $this->order_info['payment_info']['card_number']??'';
        $payneteasy_card_expiry_month = $this->order_info['payment_info']['expiry_month']??'';
        $payneteasy_card_expiry_year  = $this->order_info['payment_info']['expiry_year']??'';
        $payneteasy_card_name         = $this->order_info['payment_info']['cardholder_name']??'';
        $payneteasy_card_cvv          = $this->order_info['payment_info']['cvv2']??'';

        if ($payneteasy_card_number !== '' || $payneteasy_card_cvv !== '') {
            $digits = preg_replace('/\D/', '', (string) $payneteasy_card_number);
            fn_update_order_payment_info($this->order_id, [
                'card_number' => $digits === '' ? '' : str_repeat('X', max(strlen($digits) - 4, 0)) . substr($digits, -4),
                'cvv2' => '',
            ]);
        }

        $amount = $this->getAmount();
        $return_url = $this->getReturnUrl();

        // Remember what the customer is asked to pay, to check the approved sale later.
        fn_update_order_payment_info($this->order_id, [
            'paynet_amount' => $amount,
            'paynet_currency' => $this->getCurrency(),
            'paynet_base_total' => number_format((float) $this->order_info['total'], 2, '.', ''),
        ]);
        $this->order_info['payment_info']['paynet_amount'] = $amount;
        $this->order_info['payment_info']['paynet_currency'] = $this->getCurrency();
        $this->order_info['payment_info']['paynet_base_total'] = number_format((float) $this->order_info['total'], 2, '.', '');

        $card_data = [
            'credit_card_number' => (string) ($this->card['credit_card_number'] ?? ''),
            'card_printed_name' => (string) ($this->card['card_printed_name'] ?? ''),
            'expire_month' => (string) ($this->card['expire_month'] ?? ''),
            'expire_year' => (string) ($this->card['expire_year'] ?? ''),
            'cvv2' => (string) ($this->card['cvv2'] ?? ''),
        ];
        $this->card = null;



        $data = [
            'client_orderid' => (string)$this->order_id,
            'order_desc' => 'Order # ' . $this->order_id,
            'amount' => $amount,
            'currency' => $this->getCurrency(),
            'address1' => $this->order_info['b_address']?:$this->order_info['s_address'],
            'city' => $this->order_info['b_city']?:$this->order_info['s_city'],
            'zip_code' => $this->order_info['b_zipcode']?:$this->order_info['s_zipcode'],
            'country' => $this->order_info['b_country']?:$this->order_info['s_country'],
            'phone'      => $this->order_info['phone'],
            'email'      => $this->order_info['email'],
            'ipaddress' => $_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $this->order_info['firstname'],
            'last_name'  => $this->order_info['lastname'],
            // Return through the plugin, which asks the gateway for the status and
            // then opens the order page, so the order is paid even without a callback.
            'redirect_success_url' => $return_url,
            'redirect_fail_url' => $return_url,
            'redirect_url' => $return_url,
            // The gateway's own notification is answered at once, without a redirect.
            'server_callback_url' => $this->getCallbackUrl(),
        ];
        $data['control'] = $this->signPaymentRequest($data, $this->processor_params['endpoint_id'], $this->processor_params['control_key']);

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - INPUT: ', [
            'arguments' => [
                'order_id' => $this->order_id,
                'email' => $this->order_info['email'],
                'timestamp' => $this->order_info['timestamp'],
                'amount' => $amount,
                // The return token is not written to the log
                'return_url' => preg_replace('/([?&]rt=)[0-9a-f]+/', '$1***', $return_url),
            ]
        ]);

        $action_url = $this->processor_params['live_url'];
        if ($this->processor_params['sandbox'])
            $action_url = $this->processor_params['sandbox_url'];


        if ($this->processor_params['payment_method'] == 'form') {
            $response = $this->getPaynetApi()->saleForm(
                $data,
                $this->processor_params['payment_method'],
                $this->processor_params['sandbox'],
                $action_url,
                $this->processor_params['endpoint_id']
            );
        } elseif ($this->processor_params['payment_method'] == 'direct') {
            // The mark of a card sale without an answer is written BEFORE the request: if
            // the request goes out and no answer comes back, the card may have been
            // charged, and no new sale is sent for the order. It is removed when the request
            // did not leave or the gateway refused it, and it takes the gateway id when the
            // sale is created. A signed gateway notification can bring the id as well.
            $this->ensurePaymentsTable();
            $this->markerId = (int) db_query('INSERT INTO ?:payneteasy_payments ?e', [
                'paynet_order_id' => 0,
                'merchant_order_id' => (int) $this->order_id,
            ] + (self::$hasCreated ? ['created' => time()] : []));
            if ($this->markerId <= 0) {
                throw new PaynetException('The mark of the sale was not stored');
            }

            try {
                $response = $this->getPaynetApi()->saleDirect(
                    $data,
                    $this->processor_params['payment_method'],
                    $this->processor_params['sandbox'],
                    $action_url,
                    $this->processor_params['endpoint_id']
                );
            } catch (\Throwable $e) {
                $context = method_exists($e, 'getContext') ? $e->getContext() : [];
                if (($context['request_sent'] ?? true) === false) {
                    // The request did not reach the gateway: nothing was sold
                    $this->removeMarker();
                    throw new PaynetException($e->getMessage(), []);
                }
                throw new PaynetException($e->getMessage(), ['unknown_result' => true]);
            }

            if (!ctype_digit(trim((string) ($response['paynet-order-id'] ?? '')))) {
                if (in_array((string) ($response['type'] ?? ''), ['validation-error', 'error'], true)) {
                    // The gateway refused the request before creating a sale
                    $this->removeMarker();
                } else {
                    $this->logger->error(__FUNCTION__ . ' > the answer to the card sale is not clear, the order is blocked for new sales: ', [
                        'order_id' => $this->order_id,
                        'marker_id' => $this->markerId,
                    ]);
                }
            }
        }

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > getOrderLink - OUTPUT: ', [
            'response' => $response
        ]);

        // A refused request has no gateway payment id: nothing to remember
        $paynet_order_id = trim((string)($response['paynet-order-id'] ?? ''));
        if (ctype_digit($paynet_order_id)) {
            $this->ensurePaymentsTable();
            $stored = false;
            if ($this->markerId > 0) {
                // The mark written before the request takes the id of the sale
                db_query('UPDATE ?:payneteasy_payments SET paynet_order_id = ?s WHERE id = ?i AND paynet_order_id IN (0, ?s)', $paynet_order_id, $this->markerId, $paynet_order_id);
                $stored = (bool) db_get_field('SELECT id FROM ?:payneteasy_payments WHERE id = ?i AND paynet_order_id = ?s', $this->markerId, $paynet_order_id);
            }
            if (!$stored) {
                $row = [
                    'paynet_order_id' => $paynet_order_id,
                    'merchant_order_id' => (int)$this->order_id,
                ];
                // A form attempt keeps its time, form address (https only), amount and currency:
                // while it is in progress the same form is opened again
                if ($this->processor_params['payment_method'] == 'form') {
                    if (self::$hasCreated) {
                        $row['created'] = time();
                    }
                    if (self::$hasForm) {
                        $form_url = trim((string) ($response['redirect-url'] ?? ''));
                        $row['redirect_url'] = strncasecmp($form_url, 'https://', 8) === 0 && strlen($form_url) <= 1024 ? $form_url : '';
                        $row['amount'] = $amount;
                        $row['currency'] = $this->getCurrency();
                    }
                }
                db_query('INSERT INTO ?:payneteasy_payments ?e', $row);
            }
            $this->attemptStored = true;
        }

        return $response;
    }


    /**
     * Runs after an exception is caught
     *
     * @return void
     */
    private function executeErrorScenario($e): void
    {
        // Handle exception and log error
        $context = [];
        if (method_exists($e, 'getContext')) $context = $e->getContext();

        // Handle exception and log error
        $this->logger->error(sprintf(
            __FUNCTION__ . ' > Paynet exception : %s; Order id: %s;',
            $e->getMessage(),
            $this->order_id ?: ''
        ), $context);

        // The result of the payment is not known: the order is not failed, the customer is asked
        // not to pay again (card page, or the hosted form at checkout)
        if (!empty($context['unknown_result']) && (!defined('PAYMENT_NOTIFICATION') || $this->mode === 'card')) {
            $this->unpleasantEnding($this->unknownResultText());
            return;
        }

        // The return of the customer could not be checked (gateway or network error): the
        // payment may be made. The order is not changed and the cart is not cleared as for a
        // declined payment; the customer is told not to pay again.
        if ($this->mode === 'return') {
            // The order page, not the placement routines: for an order that is not finished they
            // would show a placement error and send the customer to pay again
            if ($this->isResultOwner()) {
                fn_set_notification('W', __('warning'), $this->unknownResultText());
            }
            fn_redirect(fn_url('orders.details?order_id=' . (int) $this->order_id, 'C', 'current'));
            return;
        }

        // Set payment response for failure.
        $pp_response['order_status'] = $context['order_status'] ?? OrderStatuses::FAILED;
        // The exception text (e.g. of cURL) is in the log only. The shop shows reason_text to the
        // customer: a fixed text; the reason of the gateway is for the merchant
        $pp_response['reason_text'] = $context['reason_text'] ?? $this->notStartedText();

        // A failed notification (bad order id, foreign order, gateway or network
        // error) says nothing about the payment: only fail the order while
        // placing it, never from a notification request of any mode.
        if ((!defined('PAYMENT_NOTIFICATION') || $this->mode === 'card') && !$this->isOrderPaid()) {
            $this->setOrUpdateOrderStatus($pp_response);
        }

        if ($this->mode === 'card') {
            // The reason (of the gateway or the shop) is in the log and the payment data only
            $this->unpleasantEnding($this->notStartedText());
        }
        elseif ($this->mode === 'webhook') {
            // The payment could not be checked (gateway or network error): the
            // gateway is asked to send the notification again
            $this->answerRetry('error');
        }
    }


    /**
     * Clears the cart, sets the error text and redirects to the home page
     *
     * @param string $reason_text One of the fixed texts for the customer, never a text of the gateway
     *
     * @return void
     */
    private function unpleasantEnding(string $reason_text): void
    {
        // The cart and the reason text belong to the customer of the order;
        // any other visitor gets a general message.
        // The outcome of the payment is shown to the customer of the order only (also one
        // recognized by the return token); the cart is cleared only in the customer's session
        if ($this->isOrderOfCurrentCustomer()) {
            fn_clear_cart(Tygh::$app['session']['cart']);
        }
        if ($this->isOrderOfCurrentCustomer() || ($this->mode === 'return' && $this->isResultOwner())) {
            fn_set_notification('E', __('error'), htmlspecialchars($reason_text, ENT_QUOTES, 'UTF-8'));
        }
        fn_redirect(fn_url('', 'C', 'http'));
    }


    /**
     * Whether the order was placed by the customer of the current session.
     *
     * @return bool
     */
    private function isOrderOfCurrentCustomer(): bool
    {
        // While the order is being placed or paid on the card page (the form is signed
        // for this order and checked first) it is always the customer's own order
        if (!defined('PAYMENT_NOTIFICATION') || $this->mode === 'card') {
            return true;
        }

        $auth = Tygh::$app['session']['auth'] ?? [];

        return is_array($auth) && fn_is_order_allowed((int) $this->order_id, $auth);
    }


    /**
     * Sets or updates the final order status
     *
     * @param array $pp_response Order data for the update
     *
     * @return bool True when the order has the status now
     */
    private function setOrUpdateOrderStatus(array $pp_response): bool
    {
        $current_order_status = $this->getCurrentOrderStatus();
        $this->logger->debug(
            __FUNCTION__ . ' - INPUT: ', [
            'order_status' => $current_order_status,
            'order_id' => $this->order_id,
            'pp_response' => $pp_response
        ]);
        if (empty($current_order_status)) {
            fn_finish_payment($this->order_id, $pp_response);
        } else {
            fn_change_order_status(
                $this->order_id,
                $pp_response['order_status'],
                $current_order_status
            );
        }

        // The shop may refuse the change, or move a paid order further at once. The payment data
        // keep the status this plugin applied: it is written only when the order took it, so
        // that a refused change is tried again
        $new_order_status = $this->getCurrentOrderStatus();
        if ($new_order_status !== $pp_response['order_status']
            && !($this->isSettledStatus($pp_response['order_status']) && $this->isSettledStatus($new_order_status))) {
            $this->logger->error(__FUNCTION__ . ' > the order status was not changed: ', [
                'order_id' => $this->order_id,
                'order_status' => $new_order_status,
                'target' => $pp_response['order_status']
            ]);
            return false;
        }
        if (!empty($current_order_status)) {
            fn_update_order_payment_info($this->order_id, $pp_response);
        }

        return true;
    }


    /**
     * Gets the current order status from the database and refreshes the order data
     *
     * @return string
     */
    private function getCurrentOrderStatus(): string
    {
          $this->setOrderInfo([]);
          return (string) db_get_field('SELECT status FROM ?:orders WHERE order_id = ?i', $this->order_id);
    }


    /**
     * Gets the order status this plugin has set last (empty when it has set none)
     *
     * @return string
     */
    private function getAppliedOrderStatus(): string
    {
          return (string) ($this->order_info['payment_info']['order_status'] ?? '');
    }


    /**
     * Whether the order has a paid status now
     *
     * @return bool
     */
    private function isOrderPaid(): bool
    {
          return $this->isSettledStatus(
              (string) db_get_field('SELECT status FROM ?:orders WHERE order_id = ?i', $this->order_id)
          );
    }


    /**
     * Whether the status means that the order is paid: the paid status of the
     * plugin settings or a status the shop counts as "payment received".
     *
     * @param string $status Order status
     *
     * @return bool
     */
    private function isSettledStatus(string $status): bool
    {
          if ($status === '') {
              return false;
          }

          $settled_statuses = function_exists('fn_get_settled_order_statuses')
              ? (array) fn_get_settled_order_statuses()
              : [OrderStatuses::PAID, OrderStatuses::COMPLETE];

          return $status === (string) ($this->processor_params['statuses']['paid'] ?? '')
              || in_array($status, $settled_statuses, true);
    }


    /**
     * Create and return an instance of the PaynetApi class for Payneteasy integration.
     *
     * @return PaynetApi An instance of the PaynetApi class.
     */
    private function getPaynetApi(): PaynetApi
    {
        return new PaynetApi(
            $this->processor_params['login'],
            $this->processor_params['control_key'],
            $this->processor_params['endpoint_id'],
            $this->processor_params['payment_method'],
            (bool) $this->processor_params['sandbox']
        );
    }


    /**
     * Order total in the order currency (secondary_currency), the one sent to the gateway.
     *
     * CS-Cart keeps order totals in the primary currency.
     *
     * @return string The payment amount with two decimals.
     */
    private function getAmount(): string
    {
        $total = (float) $this->order_info['total'];
        $currency = $this->getCurrency();
        if ($currency !== CART_PRIMARY_CURRENCY) {
            $total = (float) fn_format_price_by_currency($total, CART_PRIMARY_CURRENCY, $currency);
        }
        return number_format($total, 2, '.', '');
    }


    /**
     * Removes the mark of a card sale that did not leave or was refused by the gateway.
     */
    private function removeMarker(): void
    {
        if ($this->markerId > 0) {
            db_query('DELETE FROM ?:payneteasy_payments WHERE id = ?i AND paynet_order_id = 0', $this->markerId);
            $this->markerId = 0;
        }
    }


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

        $column = db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'paynet_order_id'");
        if (!empty($column) && stripos($column['Type'], 'bigint') !== 0) {
            db_query('ALTER TABLE ?:payneteasy_payments MODIFY paynet_order_id bigint unsigned NOT NULL');
        }

        // Attempts are read newest first: give every row an id
        if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'id'")) {
            db_query('ALTER TABLE ?:payneteasy_payments ADD id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD INDEX merchant_order_id (merchant_order_id)');
        }

        // Declined attempts keep their status: the gateway is not asked about them again
        if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'final_status'")) {
            db_query('ALTER TABLE ?:payneteasy_payments ADD final_status varchar(16) DEFAULT NULL');
        }

        // The time of the mark of a card sale without an answer (0: a mark of an earlier version).
        // Without the column the marks are written as before and the lookup is not used.
        try {
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'created'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD created int unsigned NOT NULL DEFAULT 0');
            }
            self::$hasCreated = (bool) db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'created'");
        } catch (\Throwable $e) {
            self::$hasCreated = false;
            $this->logger->error(__FUNCTION__ . ' > the column of the mark time was not added (' . get_class($e) . ')');
        }

        // The time of the last status request of an attempt: a check of the order asks the
        // attempts asked longest ago first. Without the column they are asked newest first.
        try {
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'checked'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD checked int unsigned NOT NULL DEFAULT 0');
            }
            // Amount and currency of a stored approval
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'final_amount'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD final_amount varchar(32) NOT NULL DEFAULT \'\'');
            }
            self::$hasChecked = db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'checked'")
                && db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'final_amount'");
        } catch (\Throwable $e) {
            self::$hasChecked = false;
            $this->logger->error(__FUNCTION__ . ' > the column of the check time was not added (' . get_class($e) . ')');
        }

        // The payment form address, amount and currency of a form attempt: a form still in progress
        // is opened again. Without the columns a new form is made as before.
        try {
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'redirect_url'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD redirect_url varchar(1024) NOT NULL DEFAULT \'\'');
            }
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'amount'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD amount varchar(32) NOT NULL DEFAULT \'\'');
            }
            if (!db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'currency'")) {
                db_query('ALTER TABLE ?:payneteasy_payments ADD currency varchar(8) NOT NULL DEFAULT \'\'');
            }
            self::$hasForm = db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'redirect_url'")
                && db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'amount'")
                && db_get_row("SHOW COLUMNS FROM ?:payneteasy_payments LIKE 'currency'");
        } catch (\Throwable $e) {
            self::$hasForm = false;
            $this->logger->error(__FUNCTION__ . ' > the columns of the payment form were not added (' . get_class($e) . ')');
        }
    }


    private function getCurrency(): string
    {
        return $this->order_info['secondary_currency'] ?? CART_PRIMARY_CURRENCY;
    }


    /**
     * Whether the gateway sale covers this order: same currency and amount.
     *
     * The amount sent to the gateway is used while the order total is unchanged,
     * so a later exchange rate change does not matter.
     */
    private function isPaidInFull(array $payment_status_data): bool
    {
        $payment_info = $this->order_info['payment_info'] ?? [];
        $total = number_format((float) $this->order_info['total'], 2, '.', '');

        if (
            isset($payment_info['paynet_amount'], $payment_info['paynet_currency'], $payment_info['paynet_base_total']) &&
            $payment_info['paynet_base_total'] === $total
        ) {
            $expected_amount = $payment_info['paynet_amount'];
            $expected_currency = $payment_info['paynet_currency'];
        } else {
            $expected_amount = $this->getAmount();
            $expected_currency = $this->getCurrency();
        }

        $paid_amount = trim((string) ($payment_status_data['amount'] ?? ''));
        $paid_currency = strtoupper(trim((string) ($payment_status_data['currency'] ?? '')));

        return is_numeric($paid_amount)
            && $paid_currency === strtoupper($expected_currency)
            && (int) round((float) $paid_amount * 100) === (int) round((float) $expected_amount * 100);
    }


    /**
     * Generate and return the return URL for the payment.
     *
     * The address names the order and carries its return token: the customer is recognized
     * without the session (the gateway returns with a cross-site POST, and also after
     * 3-D Secure to this address).
     *
     * @return string The return URL for payment notification.
     */
    private function getReturnUrl(): string
    {
        return fn_url(
            'payment_notification.return?payment=payneteasy&merchant_order=' . (int) $this->order_id
            . '&rt=' . self::returnToken($this->order_id, (string) ($this->processor_params['control_key'] ?? '')),
            'C',
            'current'
        );
    }


    /**
     * Generate and return the URL for the notification sent by the gateway itself.
     *
     * @return string The server callback URL.
     */
    private function getCallbackUrl(): string
    {
        return fn_url('payment_notification.webhook?payment=payneteasy', 'C', 'current');
    }


    /**
     * Creates and configures the PaynetLogger object.
     *
     * This function sets up the logger the Paynet plugin writes its log with.
     *
     * @return void
     */
    private function setPaynetLogger(): void
    {
        $mode_key = $this->mode . '-' . rand(1111, 9999);
        $logger = PaynetLogger::getInstance();
        $this->logger = $logger
                        ->setOption('additionalCommonText', $mode_key)
                        ->setLogFilePath(
                            fn_get_files_dir_path() . 'Payneteasy-' . date('d-m-Y') . '.log.php'
                        )->setCustomRecording(function($message) use ($logger) {
                            if (
                                isset($this->processor_params['logging']) &&
                                $this->processor_params['logging']
                            ) $logger->writeToFile($message);
                        }, PaynetLogger::LOG_LEVEL_DEBUG);
    }


    /**
     * A card sale of the order without an answer (a mark without a gateway id): the gateway is
     * asked for the sale by the order number (a status request without the gateway id), under
     * the lock of the order.
     * - A sale of this order that the order does not know yet, of the order amount and currency,
     *   created around the time of the mark, gets the mark; its result is applied as usual.
     * - When the gateway has no other sale of the order and the mark is at least 30 minutes old,
     *   the marks are removed: the order may be paid again.
     * - Any other answer (several sales with this number, no answer) leaves the mark.
     * The merchant gets a note in the staff notes of the order.
     */
    private function resolveLostSale(): void
    {
        $this->ensurePaymentsTable();
        if (!self::$hasCreated) {
            return;
        }
        $mark = db_get_row('SELECT id, created FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1', $this->order_id);
        if (empty($mark)) {
            return;
        }

        $lock_name = $this->getOrderLockName();
        if ((int) db_get_field('SELECT GET_LOCK(?s, ?i)', $lock_name, 30) !== 1) {
            return;
        }

        try {
            $mark = db_get_row('SELECT id, created FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1', $this->order_id);
            if (empty($mark)) {
                return;
            }

            // A mark of an earlier version has no time (0). At its first lookup it gets the time of that
            // lookup, stored minus 10^9 seconds so that it stays known as an old mark: the time of its
            // lost request is not known, so no sale is attached to it, and the 30 minutes run from the
            // first lookup. A real time is always above 10^9 (2001).
            $since = (int) ($mark['created'] ?? 0);
            $legacy = $since < 1000000000;
            if ($since <= 0) {
                $since = time();
                db_query('UPDATE ?:payneteasy_payments SET created = ?i WHERE id = ?i', $since - 1000000000, (int) $mark['id']);
            } elseif ($legacy) {
                $since += 1000000000;
            }

            $login = (string) $this->processor_params['login'];
            $data = ['login' => $login, 'client_orderid' => (string) $this->order_id];
            $data['control'] = $this->signString($login . $this->order_id, $this->processor_params['control_key']);
            try {
                $response = $this->getPaynetApi()->status(
                    $data,
                    $this->processor_params['payment_method'],
                    $this->processor_params['sandbox'],
                    $this->processor_params['sandbox'] ? $this->processor_params['sandbox_url'] : $this->processor_params['live_url'],
                    $this->processor_params['endpoint_id']
                );
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not looked up (' . get_class($e) . ')', ['order_id' => $this->order_id]);
                return;
            }

            $field = function (string $name) use ($response): string {
                return isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
            };
            if ($field('merchant-order-id') !== (string) $this->order_id) {
                return;
            }

            $paynet_order_id = $field('paynet-order-id');
            $known = preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) && (bool) db_get_field(
                'SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1',
                $this->order_id,
                $paynet_order_id
            );

            if (preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) && !$known) {
                // The same order number may belong to another shop on the endpoint or to an old
                // database: only the sale of the amount and currency of this order, created around
                // the time of its mark, is taken (the gateway gives the time with its zone)
                $created = strtotime($field('transaction-date'));
                if ($legacy || strtolower($field('transaction-type')) !== 'sale' || !$this->isPaidInFull($response)
                    || !$created || $created < $since - 600 || $created > $since + 3600) {
                    $this->addStaffNote('PaynetEasy: the payment ' . $paynet_order_id . ' with the number of this order was found in the gateway, but it is not the sale of the request of this order (operation, amount, currency or time). It was not attached: check the payments in the PaynetEasy account.');
                    return;
                }

                db_query('UPDATE ?:payneteasy_payments SET paynet_order_id = ?s WHERE id = ?i AND paynet_order_id = 0', $paynet_order_id, (int) $mark['id']);
                $this->addStaffNote('PaynetEasy: the card payment ' . $paynet_order_id . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
                return;
            }

            // The only sale of this number is an attempt the order knows (several sales are
            // answered without an id), or the gateway has no sale of the order
            $none = $known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND');
            if (!$none) {
                $this->logger->error(__FUNCTION__ . ' > the sale was not found by the order number: '
                    . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)), ['order_id' => $this->order_id]);
                return;
            }
            if (time() - $since < 1800) {
                return;
            }

            // The checked mark and older ones: a mark written meanwhile stays
            db_query('DELETE FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = 0 AND id <= ?i', $this->order_id, (int) $mark['id']);
            $this->addStaffNote('PaynetEasy: the card payment request of this order got no answer, and the gateway has no payment of it. The order can be paid again.');
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > ' . get_class($e), ['order_id' => $this->order_id]);
        } finally {
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        }
    }


    /**
     * A note in the staff notes of the order (not shown to the customer), once per text, or
     * once per key when one is given (the start of the text). A note that exists already counts
     * as saved; a failure is thrown, so that a notification whose note was not saved is repeated.
     */
    private function addStaffNote(string $text, string $key = ''): void
    {
        $saved = db_query(
            "UPDATE ?:orders SET details = CONCAT(IFNULL(details, ''), IF(IFNULL(details, '') = '', '', '\n'), ?s) WHERE order_id = ?i AND LOCATE(?s, IFNULL(details, '')) = 0",
            $text,
            $this->order_id,
            $key !== '' ? $key : $text
        );
        if ($saved === false) {
            throw new PaynetException('The note of the order was not saved');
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
        $base .= (int) round($data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }


    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }
}


// Result addresses: the kind of the request is found before the order is read. An outsider
// gets the same answer for any order number, without a read of the order, a lock, a request
// to the gateway or a write to the database. The card page has its own signed form token.
$payneteasy_class = '';
if (defined('PAYMENT_NOTIFICATION') && ($mode ?? '') !== 'card') {
    $payneteasy_mode = in_array(($mode ?? ''), ['return', 'webhook'], true) ? $mode : '';
    try {
        if ($payneteasy_mode === 'return' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            Payneteasy::redirectReturnPost();
        }
        $payneteasy_class = $payneteasy_mode !== '' ? Payneteasy::classifyResultRequest($payneteasy_mode) : Payneteasy::REQUEST_OTHER;
    } catch (\Throwable $e) {
        // The settings could not be read (the database): the gateway repeats its notification
        if ($payneteasy_mode === 'webhook') {
            http_response_code(503);
            header('Retry-After: 60');
            die('error');
        }
        $payneteasy_class = Payneteasy::REQUEST_OTHER;
    }
    if ($payneteasy_class === Payneteasy::REQUEST_OTHER) {
        Payneteasy::answerOutsider($payneteasy_mode);
    }
}

try {
    $paynet = new Payneteasy(
        $order_id ?? '',
        $order_info ?? [],
        $processor_data ?? [],
        $mode ?? '',
        $payneteasy_class
    );
} catch (\Throwable $e) {
    // Unknown order, an order of another payment method, missing settings:
    // the error is already logged. No server error page: the customer gets a
    // fixed text, a notification is answered 400.
    // The return of a customer whose order cannot be used here (unknown order, another payment
    // method, no settings): the same answer as to an outsider, nothing about the order. Any
    // other failure (e.g. the database) of a customer return: the fixed text below, the
    // payment may exist.
    $payneteasy_invalid = $e instanceof PaynetException && !empty($e->getContext()['invalid_request']);
    if (defined('PAYMENT_NOTIFICATION') && ($mode ?? '') === 'return' && $payneteasy_invalid) {
        Payneteasy::answerOutsider('return');
    }
    if (!defined('PAYMENT_NOTIFICATION') || in_array(($mode ?? ''), ['card', 'return'], true)) {
        // Literal texts first: translations need the database, which may be the cause.
        // At checkout and on the card page the earlier attempts of the order could not be
        // checked: a sale may exist; a customer return could not be checked.
        $payneteasy_name = 'payneteasy_payment_unknown';
        $payneteasy_text = 'The result of your payment is not known yet. Please do not pay again: contact the store, which will check the payment.';
        try {
            $payneteasy_translated = (string) __($payneteasy_name);
            if ($payneteasy_translated !== '' && $payneteasy_translated !== $payneteasy_name && $payneteasy_translated !== '_' . $payneteasy_name) {
                $payneteasy_text = $payneteasy_translated;
            }
            fn_set_notification('E', __('error'), htmlspecialchars($payneteasy_text, ENT_QUOTES, 'UTF-8'));
            fn_redirect(fn_url('', 'C', 'current'));
        } catch (\Throwable $payneteasy_error) {
            header('Content-Type: text/html; charset=utf-8');
            echo htmlspecialchars($payneteasy_text, ENT_QUOTES, 'UTF-8');
        }
        exit;
    }
    // An identified invalid request (unknown order, an order of another payment method, no
    // settings) is answered 400; any other failure asks the gateway to repeat the notification
    if ($payneteasy_invalid) {
        http_response_code(400);
        die('error');
    }
    http_response_code(503);
    header('Retry-After: 60');
    die('error');
}

try {
    if (defined('PAYMENT_NOTIFICATION')) {
        // Handle payment response based on the provided mode.
        $paynet->handleResponse();
    }
    else {
        // Initiate a payment request using the provided order ID, order information, and processor data.
        $paynet->sendForPayment();
    }
} catch (\Throwable $e) {
    $paynet->failSafe($e);
}
