<?php
/** Server-side recovery, independent of the customer's browser/session. */
class PaytmReconciliation
{
    const HOOK = 'paytm_reconcile_payment';
    private static $cancellationLocks = array();

    public static function registerAttempt($order, $attempt)
    {
        $attempts = (array) $order->get_meta('_paytm_attempts');
        if (isset($attempts[$attempt])) {
            return;
        }
        $attempts[$attempt] = time();
        $order->update_meta_data('_paytm_attempts', $attempts);
        $order->save_meta_data();
        // Schedule independently so a crashed worker cannot break the retry chain.
        foreach (array(60, 180, 300, 600, 1200, 1800, 3600, 7200, 10800, 21600, 43200, 86400) as $delay) {
            $args = array($order->get_id(), $attempt);
            if (function_exists('as_schedule_single_action')) {
                as_schedule_single_action(time() + $delay, self::HOOK, $args, 'paytm');
            } else {
                wp_schedule_single_event(time() + $delay, self::HOOK, $args);
            }
        }
    }

    public static function attempts($order)
    {
        global $wpdb;
        $attempts = array_keys((array) $order->get_meta('_paytm_attempts'));
        // Older orders may only have their attempt identifiers in the plugin table.
        $legacy = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT paytm_order_id FROM {$wpdb->prefix}paytm_order_data WHERE order_id = %d",
            $order->get_id()
        ));
        return array_unique(array_filter(array_merge($attempts, $legacy)));
    }

    public static function reconcile($order_id, $attempt)
    {
        global $wpdb;
        // Serialize callback, webhook, manual fetch and polling across PHP workers.
        $lock = 'paytm_' . md5($wpdb->prefix . ':' . $order_id);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            return new WP_Error('paytm_busy', 'Payment verification is already running. Please retry.');
        }
        try {
            $order = wc_get_order($order_id);
            if (!$order || $order->get_payment_method() !== 'paytm' ||
                (string) PaytmHelper::getOrderId($attempt) !== (string) $order_id) {
                return new WP_Error('paytm_order', 'Invalid Paytm order.');
            }
            $settings = get_option('woocommerce_paytm_settings', array());
            $request = array(
                'body' => array(
                    'mid'     => $settings['merchant_id'],
                    'orderId' => $attempt,
                ),
            );
            $request['head'] = array(
                'signature' => PaytmChecksum::generateSignature(
                    wp_json_encode($request['body'], JSON_UNESCAPED_SLASHES),
                    $settings['merchant_key']
                ),
            );
            $data = PaytmHelper::executecUrlTxnStatus(
                PaytmHelper::getTransactionStatusURL($settings['environment']),
                $request
            );
            if (!is_array($data) || empty($data['STATUS'])) {
                return new WP_Error('paytm_response', 'Paytm status is temporarily unavailable.');
            }
            if (($data['ORDERID'] ?? '') !== $attempt || ($data['MID'] ?? '') !== $settings['merchant_id']) {
                return new WP_Error('paytm_identity', 'Paytm response does not match the payment attempt.');
            }
            if ($data['STATUS'] === 'TXN_SUCCESS') {
                $currency = $data['CURRENCY'] ?? ($data['baseCurrency'] ?? '');
                if (empty($data['TXNID']) || !isset($data['TXNAMOUNT']) ||
                    !is_numeric($data['TXNAMOUNT']) ||
                    wc_format_decimal($data['TXNAMOUNT'], 2) !== wc_format_decimal($order->get_total(), 2) ||
                    ($currency !== '' && $currency !== $order->get_currency())) {
                    return new WP_Error('paytm_amount', 'Paytm payment amount or currency does not match the order.');
                }
                // Never reopen refunded or deliberately cancelled orders automatically.
                if ((float) ($data['REFUNDAMT'] ?? 0) > 0 || $order->get_total_refunded() > 0 ||
                    $order->has_status('refunded') ||
                    ($order->has_status('cancelled') && !$order->get_meta('_paytm_auto_cancelled'))) {
                    return new WP_Error('paytm_review', 'Payment requires review: order was cancelled or refunded.');
                }
                if ($order->is_paid() || $order->get_date_paid()) {
                    if ($order->get_transaction_id() !== $data['TXNID']) {
                        return new WP_Error('paytm_duplicate', 'Another successful payment exists for this order. Review for duplicate payment.');
                    }
                } else {
                    if (!$order->payment_complete($data['TXNID'])) {
                        return new WP_Error('paytm_completion', 'WooCommerce could not record the payment. Please retry.');
                    }
                    $order = wc_get_order($order_id);
                    if (!$order->get_date_paid()) {
                        return new WP_Error('paytm_completion', 'Order status prevented payment completion.');
                    }
                    $order->add_order_note('Paytm payment verified. Transaction ID: ' . $data['TXNID']);
                }
            }
            // Pending, failed and stale responses must never downgrade a paid order.
            if (PaytmConstants::SAVE_PAYTM_RESPONSE) {
                $row = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}paytm_order_data WHERE paytm_order_id = %s ORDER BY id DESC LIMIT 1", $attempt
                ));
                saveTxnResponse($order_id, $row ? (int) $row : false, $data);
            }
            return $data;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function run($order_id, $attempt)
    {
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== 'paytm' || $order->is_paid() || $order->get_date_paid() || $order->has_status('refunded')) {
            return;
        }
        $result = self::reconcile($order_id, $attempt);
        if (is_wp_error($result)) {
            wc_get_logger()->warning('Order ' . $order_id . ': ' . $result->get_error_message(), array('source' => 'paytm-reconciliation'));
        }
    }

    public static function beforeCancel($cancel, $order)
    {
        if (!$cancel || $order->get_payment_method() !== 'paytm') {
            return $cancel;
        }
        global $wpdb;
        $lock = 'paytm_' . md5($wpdb->prefix . ':' . $order->get_id());
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            return false; // A payment worker is active; let the next cancellation pass retry.
        }
        self::$cancellationLocks[$order->get_id()] = $lock;
        $fresh = wc_get_order($order->get_id());
        foreach (self::attempts($fresh) as $attempt) {
            if ($fresh->is_paid() || $fresh->get_date_paid()) {
                break;
            }
            self::registerAttempt($fresh, $attempt);
            self::run($fresh->get_id(), $attempt);
            $fresh = wc_get_order($order->get_id());
        }
        if ($fresh->is_paid() || $fresh->get_date_paid() || !$fresh->has_status('pending')) {
            self::releaseCancellationLock($order->get_id());
            return false;
        }
        // Keep the lock until WooCommerce saves cancellation, preventing a payment
        // completion between this filter and its subsequent update_status().
        $order->update_meta_data('_paytm_auto_cancelled', true);
        $order->save_meta_data();
        return true;
    }

    public static function releaseCancellationLock($order_id)
    {
        global $wpdb;
        if (isset(self::$cancellationLocks[$order_id])) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::$cancellationLocks[$order_id]));
            unset(self::$cancellationLocks[$order_id]);
        }
    }

    public static function statusChanged($order_id, $from, $to, $order)
    {
        self::releaseCancellationLock($order_id);
        if ($from === 'cancelled' && $to !== 'cancelled') {
            $order->delete_meta_data('_paytm_auto_cancelled');
            $order->save_meta_data();
        }
    }

    public static function shutdown()
    {
        foreach (array_keys(self::$cancellationLocks) as $order_id) {
            self::releaseCancellationLock($order_id);
        }
    }
}
add_action(PaytmReconciliation::HOOK, array('PaytmReconciliation', 'run'), 10, 2);
add_filter('woocommerce_cancel_unpaid_order', array('PaytmReconciliation', 'beforeCancel'), 10, 2);
add_action('woocommerce_order_status_changed', array('PaytmReconciliation', 'statusChanged'), 10, 4);
add_action('shutdown', array('PaytmReconciliation', 'shutdown'));

