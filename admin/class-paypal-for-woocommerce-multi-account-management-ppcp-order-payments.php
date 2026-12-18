<?php

/**
 * "PayPal accounts paid" box on the order screen for PPCP orders.
 *
 * Shows which PayPal account received each part of the payment, what was captured,
 * refunded and is left to refund. New orders are shown from the data saved on the
 * order when it was paid and refunded. Orders paid with older versions did not save
 * the amounts, so their box is filled from PayPal's own record of the order, read
 * once and kept on the order until the next refund.
 *
 * @package    Paypal_For_Woocommerce_Multi_Account_Management
 * @subpackage Paypal_For_Woocommerce_Multi_Account_Management/admin
 * @author     Angell EYE <service@angelleye.com>
 */
class Paypal_For_Woocommerce_Multi_Account_Management_PPCP_Order_Payments {

    const SNAPSHOT_META = '_angelleye_pfwma_ppcp_paypal_payments';
    const AJAX_ACTION = 'angelleye_pfwma_ppcp_order_payments';
    const BOX_ID = 'angelleye_pfwma_ppcp_order_payments';

    private $plugin_name;
    private $version;

    public function __construct($plugin_name, $version) {
        $this->plugin_name = $plugin_name;
        $this->version = $version;
    }

    /**
     * Add the box on the order screen, HPOS and legacy, for PPCP orders.
     */
    public function add_meta_box($screen_id = '', $post_or_order = null) {
        $order = $this->get_order($post_or_order);
        if (!$order || !$this->is_ppcp_order($order)) {
            return;
        }
        $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        add_meta_box(self::BOX_ID, __('PayPal accounts paid', 'paypal-for-woocommerce-multi-account-management'), array($this, 'render_meta_box'), $screen, 'normal', 'default');
    }

