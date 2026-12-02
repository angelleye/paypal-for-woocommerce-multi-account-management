<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Flags PPCP accounts that PayPal reports as unable to receive payments.
 *
 * When Create Order or Update Order is rejected because a payee account is
 * restricted, locked, closed or otherwise unusable, the matching account is
 * flagged in its own meta. Flagged accounts are left out of payment routing,
 * the site owner is emailed once, and the account list shows the problem with
 * "Re-check now" and "Mark as resolved" actions.
 *
 * The account's own enable setting (woocommerce_angelleye_ppcp_enable) is never
 * changed, so the admin's choice is kept and clearing the flag is enough to put
 * the account back into routing.
 */
class Paypal_For_Woocommerce_Multi_Account_Management_PPCP_Account_Issue {

    const META_KEY = '_angelleye_ppcp_account_issue';
    const NOTICE_DISMISSED_META = '_pfwma_ppcp_account_issue_notice_dismissed';
    const RESULT_TRANSIENT = 'pfwma_ppcp_account_issue_result_';
    const ACTION_RECHECK = 'pfwma_ppcp_account_recheck';
    const ACTION_RESOLVE = 'pfwma_ppcp_account_resolve';
    const ACTION_DISMISS = 'pfwma_ppcp_account_issue_dismiss';
    const TEXT_DOMAIN = 'paypal-for-woocommerce-multi-account-management';

    /**
     * Issues that mean the payee account itself cannot receive the payment.
     * Anything else (timeouts, 5xx, AMOUNT_MISMATCH, validation errors) is not
     * the account's fault and never flags it.
     */
    const ACCOUNT_ISSUES = array(
        'PAYEE_ACCOUNT_RESTRICTED',
        'PAYEE_ACCOUNT_LOCKED_OR_CLOSED',
        'PAYEE_ACCOUNT_INVALID',
        'PAYEE_NOT_ENABLED_FOR_CARD_PROCESSING',
    );

    /**
     * WooCommerce order the current Create Order / Update Order request is for,
     * captured from angelleye_ppcp_request_args so the flag can name it.
     *
     * @var int
     */
    protected $order_id = 0;

    /**
     * Whether an account is currently flagged.
     *
     * @param int|string $account_id microprocessing post ID ('default' is never flagged).
     * @return bool
     */
    public static function is_flagged($account_id) {
        if (empty($account_id) || 'default' === $account_id || !is_numeric($account_id)) {
            return false;
        }
        return !empty(get_post_meta((int) $account_id, self::META_KEY, true));
    }

    /**
     * The stored problem for an account, or an empty array.
     *
     * @param int $account_id
     * @return array
     */
    public static function get_issue($account_id) {
        $issue = get_post_meta((int) $account_id, self::META_KEY, true);
        return is_array($issue) ? $issue : array();
    }

    /**
     * meta_query clause that leaves flagged accounts out of a microprocessing query.
     *
     * @return array
     */
    public static function exclude_flagged_meta_query() {
        return array(
            'key' => self::META_KEY,
            'compare' => 'NOT EXISTS',
        );
    }

    /**
     * Remember which WooCommerce order the next PayPal call belongs to.
     * Hooked to angelleye_ppcp_request_args; the request is returned untouched.
     */
    public function remember_order_id($request, $action = null, $order_id = null) {
        if (in_array($action, array('create_order', 'update_order'), true)) {
            $this->order_id = absint($order_id);
        }
        return $request;
    }

