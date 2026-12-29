<?php

/**
 * Plugin Name:             WooCommerce Phone Number Validator
 * WC tested up to: 11.2.2
 * Plugin URI:              https://github.com/Open-WP-Club/WooCommerce-Phone-Number-Validator
 * Description:             Adds country-specific phone number validation to WooCommerce checkout
 * Version:                 1.3.0
 * Author:                  Open WP Club
 * Author URI:              https://openwpclub.com
 * License:                 GPL-2.0 License
 * Requires Plugins:        woocommerce
 * Requires at least:       6.8
 * Requires PHP:            8.2
 * Tested up to:            7.1.4
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:             woocommerce-phone-number-validator
 */

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

require_once plugin_dir_path(__FILE__) . 'countries.php';

class WC_Phone_Validator
{
  private $countries;

  public function __construct()
  {
    $this->countries = new WC_Phone_Validator_Countries();
    add_filter('woocommerce_settings_tabs_array', array($this, 'add_settings_tab'), 50);
    add_action('woocommerce_settings_tabs_phone_validator', array($this, 'settings_tab'));
    add_action('woocommerce_update_options_phone_validator', array($this, 'update_settings'));
    add_action('woocommerce_checkout_process', array($this, 'validate_phone_number'));
    // The block checkout does not run woocommerce_checkout_process.
    add_action('woocommerce_store_api_checkout_update_order_from_request', array($this, 'validate_block_checkout'), 10, 2);
    add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
    add_action('wp_ajax_bulk_validate_phone_numbers', array($this, 'bulk_validate_phone_numbers'));
  }

  public function add_settings_tab($settings_tabs)
  {
    $settings_tabs['phone_validator'] = __('Phone Validator', 'woocommerce-phone-number-validator');
    return $settings_tabs;
  }

  public function settings_tab()
  {
    woocommerce_admin_fields($this->get_settings());
    echo '<div class="wc-phone-validator-section">';
    $this->output_bulk_validation_section();
    echo '</div>';
  }

  public function update_settings()
  {
    woocommerce_update_options($this->get_settings());
  }

  public function get_settings()
  {
    return array(
      'section_title' => array(
        'name'     => __('Phone Number Validator Settings', 'woocommerce-phone-number-validator'),
        'type'     => 'title',
        'desc'     => '',
        'id'       => 'wc_phone_validator_section_title'
      ),
      'countries' => array(
        'name'     => __('Countries to Validate', 'woocommerce-phone-number-validator'),
        'type'     => 'multiselect',
        'options'  => $this->get_country_options(),
        'desc'     => __('Select countries for phone number validation. Choose "Worldwide" to validate all countries.', 'woocommerce-phone-number-validator'),
        'id'       => 'wc_phone_validator_countries',
        'class'    => 'wc-enhanced-select',
      ),
      'custom_regex' => array(
        'name'     => __('Custom Regex', 'woocommerce-phone-number-validator'),
        'type'     => 'text',
        'desc'     => __('Enter a custom regex pattern to use for validation (optional)', 'woocommerce-phone-number-validator'),
        'id'       => 'wc_phone_validator_custom_regex'
      ),
      'test_mode' => array(
        'name'     => __('Test Mode', 'woocommerce-phone-number-validator'),
        'type'     => 'checkbox',
        'desc'     => __('Enable test mode. When active, phone validation will only be applied to admin and shop manager user roles.', 'woocommerce-phone-number-validator'),
        'id'       => 'wc_phone_validator_test_mode'
      ),
      'section_end' => array(
        'title'    => __( 'Uninstall', 'woocommerce-phone-number-validator' ),
        'desc'     => __( 'Keep data when the plugin is deleted', 'woocommerce-phone-number-validator' ),
        'desc_tip' => __( 'When unticked, deleting the plugin from the Plugins screen also removes its settings and data.', 'woocommerce-phone-number-validator' ),
        'id'       => 'wc_phone_validator_keep_data',
        'type'     => 'checkbox',
        'default'  => 'no',
 ),
 array(
        'type' => 'sectionend',
        'id' => 'wc_phone_validator_section_end'
      )
    );
  }

  private function get_country_options()
  {
    $countries = WC()->countries->get_countries();
    $options = array('WORLDWIDE' => __('Worldwide (All Countries)', 'woocommerce-phone-number-validator'));
    return array_merge($options, $countries);
  }

