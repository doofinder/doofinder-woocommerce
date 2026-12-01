<?php
/**
 * Step 1 of the wizard
 *
 * @package Doofinder\WP\Setup_Wizard
 */

namespace Doofinder\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$df_error = $df_error ?? false;

use Doofinder\WP\Settings;
use Doofinder\WP\Setup_Wizard;

/**
 * What is $this in this context?
 *
 * @var Setup_Wizard $this The Setup Wizard object.
 */

$sectors = array(
	__( 'Automotive', 'doofinder-for-woocommerce' )       => 'autos',
	__( 'Beauty & Cosmetics', 'doofinder-for-woocommerce' ) => 'beauty',
	__( 'Childcare', 'doofinder-for-woocommerce' )        => 'childcare',
	__( 'Electronics & Technology', 'doofinder-for-woocommerce' ) => 'technology',
	__( 'Fashion', 'doofinder-for-woocommerce' )          => 'fashion',
	__( 'Food & Beverage', 'doofinder-for-woocommerce' )  => 'food',
	__( 'Home & Garden', 'doofinder-for-woocommerce' )    => 'home',
	__( 'Industrial & Business Supplies', 'doofinder-for-woocommerce' ) => 'industrial',
	__( 'Jewelry & Luxury', 'doofinder-for-woocommerce' ) => 'jewelry',
	__( 'Media & Entertainment', 'doofinder-for-woocommerce' ) => 'media',
	__( 'Pets', 'doofinder-for-woocommerce' )             => 'pets',
	__( 'Pharma', 'doofinder-for-woocommerce' )           => 'pharma',
	__( 'Sports & Outdoor Activities', 'doofinder-for-woocommerce' ) => 'sport',
	__( 'Toys, Games & Hobbies', 'doofinder-for-woocommerce' ) => 'toys',
	__( 'Other', 'doofinder-for-woocommerce' )            => 'others',
);

$selected_sector = Settings::get_sector( '' )

?>
<form action="<?php echo esc_url( Setup_Wizard::get_url( array( 'step' => '1' ) ) ); ?>" method="post">
	<div class="df-setup-step__actions">
		<select id="sector-select" name="sector" required>
			<option value="" selected disabled hidden> - <?php esc_html_e( 'Choose a sector', 'doofinder-for-woocommerce' ); ?> - </option>
			<?php
			foreach ( $sectors as $sector => $key ) {
				$is_selected = false;
				if ( $selected_sector === $key ) {
					$is_selected = true;
				}
				?>
				<option value="<?php echo esc_attr( $key ); ?>"
											<?php
											if ( $is_selected ) :
												?>
					selected="selected"<?php endif; ?>><?php echo esc_html( $sector ); ?></option>
				<?php
			}
			?>
		</select>
		<button type="submit"><?php esc_html_e( 'Next', 'doofinder-for-woocommerce' ); ?></button>
		<input type="hidden" id="process-step-input" name="process-step" value="1" />
		<input type="hidden" id="next-step-input" name="next-step" value="2" />
	</div>
</form>
