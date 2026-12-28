<?php
/**
 * DooFinder Renderers methods.
 *
 * @package Doofinder\WP\Settings
 */

namespace Doofinder\WP\Settings;

use Doofinder\WP\Api\Store_Api;
use Doofinder\WP\Config;
use Doofinder\WP\Multilanguage\Language_Plugin;
use Doofinder\WP\Multilanguage\No_Language_Plugin;
use Doofinder\WP\Reset_Credentials;
use Doofinder\WP\Settings;
use Doofinder\WP\Setup_Wizard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contains all methods used to render the admin panel HTML.
 *
 * @property Language_Plugin $language
 */
trait Renderers {


	/**
	 * Display form for DooFinder settings page.
	 *
	 * If language plugin is active, but no language is selected we'll prompt the user
	 * to select a language instead of displaying settings.
	 *
	 * @since 1.0.0
	 */
	private function render_html_settings_page() {
		if ( ( $this->language instanceof No_Language_Plugin ) || $this->language->get_active_language() ) {
			$this->render_html_settings();

			return;
		}

		$this->render_html_pick_language_prompt();
	}

	/**
	 * Display the tabs.
	 */
	private function render_html_tabs() {
		// URL to the current page, but without GET for the nav item.
		$base_url = add_query_arg(
			'page',
			self::$top_level_menu,
			admin_url( 'admin.php' )
		);

		if ( count( self::$tabs ) > 1 ) :
			?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( self::$tabs as $id => $options ) : ?>
					<?php

					$current_tab_url = add_query_arg( 'tab', $id, $base_url );

					$is_active = false;
					if (
						// Current tab is selected.
						( isset( $_GET['tab'] ) && $_GET['tab'] === $id )

						// No tab is selected, and current tab is the first one.
						|| ( ! isset( $_GET['tab'] ) && array_keys( self::$tabs )[0] === $id )
					) {
						$is_active = true;
					}

					?>

					<a href="<?php echo esc_url( $current_tab_url ); ?>" class="nav-tab 
										<?php
										if ( $is_active ) :
											?>
						nav-tab-active<?php endif; ?>">
						<?php echo esc_html( $options['label'] ); ?>
					</a>

				<?php endforeach; ?>
			</nav>

			<?php
		endif;
	}

	/**
	 * Display the settings.
	 */
	private function render_html_settings() {
		// Only users that have access to wp settings can view this form.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_GET['force_normalization'] ) ) {
			echo '<h1>Force Normalization</h1>';
			$store_api = new Store_Api();
			$store_api->normalize_store_and_indices();
		}

		// add update messages if doesn't exist.
		$errors = get_settings_errors( 'doofinder_for_wp_messages' );

		if ( isset( $_GET['settings-updated'] ) && ! $this->in_2d_array( 'doofinder_for_wp_message', $errors ) ) {
			add_settings_error(
				'doofinder_for_wp_messages',
				'doofinder_for_wp_message',
				__( 'Settings Saved', 'doofinder-for-woocommerce' ),
				'updated'
			);
		}

		// show error/update messages.
		settings_errors( 'doofinder_for_wp_messages' );
		get_settings_errors( 'doofinder_for_wp_messages' );

		?>

		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php $this->render_html_tabs(); ?>

			<form id="df-settings-form" action="options.php" method="post">
				<?php

				settings_fields( self::$top_level_menu );
				$this->render_html_current_tab_id();
				do_settings_sections( self::$top_level_menu );
				submit_button( 'Save Settings' );

				?>
			</form>

			<?php
			if ( ! isset( $_GET['tab'] ) || 'authentication' === $_GET['tab'] ) {
				if ( in_array( 'administrator', wp_get_current_user()->roles, true ) ) {
					echo wp_kses_post( Reset_Credentials::get_configure_via_reset_credentials_button_html() );
				}
				echo wp_kses_post( Setup_Wizard::get_configure_via_setup_wizard_button_html() );
			}

			?>
		</div>

