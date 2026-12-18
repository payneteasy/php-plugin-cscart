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

    // Requests that may ask the gateway, per client address and window (seconds)
    private const REQUEST_LIMIT = 60;
    private const REQUEST_WINDOW = 600;


    public function __construct(
        string $order_id,
        array $order_info,
        array $processor_data,
        string $mode
    ) {
        $this->mode = $mode ?: '';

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

        } catch (\Exception $e) {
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
            throw new \Exception(__('payneteasy_order_id_not_found'));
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
            throw new \Exception(__('payneteasy_order_not_found'));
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
            throw new \Exception(__('payneteasy_empty_processor_params'));
        }

        if (empty($this->processor_params) && !empty($payment_id) && $payment_method_data = fn_get_payment_method_data($payment_id)) {
            $this->processor_params = $payment_method_data['processor_params'];
        }

        if (empty($this->processor_params)) {
            throw new \Exception(__('payneteasy_empty_processor_params'));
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
            $this->handleCardForm();
            exit;
        }

        // The gateway returns the customer with a cross-site POST, which carries
        // no SameSite=Lax session cookie. Answering it would replace the
        // customer's session with an empty one and send them to the login page.
        // Re-issue the request as a same-site GET without a new session cookie.
        if ($this->mode === 'return' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            header_remove('Set-Cookie');
            header('Location: ' . fn_url(
                'payment_notification.return?payment=payneteasy&merchant_order=' . (int) $this->order_id,
                'C',
                'current'
            ), true, 303);
            exit;
        }

        try {
            // Anyone can open these addresses: a request that is not a signed
            // gateway notification asks the gateway only within a limit per
            // client address. Over the limit the order is shown as it is.
            $may_ask = $this->isSignedCallback() || $this->mayAskGateway();
            if (!$may_ask && $this->mode === 'webhook') {
                http_response_code(429);
                die('busy');
            }

            // A signed notification may bring the gateway id of a card sale whose
            // answer was lost
            if ($this->mode === 'webhook') {
                $this->adoptCallbackAttempt();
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
                http_response_code(503);
                die('busy');
            }

            if ($this->mode === 'return') {
                $current_order_status = $this->getCurrentOrderStatus();

                // The gateway gave no usable result for an attempt of the order, or it was not
                // asked now (request limit, the order busy): it may be paid. The order page, not a
                // decline or the placement routines (they offer to pay again)
                if ((!$checked || $this->status_unknown) && !$this->isOrderPaid()) {
                    if ($this->isOrderOfCurrentCustomer()) {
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
                die('ok');
            }

        } catch (\Throwable $e) {
            $this->executeErrorScenario($e);
        }
    }


    /**
     * Changes the order status under a lock of this order.
     *
     * @return bool False when another request holds the lock and nothing was done
     */
    private function changePaymentStatusLocked(): bool
    {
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
        // Get the current payment status
        $payment_status_data = $this->getPaymentStatusData($this->order_id);
        $payment_status = trim($payment_status_data['status'] ?? '');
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
                $this->setOrUpdateOrderStatus([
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
                $this->setOrUpdateOrderStatus([
                    'order_status' => $order_status_data['order_status'],
                    'reason_text' => $order_status_data['reason_text']
                ]);

//                if (isset($order_status_data['fnc'])) $order_status_data['fnc']();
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

        $action_url = $this->processor_params['live_url'];
        if ($this->processor_params['sandbox'])
            $action_url = $this->processor_params['sandbox_url'];

        // A customer may pay again after a declined attempt, or in another tab:
        // check all attempts of the order, newest first. An approved attempt wins,
        // then a processing one, otherwise the latest attempt.
        $this->ensurePaymentsTable();
        $attempts = db_get_array(
            'SELECT id, paynet_order_id, final_status FROM ?:payneteasy_payments WHERE merchant_order_id = ?i ORDER BY id DESC LIMIT 20',
            $order_id
        );

        $latest = null;
        $processing = null;
        $response = [];
        $unknown = false;
        // An attempt whose answer can not be used (not about it, an error, an unknown
        // status) may be paid: no decline is concluded from the other attempts
        $unclear = false;

        // Without an attempt there is nothing to ask: a status request without the
        // gateway id is answered by the merchant order number, which may belong to
        // a transaction of another shop or of an earlier database
        foreach ($attempts ?: [] as $row) {
            $paynet_order_id = (string) $row['paynet_order_id'];

            // A card sale without an answer: there is no gateway id to ask about
            if ((int) $row['id'] > 0 && $paynet_order_id === '0') {
                $unknown = true;
                continue;
            }

            // An attempt the gateway has already declined does not change any more:
            // its stored status is used and the gateway is not asked again.
            $final_status = trim((string) ($row['final_status'] ?? ''));
            if (in_array($final_status, self::FINAL_DECLINED, true)) {
                if ($latest === null) {
                    $latest = [
                        'type' => 'status-response',
                        'status' => $final_status,
                        'paynet-order-id' => $paynet_order_id,
                        'merchant-order-id' => (string) $order_id,
                    ];
                }
                continue;
            }

            $data = [
                'login' => $this->processor_params['login'],
                'client_orderid' => (string)$order_id,
                'orderid' => (string)$paynet_order_id,
            ];
            $data['control'] = $this->signStatusRequest($data, $this->processor_params['login'], $this->processor_params['control_key']);

            $attempt = $this->getPaynetApi()->status(
                $data,
                $this->processor_params['payment_method'],
                $this->processor_params['sandbox'],
                $action_url,
                $this->processor_params['endpoint_id']
            );

            // Logging output
            $this->logger->debug(
                __FUNCTION__ . ' > getOrderInfo - OUTPUT: ', [
                'paynet_order_id' => $paynet_order_id,
                'response' => $attempt
            ]);

            // The gateway answers for any transaction id: use only answers about this
            // attempt of this order
            if (trim((string) ($attempt['merchant-order-id'] ?? '')) !== (string) $order_id
                || trim((string) ($attempt['paynet-order-id'] ?? '')) !== $paynet_order_id) {
                $unclear = true;
                continue;
            }

            // An approved refund (reversal) of the sale is not a payment: the money
            // went back to the customer
            if (trim((string) ($attempt['status'] ?? '')) === 'approved'
                && !in_array(strtolower(trim((string) ($attempt['transaction-type'] ?? ''))), ['', 'sale'], true)) {
                $attempt['status'] = 'refunded';
            }

            $status = trim((string)($attempt['status'] ?? ''));

            // Only a declined sale of this order: a declined refund leaves the sale paid
            if (
                (int) $row['id'] > 0 &&
                in_array($status, self::FINAL_DECLINED, true) &&
                trim((string) ($attempt['type'] ?? '')) === 'status-response' &&
                trim((string) ($attempt['merchant-order-id'] ?? '')) === (string) $order_id &&
                trim((string) ($attempt['paynet-order-id'] ?? '')) === $paynet_order_id &&
                in_array(strtolower(trim((string) ($attempt['transaction-type'] ?? ''))), ['', 'sale'], true)
            ) {
                db_query('UPDATE ?:payneteasy_payments SET final_status = ?s WHERE id = ?i', $status, (int) $row['id']);
            }

            if ($status === 'approved') {
                return $attempt;
            }
            if ($status === 'processing' && $processing === null) {
                $processing = $attempt;
            }
            if (!in_array($status, array_merge(['approved', 'processing', 'refunded'], self::FINAL_DECLINED), true)) {
                $unclear = true;
            }
            if ($latest === null) {
                $latest = $attempt;
            }
        }

        if ($processing === null && ($unknown || $unclear)) {
            $this->status_unknown = true;
            return ['status' => self::STATUS_UNKNOWN];
        }

        $this->status_unknown = false;
        return $processing ?? $latest ?? $response;
    }

    /**
     * Takes the gateway id from a signed gateway notification for a card sale
     * whose answer was lost, after a status request confirms the id belongs to
     * this order.
     */
    private function adoptCallbackAttempt(): void
    {
        $field = function (string $name): string {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };
        $paynet_order_id = $field('orderid');
        $key = (string) ($this->processor_params['control_key'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) || !$this->isSignedCallback()) {
            return;
        }

        $this->ensurePaymentsTable();
        $marker = db_get_field('SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1', $this->order_id);
        $known = db_get_field('SELECT id FROM ?:payneteasy_payments WHERE merchant_order_id = ?i AND paynet_order_id = ?s LIMIT 1', $this->order_id, $paynet_order_id);
        if (!$marker || $known) {
            return;
        }

        $action_url = $this->processor_params['sandbox'] ? $this->processor_params['sandbox_url'] : $this->processor_params['live_url'];
        $data = [
            'login' => $this->processor_params['login'],
            'client_orderid' => (string) $this->order_id,
            'orderid' => $paynet_order_id,
        ];
        $data['control'] = $this->signStatusRequest($data, $this->processor_params['login'], $key);
        $status = $this->getPaynetApi()->status(
            $data,
            $this->processor_params['payment_method'],
            $this->processor_params['sandbox'],
            $action_url,
            $this->processor_params['endpoint_id']
        );
        if (trim((string) ($status['merchant-order-id'] ?? '')) === (string) $this->order_id
            && trim((string) ($status['paynet-order-id'] ?? '')) === $paynet_order_id) {
            db_query('UPDATE ?:payneteasy_payments SET paynet_order_id = ?s WHERE id = ?i AND paynet_order_id = 0', $paynet_order_id, $marker);
        }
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
     * Counts a request that may ask the gateway, per client address: FALSE when the
     * address has made REQUEST_LIMIT such requests in REQUEST_WINDOW seconds. There
     * is no limit per order: an outsider must not block the order's customer.
     */
    private function mayAskGateway(): bool
    {
        db_query('CREATE TABLE IF NOT EXISTS ?:payneteasy_request_limit ('
            . 'address char(64) NOT NULL PRIMARY KEY, window_start int unsigned NOT NULL, hits int unsigned NOT NULL)');

        $address = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $now = time();
        $old = $now - self::REQUEST_WINDOW;
        // A new window starts when the previous one is over; otherwise the request is counted
        db_query(
            'INSERT INTO ?:payneteasy_request_limit (address, window_start, hits) VALUES (?s, ?i, 1)'
            . ' ON DUPLICATE KEY UPDATE hits = IF(window_start < ?i, 1, hits + 1), window_start = IF(window_start < ?i, ?i, window_start)',
            $address, $now, $old, $old, $now
        );
        // Old windows of other addresses are removed now and then
        if (mt_rand(1, 100) === 1) {
            db_query('DELETE FROM ?:payneteasy_request_limit WHERE window_start < ?i', $old);
        }

        return (int) db_get_field('SELECT hits FROM ?:payneteasy_request_limit WHERE address = ?s', $address) <= self::REQUEST_LIMIT;
    }

    /**
     * The customer message for a card sale whose result is not known.
     */
    private function unknownResultText(): string
    {
        return $this->text('payneteasy_payment_unknown', 'The result of your payment is not known yet. Please do not pay again: contact the store, which will check the payment.');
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
        return $this->text('payneteasy_not_started', 'The payment could not be started. Please try again later or choose another payment method.');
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
            try {
                $prior = trim((string) ($this->getPaymentStatusData($this->order_id)['status'] ?? ''));
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the payment status could not be checked, no new form: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                fn_set_notification('E', __('error'), $this->text('payneteasy_try_later', 'The payment cannot be checked now. Please try again later.'));
                fn_redirect(fn_url('checkout.checkout', 'C', 'current'));
                return;
            }
            if ($prior === 'approved') {
                $this->changePaymentStatusLocked();
                fn_order_placement_routines('route', $this->order_id, false);
                return;
            }
            if ($prior === self::STATUS_UNKNOWN) {
                // An earlier card sale of this order has no known result: no new sale now
                $this->unpleasantEnding($this->unknownResultText());
                return;
            }
        }

        try {
            $pay_url_response = $this->getPayUrl();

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

            if ($status === 'processing') {
                if ($this->processor_params['payment_method'] == 'form') {
                    fn_create_payment_form($pay_url_response['redirect-url'], [], 'Payneteasy', true, 'GET');
                } elseif (!empty($payment_status_data['html'])) {
                    // 3-D Secure page from the gateway
                    echo $payment_status_data['html'];
                } else {
                    // Still in progress: the order becomes visible to the merchant as open,
                    // the callback sets the final status.
                    $this->changePaymentStatusLocked();
                    fn_order_placement_routines('route', $this->order_id, false);
                }
            } elseif (in_array($status, ['approved', 'declined', 'filtered', 'error'], true)) {
                // Same rules as for the callback: configured statuses, amount check.
                $this->changePaymentStatusLocked();
                $current_order_status = $this->getCurrentOrderStatus();
                if ($current_order_status === $this->processor_params['statuses']['failed']) {
                    $this->unpleasantEnding($this->declinedText());
                } else {
                    fn_order_placement_routines('route', $this->order_id, false);
                }
            } elseif ($this->processor_params['payment_method'] == 'direct') {
                // No usable status after the sale: the result is not known yet
                throw new PaynetException('The status of the card sale is not usable', ['unknown_result' => true]);
            }

        } catch (\Throwable $e) {
            // A card sale with a stored gateway id may be paid: a failed check of its
            // status does not fail the order, the result is not known yet
            if ($this->processor_params['payment_method'] == 'direct' && ($this->markerId > 0 || $this->attemptStored)
                && empty((method_exists($e, 'getContext') ? $e->getContext() : [])['unknown_result'])) {
                $this->logger->error(__FUNCTION__ . ' > ' . get_class($e) . ' after the card sale was sent: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                $e = new PaynetException($e->getMessage(), ['unknown_result' => true], 0, $e);
            }
            $this->executeErrorScenario($e);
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
            fn_order_placement_routines('route', $this->order_id, false);
            return;
        }

        try {
            // A parallel submit of the same form may have started a sale while this
            // request waited for the lock: then the form is no longer valid.
            if (!$this->isCardFormTokenValid((string) ($_POST['payneteasy_card'] ?? ''))) {
                fn_order_placement_routines('route', $this->order_id, false);
                return;
            }

            // A card sale without an answer: the gateway is asked for it by the order number
            $this->resolveLostSale();

            // The earlier attempts must be checked before a new sale: if the gateway
            // cannot be asked now, no sale is sent and the customer may try later
            try {
                $status = trim((string) ($this->getPaymentStatusData($this->order_id)['status'] ?? ''));
            } catch (\Throwable $e) {
                $this->logger->error(__FUNCTION__ . ' > the payment status could not be checked, no sale sent: ' . $e->getMessage(), [
                    'order_id' => $this->order_id
                ]);
                $this->showCardForm(false, $this->text('payneteasy_try_later', 'The payment cannot be checked now. Please try again later.'));
                return;
            }
            if (in_array($status, ['approved', 'processing'], true)) {
                fn_order_placement_routines('route', $this->order_id, false);
                return;
            }
            if ($status === self::STATUS_UNKNOWN) {
                $this->unpleasantEnding($this->unknownResultText());
                return;
            }

            $this->card = $card;
            unset($card);
            $this->sendForPayment();
        } finally {
            $this->card = null;
            db_get_field('SELECT RELEASE_LOCK(?s)', $lock_name);
        }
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
                'return_url' => $return_url,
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
                db_query('INSERT INTO ?:payneteasy_payments ?e', [
                    'paynet_order_id' => $paynet_order_id,
                    'merchant_order_id' => (int)$this->order_id,
                ]);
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

        // The result of the card sale is not known: the order is not failed, the
        // customer is asked not to pay again
        if (!empty($context['unknown_result']) && $this->mode === 'card') {
            $this->unpleasantEnding($this->unknownResultText());
            return;
        }

        // The return of the customer could not be checked (gateway or network error): the
        // payment may be made. The order is not changed and the cart is not cleared as for a
        // declined payment; the customer is told not to pay again.
        if ($this->mode === 'return') {
            // The order page, not the placement routines: for an order that is not finished they
            // would show a placement error and send the customer to pay again
            if ($this->isOrderOfCurrentCustomer()) {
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
            http_response_code(503);
            die('error');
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
        // The outcome of the payment is shown to the customer of the order only
        if ($this->isOrderOfCurrentCustomer()) {
            fn_clear_cart(Tygh::$app['session']['cart']);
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
     * @return void
     */
    private function setOrUpdateOrderStatus(array $pp_response): void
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
            fn_update_order_payment_info($this->order_id, $pp_response);
        }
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
     * @return string The return URL for payment notification.
     */
    private function getReturnUrl(): string
    {
        return fn_url('payment_notification.return?payment=payneteasy', 'C', 'current');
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
     * A note in the staff notes of the order (not shown to the customer), once per text
     */
    private function addStaffNote(string $text): void
    {
        try {
            db_query(
                "UPDATE ?:orders SET details = CONCAT(IFNULL(details, ''), IF(IFNULL(details, '') = '', '', '\n'), ?s) WHERE order_id = ?i AND LOCATE(?s, IFNULL(details, '')) = 0",
                $text,
                $this->order_id,
                $text
            );
        } catch (\Throwable $e) {
            $this->logger->error(__FUNCTION__ . ' > the note was not saved (' . get_class($e) . ')', ['order_id' => $this->order_id]);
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


try {
    $paynet = new Payneteasy(
        $order_id ?? '',
        $order_info ?? [],
        $processor_data ?? [],
        $mode ?? ''
    );
} catch (\Exception $e) {
    // Unknown order, an order of another payment method, missing settings:
    // the error is already logged. Do not answer a notification with a 500.
    if (!defined('PAYMENT_NOTIFICATION')) {
        throw $e;
    }
    if (($mode ?? '') === 'return') {
        fn_set_notification('E', __('error'), __('payneteasy_order_not_found'));
        fn_redirect(fn_url('', 'C', 'current'));
    }
    http_response_code(400);
    die('error');
}

if (defined('PAYMENT_NOTIFICATION')) {
    // Handle payment response based on the provided mode.
    $paynet->handleResponse();
}
else {
    // Initiate a payment request using the provided order ID, order information, and processor data.
    $paynet->sendForPayment();
}
