<?php

/**
 * This class is responsible for communicating with the Blockonomics API
 */
class Blockonomics
{
    // eth tx hash, or the 64-char hash the dashboard test wallet sends in test mode
    const USDT_TXHASH_PATTERN = '/^(0x[a-fA-F0-9]{64}|TestUSDTTxid_[A-Za-z0-9_]{51})$/';
    const QUOTE_MINUTES = 10;
    const BASE_URL = 'https://www.blockonomics.co';
    const STORES_URL = self::BASE_URL . '/api/v2/stores?wallets=true';

    const NEW_ADDRESS_URL = self::BASE_URL . '/api/new_address';
    const PRICE_URL = self::BASE_URL . '/api/price';

    const BCH_BASE_URL = 'https://bch.blockonomics.co';
    const BCH_PRICE_URL = self::BCH_BASE_URL . '/api/price';
    const BCH_NEW_ADDRESS_URL = self::BCH_BASE_URL . '/api/new_address';


    function get_order_paid_fiat($order_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';
        $query = $wpdb->prepare("SELECT expected_fiat,paid_fiat,currency FROM " . $table_name . " WHERE order_id = %d ", $order_id);
        $results = $wpdb->get_results($query, ARRAY_A);
        return $this->calculate_total_paid_fiat($results);
    }

    public function calculate_total_paid_fiat($transactions) {
        $total_paid_fiats = 0.0;

        foreach ($transactions as $transaction) {
            $total_paid_fiats += (float) $transaction['paid_fiat'];
        }
        $rounded_total_paid_fiats = round($total_paid_fiats, wc_get_price_decimals(), PHP_ROUND_HALF_UP);

        return $rounded_total_paid_fiats;
    }

    protected $api_key;
    private $logger;

    public function __construct()
    {
        $this->api_key = $this->get_api_key();
        $this->logger = wc_get_logger();
    }

    private function log($message, $level = 'info') {
        $this->logger->log($level, $message, array('source' => 'blockonomics'));
    }

    public function get_api_key()
    {
        $api_key = get_option("blockonomics_api_key");
        return $api_key;
    }

    public function get_price($currency, $crypto) {
        if($crypto === 'bch'){
            $url = Blockonomics::BCH_PRICE_URL. "?currency=$currency";
        }else{
            $crypto = strtoupper($crypto);
            $url = Blockonomics::PRICE_URL. "?currency=$currency&crypto=$crypto";
        }
        $response = $this->get($url);
        if (!isset($responseObj)) $responseObj = new stdClass();
        $responseObj->{'response_code'} = wp_remote_retrieve_response_code($response);
        $responseObj->{'response_message'} = is_wp_error($response) ? $response->get_error_message() : '';
        $responseObj->{'price'} = '';
        if (wp_remote_retrieve_body($response)) {
            $body = json_decode(wp_remote_retrieve_body($response));
            // Check if api response is {"price":null} which indicates unsupported currency
            if ($body && property_exists($body, 'price') && $body->price === null) {
                $responseObj->{'response_message'} = sprintf(
                    __('Currency %s is not supported by Blockonomics', 'blockonomics-bitcoin-payments'),
                    $currency
                );
            } else {
                $responseObj->{'response_message'} = isset($body->message) ? $body->message : '';
                $responseObj->{'price'} = isset($body->price) ? $body->price : '';
            }
        }
        return $responseObj;
    }

    /*
     * Get list of crypto currencies supported by Blockonomics
     */
    public function getSupportedCurrencies() {
        return array(
              'btc' => array(
                    'code' => 'btc',
                    'name' => 'Bitcoin',
                    'uri' => 'bitcoin',
                    'decimals' => 8,
                ),
                'bch' => array(
                    'code' => 'bch',
                    'name' => 'Bitcoin Cash',
                    'uri' => 'bitcoincash',
                    'decimals' => 8,
                ),
                'usdt' => array(
                    'code' => 'usdt',
                    'name' => 'USDT',
                    'decimals' => 6,
                )
          );
    }

    /* Get cached active currencies from wp_options (for checkout display)
     * Uses value saved during Test Setup - no more stores API call
     */
    public function getCachedActiveCurrencies() {
        $cached_cryptos = get_option("blockonomics_enabled_cryptos", "");
        $supported_currencies = $this->getSupportedCurrencies();
        $checkout_currencies = [];
        if (!empty($cached_cryptos)) {
            $crypto_codes = explode(',', $cached_cryptos);
            foreach ($crypto_codes as $code) {
                $code = trim(strtolower($code));
                if (isset($supported_currencies[$code])) {
                    $checkout_currencies[$code] = $supported_currencies[$code];
                }
            }
        }
        //add BCH only if enabled in plugin settings
        $settings = get_option('woocommerce_blockonomics_settings');
        if (is_array($settings) && isset($settings['enable_bch']) && $settings['enable_bch'] === 'yes') {
            $checkout_currencies['bch'] = $supported_currencies['bch'];
        }
        return $checkout_currencies;
    }

    /**
     * Fetches stores from Blockonomics API.
     *
     * @param string $api_key Blockonomics API key.
     * @return array ['error' => string, 'stores' => array]
     */
    private function get_stores($api_key) {
        $result = [];
        $response = $this->get(self::STORES_URL, $api_key);

        $error = $this->check_api_response_error($response);
        if ($error) {
            return ['error' => $error];
        }

        $body = wp_remote_retrieve_body($response);
        $response_data = json_decode($body);

        if (!$response_data || !isset($response_data->data)) {
            $result['error'] = __('Invalid response was received. Please retry.', 'blockonomics-bitcoin-payments');
            return $result;
        }

        $result['stores'] = is_array($response_data->data) ? $response_data->data : [];

        if (empty($result['stores'])) {
            $result['error'] = __('Please add a <a href="https://www.blockonomics.co/dashboard#/store" target="_blank"><i>Store</i></a> on Blockonomics Dashboard', 'blockonomics-bitcoin-payments');
            return $result;
        }

        return $result;
    }

    private function get($url, $api_key = '')
    {
        $headers = $this->set_headers($api_key);

        $response = wp_remote_get( $url, array(
            'method' => 'GET',
            'headers' => $headers
            )
        );

        return $response;
    }

    private function post($url, $api_key = '', $body = '', $timeout = '')
    {
        $headers = $this->set_headers($api_key);

        $data = array(
            'method' => 'POST',
            'headers' => $headers,
            'body' => $body
            );
        if($timeout){
            $data['timeout'] = $timeout;
        }

        $response = wp_remote_post( $url, $data );
        return $response;
    }

