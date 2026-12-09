<?php
/**
 * 2nd step of the wizard
 *
 * @package Doofinder\WP\Setup_Wizard
 */

namespace Doofinder\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$df_error = $df_error ?? false;

use Doofinder\WP\Setup_Wizard;

/**
 * What is $this in this context?
 *
 * @var Setup_Wizard $this The Setup Wizard object.
 */
?>

<div class="df-setup-step__actions">
	<a class="button button-primary open-window" data-type="login" href="#"><?php esc_html_e( 'Log in', 'doofinder-for-woocommerce' ); ?></a>
	<a class="button button-primary open-window" data-type="signup" href="#"><?php esc_html_e( 'Sign up', 'doofinder-for-woocommerce' ); ?></a>
</div>

<div class="errors-wrapper doofinder-for-wc-indexing-error" style="display:none">
	<h3 style="color: #cc0000;"><?php esc_html_e( 'An error occurred during the installation process.', 'doofinder-for-woocommerce' ); ?></h3>
	<p style="color: #cc0000;"><?php esc_html_e( 'Please contact our support team on', 'doofinder-for-woocommerce' ); ?> 
	<a href="https://admin.doofinder.com/admin/support" target="_blank" rel="noopener noreferrer">https://admin.doofinder.com/admin/support</a></p>
</div>