    public function render_meta_box($post_or_order) {
        $order = $this->get_order($post_or_order);
        if (!$order) {
            return;
        }
        echo '<div class="angelleye-pfwma-ppcp-payments" data-order-id="' . esc_attr($order->get_id()) . '">';
        echo $this->get_box_html($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        $this->print_script();
    }

    /**
     * Read the order from PayPal and redraw the box.
     */
    public function ajax_check_with_paypal() {
        check_ajax_referer(self::AJAX_ACTION, 'security');
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order = $order_id ? wc_get_order($order_id) : false;
        if (!$order || !current_user_can('edit_shop_orders') || !$this->is_ppcp_order($order)) {
            wp_send_json_error(array('message' => __('You cannot view this order.', 'paypal-for-woocommerce-multi-account-management')));
        }
        $error = $this->refresh_from_paypal($order);
        wp_send_json_success(array('html' => $this->get_box_html(wc_get_order($order_id), $error)));
    }

    /**
     * A refund changes the amounts: the next view reads them again.
     */
    public function clear_snapshot($order_id) {
        $order = wc_get_order($order_id);
        if ($order && $order->get_meta(self::SNAPSHOT_META, true)) {
            $order->delete_meta_data(self::SNAPSHOT_META);
            $order->save_meta_data();
        }
    }

    public function get_box_html($order, $error = '') {
        $snapshot = $order->get_meta(self::SNAPSHOT_META, true);
        $from_paypal = is_array($snapshot) && !empty($snapshot['accounts']);
        $accounts = $from_paypal ? $this->get_accounts_from_snapshot($order, $snapshot) : $this->get_accounts_from_order($order);
        $is_complete = $this->is_complete($accounts);
        $has_breakdown = $this->has_breakdown($accounts);
        $can_check = $this->can_check_with_paypal($order);
        $currency = array('currency' => $order->get_currency());
        ob_start();
        if ('' !== $error) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
        }
        if (empty($accounts)) {
            echo '<p>' . esc_html__('No PayPal payment was captured for this order yet.', 'paypal-for-woocommerce-multi-account-management') . '</p>';
        } else {
            if (1 === count($accounts) && 'main' === $accounts[0]['type']) {
                echo '<p>' . esc_html__('Paid entirely to the main account.', 'paypal-for-woocommerce-multi-account-management') . '</p>';
            }
            $columns = $this->get_amount_columns($accounts);
            echo '<table class="widefat striped angelleye-pfwma-ppcp-payments-table"><thead><tr>';
            echo '<th class="account">' . esc_html__('PayPal account', 'paypal-for-woocommerce-multi-account-management') . '</th>';
            echo '<th class="paid-for">' . esc_html__('Paid for', 'paypal-for-woocommerce-multi-account-management') . '</th>';
            foreach ($columns as $column) {
                echo '<th class="amount">' . esc_html($column['label']) . '</th>';
            }
            echo '<th class="amount captured">' . esc_html__('Captured', 'paypal-for-woocommerce-multi-account-management') . '</th>';
            echo '<th class="amount">' . esc_html__('Refunded', 'paypal-for-woocommerce-multi-account-management') . '</th>';
            echo '<th class="amount">' . esc_html__('Left to refund', 'paypal-for-woocommerce-multi-account-management') . '</th>';
            echo '</tr></thead><tbody>';
            $totals = array();
            foreach ($accounts as $account) {
                $left = (null === $account['captured'] || null === $account['refunded']) ? null : max(0, round($account['captured'] - $account['refunded'], wc_get_price_decimals()));
                $values = array();
                foreach ($columns as $key => $column) {
                    $values[$key] = $this->get_column_value($account, $column);
                }
                $values['captured'] = $account['captured'];
                $values['refunded'] = $account['refunded'];
                $values['left'] = $left;
                echo '<tr><td class="account">' . $this->get_account_label_html($account) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo '<td class="paid-for">' . $this->get_lines_html($account, $currency) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                foreach ($values as $key => $value) {
                    $is_minus = isset($columns[$key]) && !empty($columns[$key]['minus']);
                    echo '<td class="amount' . ('captured' === $key ? ' captured' : '') . '">' . $this->format_amount($value, $currency, $is_minus) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                    $totals[$key] = (null === $value || (array_key_exists($key, $totals) && null === $totals[$key])) ? null : (isset($totals[$key]) ? $totals[$key] : 0) + $value;
                }
                echo '</tr>';
            }
            echo '</tbody>';
            if (count($accounts) > 1) {
                echo '<tfoot><tr><th class="account" colspan="2">' . esc_html__('Total', 'paypal-for-woocommerce-multi-account-management') . '</th>';
                foreach ($totals as $key => $total) {
                    $is_minus = isset($columns[$key]) && !empty($columns[$key]['minus']);
                    echo '<th class="amount' . ('captured' === $key ? ' captured' : '') . '">' . $this->format_amount(null === $total ? null : round($total, wc_get_price_decimals()), $currency, $is_minus) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                }
                echo '</tr></tfoot>';
            }
            echo '</table>';
        }
        echo '<p class="angelleye-pfwma-ppcp-payments-footer">';
        if ($from_paypal) {
            /* translators: %s: date and time */
            echo '<span class="description">' . esc_html(sprintf(__('From PayPal, checked %s.', 'paypal-for-woocommerce-multi-account-management'), wc_format_datetime(new WC_DateTime('@' . (int) $snapshot['checked']), get_option('date_format') . ' ' . get_option('time_format')))) . '</span> ';
        } elseif (!$is_complete) {
            echo '<span class="description">' . esc_html__('This order was paid with an older version, which did not save every amount.', 'paypal-for-woocommerce-multi-account-management') . '</span> ';
        }
        if ($can_check) {
            echo '<button type="button" class="button angelleye-pfwma-ppcp-payments-check"' . ((!$from_paypal && (!$is_complete || !$has_breakdown) && '' === $error) ? ' data-auto="1"' : '') . '>' . esc_html__('Check with PayPal', 'paypal-for-woocommerce-multi-account-management') . '</button>';
        }
        echo '</p>';
        return ob_get_clean();
    }

