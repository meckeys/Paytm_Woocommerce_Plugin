
<?php
/**
 * Server-side Paytm payment verification.
 *
 * Verification is driven by Paytm's callback/webhook, the admin "Fetch Status"
 * action and a final check right before WooCommerce cancels an unpaid order.
 * No recurring polling jobs are scheduled.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/PaytmHelper.php';
require_once __DIR__ . '/PaytmChecksum.php';

class PaytmReconciliation
{
    /** Order meta key holding the Paytm order ids (attempts) created for an order. */
    const ATTEMPTS_META = '_paytm_attempts';

    /** Keep a bounded history of attempts per order. */
    const MAX_ATTEMPTS = 20;

    /** Maximum attempts to re-check while WooCommerce is cancelling an order. */
    const CANCEL_CHECK_LIMIT = 10;

    /** Outcomes that will not change if Paytm is asked again. */
    private static $permanentErrors = array(
        'paytm_order',
        'paytm_identity',
        'paytm_amount',
        'paytm_review',
        'paytm_duplicate',
        'paytm_config',
    );

    /** @var array<int,string> Locks held across the auto-cancellation of an order. */
    private static $cancellationLocks = array();

    /**
     * Remember a Paytm attempt so the order can be verified later even when the
     * customer's browser never returns and no callback arrives.
     *
     * @param WC_Order $order
     * @param string   $attempt Paytm order id.
     */
    public static function rememberAttempt($order, $attempt)
    {
        if (!$order instanceof WC_Order || !is_string($attempt) || '' === $attempt) {
            return;
        }

        $attempts = (array) $order->get_meta(self::ATTEMPTS_META);
        if (isset($attempts[$attempt])) {
            return;
        }

        $attempts[$attempt] = time();
        if (count($attempts) > self::MAX_ATTEMPTS) {
            arsort($attempts);
            $attempts = array_slice($attempts, 0, self::MAX_ATTEMPTS, true);
        }

        $order->update_meta_data(self::ATTEMPTS_META, $attempts);
        $order->save_meta_data();
    }

    /**
     * Known Paytm attempts for an order, most recent first.
     *
     * @param WC_Order $order
     * @param int      $limit 0 for no limit.
     * @return string[]
     */
    public static function attempts($order, $limit = 0)
    {
        global $wpdb;

        $stored = (array) $order->get_meta(self::ATTEMPTS_META);
        arsort($stored);
        $attempts = array_map('strval', array_keys($stored));

        // Older orders may only have their attempt ids in the plugin table.
        $table  = $wpdb->prefix . 'paytm_order_data';
        $legacy = $wpdb->get_col($wpdb->prepare(
            "SELECT paytm_order_id FROM {$table} WHERE order_id = %d GROUP BY paytm_order_id ORDER BY MAX(id) DESC",
            $order->get_id()
        ));

        $attempts = array_values(array_unique(array_filter(array_merge($attempts, (array) $legacy))));
        if ($limit > 0) {
            $attempts = array_slice($attempts, 0, $limit);
        }

        return $attempts;
    }

    /**
     * Verify one Paytm attempt against Paytm's status API.
     *
     * @param int $wait Seconds to wait for another verification of the same
     *                  order to finish. The customer's redirect should wait so
     *                  it does not report a scary failure when it races the
     *                  webhook; webhook/cancellation checks should not wait.
     * @return array|WP_Error Verified response, or a WP_Error whose code tells
     *                        callback/webhook handlers whether a retry can help.
     */
    public static function reconcile($order_id, $attempt, $wait = 0)
    {
        $lock = self::acquireLock($order_id, $wait);
        if (!$lock) {
            return new WP_Error('paytm_busy', 'Payment verification is already running. Please retry.');
        }

        try {
            return self::reconcileLocked($order_id, $attempt);
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * Callback/webhook safety net: check Paytm once more before WooCommerce
     * cancels an unpaid order, so a successful payment is not lost.
     *
     * @param bool     $cancel Whether WooCommerce intends to cancel the order.
     * @param WC_Order $order  Order being cancelled.
     * @return bool
     */
    public static function beforeCancel($cancel, $order)
    {
        if (!$cancel || !$order instanceof WC_Order || PaytmConstants::ID !== $order->get_payment_method()) {
            return $cancel;
        }

        $order_id = $order->get_id();
        if ($order->is_paid() || $order->get_date_paid()) {
            return false;
        }

        $lock = self::acquireLock($order_id);
        if (!$lock) {
            // A verification is already running; let the next cancellation pass retry.
            return false;
        }
        self::$cancellationLocks[$order_id] = $lock;

        $fresh = wc_get_order($order_id);
        if (!$fresh instanceof WC_Order) {
            self::releaseCancellationLock($order_id);
            return $cancel;
        }

        foreach (self::attempts($fresh, self::CANCEL_CHECK_LIMIT) as $attempt) {
            if ($fresh->is_paid() || $fresh->get_date_paid() || !$fresh->has_status('pending')) {
                break;
            }
            self::rememberAttempt($fresh, $attempt);
            $result = self::reconcileLocked($order_id, $attempt);
            $fresh  = wc_get_order($order_id);
            if (!$fresh instanceof WC_Order) {
                break;
            }

            // Transport/config failures will not be fixed by checking older
            // attempts; leave verification to the next cancellation pass.
            if (is_wp_error($result) && !self::isPermanent($result)) {
                break;
            }
        }

        $paid = $fresh instanceof WC_Order && ($fresh->is_paid() || $fresh->get_date_paid());
        if ($paid || !($fresh instanceof WC_Order) || !$fresh->has_status('pending')) {
            self::releaseCancellationLock($order_id);
            return false;
        }

        // Allow cancellation, but let a late successful webhook reopen an
        // order that was cancelled automatically rather than by the merchant.
        $fresh->update_meta_data('_paytm_auto_cancelled', true);
        $fresh->save_meta_data();

        // Keep the lock until WooCommerce saves the cancellation so a payment
        // cannot complete between this filter and the status update.
        return true;
    }

    /**
     * Release the lock held across an auto-cancellation.
     */
    public static function statusChanged($order_id, $from, $to, $order)
    {
        // The lock exists only to cover the gap between the cancellation filter
        // and the saved cancellation, so release it when that status lands.
        if ('cancelled' === $to) {
            self::releaseCancellationLock($order_id);
        }

        if ('cancelled' === $from && 'cancelled' !== $to
            && $order instanceof WC_Order
            && PaytmConstants::ID === $order->get_payment_method()
            && $order->get_meta('_paytm_auto_cancelled')) {
            $order->delete_meta_data('_paytm_auto_cancelled');
            $order->save_meta_data();
        }
    }

    /**
     * Whether a reconciliation error is final for the attempted payment.
     *
     * @param WP_Error $error
     * @return bool
     */
    public static function isPermanent($error)
    {
        return $error instanceof WP_Error && in_array($error->get_error_code(), self::$permanentErrors, true);
    }

    /**
     * Release any locks still held when the request ends.
     */
    public static function shutdown()
    {
        foreach (array_keys(self::$cancellationLocks) as $order_id) {
            self::releaseCancellationLock($order_id);
        }
    }

    /**
     * Verify one attempt while the caller already holds the order lock.
     *
     * @return array|WP_Error
     */
    private static function reconcileLocked($order_id, $attempt)
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order
            || PaytmConstants::ID !== $order->get_payment_method()
            || (string) PaytmHelper::getOrderId($attempt) !== (string) $order_id) {
            return new WP_Error('paytm_order', 'Invalid Paytm order.');
        }

        $settings     = get_option('woocommerce_paytm_settings', array());
        $merchant_id  = isset($settings['merchant_id']) ? trim((string) $settings['merchant_id']) : '';
        $merchant_key = isset($settings['merchant_key']) ? trim((string) $settings['merchant_key']) : '';

        if ('' === $merchant_id || '' === $merchant_key) {
            return new WP_Error('paytm_config', 'Paytm is not configured.');
        }

        $request = array(
            'body' => array(
                'mid'     => $merchant_id,
                'orderId' => $attempt,
            ),
        );
        $request['head'] = array(
            'signature' => PaytmChecksum::generateSignature(
                wp_json_encode($request['body'], JSON_UNESCAPED_SLASHES),
                $merchant_key
            ),
        );

        $data = PaytmHelper::executecUrlTxnStatus(
            PaytmHelper::getTransactionStatusURL(isset($settings['environment']) ? $settings['environment'] : 0),
            $request
        );
        if (!is_array($data) || empty($data['STATUS'])) {
            return new WP_Error('paytm_response', 'Paytm status is temporarily unavailable.');
        }

        if ((!empty($data['ORDERID']) && (string) $data['ORDERID'] !== (string) $attempt)
            || (!empty($data['MID']) && (string) $data['MID'] !== $merchant_id)) {
            return new WP_Error('paytm_identity', 'Paytm response does not match the payment attempt.');
        }

        if ('TXN_SUCCESS' === $data['STATUS']) {
            return self::completePayment($order, $attempt, $data);
        }

        // Pending, failed and stale responses must never downgrade a paid order
        // or replace an earlier successful response read by the amount validator.
        if (!$order->is_paid() && !$order->get_date_paid() && !self::hasSuccessfulResponse($order_id)) {
            self::saveResponse($order_id, $attempt, $data, false);
        }

        return $data;
    }

    /**
     * Validate and record a successful Paytm payment.
     *
     * @return array|WP_Error
     */
    private static function completePayment($order, $attempt, $data)
    {
        $decimals = wc_get_price_decimals();
        $currency = isset($data['CURRENCY']) ? $data['CURRENCY'] : (isset($data['baseCurrency']) ? $data['baseCurrency'] : '');

        // Never reopen refunded or deliberately cancelled orders automatically.
        if ((float) (isset($data['REFUNDAMT']) ? $data['REFUNDAMT'] : 0) > 0
            || $order->get_total_refunded() > 0
            || $order->has_status('refunded')
            || ($order->has_status('cancelled') && !$order->get_meta('_paytm_auto_cancelled'))) {
            return new WP_Error('paytm_review', 'Payment requires review: order was cancelled or refunded.');
        }

        if (empty($data['TXNID'])) {
            return new WP_Error('paytm_identity', 'Paytm did not return a transaction id.');
        }

        $already_paid         = $order->is_paid() || $order->get_date_paid();
        $existing_transaction = (string) $order->get_transaction_id();

        // A paid order with a different known transaction is a duplicate. An
        // empty transaction ID can occur after a manual status update, so it
        // is safe to attach the verified Paytm ID after amount validation.
        if ($already_paid && '' !== $existing_transaction && $existing_transaction !== (string) $data['TXNID']) {
            return new WP_Error('paytm_duplicate', 'Another successful payment exists for this order. Review for duplicate payment.');
        }

        if (!isset($data['TXNAMOUNT'])
            || !is_numeric($data['TXNAMOUNT'])
            || wc_format_decimal($data['TXNAMOUNT'], $decimals) !== wc_format_decimal($order->get_total(), $decimals)
            || ('' !== $currency && strtoupper($currency) !== strtoupper($order->get_currency()))) {
            // Keep a paid-but-mismatched order out of WooCommerce's unpaid
            // cancellation queue and leave the values visible for review.
            if (!$order->has_status('on-hold')) {
                self::saveResponse($order->get_id(), $attempt, $data, true);
                $order->update_status('on-hold', sprintf(
                    'Paytm payment requires review: expected %1$s %2$s, Paytm reported %3$s %4$s for transaction %5$s.',
                    $order->get_currency(),
                    $order->get_total(),
                    '' !== $currency ? $currency : 'unknown currency',
                    isset($data['TXNAMOUNT']) ? $data['TXNAMOUNT'] : 'unknown amount',
                    $data['TXNID']
                ));
            }
            return new WP_Error('paytm_amount', 'Paytm payment amount or currency does not match the order.');
        }

        // The saved response must exist before payment_complete() so the
        // production amount/currency validator can read the verified values.
        if (!self::saveResponse($order->get_id(), $attempt, $data, true)) {
            return new WP_Error('paytm_response', 'Could not save the verified Paytm response. Please retry.');
        }

        if ($already_paid) {
            if ('' === $existing_transaction) {
                $order->set_transaction_id($data['TXNID']);
                $order->save();
                $order->add_order_note('Paytm transaction ID attached to an already-paid order: ' . $data['TXNID']);
            }
            return $data;
        }

        if ($order->has_status('cancelled')) {
            // Older WooCommerce versions do not allow payment_complete() on a
            // cancelled order, so reopen the automatically cancelled order first.
            $order->update_status('pending', 'Paytm payment confirmed after automatic cancellation. Reopening order.');
            $order = wc_get_order($order->get_id());
            if (!$order instanceof WC_Order) {
                return new WP_Error('paytm_completion', 'WooCommerce could not reopen the order. Please retry.');
            }
        }

        if (!$order->payment_complete($data['TXNID'])) {
            return new WP_Error('paytm_completion', 'WooCommerce could not record the payment. Please retry.');
        }

        $order = wc_get_order($order->get_id());
        if (!$order instanceof WC_Order || !$order->get_date_paid()) {
            return new WP_Error('paytm_completion', 'Order status prevented payment completion. Please retry.');
        }

        return $data;
    }

    /**
     * Persist a verified Paytm response.
     *
     * @param int    $order_id
     * @param string $attempt
     * @param array  $data
     * @param bool   $new_row Insert a fresh row so it is the latest one read by
     *                        the amount/currency validator.
     * @return bool
     */
    private static function saveResponse($order_id, $attempt, $data, $new_row)
    {
        if (!PaytmConstants::SAVE_PAYTM_RESPONSE || !function_exists('saveTxnResponse')) {
            // Nothing persists responses, so there is nothing to validate against.
            return true;
        }

        global $wpdb;

        $row_id = false;
        if (!$new_row) {
            $table  = $wpdb->prefix . 'paytm_order_data';
            $row_id = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE order_id = %d AND paytm_order_id = %s ORDER BY id DESC LIMIT 1",
                $order_id,
                $attempt
            ));
        }

        $saved = saveTxnResponse($order_id, $row_id ? (int) $row_id : false, $data);

        return false !== $saved;
    }

    /**
     * Whether the order already has a saved successful Paytm response.
     *
     * @param int $order_id
     * @return bool
     */
    private static function hasSuccessfulResponse($order_id)
    {
        global $wpdb;

        $table = $wpdb->prefix . 'paytm_order_data';

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE order_id = %d AND status = 1 ORDER BY id DESC LIMIT 1",
            $order_id
        ));
    }

    /**
     * @param int $order_id
     * @param int $wait Seconds to wait for the lock (0 = do not wait).
     * @return string|false MySQL lock name on success, false when busy.
     */
    private static function acquireLock($order_id, $wait = 0)
    {
        global $wpdb;

        $lock = 'paytm_' . md5($wpdb->prefix . ':' . (int) $order_id);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, (int) $wait))) {
            return false;
        }

        return $lock;
    }

    private static function releaseLock($lock)
    {
        global $wpdb;

        if ($lock) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function releaseCancellationLock($order_id)
    {
        if (isset(self::$cancellationLocks[$order_id])) {
            self::releaseLock(self::$cancellationLocks[$order_id]);
            unset(self::$cancellationLocks[$order_id]);
        }
    }
}

add_filter('woocommerce_cancel_unpaid_order', array('PaytmReconciliation', 'beforeCancel'), 10, 2);
add_action('woocommerce_order_status_changed', array('PaytmReconciliation', 'statusChanged'), 10, 4);
add_action('shutdown', array('PaytmReconciliation', 'shutdown'));