		<?php
	}

	/**
	 * Prompt the user to select a language.
	 */
	private function render_html_pick_language_prompt() {
		?>

		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<div class="notice notice-error">
				<p>
				<?php
				esc_html_e(
					'You have a multi-language plugin installed. Please choose language first to configure Doofinder.',
					'doofinder-for-woocommerce'
				);
				?>
					</p>
			</div>
		</div>

		<?php
	}

	/**
	 * Renders the hidden input containing the information which tab
	 * is currently selected.
	 *
	 * We need to render the same group of settings when displaying
	 * them to the user (via GET) and when processing the save action
	 * (POST), otherwise validation will fail. Since we cannot know
	 * from which tab the data was posted (there's not GET variables
	 * in POST request), we'll submit it in the hidden field.
	 */
	private function render_html_current_tab_id() {
		$selected_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : array_keys( self::$tabs )[0];

		?>

		<input type="hidden" name="doofinder_for_wp_selected_tab" value="<?php echo esc_attr( htmlspecialchars( $selected_tab ) ); ?>">

		<?php
	}

	/**
	 * Print HTML for the "API Key" option.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_api_key( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		?>

		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'The secret token is used to authenticate requests. Don`t need to use prefixes like eu1-, us1-...',
			'doofinder-for-woocommerce'
		);
		?>
												</span></span>
		<input type="text" name="<?php echo esc_attr( $option_name ); ?>" class="widefat" 
											<?php
											if ( $saved_value ) :
												?>
			value="<?php echo esc_attr( htmlspecialchars( $saved_value ) ); ?>" <?php endif; ?>>

		<?php
	}

	/**
	 * Print HTML for the "API Host" option.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_zone_select( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		$key_eu = 'eu1';
		$key_us = 'us1';
		$key_ap = 'ap1';

		?>

		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'The region in which you are registered in doofinder',
			'doofinder-for-woocommerce'
		);
		// Allow `<option>` and its attributes in `wp_kses()` function.
		$kses_args = array(
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
		?>
												</span></span>

		<select name="<?php echo esc_attr( $option_name ); ?>" class="widefat">
			<option> - Select a region - </option>
			<?php
			$selected_eu = $saved_value === $key_eu ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_eu ) . ' "' . $selected_eu . '> Europe -  ' . strtoupper( $key_eu ) . '  </option>', $kses_args );
			$selected_us = $saved_value === $key_us ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_us ) . ' "' . $selected_us . '> USA -  ' . strtoupper( $key_us ) . '  </option>', $kses_args );
			$selected_ap = $saved_value === $key_ap ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_ap ) . ' "' . $selected_ap . '> Asia-Pacific -  ' . strtoupper( $key_ap ) . '  </option>', $kses_args );
			?>
		</select>
		<?php
	}

	/**
	 * Print HTML for the "API Host" option.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_dooplugins_host( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		$key_eu = 'https://eu1-plugins.doofinder.com';
		$key_us = 'https://us1-plugins.doofinder.com';
		$key_ap = 'https://ap1-plugins.doofinder.com';

		// Allow `<option>` and its attributes in `wp_kses()` function.
		$kses_args = array(
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);

		?>

		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'The host for plugins must contain point to the server where you have registered.',
			'doofinder-for-woocommerce'
		);
		?>
												</span></span>

		<select name="<?php echo esc_attr( $option_name ); ?>" class="widefat">
			<?php
			$selected_eu = $saved_value === $key_eu ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_eu ) . ' "' . $selected_eu . '> Europa -  ' . $key_eu . '  </option>', $kses_args );
			$selected_us = $saved_value === $key_us ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_us ) . ' "' . $selected_us . '> USA -  ' . $key_us . '  </option>', $kses_args );
			$selected_ap = $saved_value === $key_ap ? ' selected ' : '';
			echo wp_kses( '<option value=" ' . esc_attr( $key_ap ) . ' "' . $selected_ap . '> Asia-Pacific -  ' . $key_ap . '  </option>', $kses_args );
			?>
		</select>
		<?php
	}

	/**
	 * Print HTML for the "Search engine hash" option.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_search_engine_hash( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		?>

		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'The Hash id of a search engine in your Doofinder Account.',
			'doofinder-for-woocommerce'
		);
		?>
												</span></span>

		<div style="display: flex; align-items: center; gap: 8px;">
			<input type="text" name="<?php echo esc_attr( $option_name ); ?>" id="doofinder-search-engine-hash" class="widefat" style="flex: 1;" <?php echo $saved_value ? 'readonly="readonly"' : ''; ?>
												<?php
												if ( $saved_value ) :
													?>
				value="<?php echo esc_attr( htmlspecialchars( $saved_value ) ); ?>" <?php endif; ?>>

			<?php if ( ! $saved_value ) : ?>
				<button type="button" id="doofinder-create-search-engine" class="button-secondary" style="white-space: nowrap;" data-lang="<?php echo esc_attr( (string) $this->language->get_active_language() ); ?>">
					<?php esc_html_e( 'Create Search Engine', 'doofinder-for-woocommerce' ); ?>
				</button>
				<span class="spinner" id="doofinder-create-search-engine-spinner" style="float: none; margin: 0;"></span>
			<?php endif; ?>
		</div>

		<span class="create-search-engine-result-wrapper"></span>

		<?php
	}

	/**
	 * Print HTML for the "API Host" option.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_update_on_save( $option_name ) {
		$saved_value = Settings::get_update_on_save();
		$schedules   = wp_get_schedules();
		// Sort by interval.
		uasort(
			$schedules,
			function ( $a, $b ) {
				return $a['interval'] - $b['interval'];
			}
		);

		// Allow `<option>` and its attributes in `wp_kses()` function.
		$kses_args = array(
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
		?>

		<span class="doofinder-tooltip">
			<span>
				<?php esc_html_e( 'Configure how often changes will be sent to Doofinder. It will only be executed if there are changes.', 'doofinder-for-woocommerce' ); ?>
			</span>
		</span>
		<select name="<?php echo esc_attr( $option_name ); ?>" class="widefat">
			<?php
			foreach ( $schedules as $key => $schedule ) {
				if ( strpos( $key, 'wp_doofinder' ) === 0 ) {
					$selected = $saved_value === $key ? " selected='selected' " : '';
					echo wp_kses( '<option value="' . esc_attr( $key ) . '" ' . $selected . '>' . esc_html( $schedule['display'] ) . '</option>', $kses_args );
				}
			}
			?>
		</select>
		<?php
		if ( Settings::is_update_on_save_enabled() ) :
			?>
				<a id="force-update-on-save" href="#" class="button-secondary update-on-save-btn update-icon">
					<span class="dashicons dashicons-update"></span>
					<?php esc_html_e( 'Update now!', 'doofinder-for-woocommerce' ); ?>
				</a>
		<?php endif; ?>
		<span class="update-result-wrapper"></span>
		<?php
	}

	/**
	 * Render a checkbox allowing user to enable / disable the JS layer.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_enable_js_layer( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		?>
		<span class="doofinder-tooltip">
			<span>
				<?php esc_html_e( 'Activating this option you are inserting the script into your store code. You can manage product visibility in Doofinder.', 'doofinder-for-woocommerce' ); ?>
			</span>
		</span>

		<label class="df-toggle-switch">
			<input type="checkbox" name="<?php echo esc_attr( $option_name ); ?>" 
													<?php
													if ( $saved_value ) :
														?>
				checked <?php endif; ?>>
			<span class="toggle-slider"></span>
		</label>
		<?php
	}

	/**
	 * Render a checkbox allowing user to enable / disable the JS layer.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_load_js_layer_from_doofinder( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		?>
		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'The script is obtained from Doofinder servers instead of from the JS Layer Script field.',
			'doofinder-for-woocommerce'
		);
		?>
												</span></span>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( $option_name ); ?>" 
													<?php
													if ( $saved_value ) :
														?>
				checked <?php endif; ?>>

			<?php esc_html_e( 'Load JS Layer directly from Doofinder', 'doofinder-for-woocommerce' ); ?>
		</label>

		<?php
	}

	/**
	 * Render the textarea containing Doofinder JS Layer code.
	 *
	 * @param string $option_name Name of the option.
	 */
	private function render_html_js_layer( $option_name ) {
		$saved_value = Config::get_multilang_option( $option_name );

		?>
		<span class="doofinder-tooltip"><span>
		<?php
		esc_html_e(
			'Paste here the JS Layer code obtained from Doofinder.',
			'doofinder-for-woocommerce'
		);
		$textarea_value = ! empty( $saved_value ) ? wp_unslash( $saved_value ) : '';
		?>
												</span></span>
		<textarea 
			name="<?php echo esc_attr( $option_name ); ?>" 
			class="widefat" rows="16"><?php echo $textarea_value; // phpcs:ignore WordPress.Security.EscapeOutput ?></textarea>
		<?php
	}


	/**
	 * Renders an HTML select field for choosing the image size option.
	 *
	 * This function generates and renders a select dropdown field in the HTML form, allowing the user to choose
	 * from the available image sizes. The current value is pre-selected, and the "medium" size is recommended by default.
	 *
	 * @param string $option_name The name of the option to be saved in the WordPress database.
	 *
	 * @return void This function outputs the HTML for the select field and does not return any value.
	 */
	private function render_html_image_size_field( $option_name ) {
		$current_value = Settings::get_image_size();
		$image_sizes   = $this->get_all_image_sizes();
		$options       = array();
		foreach ( $image_sizes as $id => $image_size ) {
			$name      = $id . ' - ' . $image_size['width'] . ' x ' . $image_size['height'];
			$name      = 'medium' === $id ? $name . ' (' . __( 'Recommended', 'doofinder-for-woocommerce' ) . ')' : $name;
			$options[] = array(
				'value' => $id,
				'name'  => $name,
			);
		}

		$this->render_select_field( 'df-image-size', $option_name, $options, array( 'df-image-size-select' ), $current_value );
	}

	/**
	 * Get all the registered image sizes along with their dimensions
	 *
	 * @global array $_wp_additional_image_sizes
	 *
	 * @return array $image_sizes The image sizes
	 */
	private function get_all_image_sizes() {
		global $_wp_additional_image_sizes;

		$default_image_sizes = get_intermediate_image_sizes();

		$image_sizes = array();

		foreach ( $default_image_sizes as $size ) {
			$image_sizes[ $size ]           = array();
			$image_sizes[ $size ]['width']  = intval( get_option( "{$size}_size_w" ) );
			$image_sizes[ $size ]['height'] = intval( get_option( "{$size}_size_h" ) );
			$image_sizes[ $size ]['crop']   = get_option( "{$size}_crop" ) ? get_option( "{$size}_crop" ) : false;
		}

		if ( isset( $_wp_additional_image_sizes ) && count( $_wp_additional_image_sizes ) ) {
			$image_sizes = array_merge( $image_sizes, $_wp_additional_image_sizes );
		}

		return $image_sizes;
	}

	/**

	 * E.g.:
	 *
	 * @param array $config The configuration used to render the select.
	 * @return void
	 */

	/**
	 * Generates a select field with the received configuration.
	 *
	 * @param string $id The id of the select field.
	 * @param string $name The name attribute of the select field.
	 * @param array  $options The available options. Each option should have the keys value and name.
	 * @param array  $classes (Optional) The classes for the select field.
	 * @param string $selected (Optional) The key of the selected option.
	 * @param string $default_option (Optional) A default option name to add to your select. This option will appear as disabled.
	 *
	 * @return void
	 */
	private function render_select_field( $id, $name, $options, $classes = array(), $selected = null, $default_option = null ) {
		// Add default class.
		$classes[] = 'df-select';
		$classes   = implode( ' ', array_unique( $classes ) );
		?>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" class="<?php echo esc_attr( $classes ); ?>">
			<?php if ( ! empty( $default_option ) ) : ?>
				<option disabled><?php echo esc_html( $default_option ); ?></option>

			<?php endif; ?>
			<?php
			foreach ( $options as $option ) {
				?>
				<option value="<?php echo esc_attr( $option['value'] ); ?>" <?php echo $selected === $option['value'] ? 'selected' : ''; ?>><?php echo esc_html( $option['name'] ); ?></option>
				<?php
			}
			?>
		</select>
		<?php
	}
}