    /**
     * Flag the payee account when PayPal rejects an order because of it.
     * Hooked to PFW's angelleye_ppcp_request_respose_data action.
     *
     * @param array  $request     Request args as sent (body is an array or a JSON string).
     * @param mixed  $response    Decoded PayPal response.
     * @param string $action_name PFW action name.
     * @param string $debug_id    PayPal debug ID.
     */
    public function handle_paypal_response($request, $response, $action_name = '', $debug_id = '') {
        if (!in_array($action_name, array('create_order', 'update_order'), true)) {
            return;
        }
        if (!is_array($response) || empty($response['details']) || !is_array($response['details'])) {
            return;
        }
        $units = null;
        foreach ($response['details'] as $detail) {
            $issue = isset($detail['issue']) ? strtoupper((string) $detail['issue']) : '';
            if (!in_array($issue, self::ACCOUNT_ISSUES, true)) {
                continue;
            }
            if (null === $units) {
                $units = $this->get_purchase_units($request);
            }
            $payee = $this->find_payee($units, isset($detail['field']) ? (string) $detail['field'] : '');
            if (empty($payee)) {
                $this->log(sprintf('Multi-account: PayPal returned %s for %s, but the payee could not be identified in the request.', $issue, $action_name), 'warning');
                continue;
            }
            $account_id = $this->find_account_id($payee);
            if (!$account_id) {
                // The site owner's own account, or a payee this plugin does not manage.
                $this->log(sprintf('Multi-account: PayPal returned %s for payee %s, which is not a Multi-Account account; nothing flagged.', $issue, $this->payee_label($payee)), 'warning');
                continue;
            }
            $this->flag($account_id, array(
                'issue' => $issue,
                'description' => isset($detail['description']) ? sanitize_text_field($detail['description']) : '',
                'debug_id' => sanitize_text_field(!empty($debug_id) ? $debug_id : (isset($response['debug_id']) ? $response['debug_id'] : '')),
                'order_id' => $this->order_id,
                'payee' => $this->payee_label($payee),
            ));
        }
    }

    /**
     * Purchase units from a Create Order body, or the units carried by an
     * Update Order (PATCH) body.
     *
     * @return array
     */
    protected function get_purchase_units($request) {
        $body = isset($request['body']) ? $request['body'] : array();
        if (is_string($body)) {
            $body = json_decode($body, true);
        }
        if (!is_array($body)) {
            return array();
        }
        if (isset($body['purchase_units']) && is_array($body['purchase_units'])) {
            return array_values(array_filter($body['purchase_units'], 'is_array'));
        }
        $units = array();
        foreach ($body as $operation) {
            if (!is_array($operation) || empty($operation['value']) || !is_array($operation['value'])) {
                continue;
            }
            $unit = $operation['value'];
            if (empty($unit['reference_id']) && !empty($operation['path']) && preg_match("/@reference_id=='([^']+)'/", $operation['path'], $match)) {
                $unit['reference_id'] = $match[1];
            }
            if (!empty($unit['payee'])) {
                $units[] = $unit;
            }
        }
        return $units;
    }

    /**
     * The payee of the purchase unit an error field points to.
     *
     * @param array  $units
     * @param string $field e.g. /purchase_units/@reference_id=='X'/payee or /purchase_units/0/payee
     * @return array
     */
    protected function find_payee($units, $field) {
        if (empty($units)) {
            return array();
        }
        $unit = null;
        if (preg_match("/@reference_id=='([^']+)'/", $field, $match)) {
            foreach ($units as $candidate) {
                if (isset($candidate['reference_id']) && (string) $candidate['reference_id'] === $match[1]) {
                    $unit = $candidate;
                    break;
                }
            }
        } elseif (preg_match('#^/purchase_units/(\d+)#', $field, $match) && isset($units[(int) $match[1]])) {
            $unit = $units[(int) $match[1]];
        } elseif (1 === count($units)) {
            $unit = reset($units);
        }
        if (empty($unit['payee']) || !is_array($unit['payee'])) {
            return array();
        }
        return array_filter(array(
            'merchant_id' => isset($unit['payee']['merchant_id']) ? (string) $unit['payee']['merchant_id'] : '',
            'email_address' => isset($unit['payee']['email_address']) ? (string) $unit['payee']['email_address'] : '',
        ));
    }

    /**
     * The microprocessing post a payee belongs to.
     *
     * @param array $payee merchant_id and/or email_address.
     * @return int Post ID, or 0 when the payee is not a Multi-Account account.
     */
    protected function find_account_id($payee) {
        $clauses = array('relation' => 'OR');
        if (!empty($payee['merchant_id'])) {
            foreach (array('woocommerce_angelleye_ppcp_merchant_id', 'woocommerce_angelleye_ppcp_sandbox_merchant_id') as $key) {
                $clauses[] = array('key' => $key, 'value' => $payee['merchant_id'], 'compare' => '=');
            }
        }
        if (!empty($payee['email_address'])) {
            foreach (array('woocommerce_angelleye_ppcp_email_address', 'woocommerce_angelleye_ppcp_sandbox_email_address') as $key) {
                $clauses[] = array('key' => $key, 'value' => $payee['email_address'], 'compare' => '=');
            }
        }
        if (count($clauses) < 2) {
            return 0;
        }
        $ids = get_posts(array(
            'post_type' => 'microprocessing',
            'post_status' => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => $clauses,
        ));
        return !empty($ids) ? (int) $ids[0] : 0;
    }