    /**
     * The accounts as saved on the order when it was paid and refunded.
     */
    public function get_accounts_from_order($order) {
        $accounts = array();
        $map = $order->get_meta('_angelleye_multi_account_ppcp_parallel_data_map', true);
        $has_map = false;
        if (is_array($map)) {
            foreach ($map as $key => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entries = ('always' === $key) ? $entry : array($entry);
                foreach ($entries as $account) {
                    if (!is_array($account) || empty($account['transaction_id'])) {
                        continue;
                    }
                    $has_map = true;
                    $capture_id = $account['transaction_id'];
                    if (!isset($accounts[$capture_id])) {
                        $accounts[$capture_id] = $this->new_account(
                            isset($account['merchant_id']) ? $account['merchant_id'] : '',
                            isset($account['multi_account_id']) ? $account['multi_account_id'] : '',
                            $capture_id,
                            isset($account['capture_amount']) ? (float) $account['capture_amount'] : null,
                            // 4.1.3 and later add up every refund; older versions kept only the last one.
                            isset($account['capture_amount']) ? (isset($account['gross_amount']) ? (float) $account['gross_amount'] : 0.0) : null,
                            $order
                        );
                        $accounts[$capture_id]['status'] = isset($account['capture_status']) ? $account['capture_status'] : '';
                        $accounts[$capture_id]['breakdown'] = isset($account['breakdown']) && is_array($account['breakdown']) ? $account['breakdown'] : array();
                        $accounts[$capture_id]['paypal_items'] = isset($account['paypal_items']) && is_array($account['paypal_items']) ? $account['paypal_items'] : array();
                    } elseif (isset($account['gross_amount']) && null !== $accounts[$capture_id]['refunded']) {
                        $accounts[$capture_id]['refunded'] = max($accounts[$capture_id]['refunded'], (float) $account['gross_amount']);
                    }
                    if ('always' === $key) {
                        $accounts[$capture_id]['is_commission'] = true;
                    }
                }
            }
        }
        if ($has_map) {
            $this->add_lines($order, $map, $accounts);
            return $this->sort_accounts(array_values($accounts));
        }
        if (!$order->get_transaction_id()) {
            return array();
        }
        // One capture for the whole order: the load balancer's account or the main account.
        $merchant_id = '';
        $multi_account_id = '';
        $load_balancer = $order->get_meta('_angelleye_payment_load_balancer_account', true);
        if (is_array($load_balancer) && !empty($load_balancer['merchant_id']) && 'default' !== $load_balancer['merchant_id']) {
            $merchant_id = $load_balancer['merchant_id'];
            $multi_account_id = isset($load_balancer['multi_account_id']) ? $load_balancer['multi_account_id'] : '';
        }
        $account = $this->new_account($merchant_id, $multi_account_id, $order->get_transaction_id(), (float) $order->get_total(), (float) $order->get_total_refunded(), $order);
        if ('' !== $merchant_id && 'main' !== $account['type']) {
            $account['is_load_balancer'] = true;
        }
        $account['lines'][] = array('label' => __('Whole order', 'paypal-for-woocommerce-multi-account-management'), 'amount' => (float) $order->get_total());
        $account['breakdown'] = $this->get_order_breakdown($order);
        return array($account);
    }

    /**
     * The accounts as PayPal reports them.
     */
    public function get_accounts_from_snapshot($order, $snapshot) {
        $accounts = array();
        $map = $order->get_meta('_angelleye_multi_account_ppcp_parallel_data_map', true);
        $map_ids = array();
        if (is_array($map)) {
            foreach ($map as $key => $entry) {
                $entries = ('always' === $key && is_array($entry)) ? $entry : array($entry);
                foreach ($entries as $account) {
                    if (is_array($account) && !empty($account['merchant_id']) && !empty($account['multi_account_id'])) {
                        $map_ids[$account['merchant_id']] = $account['multi_account_id'];
                    }
                }
            }
        }
        $load_balancer = $order->get_meta('_angelleye_payment_load_balancer_account', true);
        foreach ($snapshot['accounts'] as $unit) {
            $merchant_id = !empty($unit['merchant_id']) ? $unit['merchant_id'] : (isset($unit['email']) ? $unit['email'] : '');
            $multi_account_id = isset($map_ids[$merchant_id]) ? $map_ids[$merchant_id] : '';
            if ('' === $multi_account_id && is_array($load_balancer) && isset($load_balancer['merchant_id']) && $load_balancer['merchant_id'] === $merchant_id && !empty($load_balancer['multi_account_id'])) {
                $multi_account_id = $load_balancer['multi_account_id'];
            }
            $account = $this->new_account($merchant_id, $multi_account_id, $unit['capture_id'], $unit['captured'], $unit['refunded'], $order);
            $account['status'] = isset($unit['status']) ? $unit['status'] : '';
            $account['breakdown'] = isset($unit['breakdown']) ? $unit['breakdown'] : array();
            $account['paypal_items'] = isset($unit['items']) && is_array($unit['items']) ? $unit['items'] : array();
            if (1 === count($snapshot['accounts']) && is_array($load_balancer) && 'main' !== $account['type']) {
                $account['is_load_balancer'] = true;
            }
            $accounts[$unit['capture_id']] = $account;
        }
        if (is_array($map)) {
            $this->add_lines($order, $map, $accounts);
        }
        foreach ($accounts as $capture_id => $account) {
            if (empty($accounts[$capture_id]['lines']) && 1 === count($accounts)) {
                $accounts[$capture_id]['lines'][] = array('label' => __('Whole order', 'paypal-for-woocommerce-multi-account-management'), 'amount' => (float) $order->get_total());
            }
        }
        return $this->sort_accounts(array_values($accounts));
    }

