<?php
// Preventing direct access to the script, because it must be included by the "include" directive.
defined('BOOTSTRAP') or die('Access denied');

/**
 * Keeps the saved control key when the settings form is saved with an empty key
 * field: the form does not show the key.
 *
 * @param array $payment_data Payment data from the form
 * @param int   $payment_id   Payment id, 0 for a new payment
 */
function fn_payneteasy_update_payment_pre(&$payment_data, $payment_id = 0, ...$rest)
{
    if (empty($payment_id) || !isset($payment_data['processor_params']) || !is_array($payment_data['processor_params'])
        || !array_key_exists('control_key', $payment_data['processor_params'])
        || trim((string) $payment_data['processor_params']['control_key']) !== '') {
        return;
    }

    $saved = db_get_field(
        'SELECT p.processor_params FROM ?:payments p INNER JOIN ?:payment_processors pp ON pp.processor_id = p.processor_id'
        . ' WHERE p.payment_id = ?i AND pp.processor_script = ?s',
        $payment_id,
        'payneteasy.php'
    );
    $saved = $saved ? @unserialize($saved, ['allowed_classes' => false]) : [];

    if (is_array($saved) && !empty($saved['control_key'])) {
        $payment_data['processor_params']['control_key'] = $saved['control_key'];
    }
}


/**
 * Install the Payneteasy payment processor.
 *
 * This function is responsible for installing the Payneteasy payment processor. It defines the processor data,
 * checks if the processor exists, and either inserts a new processor entry or updates an existing one in the
 * payment_processors table.
 */
function fn_payneteasy_install()
{
    $processor_data = [
        'processor' => 'PaynetEasy Payment',
        'processor_script' => 'payneteasy.php',
        'processor_template' => 'addons/payneteasy/views/orders/components/payments/payneteasy.tpl',
        'admin_template' => 'payneteasy.tpl',
        'callback' => 'Y',
        'type' => 'P',
        'position' => 10,
        'addon' => 'payneteasy',
    ];

    $processor_id = db_get_field(
        'SELECT processor_id FROM ?:payment_processors WHERE admin_template = ?s',
        $processor_data['admin_template']
    );

    if (empty($processor_id)) {
        db_query('INSERT INTO ?:payment_processors ?e', $processor_data);
    } else {
        db_query('UPDATE ?:payment_processors SET ?u WHERE processor_id = ?i', $processor_data, $processor_id);
    }

    db_query('CREATE TABLE IF NOT EXISTS ?:payneteasy_payments (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, paynet_order_id bigint unsigned NOT NULL, merchant_order_id int NOT NULL, final_status varchar(16) DEFAULT NULL, created int unsigned NOT NULL DEFAULT 0, checked int unsigned NOT NULL DEFAULT 0, final_amount varchar(32) NOT NULL DEFAULT \'\', redirect_url varchar(1024) NOT NULL DEFAULT \'\', amount varchar(32) NOT NULL DEFAULT \'\', currency varchar(8) NOT NULL DEFAULT \'\', INDEX merchant_order_id (merchant_order_id))');

    // The time of the last status request per order (customer requests) and of each signed notification
    db_query('CREATE TABLE IF NOT EXISTS ?:payneteasy_status_window (wkey varchar(64) NOT NULL PRIMARY KEY, asked bigint unsigned NOT NULL)');
}


/**
 * Uninstall the Payneteasy payment processor.
 *
 * This function is responsible for uninstalling the Payneteasy payment processor. It retrieves payment IDs
 * associated with the processor's admin_template, deletes those payments, removes the processor entry from
 * payment_processors, and sets processor IDs in payments to 0 and status to 'D' if applicable.
 */
function fn_payneteasy_uninstall()
{
    $admin_tpl = 'payneteasy.tpl';

    $payment_ids = db_get_fields(
        'SELECT a.payment_id FROM ?:payments AS a
        LEFT JOIN ?:payment_processors AS b ON a.processor_id = b.processor_id
        WHERE b.admin_template = ?s',
        $admin_tpl
    );
    foreach ($payment_ids as $payment_id) {
        fn_delete_payment($payment_id);
    }
    db_query('DELETE FROM ?:payment_processors WHERE admin_template = ?s', $admin_tpl);

    db_query('DROP TABLE ?:payneteasy_payments');
    db_query('DROP TABLE IF EXISTS ?:payneteasy_status_window');
    // The table of the per-address limit of earlier versions (no longer used)
    db_query('DROP TABLE IF EXISTS ?:payneteasy_request_limit');
}
