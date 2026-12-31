<?php
/**
 * Blockonomics Setup Wizard
 *
 * Handles the intial setup wizard functionality for Blockonomics plugin
 */
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class Blockonomics_Setup {
    private function connection_error($context, $error) {
        wc_get_logger()->error($context . ': ' . $error->get_error_message(), array('source' => 'blockonomics'));

        return array(
            'error' => __('Could not reach Blockonomics. Please check your connection and try again.', 'blockonomics-bitcoin-payments')
        );
    }

    private function response_error($response, $context, $fallback_message) {
        if (is_wp_error($response)) {
            return $this->connection_error($context, $response);
        }

        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code === 200) {
            return null;
        }

        if ($response_code === 401) {
            return array('error' => __('API Key is incorrect', 'blockonomics-bitcoin-payments'));
        }

        if ($response_code === 429 || ($response_code >= 500 && $response_code < 600)) {
            return array(
                'error' => __('Blockonomics is temporarily unavailable. Please try again in a few minutes.', 'blockonomics-bitcoin-payments')
            );
        }

        return array('error' => $fallback_message);
    }

    // Check if API key is valid and has wallets
    public function validate_api_key($api_key) {
        $response = wp_remote_get(Blockonomics::BASE_URL . '/api/v2.1/wallets', array(
            'headers' => array('Authorization' => 'Bearer ' . $api_key),
            'timeout' => 8
        ));

        $error = $this->response_error(
            $response,
            'Setup wizard wallet lookup failed',
            __('Could not verify API key', 'blockonomics-bitcoin-payments')
        );
        if ($error) {
            return $error;
        }

        $response_data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($response_data) || !isset($response_data['data']) || !is_array($response_data['data'])) {
            return array('error' => __('Could not verify API key', 'blockonomics-bitcoin-payments'));
        }

        if (empty($response_data['data'])) {
            return array(
                'error' => __('Please create a Wallet', 'blockonomics-bitcoin-payments'),
                'error_code' => 'wallet_required'
            );
        }

        update_option('blockonomics_api_key', $api_key);

        return array('success' => true);
    }

    // The merchant adds the store on Blockonomics, the wizard only runs the Test Setup checks on it
    public function check_store_setup() {
        $result = (new Blockonomics)->testSetup();

        if (isset($result['needs_store'])) {
            // Forget a store saved earlier, its cryptos must not stay at checkout
            delete_option('blockonomics_store_name');
            delete_option('blockonomics_enabled_cryptos');
            $result['error'] = __('No store found with this callback URL. Please add it to your store.', 'blockonomics-bitcoin-payments');
            return $result;
        }

        if (isset($result['error_messages'])) {
            return array('error' => implode('<br>', $result['error_messages']));
        }

        if (isset($result['error'])) {
            return $result;
        }

        $this->enable_gateway();

        return array('success' => true);
    }

    private function enable_gateway() {
        $settings = get_option('woocommerce_blockonomics_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }

        $settings['enabled'] = 'yes';
        update_option('woocommerce_blockonomics_settings', $settings);
    }
}