    /**
     * Read the order from PayPal and keep its captures and refunds on the order.
     *
     * @return string An error message, or '' when it worked.
     */
    public function refresh_from_paypal($order) {
        if (!$this->can_check_with_paypal($order)) {
            return __('This order cannot be checked with PayPal from this site.', 'paypal-for-woocommerce-multi-account-management');
        }
        $payment = AngellEYE_PayPal_PPCP_Payment::instance();
        $args = array(
            'method' => 'GET',
            'timeout' => 60,
            'headers' => array('Content-Type' => 'application/json', 'Authorization' => '', 'prefer' => 'return=representation', 'PayPal-Request-Id' => $payment->generate_request_id(), 'Paypal-Auth-Assertion' => $payment->angelleye_ppcp_paypalauthassertion()),
        );
        $response = $payment->api_request->request($payment->paypal_order_api . rawurlencode($order->get_meta('_paypal_order_id', true)), $args, 'get_order');
        $response = json_decode(wp_json_encode($response), true);
        if (empty($response['purchase_units']) || !is_array($response['purchase_units'])) {
            $message = !empty($response['message']) ? $response['message'] : (!empty($response['details'][0]['description']) ? $response['details'][0]['description'] : '');
            /* translators: %s: PayPal error message */
            return '' !== $message ? sprintf(__('PayPal did not return the order: %s', 'paypal-for-woocommerce-multi-account-management'), $message) : __('PayPal did not return the order.', 'paypal-for-woocommerce-multi-account-management');
        }
        $accounts = array();
        foreach ($response['purchase_units'] as $unit) {
            $captures = isset($unit['payments']['captures']) && is_array($unit['payments']['captures']) ? $unit['payments']['captures'] : array();
            $refunds = isset($unit['payments']['refunds']) && is_array($unit['payments']['refunds']) ? $unit['payments']['refunds'] : array();
            $details = self::get_unit_details($unit);
            foreach ($captures as $capture) {
                if (empty($capture['id'])) {
                    continue;
                }
                $refunded = 0;
                foreach ($refunds as $refund) {
                    if (isset($refund['status']) && in_array($refund['status'], array('CANCELLED', 'FAILED'), true)) {
                        continue;
                    }
                    if (count($captures) > 1 && !$this->is_refund_of_capture($refund, $capture['id'])) {
                        continue;
                    }
                    $refunded += isset($refund['amount']['value']) ? (float) $refund['amount']['value'] : 0;
                }
                $accounts[] = array(
                    'merchant_id' => isset($unit['payee']['merchant_id']) ? $unit['payee']['merchant_id'] : '',
                    'email' => isset($unit['payee']['email_address']) ? $unit['payee']['email_address'] : '',
                    'capture_id' => $capture['id'],
                    'captured' => isset($capture['amount']['value']) ? (float) $capture['amount']['value'] : null,
                    'refunded' => round($refunded, wc_get_price_decimals()),
                    'status' => isset($capture['status']) ? $capture['status'] : '',
                    // One capture per account: its breakdown is the account's.
                    'breakdown' => 1 === count($captures) ? $details['breakdown'] : array(),
                    'items' => $details['items'],
                );
            }
        }
        if (empty($accounts)) {
            return __('PayPal has no captured payment for this order.', 'paypal-for-woocommerce-multi-account-management');
        }
        $order->update_meta_data(self::SNAPSHOT_META, array('checked' => time(), 'accounts' => $accounts));
        $order->save_meta_data();
        return '';
    }

    /**
     * What one account was paid for, as PayPal reports it: the amount breakdown and the items.
     */
    public static function get_unit_details($unit) {
        $details = array('breakdown' => array(), 'items' => array());
        if (!empty($unit['amount']['breakdown']) && is_array($unit['amount']['breakdown'])) {
            foreach ($unit['amount']['breakdown'] as $key => $money) {
                if (isset($money['value'])) {
                    $details['breakdown'][$key] = (float) $money['value'];
                }
            }
        }
        if (!empty($unit['items']) && is_array($unit['items'])) {
            foreach ($unit['items'] as $item) {
                if (empty($item['name'])) {
                    continue;
                }
                $quantity = !empty($item['quantity']) ? max(1, (int) $item['quantity']) : 1;
                $details['items'][] = array(
                    'name' => $item['name'],
                    'description' => isset($item['description']) ? $item['description'] : '',
                    'quantity' => $quantity,
                    'amount' => isset($item['unit_amount']['value']) ? round((float) $item['unit_amount']['value'] * $quantity, 2) : null,
                );
            }
        }
        return $details;
    }