    /**
     * Flag an account. The first flag emails the site owner; a repeat only
     * updates the latest details and the failure count.
     *
     * @param int   $account_id
     * @param array $details issue, description, debug_id, order_id, payee.
     */
    protected function flag($account_id, $details) {
        $now = time();
        $record = array_merge($details, array(
            'time' => $now,
            'last_time' => $now,
            'count' => 1,
        ));
        // add_post_meta() with $unique refuses a second row, so two checkouts
        // failing at the same moment cannot both send the first-flag email.
        if (add_post_meta($account_id, self::META_KEY, $record, true)) {
            $this->log(sprintf('Multi-account: account #%1$d (%2$s) flagged after PayPal returned %3$s on order #%4$s (debug ID %5$s). It is left out of payment routing until it is re-checked or marked as resolved.', $account_id, $details['payee'], $details['issue'], $details['order_id'] ? $details['order_id'] : '-', $details['debug_id'] ? $details['debug_id'] : '-'), 'warning');
            $this->send_flagged_email($account_id, $record);
            return;
        }
        $existing = self::get_issue($account_id);
        $existing = array_merge($existing, $details, array(
            'time' => isset($existing['time']) ? $existing['time'] : $now,
            'last_time' => $now,
            'count' => (isset($existing['count']) ? (int) $existing['count'] : 1) + 1,
        ));
        update_post_meta($account_id, self::META_KEY, $existing);
        $this->log(sprintf('Multi-account: account #%1$d is already flagged; PayPal returned %2$s again (failure %3$d).', $account_id, $details['issue'], $existing['count']), 'warning');
    }

    /**
     * Clear an account's flag so it is used in payment routing again.
     *
     * @param int    $account_id
     * @param string $how Short description of what cleared it, for the log.
     */
    public function clear($account_id, $how) {
        delete_post_meta($account_id, self::META_KEY);
        $user = wp_get_current_user();
        $this->log(sprintf('Multi-account: flag on account #%1$d cleared by %2$s (user #%3$d).', $account_id, $how, $user ? $user->ID : 0));
    }

    /**
     * Email the site owner once, when an account is first flagged. Respects
     * PayPal for WooCommerce's "Error Email Notifications" setting.
     */
    protected function send_flagged_email($account_id, $record) {
        $settings = get_option('woocommerce_angelleye_ppcp_settings', array());
        if (is_array($settings) && isset($settings['error_email_notification']) && 'yes' !== $settings['error_email_notification']) {
            return;
        }
        if (!function_exists('WC')) {
            return;
        }
        try {
            $mailer = WC()->mailer();
            $account_name = self::account_name($account_id);
            /* translators: 1: site name, 2: account name. */
            $subject = sprintf(__('[%1$s] PayPal account "%2$s" can no longer receive payments', self::TEXT_DOMAIN), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $account_name);
            $rows = array(
                __('Account', self::TEXT_DOMAIN) => sprintf('%s (#%d)', $account_name, $account_id),
                __('PayPal account', self::TEXT_DOMAIN) => $record['payee'],
                __('PayPal issue', self::TEXT_DOMAIN) => $record['issue'] . (!empty($record['description']) ? ' - ' . $record['description'] : ''),
                __('PayPal debug ID', self::TEXT_DOMAIN) => !empty($record['debug_id']) ? $record['debug_id'] : '-',
                __('Order', self::TEXT_DOMAIN) => !empty($record['order_id']) ? '#' . $record['order_id'] : '-',
                __('Time', self::TEXT_DOMAIN) => wp_date(get_option('date_format') . ' ' . get_option('time_format'), $record['time']),
            );
            $message = '<p>' . esc_html__('PayPal rejected a payment because the PayPal account below cannot receive payments.', self::TEXT_DOMAIN) . '</p>';
            $message .= '<table cellspacing="0" cellpadding="6" border="1" style="border-collapse:collapse;width:100%;">';
            foreach ($rows as $label => $value) {
                $message .= '<tr><th style="text-align:left;">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
            }
            $message .= '</table>';
            $message .= '<p><strong>' . esc_html__('What this means', self::TEXT_DOMAIN) . '</strong><br>' . esc_html__('PayPal Multi-Account Management no longer sends payments to this account. Orders that would have used it are paid to your main PayPal account (or, with the payment load balancer, to your other accounts).', self::TEXT_DOMAIN) . '</p>';
            $message .= '<p><strong>' . esc_html__('What to do', self::TEXT_DOMAIN) . '</strong><br>' . esc_html__('The holder of this PayPal account must resolve the issue in their PayPal account. Then open the account list and use "Re-check now", or "Mark as resolved" once PayPal has confirmed the account.', self::TEXT_DOMAIN) . '</p>';
            $message .= '<p><a href="' . esc_url(self::account_list_url()) . '">' . esc_html__('Open the account list', self::TEXT_DOMAIN) . '</a></p>';
            $mailer->send(get_option('admin_email'), $subject, $mailer->wrap_message($subject, $message));
        } catch (Exception $ex) {
            $this->log('Multi-account: could not send the flagged account email: ' . $ex->getMessage(), 'error');
        }
    }

