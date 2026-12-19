<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Decide whether the review notice should be shown on the current admin page.
 * It shows on the Dashboard once the store has received 30 confirmed payments.
 * blockonomics_review_show_after: time before which the notice is snoozed, or 'done' to never show it again.
 * blockonomics_review_responses: how many times the merchant has responded to the notice.
 */
function blockonomics_review_notice_is_due() {
    if (!current_user_can('manage_options')) {
        return false;
    }

    $show_after = get_option('blockonomics_review_show_after');
    if ($show_after === 'done' || ($show_after !== false && time() < (int) $show_after)) {
        return false;
    }

    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'dashboard') {
        return false;
    }

    global $wpdb;
    $payments = (int) $wpdb->get_var("SELECT COUNT(DISTINCT order_id) FROM {$wpdb->prefix}blockonomics_payments WHERE payment_status = 2");
    return $payments >= 30;
}

// Load the notice styles and script early enough to be printed in the page head
function blockonomics_review_notice_assets() {
    if (!blockonomics_review_notice_is_due()) {
        return;
    }

    $version = get_plugin_data(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'blockonomics-woocommerce.php')['Version'];
    wp_enqueue_style('bnomics-review-notice', plugins_url('../css/review-notice.css', __FILE__), array(), $version);
    wp_enqueue_script('bnomics-review-notice', plugins_url('../js/review-notice.js', __FILE__), array(), $version, true);
    wp_localize_script('bnomics-review-notice', 'bnomicsReview', array(
        'ajaxurl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('blockonomics_review')
    ));
}
add_action('admin_enqueue_scripts', 'blockonomics_review_notice_assets');

// Ask the merchant for a wordpress.org review on the Dashboard
function blockonomics_review_notice() {
    if (!blockonomics_review_notice_is_due()) {
        return;
    }

    $logo_url = plugins_url('../img/logo.png', __FILE__);
    ?>
<div id="bnomics-review-notice" class="notice is-dismissible">
    <img class="bnomics-review-logo" src="<?php echo esc_url( $logo_url ); ?>" alt="Blockonomics">
    <div class="bnomics-review-body">
        <p class="bnomics-review-text">
            <?php esc_html_e( "Hey, you've received over 30 payments with Blockonomics, that's awesome!", 'blockonomics-bitcoin-payments' ); ?><br>
            <?php esc_html_e( "If it's been useful, would you consider leaving us a 5-star review?", 'blockonomics-bitcoin-payments' ); ?>
        </p>
        <div class="bnomics-review-links">
            <a href="https://wordpress.org/support/plugin/blockonomics-bitcoin-payments/reviews/?filter=5#new-post" target="_blank" rel="noopener" data-action="done"><?php esc_html_e( 'Yes, you deserve it', 'blockonomics-bitcoin-payments' ); ?></a>
            <button type="button" class="button-link" data-action="later"><?php esc_html_e( 'No, maybe later', 'blockonomics-bitcoin-payments' ); ?></button>
            <button type="button" class="button-link" data-action="done"><?php esc_html_e( 'I already did', 'blockonomics-bitcoin-payments' ); ?></button>
        </div>
    </div>
</div>
    <?php
}
add_action('admin_notices', 'blockonomics_review_notice');

// Save what the merchant chose on the review notice
function blockonomics_review_notice_ajax() {
    check_ajax_referer('blockonomics_review', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }

    $review_action = isset($_POST['review_action']) ? sanitize_text_field(wp_unslash($_POST['review_action'])) : '';
    $responses = (int) get_option('blockonomics_review_responses', 0) + 1;
    update_option('blockonomics_review_responses', $responses);

    // Review left, or the 3rd response: never show again. Anything else: snooze for 14 days.
    if ($review_action === 'done' || $responses >= 3) {
        update_option('blockonomics_review_show_after', 'done');
    } else {
        update_option('blockonomics_review_show_after', time() + 14 * DAY_IN_SECONDS);
    }
    wp_send_json_success();
}
add_action('wp_ajax_blockonomics_review', 'blockonomics_review_notice_ajax');