    private function is_refund_of_capture($refund, $capture_id) {
        if (empty($refund['links']) || !is_array($refund['links'])) {
            return false;
        }
        foreach ($refund['links'] as $link) {
            if (isset($link['rel'], $link['href']) && 'up' === $link['rel'] && false !== strpos($link['href'], '/captures/' . $capture_id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The products and commission each account was paid for, from the order's map.
     */
    private function add_lines($order, $map, &$accounts) {
        $main_capture = '';
        foreach ($accounts as $capture_id => $account) {
            if ('main' === $account['type']) {
                $main_capture = $capture_id;
                break;
            }
        }
        $by_merchant = array();
        foreach ($accounts as $capture_id => $account) {
            if ('' !== $account['merchant_id']) {
                $by_merchant[$account['merchant_id']] = $capture_id;
            }
        }
        $mapped_items = array();
        foreach ($map as $key => $entry) {
            if ('always' === $key || 'primary' === $key || !is_array($entry)) {
                continue;
            }
            $item = !empty($entry['order_item_id']) ? $order->get_item((int) $entry['order_item_id']) : null;
            if (!$item) {
                foreach ($order->get_items() as $order_item) {
                    if ((int) $order_item->get_product_id() === (int) $key || (int) $order_item->get_variation_id() === (int) $key) {
                        $item = $order_item;
                        break;
                    }
                }
            }
            if (!$item) {
                continue;
            }
            $capture_id = '';
            if (!empty($entry['transaction_id']) && isset($accounts[$entry['transaction_id']])) {
                $capture_id = $entry['transaction_id'];
            } elseif (!empty($entry['merchant_id']) && isset($by_merchant[$entry['merchant_id']])) {
                $capture_id = $by_merchant[$entry['merchant_id']];
            } elseif (isset($entry['multi_account_id']) && 'default' === $entry['multi_account_id']) {
                $capture_id = $main_capture;
            }
            if ('' === $capture_id) {
                continue;
            }
            $mapped_items[$item->get_id()] = true;
            $accounts[$capture_id]['lines'][] = array('label' => $item->get_name() . ($item->get_quantity() > 1 ? ' × ' . $item->get_quantity() : ''), 'amount' => (float) $item->get_total() + (float) $item->get_total_tax());
        }
        if ('' !== $main_capture) {
            // The site owner's own products that are not in the map.
            foreach ($order->get_items() as $item_id => $item) {
                // A vendor item with nothing to pay (a zero share) was left out of the payment.
                if (!isset($mapped_items[$item_id]) && ((float) $item->get_total() + (float) $item->get_total_tax()) > 0) {
                    $accounts[$main_capture]['lines'][] = array('label' => $item->get_name() . ($item->get_quantity() > 1 ? ' × ' . $item->get_quantity() : ''), 'amount' => (float) $item->get_total() + (float) $item->get_total_tax());
                }
            }
            $has_commission = false;
            foreach ($map as $key => $entry) {
                if (is_array($entry) && !empty($entry['is_commission_enable'])) {
                    $has_commission = true;
                    break;
                }
            }
            if ($has_commission) {
                $accounts[$main_capture]['lines'][] = array('label' => __('Site owner commission', 'paypal-for-woocommerce-multi-account-management'), 'amount' => null);
            }
        }
        foreach ($accounts as $capture_id => $account) {
            if (!empty($account['is_commission']) && empty($account['lines'])) {
                $accounts[$capture_id]['lines'][] = array('label' => __('Commission', 'paypal-for-woocommerce-multi-account-management'), 'amount' => null);
            }
        }
    }

    private function new_account($merchant_id, $multi_account_id, $capture_id, $captured, $refunded, $order) {
        $main_merchant_id = $this->get_main_merchant_id($order);
        $is_main = ('default' === $multi_account_id && ('' === $merchant_id || 'default' === $merchant_id)) || ('' !== $merchant_id && $merchant_id === $main_merchant_id) || ('' === $merchant_id && '' === $multi_account_id);
        $account = array(
            'type' => $is_main ? 'main' : 'account',
            'merchant_id' => ('default' === $merchant_id || ('' === $merchant_id && $is_main)) ? $main_merchant_id : $merchant_id,
            'account_id' => 0,
            'name' => '',
            'email' => '',
            'capture_id' => $capture_id,
            'captured' => $captured,
            'refunded' => $refunded,
            'status' => '',
            'lines' => array(),
            'breakdown' => array(),
            'paypal_items' => array(),
        );
        if (!$is_main) {
            $post_id = (is_numeric($multi_account_id) && (int) $multi_account_id > 0) ? (int) $multi_account_id : $this->find_account_by_merchant_id($account['merchant_id'], $order);
            if ($post_id && get_post($post_id)) {
                $is_sandbox = $this->is_sandbox_order($order);
                $account['account_id'] = $post_id;
                $account['name'] = (string) get_post_meta($post_id, 'woocommerce_angelleye_ppcp_account_name', true);
                $account['email'] = (string) get_post_meta($post_id, $is_sandbox ? 'woocommerce_angelleye_ppcp_sandbox_email_address' : 'woocommerce_angelleye_ppcp_email_address', true);
            }
            if ('' === $account['email'] && is_email($account['merchant_id'])) {
                $account['email'] = $account['merchant_id'];
            }
        }
        return $account;
    }

    private function find_account_by_merchant_id($merchant_id, $order) {
        if ('' === $merchant_id) {
            return 0;
        }
        $is_sandbox = $this->is_sandbox_order($order);
        $meta_keys = is_email($merchant_id)
            ? array($is_sandbox ? 'woocommerce_angelleye_ppcp_sandbox_email_address' : 'woocommerce_angelleye_ppcp_email_address')
            : array($is_sandbox ? 'woocommerce_angelleye_ppcp_sandbox_merchant_id' : 'woocommerce_angelleye_ppcp_merchant_id');
        $posts = get_posts(array(
            'post_type' => 'microprocessing',
            'post_status' => array('publish', 'draft', 'pending', 'private', 'trash'),
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_query' => array(array('key' => $meta_keys[0], 'value' => $merchant_id)),
        ));
        return !empty($posts) ? (int) $posts[0] : 0;
    }

    private function get_main_merchant_id($order) {
        $settings = $this->get_ppcp_settings();
        $key = $this->is_sandbox_order($order) ? 'sandbox_merchant_id' : 'live_merchant_id';
        return is_array($settings) && !empty($settings[$key]) ? $settings[$key] : '';
    }

    private function is_sandbox_order($order) {
        $environment = $order->get_meta('_enviorment', true);
        if (in_array($environment, array('sandbox', 'live'), true)) {
            return 'sandbox' === $environment;
        }
        return $this->is_site_sandbox();
    }

    private function get_ppcp_settings() {
        $settings = function_exists('angelleye_pfw_get_ppcp_settings') ? angelleye_pfw_get_ppcp_settings() : get_option('woocommerce_angelleye_ppcp_settings', array());
        return is_array($settings) ? $settings : array();
    }

    private function is_site_sandbox() {
        $settings = $this->get_ppcp_settings();
        return is_array($settings) && isset($settings['testmode']) && 'yes' === $settings['testmode'];
    }

    private function can_check_with_paypal($order) {
        return class_exists('AngellEYE_PayPal_PPCP_Payment')
            && '' !== (string) $order->get_meta('_paypal_order_id', true)
            // PayPal for WooCommerce reads from the environment the site is set to.
            && $this->is_sandbox_order($order) === $this->is_site_sandbox();
    }

    /**
     * The breakdown of an order paid to one account: the WooCommerce totals.
     */
    private function get_order_breakdown($order) {
        $items = 0;
        foreach ($order->get_items() as $item) {
            $items += (float) $item->get_subtotal();
        }
        foreach ($order->get_fees() as $fee) {
            $items += (float) $fee->get_total();
        }
        return array(
            'item_total' => round($items, wc_get_price_decimals()),
            'discount' => (float) $order->get_discount_total(),
            'shipping' => (float) $order->get_shipping_total(),
            'tax_total' => (float) $order->get_total_tax(),
        );
    }

    private function has_breakdown($accounts) {
        foreach ($accounts as $account) {
            if (empty($account['breakdown'])) {
                return false;
            }
        }
        return !empty($accounts);
    }

    /**
     * The breakdown columns: items, discount, shipping and tax, plus handling and
     * insurance when an account has them.
     */
    private function get_amount_columns($accounts) {
        $columns = array(
            'item_total' => array('label' => __('Items', 'paypal-for-woocommerce-multi-account-management'), 'keys' => array('item_total'), 'minus' => false),
            'discount' => array('label' => __('Discount', 'paypal-for-woocommerce-multi-account-management'), 'keys' => array('discount'), 'minus' => true),
            'shipping' => array('label' => __('Shipping', 'paypal-for-woocommerce-multi-account-management'), 'keys' => array('shipping'), 'subtract' => array('shipping_discount'), 'minus' => false),
            'tax_total' => array('label' => __('Tax', 'paypal-for-woocommerce-multi-account-management'), 'keys' => array('tax_total'), 'minus' => false),
        );
        foreach ($accounts as $account) {
            if (!empty($account['breakdown']['handling']) || !empty($account['breakdown']['insurance'])) {
                $columns['other'] = array('label' => __('Handling', 'paypal-for-woocommerce-multi-account-management'), 'keys' => array('handling', 'insurance'), 'minus' => false);
                break;
            }
        }
        return $columns;
    }

    /**
     * One breakdown figure of an account: null when PayPal's breakdown is not known.
     */
    private function get_column_value($account, $column) {
        if (empty($account['breakdown'])) {
            return null;
        }
        $value = 0;
        foreach ($column['keys'] as $key) {
            $value += isset($account['breakdown'][$key]) ? (float) $account['breakdown'][$key] : 0;
        }
        if (!empty($column['subtract'])) {
            foreach ($column['subtract'] as $key) {
                $value -= isset($account['breakdown'][$key]) ? (float) $account['breakdown'][$key] : 0;
            }
        }
        return round($value, wc_get_price_decimals());
    }

    private function is_complete($accounts) {
        foreach ($accounts as $account) {
            if (null === $account['captured'] || null === $account['refunded']) {
                return false;
            }
        }
        return !empty($accounts);
    }

    private function sort_accounts($accounts) {
        usort($accounts, function ($a, $b) {
            return ('main' === $a['type'] ? 1 : 0) - ('main' === $b['type'] ? 1 : 0);
        });
        return $accounts;
    }

    private function get_account_label_html($account) {
        if ('main' === $account['type']) {
            $html = '<strong>' . esc_html__('Main account', 'paypal-for-woocommerce-multi-account-management') . '</strong>';
        } else {
            $name = '' !== $account['name'] ? $account['name'] : ('' !== $account['email'] ? $account['email'] : __('Other PayPal account', 'paypal-for-woocommerce-multi-account-management'));
            if ($account['account_id']) {
                $url = add_query_arg(array('page' => 'wc-settings', 'tab' => 'multi_account_management', 'section' => 'add_edit_account', 'action' => 'edit', 'ID' => $account['account_id']), admin_url('admin.php'));
                $html = '<strong><a href="' . esc_url($url) . '">' . esc_html($name) . '</a></strong>';
            } else {
                $html = '<strong>' . esc_html($name) . '</strong>';
            }
            if ('' !== $account['email'] && $account['email'] !== $name) {
                $html .= '<br>' . esc_html($account['email']);
            }
            if (!empty($account['is_load_balancer'])) {
                $html .= '<br><span class="description">' . esc_html__('Chosen by the load balancer', 'paypal-for-woocommerce-multi-account-management') . '</span>';
            }
        }
        if ('' !== $account['merchant_id'] && !is_email($account['merchant_id'])) {
            /* translators: %s: PayPal merchant ID */
            $html .= '<br><span class="description">' . esc_html(sprintf(__('Merchant ID: %s', 'paypal-for-woocommerce-multi-account-management'), $account['merchant_id'])) . '</span>';
        }
        if (!empty($account['capture_id'])) {
            /* translators: %s: PayPal capture ID */
            $html .= '<br><span class="description">' . esc_html(sprintf(__('Capture: %s', 'paypal-for-woocommerce-multi-account-management'), $account['capture_id'])) . '</span>';
            if (!empty($account['status'])) {
                $html .= ' <mark class="angelleye-pfwma-status status-' . esc_attr(strtolower($account['status'])) . '">' . esc_html($this->get_status_label($account['status'])) . '</mark>';
            }
        }
        return $html;
    }

    private function get_lines_html($account, $currency) {
        if (!empty($account['paypal_items'])) {
            // What PayPal was told this account was paid for, after commission. Items with the
            // same name and no description, such as one commission line per product, are added up.
            $merged = array();
            foreach ($account['paypal_items'] as $item) {
                if (!is_array($item) || empty($item['name'])) {
                    continue;
                }
                $item += array('quantity' => 1, 'description' => '', 'amount' => null);
                $key = '' === $item['description'] ? 'name:' . $item['name'] : 'item:' . count($merged);
                if (isset($merged[$key]) && null !== $merged[$key]['amount'] && null !== $item['amount']) {
                    $merged[$key]['amount'] = round($merged[$key]['amount'] + $item['amount'], 2);
                    $merged[$key]['count']++;
                    continue;
                }
                $merged[$key] = $item + array('count' => 1);
            }
            $parts = array();
            foreach ($merged as $item) {
                if ($item['count'] > 1) {
                    $item['quantity'] = 1;
                }
                $label = $item['name'] . ($item['quantity'] > 1 ? ' × ' . $item['quantity'] : '');
                if ('' !== $item['description'] && $item['description'] !== $item['name']) {
                    $label .= ' (' . $item['description'] . ')';
                }
                $parts[] = '<li><span class="name">' . esc_html($label) . '</span>' . (null !== $item['amount'] ? '<span class="value">' . wc_price($item['amount'], $currency) . '</span>' : '') . '</li>';
            }
            return '<ul class="angelleye-pfwma-lines">' . implode('', $parts) . '</ul>';
        }
        if (empty($account['lines'])) {
            return '&ndash;';
        }
        $parts = array();
        foreach ($account['lines'] as $line) {
            $parts[] = '<li><span class="name">' . esc_html($line['label']) . '</span>' . (null !== $line['amount'] ? '<span class="value">' . wc_price($line['amount'], $currency) . '</span>' : '') . '</li>';
        }
        return '<ul class="angelleye-pfwma-lines">' . implode('', $parts) . '</ul>';
    }

    private function format_amount($amount, $currency, $is_minus = false) {
        if (null === $amount) {
            return '<span class="description" title="' . esc_attr__('Not known for this order', 'paypal-for-woocommerce-multi-account-management') . '">&ndash;</span>';
        }
        if (0.0 === round((float) $amount, 2)) {
            return '<span class="zero">' . wc_price(0, $currency) . '</span>';
        }
        return ($is_minus ? '&minus;' : '') . wc_price($amount, $currency);
    }

    private function get_status_label($status) {
        $labels = array(
            'COMPLETED' => __('Completed', 'paypal-for-woocommerce-multi-account-management'),
            'PENDING' => __('Pending', 'paypal-for-woocommerce-multi-account-management'),
            'PARTIALLY_REFUNDED' => __('Partially refunded', 'paypal-for-woocommerce-multi-account-management'),
            'REFUNDED' => __('Refunded', 'paypal-for-woocommerce-multi-account-management'),
            'DECLINED' => __('Declined', 'paypal-for-woocommerce-multi-account-management'),
            'FAILED' => __('Failed', 'paypal-for-woocommerce-multi-account-management'),
        );
        return isset($labels[$status]) ? $labels[$status] : ucwords(strtolower(str_replace('_', ' ', $status)));
    }

    private function is_ppcp_order($order) {
        return 0 === strpos((string) $order->get_payment_method(), 'angelleye_ppcp');
    }

    private function get_order($post_or_order) {
        if ($post_or_order instanceof WC_Order) {
            return $post_or_order;
        }
        if ($post_or_order instanceof WP_Post) {
            return wc_get_order($post_or_order->ID);
        }
        return false;
    }

    private function print_script() {
        ?>
        <style>
            #<?php echo esc_attr(self::BOX_ID); ?> .inside { padding: 0 12px 12px; margin-top: 0; overflow-x: auto; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table { margin-top: 12px; border-collapse: collapse; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table th,
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table td { vertical-align: top; padding: 10px 8px; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table thead th { font-weight: 600; white-space: nowrap; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table .amount { text-align: right; white-space: nowrap; width: 1%; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table .captured { font-weight: 600; border-left: 1px solid #dcdcde; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table td.account { min-width: 220px; overflow-wrap: anywhere; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table td.paid-for { min-width: 180px; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table tfoot th { font-weight: 600; border-top: 2px solid #c3c4c7; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-table .zero { color: #a7aaad; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-lines { margin: 0; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-lines li { display: flex; justify-content: space-between; gap: 16px; margin: 0 0 4px; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-lines .value { color: #646970; white-space: nowrap; }
            #<?php echo esc_attr(self::BOX_ID); ?> mark.angelleye-pfwma-status { display: inline-block; padding: 0 6px; border-radius: 3px; font-size: 11px; line-height: 18px; background: #f0f0f1; color: #50575e; }
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-completed { background: #edfaef; color: #00450c; }
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-pending { background: #fcf9e8; color: #614200; }
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-refunded,
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-partially_refunded { background: #f0f6fc; color: #043959; }
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-declined,
            #<?php echo esc_attr(self::BOX_ID); ?> mark.status-failed { background: #fcf0f1; color: #8a2424; }
            #<?php echo esc_attr(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments-footer { margin: 12px 0 0; display: flex; align-items: center; gap: 12px; }
        </style>
        <script>
            jQuery(function ($) {
                var $box = $('#<?php echo esc_js(self::BOX_ID); ?> .angelleye-pfwma-ppcp-payments');
                function check() {
                    var $button = $box.find('.angelleye-pfwma-ppcp-payments-check').prop('disabled', true).text('<?php echo esc_js(__('Checking…', 'paypal-for-woocommerce-multi-account-management')); ?>');
                    $.post(ajaxurl, {action: '<?php echo esc_js(self::AJAX_ACTION); ?>', security: '<?php echo esc_js(wp_create_nonce(self::AJAX_ACTION)); ?>', order_id: $box.data('order-id')}).done(function (response) {
                        if (response && response.success) {
                            $box.html(response.data.html);
                        } else {
                            $button.prop('disabled', false).text('<?php echo esc_js(__('Check with PayPal', 'paypal-for-woocommerce-multi-account-management')); ?>');
                            window.alert(response && response.data && response.data.message ? response.data.message : '<?php echo esc_js(__('PayPal could not be reached.', 'paypal-for-woocommerce-multi-account-management')); ?>');
                        }
                    }).fail(function () {
                        $button.prop('disabled', false).text('<?php echo esc_js(__('Check with PayPal', 'paypal-for-woocommerce-multi-account-management')); ?>');
                    });
                }
                $box.on('click', '.angelleye-pfwma-ppcp-payments-check', check);
                if ($box.find('.angelleye-pfwma-ppcp-payments-check[data-auto]').length) {
                    check();
                }
            });
        </script>
        <?php
    }
}