    /**
     * Status column text for a flagged account, or '' when it is not flagged.
     *
     * @param int $account_id
     * @return string HTML.
     */
    public static function status_column_html($account_id) {
        $issue = self::get_issue($account_id);
        if (empty($issue)) {
            return '';
        }
        $date_format = get_option('date_format') . ' ' . get_option('time_format');
        $html = '<strong style="color:#b32d2e;">' . esc_html__('Restricted by PayPal', self::TEXT_DOMAIN) . '</strong>';
        $html .= '<p class="description">' . esc_html($issue['issue']) . (!empty($issue['description']) ? ': ' . esc_html($issue['description']) : '') . '</p>';
        /* translators: 1: date first flagged, 2: number of failed orders. */
        $html .= '<p class="description">' . esc_html(sprintf(_n('Since %1$s, %2$d failed order', 'Since %1$s, %2$d failed orders', (int) $issue['count'], self::TEXT_DOMAIN), wp_date($date_format, (int) $issue['time']), (int) $issue['count'])) . '</p>';
        return $html;
    }

    /**
     * Row actions for a flagged account.
     *
     * @param int $account_id
     * @return array
     */
    public static function row_actions($account_id) {
        if (!self::is_flagged($account_id) || !current_user_can('manage_woocommerce')) {
            return array();
        }
        $actions = array();
        foreach (array(
            self::ACTION_RECHECK => __('Re-check now', self::TEXT_DOMAIN),
            self::ACTION_RESOLVE => __('Mark as resolved', self::TEXT_DOMAIN),
        ) as $action => $label) {
            $url = wp_nonce_url(add_query_arg(array('action' => $action, 'ID' => (int) $account_id), admin_url('admin-post.php')), $action . '_' . (int) $account_id);
            $actions[$action] = sprintf('<a href="%s">%s</a>', esc_url($url), esc_html($label));
        }
        return $actions;
    }

    /**
     * admin-post handler: ask PayPal for the account's status and clear the
     * flag when it can receive payments again.
     */
    public function handle_recheck() {
        $account_id = $this->verify_row_action(self::ACTION_RECHECK);
        $merchant_id = $this->get_account_merchant_id($account_id);
        if (empty($merchant_id)) {
            $this->finish_row_action('error', __('This account has no PayPal merchant ID to check. Once PayPal has confirmed the account, use "Mark as resolved".', self::TEXT_DOMAIN));
        }
        $onboarding = $this->get_seller_onboarding();
        if (!$onboarding) {
            $this->finish_row_action('error', __('PayPal for WooCommerce is not available, so the account could not be checked.', self::TEXT_DOMAIN));
        }
        $status = $onboarding->angelleye_track_seller_onboarding_status($merchant_id);
        if (!is_array($status) || empty($status['merchant_id'])) {
            $this->log(sprintf('Multi-account: re-check of account #%1$d (%2$s) returned no status from PayPal; flag kept.', $account_id, $merchant_id), 'warning');
            $this->finish_row_action('error', __('PayPal did not return a status for this account. The account is still flagged. Try again later, or use "Mark as resolved" once PayPal has confirmed the account.', self::TEXT_DOMAIN));
        }
        $payments_receivable = !empty($status['payments_receivable']);
        $email_confirmed = !empty($status['primary_email_confirmed']);
        if ($payments_receivable && $email_confirmed) {
            $this->clear($account_id, 're-check (PayPal reports the account can receive payments)');
            $this->finish_row_action('success', sprintf(__('PayPal reports that "%s" can receive payments again. The account is back in payment routing.', self::TEXT_DOMAIN), self::account_name($account_id)));
        }
        $this->log(sprintf('Multi-account: re-check of account #%1$d (%2$s): payments_receivable=%3$s, primary_email_confirmed=%4$s; flag kept.', $account_id, $merchant_id, $payments_receivable ? 'yes' : 'no', $email_confirmed ? 'yes' : 'no'), 'warning');
        $this->finish_row_action('error', sprintf(
                /* translators: 1: account name, 2: yes/no, 3: yes/no. */
                __('"%1$s" still cannot receive payments (payments receivable: %2$s, primary email confirmed: %3$s). The account stays flagged.', self::TEXT_DOMAIN),
                self::account_name($account_id),
                $payments_receivable ? __('yes', self::TEXT_DOMAIN) : __('no', self::TEXT_DOMAIN),
                $email_confirmed ? __('yes', self::TEXT_DOMAIN) : __('no', self::TEXT_DOMAIN)
        ));
    }