    private function set_headers($api_key)
    {
        $headers = array(
            'Content-Type' => 'application/json'
        );
        if($api_key){
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        return $headers;
    }

    /* Value sent as match_callback: the secret identifies this install's store
     * regardless of URL shape (WPML/Polylang language prefixes). Null when no
     * secret is set — an empty secret would match any store.
     *
     * @return string|null
     */
    private function get_match_callback()
    {
        $secret = get_option("blockonomics_callback_secret");
        if (!is_string($secret) || $secret === '') {
            return null;
        }
        return 'secret=' . $secret;
    }

    /* Build URL for api/new_address
     *
     * @param string $crypto Cryptocurrency code (btc, bch, usdt)
     * @return string Full URL with query parameters
     */
    private function build_new_address_url($crypto)
    {
        $params = array();
        $match_callback = $this->get_match_callback();
        if ($match_callback) {
            $params['match_callback'] = $match_callback;
        }
        if ($crypto === 'usdt') {
            $params['crypto'] = "USDT";
        }

        $url = $crypto === 'bch' ? self::BCH_NEW_ADDRESS_URL : self::NEW_ADDRESS_URL;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return $url;
    }

    /* Build URL for price API call
     *
     * @param string $currency Fiat currency code (USD, EUR, etc.)
     * @param string $crypto Cryptocurrency code (btc, bch, usdt)
     * @return string Full URL with query parameters
     */
    private function build_price_url($currency, $crypto)
    {
        if ($crypto === 'bch') {
            return self::BCH_PRICE_URL . "?currency=$currency";
        }
        $crypto_upper = strtoupper($crypto);
        return self::PRICE_URL . "?currency=$currency&crypto=$crypto_upper";
    }

    /* Fetch address and price in parallel using WordPress Requests library
     *
     * @param string $crypto Cryptocurrency code
     * @param string $currency Fiat currency code
     * @return array ['address' => string, 'price' => float] or ['error' => string]
     */
    private function fetch_order_data_parallel($crypto, $currency){
        // build url for both API calls
        $address_url = $this->build_new_address_url($crypto);
        $price_url = $this->build_price_url($currency, $crypto);

        // build requests array for Requests::request_multiple()
        $requests = array(
            'address' => array(
                'url' => $address_url,
                'type' => \WpOrg\Requests\Requests::POST,
                'headers' => $this->set_headers($this->api_key),
                'options' => array('timeout' => 8)
            ),
            'price' => array(
                'url' => $price_url,
                'type' => \WpOrg\Requests\Requests::GET,
                'headers' => $this->set_headers('')
            )
        );

        // parallely process api/price and api/new_address
        try {
            $responses = \WpOrg\Requests\Requests::request_multiple($requests);
        } catch (\Exception $e) {
            $this->log('Checkout: parallel request exception: ' . $e->getMessage(), 'error');
            return array('error' => $e->getMessage());
        }
        return $this->process_parallel_responses($responses, $currency);
    }

    /* Process responses from parallel API calls (Requests library format)
     *
     * @param array $responses Array of \WpOrg\Requests\Response objects
     * @param string $currency Fiat currency for error messages
     * @return array ['address' => string, 'price' => float] or ['error' => string]
     */
    private function process_parallel_responses($responses, $currency)
    {
        $result = array();

        // Process address response
        $address_response = $responses['address'];
        if ($address_response instanceof \WpOrg\Requests\Exception) {
            $this->log('Checkout: new_address exception: ' . $address_response->getMessage(), 'error');
            return array('error' => $address_response->getMessage());
        }
        if ($address_response->status_code != 200) {
            $body = json_decode($address_response->body);
            $error_msg = '';
            if (isset($body->message)) {
                $error_msg = $body->message;
            } elseif (isset($body->error) && isset($body->error->message)) {
                $error_msg = $body->error->message;
            }
            $this->log('Checkout: new_address HTTP ' . $address_response->status_code . ' - ' . ($error_msg ?: $address_response->body), 'error');
            return array('error' => $error_msg ?: __('Could not generate address', 'blockonomics-bitcoin-payments'));
        }
        $address_body = json_decode($address_response->body);
        if (!isset($address_body->address) || empty($address_body->address)) {
            $this->log('Checkout: new_address returned 200 but no address in body: ' . $address_response->body, 'error');
            return array('error' => __('Could not generate address', 'blockonomics-bitcoin-payments'));
        }
        $result['address'] = $address_body->address;

        // Process price response
        $price_response = $responses['price'];
        if ($price_response instanceof \WpOrg\Requests\Exception) {
            $this->log('Checkout: price API exception: ' . $price_response->getMessage(), 'error');
            return array('error' => $price_response->getMessage());
        }
        if ($price_response->status_code != 200) {
            $this->log('Checkout: price API HTTP ' . $price_response->status_code . ' - ' . $price_response->body, 'error');
            return array('error' => __('Could not get price', 'blockonomics-bitcoin-payments'));
        }
        $price_body = json_decode($price_response->body);

        // Check for null price (unsupported currency)
        if ($price_body && property_exists($price_body, 'price') && $price_body->price === null) {
            $this->log('Checkout: price API returned null price for currency ' . $currency, 'error');
            return array('error' => sprintf(
                __('Currency %s is not supported by Blockonomics', 'blockonomics-bitcoin-payments'),
                $currency
            ));
        }
        if (!isset($price_body->price) || empty($price_body->price)) {
            $this->log('Checkout: price API returned empty/missing price: ' . $price_response->body, 'error');
            return array('error' => __('Could not get price', 'blockonomics-bitcoin-payments'));
        }
        $result['price'] = $price_body->price;

        return $result;
    }

    /* Calculate order parameters using pre-fetched price
     *
     * @param array $order Order data with order_id, crypto, address
     * @param float $price Crypto price (already fetched)
     * @return array Order with expected_fiat, expected_satoshi, currency
     */
    public function calculate_order_params_with_price($order, $price)
    {
        $wc_order = new WC_Order($order['order_id']);
        global $wpdb;
        $order_id = $wc_order->get_id();
        $table_name = $wpdb->prefix . 'blockonomics_payments';
        $query = $wpdb->prepare("SELECT expected_fiat,paid_fiat,currency FROM " . $table_name . " WHERE order_id = %d", $order_id);
        $results = $wpdb->get_results($query, ARRAY_A);
        $paid_fiat = $this->calculate_total_paid_fiat($results);

        // woocommerce_cart_calculate_fees already applied crypto payment discount
        $total = (float) $wc_order->get_total();
        $order['expected_fiat'] = $total - $paid_fiat;
        $order['currency'] = $wc_order->get_currency();

        // apply margin to price
        $margin = floatval(get_option('blockonomics_margin', 0));
        $adjusted_price = $price * 100 / (100 + $margin);

        $crypto_data = $this->getSupportedCurrencies();
        $crypto = $crypto_data[$order['crypto']];
        $multiplier = pow(10, $crypto['decimals']);
        $order['expected_satoshi'] = (int) round($multiplier * $order['expected_fiat'] / $adjusted_price);

        return $this->round_usdt_up_to_cent($order);
    }

    // USDT is quoted in whole cents, rounded up so the merchant is never short
    private function round_usdt_up_to_cent($order) {
        if ($order['crypto'] === 'usdt') {
            $order['expected_satoshi'] = (int) (ceil($order['expected_satoshi'] / 10000) * 10000);
        }
        return $order;
    }

    /**
     * Get enabled cryptocurrencies from a store's wallets
     *
     * @param object $store Store object from Blockonomics API
     * @return array List of enabled cryptocurrency codes
     */
    private function getStoreEnabledCryptos($store)
    {
        $enabled_cryptos = [];

        if (!empty($store->wallets)) {
            foreach ($store->wallets as $wallet) {
                if (isset($wallet->crypto)) {
                    $crypto = strtolower($wallet->crypto);
                    if (!in_array($crypto, $enabled_cryptos)) {
                        $enabled_cryptos[] = $crypto;
                    }
                }
            }
        }

        return $enabled_cryptos;
    }

    // save to cache, what cryptos are enabled on blockonomics store
    public function saveBlockonomicsEnabledCryptos($cryptos)
    {
        return update_option("blockonomics_enabled_cryptos", implode(',', $cryptos));

    }

    /* Check if a store's registered http_callback carries this install's callback secret.
     *
     * @param object $store store from dashboard
     * @param string $secret instance's secret
     * @return bool
     */
    public static function store_matches_secret($store, $secret) {
        if (!is_string($secret) || $secret === '') {
            return false;
        }
        if (!isset($store->http_callback) || !is_string($store->http_callback)) {
            return false;
        }
        $query = parse_url($store->http_callback, PHP_URL_QUERY);
        if (!is_string($query)) {
            return false;
        }
        parse_str($query, $params);
        return isset($params['secret']) && $params['secret'] === $secret;
    }

    public static function get_callback_url() {
        return add_query_arg('secret', get_option('blockonomics_callback_secret'), WC()->api_request_url('WC_Gateway_Blockonomics'));
    }

    /* Find this install's store by callback secret, if multiple matches exist, prefers store with wallets attached
     *
     * @param array $stores List of stores from API
     * @return object|null Matching store or null
     */
    public static function findMatchingStore($stores) {
        $secret = get_option("blockonomics_callback_secret");
        $best_store = null;
        foreach ($stores as $store) {
            if (self::store_matches_secret($store, $secret)) {
                // prefer store with wallets (so checkout works)
                if (!$best_store || (!empty($store->wallets) && empty($best_store->wallets))) {
                    $best_store = $store;
                }
            }
        }
        return $best_store;
    }

    /**
     * Helper to check API response for errors.
     *
     * @param mixed $response WP HTTP response object.
     * @return string|false String with 'error' if error, false otherwise.
     */
    private function check_api_response_error($response)
    {
        if (is_wp_error($response)) {
            return __('Something went wrong', 'blockonomics-bitcoin-payments') . ': ' . $response->get_error_message();
        }
        if (!$response) {
            return __('Your server is blocking outgoing HTTPS calls', 'blockonomics-bitcoin-payments');
        }

        $http_code = wp_remote_retrieve_response_code($response);

        if ($http_code === 401) {
            return __('API Key is incorrect', 'blockonomics-bitcoin-payments');
        }

        if ($http_code !== 200) {
            $body = wp_remote_retrieve_body($response);
            return __('API Error: ', 'blockonomics-bitcoin-payments') . $body;
        }

        return false;
    }

    public function testSetup()
    {
        $api_key = $this->get_api_key();

        if (empty($api_key)) {
            return $this->setup_error(__('API Key is not set. Please enter your API Key.', 'blockonomics-bitcoin-payments'));
        }

        $stores_result = $this->get_stores($api_key);
        if (!empty($stores_result['error'])) {
            return $this->setup_error($stores_result['error']);
        }

        $matching_store = self::findMatchingStore($stores_result['stores']);

        if (!$matching_store) {
            return $this->setup_error(__('Please add a <a href="https://www.blockonomics.co/dashboard#/store" target="_blank">new store</a> with the callback URL shown in advanced settings', 'blockonomics-bitcoin-payments'));
        }

        $this->update_store_name_option($matching_store->name);

        $enabled_cryptos = $this->getStoreEnabledCryptos($matching_store);
        if (empty($enabled_cryptos)) {
            // if no crypto enabled on store, show error msg
            // with store name: Please enable Payment method on your store MySampleStoreName
            // empty store name: Please enable Payment method on Stores
            if (!empty($matching_store->name)){
                $error_msg = sprintf(
                    __('Please enable Payment method on your store <a href="https://www.blockonomics.co/dashboard#/store" target="_blank"><i>%s</i></a>', 'blockonomics-bitcoin-payments'),
                    esc_html($matching_store->name)
                );
            } else{
                $error_msg = __('Please enable Payment method on <a href="https://www.blockonomics.co/dashboard#/store" target="_blank"><i>Stores</i></a>', 'blockonomics-bitcoin-payments');
            }
            return $this->setup_error($error_msg);
        }

        $this->saveBlockonomicsEnabledCryptos($enabled_cryptos);

        $result = $this->test_cryptos($enabled_cryptos);
        // include store info for JS to update UI without page refresh
        $result['store_name'] = $matching_store->name ?? '';
        $result['enabled_cryptos'] = $enabled_cryptos;

        return $result;
    }

    private function setup_error($msg) {
        return ['error' => $msg];
    }

    private function update_store_name_option($store_name) {
        $current_name = get_option("blockonomics_store_name", "");
        if ($current_name !== $store_name) {
            update_option("blockonomics_store_name", $store_name);
        }
    }

    private function test_cryptos($enabled_cryptos) {
        // Build parallel requests for all cryptos (BTC, USDT from stores API - not BCH)
        $requests = [];
        foreach ($enabled_cryptos as $code) {
            $requests[$code] = [
                'url' => $this->build_new_address_url($code),
                'type' => \WpOrg\Requests\Requests::POST,
                'headers' => $this->set_headers($this->api_key),
                'options' => ['timeout' => 8]
            ];
        }

        // Execute all requests in parallel
        try {
            $responses = \WpOrg\Requests\Requests::request_multiple($requests);
        } catch (\Exception $e) {
            return ['error_messages' => [__('Could not connect to Blockonomics API', 'blockonomics-bitcoin-payments')]];
        }

        // Process responses
        $success_messages = [];
        $error_messages = [];

        foreach ($responses as $code => $response) {
            if ($response instanceof \WpOrg\Requests\Exception) {
                $msg = $response->getMessage();
                // cURL error 28 is standard for api timeoput
                if (strpos($msg, 'cURL error 28') !== false || stripos($msg, 'timed out') !== false) {
                    $error_messages[] = strtoupper($code) . ": " . __('Request timed out (server/firewall issue)', 'blockonomics-bitcoin-payments');
                } else { // other possible connection errors (DNS, rate limited, SSL)
                    $error_messages[] = strtoupper($code) . ": " . __('Connection failed (server/firewall issue)', 'blockonomics-bitcoin-payments');
                }
                continue;
            }

            $body = json_decode($response->body);
            if ($response->status_code == 200 && !empty($body->address)) {
                $success_messages[] = strtoupper($code) . " ✅";
            } else {
                $msg = isset($body->message) ? $body->message : __('Could not generate new address', 'blockonomics-bitcoin-payments');
                $error_messages[] = strtoupper($code) . ": " . $msg;
            }
        }

        $final_messages = [];
        if ($error_messages) {
            $final_messages['error_messages'] = $error_messages;
        }
        if ($success_messages) {
            $final_messages['success_messages'] = $success_messages;
        }

        return $final_messages;
    }


    // Returns WC page endpoint of order adding the given extra parameters
    public function get_parameterized_wc_url($type, $params = array())
    {   
        $order_url = ($type === 'page') ? wc_get_page_permalink('payment') : WC()->api_request_url('WC_Gateway_Blockonomics');
        
        if (is_array($params) && count($params) > 0) {
            foreach ($params as $param_name => $param_value) {
                $order_url = add_query_arg($param_name, $param_value, $order_url);
            }
        }

        return $order_url;
    }

    // Returns url to redirect the user to during checkout
    public function get_order_checkout_url($order_id){
        $active_cryptos = $this->getCachedActiveCurrencies();
        $order_hash = $this->encrypt_hash($order_id);
        if (!is_array($active_cryptos) || isset($active_cryptos['error'])) {
            return $this->get_parameterized_wc_url('page',array('crypto' => 'empty'));
        }
        // check how many crypto are activate
        if (count($active_cryptos) > 1) {
            $order_url = $this->get_parameterized_wc_url('page',array('select_crypto' => $order_hash));
        } elseif (count($active_cryptos) === 1) {
            $order_url = $this->get_parameterized_wc_url('page',array('show_order' => $order_hash, 'crypto' => array_keys($active_cryptos)[0]));
        } else {
            $order_url = $this->get_parameterized_wc_url('page',array('crypto' => 'empty'));
        }
        return $order_url;
    }
    
    // Check if the nojs setting is activated
    public function is_nojs_active(){
        return get_option('blockonomics_nojs', false);
    }

    public function is_partial_payments_active(){
        return get_option('blockonomics_partial_payments', true);
    }

    public function is_on_hold_while_confirming(){
        return get_option('blockonomics_confirming_status', 'pending') === 'on-hold';
    }

    // USDT is in progress from hash submit, so count it only once an amount is reported
    public function has_confirming_payment($order_id){
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . $wpdb->prefix . "blockonomics_payments WHERE order_id = %d AND payment_status = 1 AND (crypto != 'usdt' OR paid_satoshi > 0)",
            $order_id
        ));
    }

    public function has_confirmed_payment($order_id){
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . $wpdb->prefix . "blockonomics_payments WHERE order_id = %d AND payment_status = 2",
            $order_id
        ));
    }

    // Also true for an order put on hold because a part payment arrived after it was cancelled
    public function is_order_cancelled($wc_order){
        return $wc_order->has_status('cancelled') || ($wc_order->has_status('on-hold') && $wc_order->get_meta('_blockonomics_paid_after_cancel'));
    }

    // On by default. Agents check out as guests through this gateway, so both must be available
    public function is_agentic_checkout_active(){
        if (!get_option('blockonomics_agentic_checkout', 1) || get_option('woocommerce_enable_guest_checkout') !== 'yes') {
            return false;
        }
        $settings = get_option('woocommerce_blockonomics_settings', array());
        // Same default as the "Enable Blockonomics plugin" setting
        return isset($settings['enabled']) ? $settings['enabled'] === 'yes' : (bool) get_option('blockonomics_api_key');
    }

    // Payment details as JSON for agents. Unpaid quotes are reused until expiry so the amount doesn't change mid-payment
    public function get_agentic_payment_details($order_id, $crypto){
        $active_cryptos = $this->getCachedActiveCurrencies();
        if (!isset($active_cryptos[$crypto])) {
            return array('error' => __('Crypto is not enabled for this store', 'blockonomics-bitcoin-payments'));
        }

        $wc_order = wc_get_order($order_id);
        $order = $this->get_order_by_id_and_crypto($order_id, $crypto);

        // Only quote orders that still need payment
        if ($this->is_order_cancelled($wc_order)) {
            return array(
                'order_hash'   => $this->encrypt_hash($order_id),
                'order_status' => $wc_order->get_status(),
            );
        }
        $awaiting_payment = $wc_order->needs_payment() && !$this->has_confirming_payment($order_id);
        if (!$awaiting_payment && (!$order || $order['payment_status'] == 0)) {
            // Not awaiting payment, and no payment in this crypto
            return array('error' => __('Order is no longer awaiting payment', 'blockonomics-bitcoin-payments'));
        }

        if ($awaiting_payment) {
            // process_order keeps a valid quote and re-prices an expired one
            $order = $this->process_order($order_id, $crypto);
            if (array_key_exists('error', $order)) {
                return $order;
            }
        }

        $crypto_obj = $this->getSupportedCurrencies()[$crypto];
        $amount = rtrim(rtrim(number_format($order['expected_satoshi'] / pow(10, $crypto_obj['decimals']), $crypto_obj['decimals'], '.', ''), '0'), '.');
        $testmode = $this->is_test_address($order['address']);

        $details = array(
            'order_hash'        => $this->encrypt_hash($order_id),
            'crypto'            => $crypto,
            'address'           => $order['address'],
            'amount'            => $amount,
            'amount_base_units' => (string) $order['expected_satoshi'],
            'fiat_amount'       => wc_format_decimal($order['expected_fiat'], wc_get_price_decimals()),
            'fiat_currency'     => $order['currency'],
            'payment_status'    => $this->get_agentic_payment_status($order),
            'order_status'      => $wc_order->get_status(),
            // USDT quotes do not expire
            'expires_at'        => $order['payment_status'] == 0 && $crypto !== 'usdt' ? gmdate('c', time() + $this->get_quote_seconds_left($order_id, $crypto)) : '',
            // Test address: placeholder, no real funds. A string, because the checkout response casts values to strings
            'testmode'          => $testmode ? 'true' : 'false',
        );
        if (isset($crypto_obj['uri'])) {
            $details['payment_uri'] = $this->get_crypto_payment_uri($crypto_obj, $order['address'], $amount);
        }
        if (!$testmode) {
            $explorer_url = $this->get_explorer_url($crypto, $order['address'], isset($order['txid']) ? $order['txid'] : '');
            if ($explorer_url) {
                $details['explorer_url'] = $explorer_url;
            }
        }
        if ($crypto === 'usdt') {
            // ERC-20 transfers are only detected once the payer submits the txhash
            $details['network'] = 'ethereum';
            $details['txhash_url'] = rest_url(Blockonomics_Agentic_API::NAMESPACE_V1 . '/orders/' . $details['order_hash'] . '/txhash');
            if ($testmode && $order['payment_status'] == 0) {
                $details['test_txhash'] = $this->generate_usdt_test_txhash($order['expected_satoshi']);
            }
        }
        return $details;
    }

    // USDT and BCH links need a txid; BTC falls back to an address search
    public function get_explorer_url($crypto, $address, $txid = ''){
        if ($crypto === 'usdt') {
            return $txid ? 'https://www.etherscan.io/tx/' . $txid : '';
        }
        if ($crypto === 'bch') {
            return $txid ? self::BCH_BASE_URL . '/api/tx?txid=' . $txid . '&addr=' . $address : '';
        }
        return self::BASE_URL . '/#/search?q=' . ($txid ? $txid . '&addr=' . $address : $address);
    }

    private function is_test_address($address){
        return strpos($address, '1TestBTCAddress') === 0 || $this->is_usdt_test_address($address);
    }

    private function is_usdt_test_address($address){
        return strpos($address, '0xTestUSDTAddress') === 0;
    }

    // Same format as the web3 test modal: TestUSDTTxid_<amount base units>_<random>, 64 chars.
    // Blockonomics reads the paid amount from the middle part
    private function generate_usdt_test_txhash($amount_base_units){
        $chars = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $txhash = 'TestUSDTTxid_' . $amount_base_units . '_';
        while (strlen($txhash) < 64) {
            $txhash .= $chars[wp_rand(0, strlen($chars) - 1)];
        }
        return $txhash;
    }

    private function get_agentic_payment_status($order){
        if ($order['payment_status'] == 0) {
            return 'awaiting_payment';
        }
        if ($order['payment_status'] == 1) {
            return 'detected';
        }
        if ($order['payment_status'] == 2) {
            return $this->is_order_underpaid($order) ? 'underpaid' : 'confirmed';
        }
        return 'failed';
    }

    // Like attach_txhash, but never replaces a hash already bound to the order
    public function agentic_submit_txhash($order_id, $txhash){
        $txhash = trim($txhash);
        $this->log('USDT txhash received from agent: order_id=' . $order_id . ' txhash=' . $txhash);
        $row = $this->get_order_by_id_and_crypto($order_id, 'usdt');
        $attached = $row && !empty($row['txid']);
        if ($attached && $row['txid'] === $txhash && $row['payment_status'] > 0) {
            return array('success' => __('Transaction is already being monitored.', 'blockonomics-bitcoin-payments'));
        }
        if ($attached && $row['txid'] !== $txhash) {
            $result = array('error' => __('A different transaction hash is already attached to this order.', 'blockonomics-bitcoin-payments'));
        } else {
            $result = $this->attach_txhash($order_id, $txhash);
        }
        $wc_order = wc_get_order($order_id);
        if (isset($result['error'])) {
            $this->log('USDT txhash rejected: order_id=' . $order_id . ' ' . $result['error'], 'error');
            $wc_order->add_order_note(__('Attach txhash failed: ', 'blockonomics-bitcoin-payments') . $result['error']);
        } else {
            $wc_order->add_order_note(__('Invoice will be automatically marked as paid on transaction confirm by the network. No further action is required.', 'blockonomics-bitcoin-payments'));
        }
        return $result;
    }


    // Adds the style for blockonomics checkout page
    public function add_blockonomics_checkout_style($template_name){
        wp_enqueue_style( 'bnomics-style' );
        if ($template_name === 'checkout') {
            // No Javascript mode: the same page, without the script
            if (!$this->is_nojs_active()) {
                wp_enqueue_script( 'bnomics-checkout' );
            }
        }elseif ($template_name === 'web3_checkout') {
            wp_enqueue_script( 'bnomics-web3-checkout' );
        }
    }

    // Adds the selected template to the blockonomics page
    public function load_blockonomics_template($template_name, $context = array()){
        $this->add_blockonomics_checkout_style($template_name);

        $template = 'blockonomics_'.$template_name.'.php';
        // Load Template Context
        extract($context);
        // Load the checkout template
        ob_start(); // Start buffering
        include_once plugin_dir_path(__FILE__)."../templates/" .$template;
        return ob_get_clean(); // Return the buffered content
    }

    public function calculate_order_params($order){
        // Check if order is unused or new
        if ( $order['payment_status'] == 0) {
            return $this->calculate_new_order_params($order);
        }
        if ($order['payment_status'] == 2){
            if ($this->is_order_underpaid($order) && $this->is_partial_payments_active()){
                return $this->create_and_insert_new_order_on_underpayment($order);
            }
        }
        return $order;
    }

    // Get order info for unused or new orders
    public function calculate_new_order_params($order){
        $wc_order = new WC_Order($order['order_id']);
        global $wpdb;
        $order_id = $wc_order->get_id();
        $table_name = $wpdb->prefix .'blockonomics_payments'; 
        $query = $wpdb->prepare("SELECT expected_fiat,paid_fiat,currency FROM ". $table_name." WHERE order_id = %d " , $order_id);
        $results = $wpdb->get_results($query,ARRAY_A);
        $paid_fiat = $this->calculate_total_paid_fiat($results);
        // woocommerce_cart_calculate_fees already applied bitcoin payment method discount
        $total = (float) $wc_order->get_total();
        $order['expected_fiat'] = $total - $paid_fiat;
        $order['currency'] = $wc_order->get_currency();
        if ($order['currency'] != 'BTC') {
            $responseObj = $this->get_price($order['currency'], $order['crypto']);
            if ($responseObj->response_code != 200 || empty($responseObj->price)) {
                $error_msg = !empty($responseObj->response_message) ? $responseObj->response_message : __('Could not get price', 'blockonomics-bitcoin-payments') . ' (HTTP ' . $responseObj->response_code . ')';
                return array("error" => $error_msg);
            }
            $price = $responseObj->price;
            $margin = floatval(get_option('blockonomics_margin', 0));
            $price = $price * 100 / (100 + $margin);
        } else {
            $price = 1;
        }
        $crypto_data = $this->getSupportedCurrencies();
        $crypto = $crypto_data[$order['crypto']];
        $multiplier = pow(10, $crypto['decimals']);
        $order['expected_satoshi'] = (int) round($multiplier * $order['expected_fiat'] / $price);
        return $this->round_usdt_up_to_cent($order);
    }
    
    // Get new addr and update amount after confirmed underpayment
    public function create_and_insert_new_order_on_underpayment($order){
        $order = $this->create_new_order($order['order_id'], $order['crypto']);
        if (array_key_exists("error", $order)) {
            // Some error in Address Generation from API, return the same array.
            return $order;
        }
        $result = $this->insert_order($order);
        if (array_key_exists("error", $result)) {
            // Some error in inserting order to DB, return the error.
            return $result;
        }
        $this->record_address($order['order_id'], $order['crypto'], $order['address']);
        return $order;
    }

    // Save the new address to the WooCommerce order
    public function record_address($order_id, $crypto, $address){
        $wc_order = wc_get_order( $order_id );
        $addr_meta_key = 'blockonomics_payments_addresses';
        $addr_meta_value = $wc_order->get_meta($addr_meta_key);
        if (empty($addr_meta_value)){ 
            $wc_order->update_meta_data( $addr_meta_key, $address );
        } 
        // when address meta value is not empty and $address is not in it 
        else if (strpos($addr_meta_value, $address) === false) {
            $wc_order->update_meta_data( $addr_meta_key, $addr_meta_value. ', '. $address );
        }
        $wc_order->save();
    }

    public function create_new_order($order_id, $crypto){
        $wc_order = new WC_Order($order_id);
        $currency = $wc_order->get_currency();

        // Fetch address and price in parallel (or just address if currency is BTC)
        $api_results = $this->fetch_order_data_parallel($crypto, $currency);

        if (isset($api_results['error'])) {
            return array('error' => $api_results['error']);
        }

        $order = array(
            'order_id'       => $order_id,
            'payment_status' => 0,
            'crypto'         => $crypto,
            'address'        => $api_results['address']
        );

        // Calculate order params using the pre-fetched price
        return $this->calculate_order_params_with_price($order, $api_results['price']);
    }

    public function get_error_context($error_type){
        $context = array();

        if ($error_type == 'currency') {
            // For unsupported currency errors
            // $context['error_title'] = __('Checkout Page Error', 'blockonomics-bitcoin-payments');
            $context['error_title'] = '';

            $context['error_msg'] = sprintf(
                __('Currency %s selected on this store is not supported by Blockonomics', 'blockonomics-bitcoin-payments'),
                get_woocommerce_currency()
            );
        } else if ($error_type == 'bch_no_wallet') {
            // BCH wallet not configured on bch.blockonomics.co
            $context['error_title'] = __('Could not generate new address (This may be a temporary error. Please try again)', 'blockonomics-bitcoin-payments');
            $context['error_msg'] = __('If this continues, please ask website administrator to do following:<br/><ul><li><strong>Administrator action required:</strong> Please add a BCH wallet on <a href="https://bch.blockonomics.co/merchants#/page3" target="_blank">bch.blockonomics.co</a></li><li>Check blockonomics registered email address for error messages</li></ul>', 'blockonomics-bitcoin-payments');
        } else if ($error_type == 'bch_callback_mismatch') {
            // BCH callback URL mismatch
            $context['error_title'] = __('Could not generate new address (This may be a temporary error. Please try again)', 'blockonomics-bitcoin-payments');
            $context['error_msg'] = __('If this continues, please ask website administrator to do following:<br/><ul><li><strong>Administrator action required:</strong> Please ensure callback URL on <a href="https://bch.blockonomics.co/merchants#/page3" target="_blank">bch.blockonomics.co</a> matches the one in plugin Advanced Settings</li><li>Check blockonomics registered email address for error messages</li></ul>', 'blockonomics-bitcoin-payments');
        } else if ($error_type == 'generic') {
            // Show Generic Error to Client
            $context['error_title'] = __('Could not generate new address (This may be a temporary error. Please try again)', 'blockonomics-bitcoin-payments');
            $context['error_msg'] = __('If this continues, please ask website administrator to do following:<br/><ul><li>Login to WordPress admin panel, navigate to WooCommerce > Settings > Payment. Select Manage on "Blockonomics Bitcoin" and click Test Setup to diagnose the exact issue.</li><li>Check blockonomics registered email address for error messages</li></ul>', 'blockonomics-bitcoin-payments');
        } else if ($error_type == 'underpaid') {
            $context['error_title'] = '';
            $context['error_msg'] = __('Paid order BTC amount is less than expected. Contact merchant', 'blockonomics-bitcoin-payments');
        } else if ($error_type == 'cancelled') {
            $context['error_title'] = '';
            $context['error_msg'] = __('This order is Cancelled. It cannot be paid for. Please contact us if you need assistance.', 'blockonomics-bitcoin-payments');
        }
        return $context;
    }

    public function fix_displaying_small_values($crypto, $satoshi){
        $crypto_data = $this->getSupportedCurrencies();
        $crypto_obj = $crypto_data[$crypto];
        $divider = pow(10, $crypto_obj['decimals']);
        if ($satoshi < 10000){
            return rtrim(number_format($satoshi/$divider, $crypto_obj['decimals']), '0');
        } else {
            return $satoshi/$divider;
        }
    }

    public function get_crypto_rate_from_params($crypto, $value, $satoshi) {
        $crypto_data = $this->getSupportedCurrencies();
        $crypto_obj = $crypto_data[$crypto];
        $multiplier = pow(10, $crypto_obj['decimals']);
        return number_format($value * $multiplier / $satoshi, 2, '.', '');
    }

    public function get_crypto_payment_uri($crypto, $address, $order_amount) {
        return $crypto['uri'] . ":" . $address . "?amount=" . $order_amount;
    }

    public function get_checkout_context($order, $crypto){
        $context = array();
        $error_context = NULL;

        $context['order_id'] = isset($order['order_id']) ? $order['order_id'] : '';
        $cryptos = $this->getSupportedCurrencies();
        $context['crypto'] = $cryptos[$crypto];

        if (array_key_exists('error', $order)) {
            $this->log('get_checkout_context: error for order_id=' . ($order['order_id'] ?? 'unknown') . ' - "' . $order['error'] . '"', 'error');
            // Check if this is a currency error
            if (strpos($order['error'], 'Currency') === 0) {
                $error_context = $this->get_error_context('currency');
            } else if (strpos($order['error'], 'add an xpub') !== false) {
                // BCH wallet not configured
                $error_context = $this->get_error_context('bch_no_wallet');
            } else if (strpos($order['error'], 'Could not find matching xpub') !== false) {
                // BCH callback URL mismatch
                $error_context = $this->get_error_context('bch_callback_mismatch');
            } else {
                // All other errors use generic error handling
                $error_context = $this->get_error_context('generic');
            }
        } else {
            $context['order'] = $order;

            if ($order['payment_status'] == 1 || ($order['payment_status'] == 2 && !$this->is_order_underpaid($order)) ) {
                // Payment not confirmed i.e. payment in progress
                // Redirect to order received page- dont alllow new payment until existing payments are confirmed
                $this->redirect_finish_order($context['order_id']);
            } else if (($order['payment_status'] == 2 && $this->is_order_underpaid($order)) && !$this->is_partial_payments_active() ) {
                $error_context = $this->get_error_context('underpaid');
            } else {
                // Display Checkout Page
                $context['order_amount'] = $this->fix_displaying_small_values($context['crypto']['code'], $order['expected_satoshi']);
                $order_hash = $this->encrypt_hash($context['order_id']);
                if ($context['crypto']['code'] === 'usdt') {
                    // Include the finish_order_url for USDT payment redirect
                    $context['finish_order_url'] = $this->get_parameterized_wc_url('api',array('finish_order'=>$order_hash, 'crypto'=>  $context['crypto']['code']));
                    $context['testmode'] = $this->is_usdt_test_address($order['address']) ? '1' : '0';
                }else {
                    $context['payment_uri'] = $this->get_crypto_payment_uri($context['crypto'], $order['address'], $context['order_amount']);
                    $context['finish_order_url'] = $this->get_wc_order_received_url($context['order_id']);
                    $context['get_order_amount_url'] = $this->get_parameterized_wc_url('api', array('get_amount' => $order_hash, 'crypto' => $context['crypto']['code']));
                    $context['time_left'] = $this->get_quote_seconds_left($context['order_id'], $context['crypto']['code']);
                }
                $context['crypto_rate_str'] = $this->get_crypto_rate_from_params($context['crypto']['code'], $order['expected_fiat'], $order['expected_satoshi']);
                // The QR code is rendered on the server (svg library qrcode.php), so the page does not depend on the checkout script
                // only generate QR if payment_uri exists (USDT doesn't use payment_uri)
                if(isset($context['payment_uri'])){
                    $context['qrcode_svg_element'] = $this->generate_qrcode_svg_element($context['payment_uri']);
                }

                $context['total'] = $order['expected_fiat'];
                $paid_fiat = $this->get_order_paid_fiat($order['order_id']);

                if ($paid_fiat > 0) {
                    $context['paid_fiat'] = $paid_fiat;
                    $context['total'] = $order['expected_fiat'] + $context['paid_fiat'];
                }
            }
        }

        if ($error_context != NULL) {
            $context = array_merge($context, $error_context);
        }

        return $context;
    }


    public function get_checkout_template($context, $crypto){
        if (array_key_exists('error_msg', $context)) {
            return 'error';
        } else {
            if ($crypto === 'usdt') {
                return 'web3_checkout';
            }
            return 'checkout';
        }
    }

    public function load_cancelled_template($order_id){
        return $this->load_blockonomics_template('error', $this->get_error_context('cancelled') + array('order_id' => $order_id));
    }

    // Load the the checkout template in the page
    public function load_checkout_template($order_id, $crypto){
        $this->redirect_if_nothing_to_pay($order_id);
        if ($this->is_order_cancelled(wc_get_order($order_id))) {
            return $this->load_cancelled_template($order_id);
        }
        if (!isset($this->getCachedActiveCurrencies()[$crypto])) {
            return $this->load_blockonomics_template('error', array('order_id' => $order_id, 'error_msg' => esc_html__('Crypto is not enabled for this store', 'blockonomics-bitcoin-payments')));
        }
        // Create or update the order
        $order = $this->process_order($order_id, $crypto);
        
        // Load Checkout Context
        $context = $this->get_checkout_context($order + array('order_id' => $order_id), $crypto);
        
        // Get Template to Load
        $template_name = $this->get_checkout_template($context, $crypto);
        
        // Load the template
        return $this->load_blockonomics_template($template_name, $context);
    }

    public function get_wc_order_received_url($order_id){
        $wc_order = new WC_Order($order_id);
        return $wc_order->get_checkout_order_received_url();
    }

    public function redirect_if_nothing_to_pay($order_id){
        if (wc_get_order($order_id)->is_paid() || $this->has_confirming_payment($order_id)) {
            $this->redirect_finish_order($order_id);
        }
    }

    // Redirect the user to the woocommerce finish order page
    public function redirect_finish_order($order_id){
        $wc_order = new WC_Order($order_id);
        wp_safe_redirect($wc_order->get_checkout_order_received_url());
        exit();
    }

    // Fetch the correct crypto order linked to the order id
    public function get_order_by_id_and_crypto($order_id, $crypto){
        global $wpdb;
        $order = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . $wpdb->prefix . "blockonomics_payments WHERE order_id = %d AND crypto = %s ORDER BY payment_status = 2, expected_fiat ASC, expected_satoshi ASC",
                $order_id,
                $crypto
            ),
            ARRAY_A
        );
        if($order){
            return $order[0];
        }
        return false;
    }

    public function insert_order($order) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';

        $result = $wpdb->insert(
            $table_name,
            array(
                'order_id'         => $order['order_id'],
                'crypto'           => $order['crypto'],
                'address'          => $order['address'],
                'txid'             => isset($order['txid']) ? $order['txid'] : '',
                'payment_status'   => $order['payment_status'],
                'currency'         => $order['currency'],
                'expected_fiat'    => $order['expected_fiat'],
                'expected_satoshi' => $order['expected_satoshi'],
            ),
            array('%d', '%s', '%s', '%s', '%d', '%s', '%f', '%d')
        );

        if ($result === false) {
            $error_msg = $wpdb->last_error ?: 'Unknown database error';
            return array("error" => 'Failed to insert order into blockonomics_payments: ' . $error_msg);
        }

        return array("success" => true);
    }

    // Updates an order in blockonomics_payments table
    public function update_order($order){
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';
        $key = (strtolower($order['crypto']) === 'usdt') ? 'txid' : 'address';

        $set = array();
        foreach ($order as $col => $val) {
            // keep SQL NULL for unset amounts (fresh rows), as $wpdb->update() did
            $set[] = is_null($val) ? '`' . $col . '` = NULL' : $wpdb->prepare('`' . $col . '` = %s', $val);
        }

        // final rows are immutable: they are written exactly once, by the
        // winning claim_final_status(); any later write must not touch them
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name SET " . implode(', ', $set) . " WHERE order_id = %d AND crypto = %s AND `$key` = %s AND payment_status < 2",
                $order['order_id'],
                $order['crypto'],
                $order[$key]
            )
        );
    }

    // Check and update the crypto order or create a new order
    // $refresh: give an unpaid payment a new price even though its held quote has not run out
    public function process_order($order_id, $crypto, $refresh = false){
        if (!isset($this->getCachedActiveCurrencies()[$crypto])) {
            return array('error' => __('Crypto is not enabled for this store', 'blockonomics-bitcoin-payments'));
        }
        $order = $this->get_order_by_id_and_crypto($order_id, $crypto);
        if ($order) {
            if (!$refresh && $this->is_quote_valid($order)) {
                return $order;
            }
            $repriced = $order['payment_status'] == 0;
            // Update the existing order info
            $order = $this->calculate_order_params($order);
            if (array_key_exists("error", $order)) {
                $this->log('process_order: could not update quote order_id=' . $order_id . ' crypto=' . $crypto . ' - ' . $order['error'], 'error');
                return $order;
            }
            if ($repriced) {
                $this->update_order($order);
            }
        }else {
            // Create and add the new order to the database
            $order = $this->create_new_order($order_id, $crypto);
            if (array_key_exists("error", $order)) {
                // Some error in Address Generation from API, return the same array.
                $this->log('process_order: create_new_order error: ' . $order['error'], 'error');
                return $order;
            }
            $result = $this->insert_order($order);
            if (array_key_exists("error", $result)) {
                // Some error in inserting order to DB, return the error.
                $this->log('process_order: insert_order error: ' . $result['error'], 'error');
                return $result;
            }
            $this->log('process_order: order created order_id=' . $order_id . ' crypto=' . $crypto . ' address=' . $order['address']);
            $this->record_address($order_id, $crypto, $order['address']);
            $this->record_expected_satoshi($order_id, $crypto, $order['expected_satoshi']);
        }
        if ($order['payment_status'] == 0 && $crypto !== 'usdt') {
            $wc_order = wc_get_order($order_id);
            $wc_order->update_meta_data('_blockonomics_quote_expires_' . $crypto, time() + 60 * self::QUOTE_MINUTES);
            $wc_order->save();
        }
        return $order;
    }

    private function is_quote_valid($order){
        if ($order['payment_status'] != 0) {
            return false;
        }
        $wc_order = wc_get_order($order['order_id']);
        $due = (float) $wc_order->get_total() - $this->get_order_paid_fiat($order['order_id']);
        if (round($due, wc_get_price_decimals()) != round((float) $order['expected_fiat'], wc_get_price_decimals())) {
            return false;
        }
        return $order['crypto'] === 'usdt' || $this->get_quote_seconds_left($order['order_id'], $order['crypto']) > 0;
    }

    private function get_quote_seconds_left($order_id, $crypto){
        return max(0, (int) wc_get_order($order_id)->get_meta('_blockonomics_quote_expires_' . $crypto) - time());
    }

    // Get the order info by id and crypto
    // $refresh: the customer pressed the refresh button on the payment page
    public function get_order_amount_info($order_id, $crypto, $refresh = false){
        $order = $this->get_order_by_id_and_crypto($order_id, $crypto);
        $wc_order = wc_get_order($order_id);
        if ($wc_order->is_paid() || $this->is_order_cancelled($wc_order) || $this->has_confirming_payment($order_id) || ($order && $order['payment_status'] != 0)) {
            // The page reloads on an error, and loading it sends the customer where they should be
            $order = array('error' => __('Order is no longer awaiting payment', 'blockonomics-bitcoin-payments'));
        } else {
            // USDT has no timer and keeps its quote until paid
            $order = $this->process_order($order_id, $crypto, $refresh && $crypto !== 'usdt');
        }
        if (array_key_exists('error', $order)) {
            header("Content-Type: application/json");
            exit(json_encode(array("error" => $order['error'])));
        }
        $order_amount = $this->fix_displaying_small_values($crypto, $order['expected_satoshi']);        
        $cryptos = $this->getSupportedCurrencies();
        $crypto_obj = $cryptos[$crypto];

        $payment_uri = $this->get_crypto_payment_uri($crypto_obj, $order['address'], $order_amount);
        $response = array(
            "payment_uri" => $payment_uri,
            // The QR code carries the amount, so a new amount needs a new QR code
            "qrcode_svg" => $this->generate_qrcode_svg_element($payment_uri),
            "order_amount" => $order_amount,
            "crypto_rate_str" => $this->get_crypto_rate_from_params($crypto, $order['expected_fiat'], $order['expected_satoshi']),
            "time_left" => $this->get_quote_seconds_left($order_id, $crypto)
        );
        header("Content-Type: application/json");
        exit(json_encode($response));
    }

    // Get the order info by crypto address
    public function get_order_by_address($address){
        global $wpdb;
        $order = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM ".$wpdb->prefix."blockonomics_payments WHERE address = %s ORDER BY order_id DESC LIMIT 1", array($address)),
            ARRAY_A
        );
        if($order){
            return $order;
        }
        $this->log('get_order_by_address: no order found for address=' . $address, 'error');
        exit(__("Error: Blockonomics order not found", 'blockonomics-bitcoin-payments'));
    }

    // Get the order info by crypto txid
    public function get_order_by_txid($txid){
        global $wpdb;
        $order = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM ".$wpdb->prefix."blockonomics_payments WHERE txid = %s", array($txid)),
            ARRAY_A
        );
        if($order){
            return $order;
        }
        $this->log('get_order_by_txid: no order found for txid=' . $txid, 'error');
        exit(__("Error: Blockonomics order not found", 'blockonomics-bitcoin-payments'));
    }

    // Check if the callback secret in the request matches
    public function check_callback_secret($secret){
        $callback_secret = get_option("blockonomics_callback_secret");
        if ($callback_secret  && $callback_secret == $secret) {
            return true;
        }
        $this->log('check_callback_secret: secret mismatch, expected=' . substr($callback_secret, 0, 6) . '... got=' . substr($secret, 0, 6) . '...', 'error');
        exit(__("Error: secret does not match", 'blockonomics-bitcoin-payments'));
    }

    public function save_transaction($txid, $wc_order){
        $txid_meta_key = 'blockonomics_payments_txids';
        $txid_meta_value = $wc_order->get_meta($txid_meta_key);
        if (empty($txid_meta_value)){
            $wc_order->update_meta_data($txid_meta_key, $txid);
        }
        // when txid meta value is not empty and $txid is not in it 
        else if (strpos($txid_meta_value, $txid) === false){
            $wc_order->update_meta_data($txid_meta_key, $txid_meta_value.', '. $txid);
        }
        $wc_order->save();
    }

    // Record the expected amount as a custom field
    public function record_expected_satoshi($order_id, $crypto, $expected_satoshi){
        $wc_order = wc_get_order($order_id);
        $expected_satoshi_meta_key = 'blockonomics_expected_' . $crypto . '_amount';
        $formatted_amount = $this->fix_displaying_small_values($crypto, $expected_satoshi);
        $wc_order->update_meta_data( $expected_satoshi_meta_key, $formatted_amount );
        $wc_order->save();
    }

    // RBF: payer can still cancel it, so detected but never confirmed
    public function update_paid_amount($callback_status, $paid_satoshi, $order, $wc_order, $rbf = false){
        $network_confirmations = get_option("blockonomics_network_confirmation",2);
        if ($order['payment_status'] == 2) {
            return $order;
        }
        if ($callback_status >= $network_confirmations && !$rbf){
            $order['payment_status'] = 2;
            $order = $this->check_paid_amount($paid_satoshi, $order, $wc_order);
        } 
        else {
            // since $callback_status < $network_confirmations payment_status should be 1 i.e. payment in progress if payment is not already completed
            $order['payment_status'] = 1;
            /* translators: 1: crypto amount, 2: crypto code such as BTC */
            $note = sprintf(__('%1$s %2$s payment detected, awaiting confirmations.', 'blockonomics-bitcoin-payments'), $this->fix_displaying_small_values($order['crypto'], $paid_satoshi), strtoupper($order['crypto']));
            if ($this->is_on_hold_while_confirming() && $wc_order->get_status() === 'pending') {
                $wc_order->update_status('on-hold', $note);
            } elseif (empty($order['paid_satoshi'])) {
                $wc_order->add_order_note($note);
            }
            // Marks the payment as seen by Blockonomics
            $order['paid_satoshi'] = $paid_satoshi;
        }
        return $order;
    }

    /**
     * Atomically claim the final (status 2) transition for this payment row.
     * Two concurrent final callbacks can both pass the in-memory status check;
     * only the one whose guarded UPDATE affects a row may credit the order.
     */
    private function claim_final_status($order) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';
        $key = (strtolower($order['crypto']) === 'usdt') ? 'txid' : 'address';
        // the claim persists the paid amounts too: the winning callback's values
        // land atomically with the final status, and losers write nothing
        $claimed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name SET payment_status = 2, paid_satoshi = %s, paid_fiat = %s, txid = %s WHERE order_id = %d AND crypto = %s AND `$key` = %s AND payment_status < 2",
                $order['paid_satoshi'], $order['paid_fiat'], $order['txid'],
                $order['order_id'], $order['crypto'], $order[$key]
            )
        );
        if ($claimed === false) {
            // DB error, not a lost race — fail loudly so the server retries the callback
            $this->log('claim_final_status: DB error while claiming final status for order_id=' . $order['order_id'], 'error');
            status_header(500);
            exit(__("Error: could not update payment status", 'blockonomics-bitcoin-payments'));
        }
        return ($claimed === 1);
    }

    // Check for underpayment, overpayment or correct amount
    public function check_paid_amount($paid_satoshi, $order, $wc_order){
        $order['paid_satoshi'] = $paid_satoshi;
        $paid_amount_ratio = $paid_satoshi/$order['expected_satoshi'];
        $order['paid_fiat'] = number_format($order['expected_fiat']*$paid_amount_ratio,wc_get_price_decimals(),'.','');

        // The claim also persists paid amounts, so the row is up to date before
        // the email/note paths below run; losers of the claim write nothing
        if (!$this->claim_final_status($order)) {
            return $order;
        }

        $wc_order->add_order_note(__(wc_price($order['paid_fiat']). " paid via ".strtoupper($order['crypto'])." (Blockonomics).", 'blockonomics-bitcoin-payments'));
        $is_cancelled = $this->is_order_cancelled($wc_order);
        if ($this->is_order_underpaid($order)) {
            if ($is_cancelled){
                // Leave it to the merchant, don't ask the customer for the rest
                $wc_order->update_meta_data('_blockonomics_paid_after_cancel', 1);
                /* translators: 1: amount received, 2: order total */
                $wc_order->add_order_note(sprintf(__('Order was cancelled, but %1$s of %2$s has been received. Please refund the customer, or change the status to Pending payment to collect the rest.', 'blockonomics-bitcoin-payments'), wc_price($this->get_order_paid_fiat($order['order_id'])), wc_price($wc_order->get_total())));
                $wc_order->update_status('on-hold');
            }
            elseif ($this->is_partial_payments_active()){
                $wc_order->add_order_note(__( "Customer has been mailed invoice to pay the remaining amount. You can resend invoice from Order actions.", 'blockonomics-bitcoin-payments' ));
                $this->send_email_on_underpayment($order);
            }
            else {
                $wc_order->update_status('failed', __( "Order Underpaid.", 'blockonomics-bitcoin-payments'));
            }
        }
        else{
            $wc_order->payment_complete($order['txid']);
            if ($is_cancelled) {
                $wc_order->add_order_note(__('Payment was received after this order was cancelled. Please check the order before fulfilling it.', 'blockonomics-bitcoin-payments'));
            }
        }
        if ($order['crypto'] !== 'usdt' && $order['expected_satoshi'] < $paid_satoshi) {
            $wc_order->add_order_note(__( 'Paid amount more than expected.', 'blockonomics-bitcoin-payments' ));
        }
        return $order;
    }

    public function is_order_underpaid($order){
        // Return TRUE only if there has been a payment which is less than required.
        $underpayment_slack = ceil(floatval(get_option("blockonomics_underpayment_slack", 0))/100 * $order['expected_satoshi']);
        $is_order_underpaid = ($order['expected_satoshi'] - $underpayment_slack > $order['paid_satoshi'] && !empty($order['paid_satoshi']) && round((float) $order['paid_fiat'], wc_get_price_decimals()) < round((float) $order['expected_fiat'], wc_get_price_decimals())) ? TRUE : FALSE;
        return $is_order_underpaid;
    }

    // Process the blockonomics callback
    public function process_callback($secret, $crypto, $address, $status, $value, $txid, $rbf){
        $this->log('Callback received: crypto=' . $crypto . ' address=' . $address . ' status=' . $status . ' value=' . $value . ' txid=' . $txid . ' rbf=' . ($rbf ? 'true' : 'false'));
        $this->check_callback_secret($secret);

        if (strtolower($crypto) == "usdt"){
            $order = $this->get_order_by_txid($txid);
        }else{
            $order = $this->get_order_by_address($address);
        }
        $this->log('Callback: matched order_id=' . $order['order_id'] . ' crypto=' . $order['crypto'] . ' current_status=' . $order['payment_status']);

        $wc_order = wc_get_order($order['order_id']);

        if (empty($wc_order)) {
            $this->log('process_callback: WooCommerce order not found for order_id=' . $order['order_id'], 'error');
            exit(__("Error: Woocommerce order not found", 'blockonomics-bitcoin-payments'));
        }

        if ($order['payment_status'] != 2 && !empty($order['txid']) && $order['txid'] !== $txid) {
            $this->log('Callback: order_id=' . $order['order_id'] . ' txid ' . $order['txid'] . ' replaced by ' . $txid);
        }
        if ($rbf) {
            // https://insights.blockonomics.co/bitcoin-payments-can-now-easily-cancelled-a-step-forward-or-two-back/
            $this->log('Callback: RBF payment for order_id=' . $order['order_id'] . ' txid=' . $txid . ' detected only, payer can still replace or cancel it');
        }
        $order['txid'] = $txid;

        $order = $this->update_paid_amount($status, $value, $order, $wc_order, $rbf);
        $this->save_transaction($order['txid'], $wc_order);

        $this->update_order($order);
        $blockonomics_currencies = $this->getSupportedCurrencies();
        $selected_currency = $blockonomics_currencies[$order['crypto']];
        $wc_order->set_payment_method_title($selected_currency['name']);
        $wc_order->save();
    }

    // Send Invoice email to customer to pay remaining amount
    public function send_email_on_underpayment($order){
        $wc_email = WC()->mailer()->emails['WC_Email_Customer_Invoice'];
        $wc_email->settings['subject'] = __('Additional Payment Required for order #{order_number} on {site_title}', 'blockonomics-bitcoin-payments');
        $wc_email->settings['heading'] = __('Your payment was incomplete', 'blockonomics-bitcoin-payments');
        $wc_email->trigger($order['order_id']);
    }

    public function generate_qrcode_svg_element($data) {
        include_once plugin_dir_path(__FILE__) . 'qrcode.php';
        $codeText = sanitize_text_field($data);
        return QRcode::svg($codeText);
    } 

    /**
     * Encrypts a string using the application secret. This returns a hex representation of the binary cipher text
     *
     * @param  $input
     * @return string
     */
    public function encrypt_hash($input)
    {
        $encryption_algorithm = 'AES-128-CBC';
        $hashing_algorith = 'sha256';
        $secret = get_option('blockonomics_callback_secret');;
        $key = hash($hashing_algorith, $secret, true);
        $iv = substr($secret, 0, 16);

        $cipherText = openssl_encrypt(
            $input,
            $encryption_algorithm,
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        return bin2hex($cipherText);
    }

    /**
     * Decrypts a string using the application secret.
     *
     * @param  $hash
     * @return string
     */
    public function decrypt_hash($hash)
    {
        // prevent decrypt failing when $hash is not hex or has odd length
        if (!$this->is_valid_hash($hash)) {
            echo __("Error: Incorrect Hash. Hash cannot be validated.", 'blockonomics-bitcoin-payments');
            exit();
        }

        $decrypted = $this->decrypt_order_id($hash);
        if ($decrypted === false) {
            echo __("Error: Incorrect hash. Woocommerce order not found.", 'blockonomics-bitcoin-payments');
            exit();
        }

        return $decrypted;
    }

    public function is_valid_hash($hash)
    {
        return is_string($hash) && $hash !== '' && strlen($hash) % 2 === 0 && ctype_xdigit($hash);
    }

    // Returns the order id, or false if no order matches. Unlike decrypt_hash, doesn't exit
    public function decrypt_order_id($hash)
    {
        $encryption_algorithm = 'AES-128-CBC';
        $hashing_algorith = 'sha256';
        $secret = get_option('blockonomics_callback_secret');

        // we'll need the binary cipher
        $binaryInput = hex2bin($hash);
        $iv = substr($secret, 0, 16);
        $cipherText = $binaryInput;
        $key = hash($hashing_algorith, $secret, true);

        $decrypted = openssl_decrypt(
            $cipherText,
            $encryption_algorithm,
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decrypted === false || !ctype_digit($decrypted) || empty(wc_get_order((int) $decrypted))) {
            return false;
        }

        return (int) $decrypted;
    }

    /**
     * Get the payment row a txid is bound to, if any.
     *
     * @param string $txid The transaction ID to look up.
     * @return array|null Row with order_id and payment_status, or null.
     */
    function get_payment_by_txid($txid) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT order_id, payment_status FROM $table_name WHERE txid = %s",
                $txid
            ),
            ARRAY_A
        );
    }

    /**
     * Add a TXID to an existing order row, only if the txid is currently empty or null.
     *
     * @param int    $order_id The WooCommerce order ID.
     * @param string $crypto   The crypto code (e.g., BTC, ETH).
     * @param string $txid     The transaction ID to store.
     * @return bool True if updated, false otherwise.
     */
    function update_order_txhash($order_id, $crypto, $txid) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';

        // Empty-txid condition lives in the UPDATE itself so concurrent finishes cannot cross-bind
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name SET txid = %s WHERE order_id = %d AND crypto = %s AND (txid IS NULL OR txid = '')",
                $txid,
                $order_id,
                $crypto
            )
        );

        return ($updated === 1);
    }

    /**
     * Display a formatted error message and exit.
     *
     * @param string $msg      Main error message.
     * @param int    $order_id WooCommerce order ID.
     * @param string $txhash   Transaction hash.
     * @param string $extra    Extra error details (optional).
     */
    private function display_order_error($msg, $order_id, $txhash, $extra = '') {
        echo esc_html($msg) . ' Please contact support with your order id and transaction hash.<br/>';
        echo 'Order ID: ' . esc_html($order_id) . '<br/>';
        echo 'Transaction Hash: ' . esc_html($txhash) . '<br/>';
        if ($extra) {
            echo 'Error: ' . esc_html($extra) . '<br/>';
        }
    }

    /**
     * Start monitoring the token txhash on Blockonomics.
     *
     * @param int    $order_id WooCommerce order ID.
     * @param string $crypto   Crypto code (e.g., 'usdt').
     * @param string $txhash   Transaction hash to monitor.
     */
    public function process_token_order($order_id, $crypto, $txhash) {
        $wc_order = wc_get_order($order_id);
        $this->log('USDT txhash received: order_id=' . $order_id . ' txhash=' . $txhash);

        if (!is_string($txhash) || !preg_match(self::USDT_TXHASH_PATTERN, $txhash)) {
            $this->log('USDT txhash rejected: order_id=' . $order_id . ' invalid hash', 'error');
            $msg = __('Invalid transaction hash!', 'blockonomics-bitcoin-payments');
            $wc_order->add_order_note($msg);
            $this->display_order_error($msg, $order_id, $txhash);
            exit;
        }

        // Reject only when the hash is bound to a DIFFERENT order;
        // same-order re-submits (customer reloading the redirect URL) are idempotent
        $existing = $this->get_payment_by_txid($txhash);
        if ($existing && (int)$existing['order_id'] !== (int)$order_id) {
            $this->log('USDT txhash rejected: order_id=' . $order_id . ' hash already used by order_id=' . $existing['order_id'], 'error');
            $msg = __('Transaction already exists!', 'blockonomics-bitcoin-payments');
            $wc_order->add_order_note("$msg<br/>txhash: $txhash");
            $this->display_order_error($msg, $order_id, $txhash);
            exit;
        }

        if (!$existing) {
            if (!$this->update_order_txhash($order_id, $crypto, $txhash)) {
                // benign race: a parallel request of the same order may have just bound it
                $recheck = $this->get_payment_by_txid($txhash);
                if (!$recheck || (int)$recheck['order_id'] !== (int)$order_id) {
                    $this->log('USDT txhash rejected: order_id=' . $order_id . ' could not bind hash to the payment row', 'error');
                    $msg = __('Error updating transaction!', 'blockonomics-bitcoin-payments');
                    $wc_order->add_order_note("$msg<br/>txhash: $txhash");
                    $this->display_order_error($msg, $order_id, $txhash);
                    exit;
                }
                $existing = $recheck;
            }
        }
        if ($existing && $existing['payment_status'] > 0) {
            // Monitoring already active — nothing to redo
            return;
        }

        // Monitor transaction via Blockonomics API (first attempt, or retry after an earlier failure)
        $monitor = $this->monitor_txhash($txhash, $crypto);
        if ($monitor['code'] != 200) {
            $msg = __('Error monitoring transaction!', 'blockonomics-bitcoin-payments');
            $wc_order->add_order_note("$msg<br/>txhash: $txhash<br/>Error: " . $monitor['message']);
            $this->display_order_error($msg, $order_id, $txhash, $monitor['message']);
            exit;
        }

        $this->mark_monitoring_active($order_id, $crypto, $txhash);
        $this->save_transaction($txhash, $wc_order);
        $wc_order->add_order_note(__('Invoice will be automatically marked as paid on transaction confirm by the network. No further action is required.', 'blockonomics-bitcoin-payments'));
    }

    /**
     * Admin recovery: attach (or rebind) a USDT txhash to an order whose hash
     * never reached the plugin (window closed, external-wallet payment, gas
     * replacement). Never touches finalized rows.
     *
     * @param int    $order_id WooCommerce order ID.
     * @param string $txhash   Transaction hash supplied by the merchant.
     * @return array ['success' => string] or ['error' => string]
     */
    public function attach_txhash($order_id, $txhash) {
        $txhash = trim($txhash);
        if (!preg_match(self::USDT_TXHASH_PATTERN, $txhash)) {
            return array('error' => __('Invalid transaction hash.', 'blockonomics-bitcoin-payments'));
        }

        $row = $this->get_order_by_id_and_crypto($order_id, 'usdt');
        if (!$row) {
            return array('error' => __('No USDT payment found for this order.', 'blockonomics-bitcoin-payments'));
        }
        if ($row['payment_status'] == 2) {
            return array('error' => __('Payment is already finalized; hash not changed.', 'blockonomics-bitcoin-payments'));
        }

        $wc_order = wc_get_order($order_id);
        if ($wc_order && $wc_order->is_paid()) {
            return array('error' => __('Order is already paid; hash not changed.', 'blockonomics-bitcoin-payments'));
        }
        if ($row['txid'] !== $txhash) {
            $bound = $this->get_payment_by_txid($txhash);
            if ($bound) {
                return array('error' => __('This transaction hash is already used by another order.', 'blockonomics-bitcoin-payments'));
            }
            // one guarded UPDATE covers first-attach and rebind; the status guard
            // keeps a concurrent final callback from having its row rewritten.
            // A rebind starts over at 0 so a failed monitor of the new hash can be retried
            global $wpdb;
            $bound_ok = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}blockonomics_payments SET txid = %s, payment_status = 0 WHERE order_id = %d AND crypto = 'usdt' AND (txid IS NULL OR txid = '' OR txid = %s) AND payment_status < 2",
                    $txhash, $order_id, $row['txid']
                )
            );
            if ($bound_ok !== 1) {
                return array('error' => __('Could not attach the transaction hash.', 'blockonomics-bitcoin-payments'));
            }
            if (!empty($row['txid'])) {
                $wc_order->add_order_note('USDT txhash replaced: ' . $row['txid'] . ' &rarr; ' . $txhash);
            }
        }

        $monitor = $this->monitor_txhash($txhash, 'usdt');
        if ($monitor['code'] != 200) {
            return array('error' => __('Error monitoring transaction!', 'blockonomics-bitcoin-payments') . ' ' . $monitor['message']);
        }

        $this->mark_monitoring_active($order_id, 'usdt', $txhash);
        $this->save_transaction($txhash, $wc_order);
        return array('success' => __('Transaction hash attached. The order will complete automatically on network confirmation.', 'blockonomics-bitcoin-payments'));
    }

    /**
     * Submit a txhash to the monitor_tx API.
     *
     * @param string $txhash Transaction hash.
     * @param string $crypto Crypto code (e.g., 'usdt').
     * @return array ['code' => int, 'message' => string]
     */
    private function monitor_txhash($txhash, $crypto) {
        $post_data = array(
            'txhash' => $txhash,
            'crypto' => strtoupper($crypto),
        );
        $match_callback = $this->get_match_callback();
        if ($match_callback) {
            $post_data['match_callback'] = $match_callback;
        }

        $response = $this->post(self::BASE_URL . '/api/monitor_tx', $this->api_key, wp_json_encode($post_data), 8);
        if (is_wp_error($response)) {
            // request never got an HTTP response: timeout, DNS, blocked outgoing connection
            $code = 0;
            $message = $response->get_error_message();
        } else {
            $code = wp_remote_retrieve_response_code($response);
            $body_obj = json_decode(wp_remote_retrieve_body($response));
            $message = isset($body_obj->message) ? $body_obj->message : 'HTTP ' . $code;
        }
        if ($code != 200) {
            $this->log('monitor_tx failed: txhash=' . $txhash . ' code=' . $code . ' message=' . $message, 'error');
        }
        return array('code' => $code, 'message' => $message);
    }

    /**
     * Advance payment_status 0 -> 1 once monitoring is registered; guarded so
     * a callback that already advanced the row is never downgraded.
     */
    private function mark_monitoring_active($order_id, $crypto, $txhash) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'blockonomics_payments';
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name SET payment_status = 1 WHERE order_id = %d AND crypto = %s AND txid = %s AND payment_status = 0",
                $order_id,
                $crypto,
                $txhash
            )
        );
    }

}