  public function validate_phone_number()
  {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before woocommerce_checkout_process.
    $billing_phone = isset($_POST['billing_phone']) ? sanitize_text_field(wp_unslash($_POST['billing_phone'])) : '';
    $billing_country = isset($_POST['billing_country']) ? sanitize_text_field(wp_unslash($_POST['billing_country'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    $error = $this->phone_error($billing_phone, $billing_country);
    if ($error !== '') {
      wc_add_notice($error, 'error');
    }
  }

  /**
   * Validate the billing phone of a block checkout.
   *
   * @param WC_Order $order Order being placed
   */
  public function validate_block_checkout($order, $request = null)
  {
    $error = $this->phone_error($order->get_billing_phone(), $order->get_billing_country());
    if ($error !== '' && class_exists('\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) {
      throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('wc_phone_validator_invalid_phone', esc_html($error), 400);
    }
  }

  /**
   * The checkout error for a billing phone, or '' when it is acceptable.
   */
  private function phone_error($phone, $country)
  {
    if (get_option('wc_phone_validator_test_mode', 'no') === 'yes' && !current_user_can('manage_woocommerce')) {
      return ''; // Skip validation for non-admin users when in test mode
    }
    // An empty phone is the required-field check's business, not ours.
    if (trim((string) $phone) === '' || $country === '') {
      return '';
    }

    $valid_countries = (array) get_option('wc_phone_validator_countries', array());
    if (!in_array('WORLDWIDE', $valid_countries, true) && !in_array($country, $valid_countries, true)) {
      return '';
    }
    if ($this->is_valid_phone_number($phone, $country, get_option('wc_phone_validator_custom_regex', ''))) {
      return '';
    }

    $countries = WC()->countries->get_countries();
    /* translators: %s: country name */
    return sprintf(__('Please enter a valid phone number for %s.', 'woocommerce-phone-number-validator'), $countries[$country] ?? $country);
  }

  /**
   * Remove what people type between digits: spaces, dashes, dots and
   * brackets, and turn a leading 00 into +.
   */
  private static function normalize_phone($phone)
  {
    $phone = preg_replace('/[\s\-\.\(\)\/]+/u', '', (string) $phone);
    return preg_replace('/^00/', '+', $phone);
  }

  private function is_valid_phone_number($phone, $country, $custom_regex)
  {
    $phone = self::normalize_phone($phone);

    if (!empty($custom_regex)) {
      // An invalid custom pattern must not block every checkout.
      // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
      $result = @preg_match($custom_regex, $phone);
      if ($result !== false) {
        return $result === 1;
      }
    }

    $pattern = $this->countries->get_country_pattern($country);
    return $pattern ? preg_match($pattern, $phone) === 1 : true;
  }

  public function enqueue_admin_scripts($hook)
  {
    if ('woocommerce_page_wc-settings' !== $hook) {
      return;
    }
    wp_enqueue_script('wc-phone-validator-admin', plugins_url('assets/js/admin.js', __FILE__), array('jquery'), '1.4', true);
    wp_localize_script('wc-phone-validator-admin', 'wcPhoneValidator', array('nonce' => wp_create_nonce('wc_phone_validator_bulk')));
    wp_enqueue_style('wc-phone-validator-admin-style', plugins_url('assets/css/admin-style.css', __FILE__), array(), '1.1');
  }

  private function output_bulk_validation_section()
  {
?>
    <h2><?php echo esc_html(__('Bulk Phone Number Validation', 'woocommerce-phone-number-validator')); ?></h2>
    <p><?php echo esc_html(__('Click the button below to validate all user phone numbers.', 'woocommerce-phone-number-validator')); ?></p>
    <button id="bulk-validate-button" class="button button-secondary">
      <?php echo esc_html(__('Start Bulk Validation', 'woocommerce-phone-number-validator')); ?>
    </button>
    <div id="bulk-validation-results"></div>
<?php
  }

  public function bulk_validate_phone_numbers()
  {
    // The report lists every user's email and phone: shop managers only.
    check_ajax_referer('wc_phone_validator_bulk', 'nonce');
    if (!current_user_can('manage_woocommerce')) {
      wp_die('', '', array('response' => 403));
    }

    $users = get_users(array('fields' => array('ID', 'user_login', 'user_email')));
    $results = array(
      'valid' => 0,
      'invalid' => 0,
      'missing' => 0,
      'invalid_users' => array()
    );

    foreach ($users as $user) {
      $phone = get_user_meta($user->ID, 'billing_phone', true);
      $country = get_user_meta($user->ID, 'billing_country', true);

      if (empty($phone)) {
        $results['missing']++;
        $results['invalid_users'][] = array(
          'user_id' => $user->ID,
          'username' => $user->user_login,
          'email' => $user->user_email,
          'issue' => 'Missing phone number'
        );
      } elseif ($this->is_valid_phone_number($phone, $country, '')) {
        $results['valid']++;
      } else {
        $results['invalid']++;
        $results['invalid_users'][] = array(
          'user_id' => $user->ID,
          'username' => $user->user_login,
          'email' => $user->user_email,
          'phone' => $phone,
          'country' => $country,
          'issue' => 'Invalid phone number'
        );
      }
    }

    $output = sprintf(
      /* translators: 1: valid numbers, 2: invalid numbers, 3: missing numbers */
      __('Validation complete. Valid numbers: %1$d, Invalid numbers: %2$d, Missing numbers: %3$d', 'woocommerce-phone-number-validator'),
      $results['valid'],
      $results['invalid'],
      $results['missing']
    );

    if (!empty($results['invalid_users'])) {
      $output .= '<h3>' . esc_html__('Users with Invalid or Missing Phone Numbers:', 'woocommerce-phone-number-validator') . '</h3>';
      $output .= '<table class="wp-list-table widefat fixed striped">';
      $output .= '<thead><tr><th>User ID</th><th>Username</th><th>Email</th><th>Phone</th><th>Country</th><th>Issue</th></tr></thead><tbody>';
      foreach ($results['invalid_users'] as $invalid) {
        $output .= sprintf(
          '<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
          $invalid['user_id'],
          esc_html($invalid['username']),
          esc_html($invalid['email']),
          isset($invalid['phone']) ? esc_html($invalid['phone']) : '-',
          isset($invalid['country']) ? esc_html($invalid['country']) : '-',
          esc_html($invalid['issue'])
        );
      }
      $output .= '</tbody></table>';
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every value in the table is escaped above.
    echo $output;
    wp_die();
  }
}

function wc_phone_validator_init()
{
  if (class_exists('WooCommerce')) {
    new WC_Phone_Validator();
  }
}
add_action('plugins_loaded', 'wc_phone_validator_init');

// The plugin never reads or writes orders, so it works with High-Performance Order Storage.
add_action(
    'before_woocommerce_init',
    static function () {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        }
    }
);