    /**
     * admin-post handler: clear the flag manually.
     */
    public function handle_resolve() {
        $account_id = $this->verify_row_action(self::ACTION_RESOLVE);
        $this->clear($account_id, 'Mark as resolved');
        $this->finish_row_action('success', sprintf(__('"%s" is marked as resolved and is back in payment routing.', self::TEXT_DOMAIN), self::account_name($account_id)));
    }

    /**
     * admin-post handler: hide the admin notice for the current set of flagged accounts.
     */
    public function handle_dismiss_notice() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', self::TEXT_DOMAIN), 403);
        }
        check_admin_referer(self::ACTION_DISMISS);
        update_user_meta(get_current_user_id(), self::NOTICE_DISMISSED_META, $this->flagged_signature($this->get_flagged_account_ids()));
        wp_safe_redirect(wp_get_referer() ? wp_get_referer() : admin_url());
        exit;
    }

    /**
     * Admin notices: the result of a row action, and a warning while any
     * account is flagged.
     */
    public function admin_notices() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $result_key = self::RESULT_TRANSIENT . get_current_user_id();
        $result = get_transient($result_key);
        if (is_array($result) && !empty($result['message'])) {
            delete_transient($result_key);
            printf('<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', 'success' === $result['type'] ? 'success' : 'error', esc_html($result['message']));
        }
        if (!$this->is_notice_screen()) {
            return;
        }
        $flagged = $this->get_flagged_account_ids();
        if (empty($flagged)) {
            return;
        }
        if (get_user_meta(get_current_user_id(), self::NOTICE_DISMISSED_META, true) === $this->flagged_signature($flagged)) {
            return;
        }
        $names = array();
        foreach ($flagged as $account_id) {
            $issue = self::get_issue($account_id);
            $names[] = sprintf('%s (%s)', self::account_name($account_id), isset($issue['issue']) ? $issue['issue'] : '');
        }
        $dismiss_url = wp_nonce_url(add_query_arg('action', self::ACTION_DISMISS, admin_url('admin-post.php')), self::ACTION_DISMISS);
        printf(
                '<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p>%3$s</p><p><a href="%4$s" class="button button-primary">%5$s</a> <a href="%6$s" class="button">%7$s</a></p></div>',
                esc_html__('PayPal Multi-Account Management:', self::TEXT_DOMAIN),
                esc_html(_n('PayPal reports that this account cannot receive payments, so it is left out of payment routing:', 'PayPal reports that these accounts cannot receive payments, so they are left out of payment routing:', count($flagged), self::TEXT_DOMAIN)),
                esc_html(implode(', ', $names)),
                esc_url(self::account_list_url()),
                esc_html__('View accounts', self::TEXT_DOMAIN),
                esc_url($dismiss_url),
                esc_html__('Dismiss', self::TEXT_DOMAIN)
        );
    }

    /**
     * IDs of all flagged accounts that are not trashed.
     *
     * @return int[]
     */
    protected function get_flagged_account_ids() {
        return array_map('intval', get_posts(array(
            'post_type' => 'microprocessing',
            'post_status' => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'orderby' => 'ID',
            'order' => 'ASC',
            'meta_query' => array(
                array('key' => self::META_KEY, 'compare' => 'EXISTS'),
            ),
        )));
    }

    /**
     * Changes whenever an account is flagged anew, so a dismissed notice comes
     * back for a newly flagged account.
     */
    protected function flagged_signature($account_ids) {
        $parts = array();
        foreach ($account_ids as $account_id) {
            $issue = self::get_issue($account_id);
            $parts[] = $account_id . ':' . (isset($issue['time']) ? $issue['time'] : '');
        }
        return md5(implode('|', $parts));
    }

    protected function is_notice_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return false;
        }
        $screen_ids = function_exists('wc_get_screen_ids') ? wc_get_screen_ids() : array();
        $screen_ids[] = 'dashboard';
        $screen_ids[] = 'plugins';
        return in_array($screen->id, $screen_ids, true);
    }

    /**
     * Capability and nonce check shared by the row actions.
     *
     * @return int The account ID.
     */
    protected function verify_row_action($action) {
        $account_id = isset($_GET['ID']) ? absint(wp_unslash($_GET['ID'])) : 0;
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', self::TEXT_DOMAIN), 403);
        }
        check_admin_referer($action . '_' . $account_id);
        if (!$account_id || 'microprocessing' !== get_post_type($account_id)) {
            wp_die(esc_html__('Account not found.', self::TEXT_DOMAIN), 404);
        }
        return $account_id;
    }

    protected function finish_row_action($type, $message) {
        set_transient(self::RESULT_TRANSIENT . get_current_user_id(), array('type' => $type, 'message' => $message), MINUTE_IN_SECONDS * 5);
        wp_safe_redirect(self::account_list_url());
        exit;
    }

    /**
     * The account's PayPal merchant ID for its own mode (sandbox or live).
     */
    protected function get_account_merchant_id($account_id) {
        $is_sandbox = 'on' === get_post_meta($account_id, 'woocommerce_angelleye_ppcp_testmode', true);
        return (string) get_post_meta($account_id, $is_sandbox ? 'woocommerce_angelleye_ppcp_sandbox_merchant_id' : 'woocommerce_angelleye_ppcp_merchant_id', true);
    }

    /**
     * PFW's seller onboarding helper, which reads a merchant's status with the
     * platform's partner credentials (so it also works on sites connected
     * through PayPal onboarding).
     */
    protected function get_seller_onboarding() {
        if (!class_exists('AngellEYE_PayPal_PPCP_Seller_Onboarding') && function_exists('angelleye_pfw_bootstrap_ppcp_runtime')) {
            angelleye_pfw_bootstrap_ppcp_runtime();
        }
        if (!class_exists('AngellEYE_PayPal_PPCP_Seller_Onboarding') && defined('PAYPAL_FOR_WOOCOMMERCE_PLUGIN_DIR') && file_exists(PAYPAL_FOR_WOOCOMMERCE_PLUGIN_DIR . '/ppcp-gateway/class-angelleye-paypal-ppcp-seller-onboarding.php')) {
            include_once PAYPAL_FOR_WOOCOMMERCE_PLUGIN_DIR . '/ppcp-gateway/class-angelleye-paypal-ppcp-seller-onboarding.php';
        }
        if (!class_exists('AngellEYE_PayPal_PPCP_Seller_Onboarding') || !method_exists('AngellEYE_PayPal_PPCP_Seller_Onboarding', 'instance')) {
            return null;
        }
        $onboarding = AngellEYE_PayPal_PPCP_Seller_Onboarding::instance();
        return method_exists($onboarding, 'angelleye_track_seller_onboarding_status') ? $onboarding : null;
    }

    /**
     * The account name as the account list shows it, falling back to the
     * PayPal email and then the account ID when no name was entered.
     *
     * @param int $account_id
     * @return string
     */
    public static function account_name($account_id) {
        $name = (string) get_post_meta($account_id, 'woocommerce_angelleye_ppcp_account_name', true);
        if ('' === $name) {
            $is_sandbox = 'on' === get_post_meta($account_id, 'woocommerce_angelleye_ppcp_testmode', true);
            $name = (string) get_post_meta($account_id, $is_sandbox ? 'woocommerce_angelleye_ppcp_sandbox_email_address' : 'woocommerce_angelleye_ppcp_email_address', true);
        }
        /* translators: %d: account ID. */
        return '' !== $name ? $name : sprintf(__('Account #%d', self::TEXT_DOMAIN), $account_id);
    }

    public static function account_list_url() {
        return admin_url('admin.php?page=wc-settings&tab=multi_account_management');
    }

    protected function payee_label($payee) {
        return !empty($payee['merchant_id']) ? $payee['merchant_id'] : (!empty($payee['email_address']) ? $payee['email_address'] : '');
    }

    protected function log($message, $level = 'info') {
        if (class_exists('AngellEYE_PayPal_PPCP_Log')) {
            AngellEYE_PayPal_PPCP_Log::instance()->log($message, $level);
        }
    }
}
