<?php
/**
 * Blockonomics Admin Setup Page
 *
 * Handles the admin setup page UI and form processing
 */
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

function blockonomics_setup_page() {
    $setup = new Blockonomics_Setup();
    // Check if form is submitted
    if (isset($_POST['submit'])) {
        if (!isset($_POST['blockonomics_setup_nonce']) || !wp_verify_nonce($_POST['blockonomics_setup_nonce'], 'blockonomics_setup_action')) {
            wp_die('Security check failed');
        }

        // Store the submitted API key
        $api_key = isset($_POST['blockonomics_api_key']) ? sanitize_text_field($_POST['blockonomics_api_key']) : '';
        if (empty($api_key)) {
            $error_message = 'Please enter your API key';
        } else {
            $result = $setup->validate_api_key($api_key);

            if (isset($result['error'])) {
                $error_message = $result['error'];
                $wallet_required = ($result['error_code'] ?? '') === 'wallet_required';
            } else {
                // API key is valid and has wallets
                // Check store setup
                $store_result = $setup->check_store_setup();
                if (isset($store_result['needs_store'])) {
                    wp_redirect(admin_url('admin.php?page=blockonomics-setup&step=2'));
                    exit;
                } else if (isset($store_result['success'])) {
                    wp_redirect(admin_url('admin.php?page=blockonomics-setup&step=2&setup_complete=1'));
                    exit;
                } else {
                    $error_message = $store_result['error'];
                }
            }
        }
    }
    // The merchant has added the store on Blockonomics
    if (isset($_POST['submit_store'])) {
        if (!isset($_POST['blockonomics_setup_nonce']) || !wp_verify_nonce($_POST['blockonomics_setup_nonce'], 'blockonomics_setup_action')) {
            wp_die('Security check failed');
        }

        $result = $setup->check_store_setup();

        if (isset($result['error'])) {
            $store_error = $result['error'];
        } else {
            wp_redirect(admin_url('admin.php?page=blockonomics-setup&step=2&setup_complete=1'));
            exit;
        }
    }

    // Keep the submitted value on failed validation instead of reverting to the stored key
    $api_key = isset($_POST['blockonomics_api_key'])
        ? sanitize_text_field(wp_unslash($_POST['blockonomics_api_key']))
        : get_option('blockonomics_api_key', '');
    $current_step = isset($_GET['step']) ? intval($_GET['step']) : 1;
    // A key that was not accepted stays on the key screen, whatever step the link has
    if (empty($api_key) || isset($error_message)) {
        $current_step = 1;
    }

    // Wizard stage: 1 = connect account, 2 = store setup, 3 = ready
    $wizard_stage = 1;
    if ($current_step != 1) {
        // Ready only right after a check that passed: a failed one may already have saved the store's cryptos
        $wizard_stage = (isset($_GET['setup_complete']) && !isset($store_error) && get_option('blockonomics_enabled_cryptos')) ? 3 : 2;
    }
    $wizard_steps = array(1 => 'Connect account', 2 => 'Store setup', 3 => 'Ready');
    $logo_url = plugins_url('../img/blockonomics_logo_black.svg', __FILE__);
    ?>
    <div class="wrap">
        <div class="bnomics-welcome-header">
            <!-- Empty h1 tag is required for UI consistency -->
            <h1></h1>
        </div>
        <div class="bnomics-progress-bar">
            <?php foreach ($wizard_steps as $step_num => $step_label): ?>
                <?php if ($step_num > 1): ?>
                    <div class="bnomics-progress-line<?php echo $wizard_stage >= $step_num ? ' filled' : ''; ?>"></div>
                <?php endif; ?>
                <div class="bnomics-progress-step<?php echo $wizard_stage > $step_num ? ' done' : ($wizard_stage == $step_num ? ' active' : ''); ?>"<?php echo $wizard_stage == $step_num ? ' aria-current="step"' : ''; ?>>
                    <span class="bnomics-progress-circle"><?php echo $wizard_stage > $step_num ? '&#10003;' : $step_num; ?></span>
                    <span class="bnomics-progress-label"><?php echo esc_html($step_label); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="blockonomics-setup-wizard">
            <?php if ($current_step == 1): ?>
                <div class="bnomics-wizard-heading">
                    <h2>Get started with Blockonomics</h2>
                    <div class="blockonomics-logo">
                        <img src="<?php echo esc_url($logo_url); ?>" alt="Blockonomics Logo">
                    </div>
                </div>
                <ol>
                    <li><a href="https://www.blockonomics.co/register" target="_blank">Sign up</a> to Blockonomics</li>
                    <li>Add a <a href="https://www.blockonomics.co/dashboard#/wallet" target="_blank">Wallet</a></li>
                    <li>Copy your <a href="https://www.blockonomics.co/dashboard#/store" target="_blank">API Key</a> and click Continue</li>
                </ol>
                <form method="post" action="" id="bnomics-setup-form">
                    <?php wp_nonce_field('blockonomics_setup_action', 'blockonomics_setup_nonce'); ?>
                    <label class="screen-reader-text" for="blockonomics_api_key">API Key</label>
                    <input type="text"
                           name="blockonomics_api_key"
                           id="blockonomics_api_key"
                           value="<?php echo esc_attr($api_key); ?>"
                           placeholder="Enter your API Key"
                           autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false"
                           <?php echo isset($error_message) ? 'aria-describedby="bnomics-api-key-message"' : ''; ?>
                           style="width: 100%;">
                    <?php if (!empty($wallet_required)): ?>
                        <p class="bnomics-wallet-required" id="bnomics-api-key-message">
                            <span>No wallet on this account yet</span>
                            <a href="https://www.blockonomics.co/dashboard#/wallet" target="_blank" class="button">Add a wallet</a>
                        </p>
                    <?php elseif (isset($error_message)): ?>
                        <p class="bnomics-error-message" id="bnomics-api-key-message"><?php echo wp_kses_post($error_message); ?></p>
                    <?php endif; ?>
                    <p class="bnomics-error-message" id="api-key-error" style="display: none;">Please enter your API key</p>
                    <?php submit_button(empty($wallet_required) ? 'Continue' : 'Check again', 'primary', 'submit', false); ?>
                </form>
                <script>
                    document.getElementById('bnomics-setup-form').addEventListener('submit', function(e) {
                        const apiKey = document.getElementById('blockonomics_api_key').value.trim();
                        const errorElement = document.getElementById('api-key-error');
                        if (apiKey === '') {
                            e.preventDefault();
                            errorElement.style.display = 'block';
                            return false;
                        }
                        errorElement.style.display = 'none';
                    });
                </script>
            <?php else: ?>
                <?php if ($wizard_stage == 2): ?>
                    <!-- Add Store Screen: the merchant adds the store on Blockonomics -->
                    <div class="bnomics-wizard-heading">
                        <h2>Add your store</h2>
                        <div class="blockonomics-logo">
                            <img src="<?php echo esc_url($logo_url); ?>" alt="Blockonomics Logo">
                        </div>
                    </div>
                    <ol>
                        <li>Copy the callback URL below</li>
                        <li><a href="https://www.blockonomics.co/dashboard#/store" target="_blank">Add a store</a> on Blockonomics with this callback URL and click Continue</li>
                    </ol>
                    <form method="post" action="">
                        <?php wp_nonce_field('blockonomics_setup_action', 'blockonomics_setup_nonce'); ?>
                        <input type="text"
                               id="bnomics-callback-url"
                               value="<?php echo esc_attr(Blockonomics::get_callback_url()); ?>"
                               aria-label="Callback URL"
                               <?php echo isset($store_error) ? 'aria-describedby="bnomics-store-error"' : ''; ?>
                               readonly
                               data-copy>
                        <?php if (isset($store_error)): ?>
                            <p class="bnomics-error-message" id="bnomics-store-error"><?php echo wp_kses_post($store_error); ?></p>
                        <?php endif; ?>
                        <?php submit_button('Continue', 'primary', 'submit_store', false); ?>
                    </form>
                <?php else: ?>
                    <!-- Final Success Screen -->
                    <?php $currencies = (new Blockonomics())->getSupportedCurrencies(); ?>
                    <div class="bnomics-wizard-heading">
                        <div>
                            <h3>Success!</h3>
                            <p class="bnomics-success-store">
                                <strong><?php echo esc_html(get_option('blockonomics_store_name') ?: get_option('blogname')); ?></strong> can now accept
                                <?php foreach (explode(',', get_option('blockonomics_enabled_cryptos', '')) as $code): ?>
                                    <?php if (isset($currencies[$code])): ?>
                                        <img src="<?php echo esc_url(plugins_url('../img/' . $code . '.svg', __FILE__)); ?>" alt="<?php echo esc_attr($currencies[$code]['name']); ?>">
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </p>
                        </div>
                        <div class="blockonomics-logo">
                            <img src="<?php echo esc_url($logo_url); ?>" alt="Blockonomics Logo">
                        </div>
                    </div>
                    <p><a href="<?php echo admin_url('admin.php?page=wc-settings&tab=checkout&section=blockonomics'); ?>" class="button button-primary">Done</a></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
