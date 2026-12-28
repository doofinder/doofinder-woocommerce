<?php
/**
 * DooFinder Endpoint_Product methods.
 *
 * @package Doofinder\WP\Endpoints
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet

use Doofinder\WP\Endpoints;
use Doofinder\WP\Helpers\Helpers;
use Doofinder\WP\Multilanguage;
use Doofinder\WP\Settings;
use Doofinder\WP\Thumbnail;

/**
 * Class Endpoint_Product
 *
 * This class defines various methods for handling custom product endpoints.
 */
class Endpoint_Product {

	const PER_PAGE = 100;
	const CONTEXT  = 'doofinder/v1';
	const ENDPOINT = '/product';

	/**
	 * Fields left out of the response.
	 *
	 * Only wrappers, traps and duplicates of something already emitted belong here. Deciding
	 * which fields are worth indexing is the search engine's job, so this is not the place to
	 * drop a field for being uninteresting.
	 */
	const EXCLUDED_FIELDS = array(
		'image',
		'gallery_image_ids',
		'images',
		'attributes',
		'meta_data',
		'dimensions',
		'_links',
		'post_password',
		// SEO markup Yoast adds to the REST response, built from fields already emitted.
		'yoast_head',
		'yoast_head_json',
	);

	const TAXONOMY = 'product_cat';

	// Prefix every metafield gets, so its key can be kept verbatim without colliding with anything else.
	const META_PREFIX = 'meta_';

	// WooCommerce's own product taxonomies, left out of the emitted ones.
	const EXCLUDED_TAXONOMIES = array(
		'product_cat',
		'product_tag',
		'product_type',
		'product_visibility',
		'product_shipping_class',
	);

	/**
	 * Initialize the custom product endpoint.
	 *
	 * @return void
	 */
	public static function initialize() {
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					self::CONTEXT,
					self::ENDPOINT,
					array(
						'methods'             => 'GET',
						'callback'            => array( self::class, 'custom_product_endpoint' ),
						'permission_callback' => '__return_true',
					)
				);
				self::ensure_woocommerce_prepare_response_never_null();
			}
		);
	}

	/**
	 * Ensures the WooCommerce REST prepare filters never pass null to the next callback.
	 * Some plugins (e.g. Google Listings and Ads at PHP_INT_MAX - 1) expect a WP_REST_Response and fatal if they receive null.
	 * When our endpoint uses rest_do_request() for products/variations, a callback in the chain may return null.
	 * This safeguard runs just before those plugins (PHP_INT_MAX - 2) and replaces null with a valid response.
	 *
	 * @return void
	 */
	private static function ensure_woocommerce_prepare_response_never_null() {
		$safeguard = function ( $response, $item ) {
			if ( isset( $response ) ) {
				return $response;
			}
			if ( ! is_a( $item, 'WC_Product' ) ) {
				return new \WP_REST_Response( array(), 200 );
			}
			return new \WP_REST_Response( $item->get_data(), 200 );
		};
		// Run before plugins that use PHP_INT_MAX - 1 (e.g. Google Listings and Ads) so they never receive null.
		$priority = PHP_INT_MAX - 2;
		add_filter( 'woocommerce_rest_prepare_product_object', $safeguard, $priority, 3 );
		add_filter( 'woocommerce_rest_prepare_product_variation_object', $safeguard, $priority, 3 );
	}

	/**
	 * Custom product endpoint callback.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 * @param array           $config_request Array config for internal requests.
	 *
	 * @return WP_REST_Response Response containing modified data.
	 */
	public static function custom_product_endpoint( $request, $config_request = false ) {
		ob_start();

		$custom_attr   = Settings::get_custom_attributes();
		$multilanguage = Multilanguage::instance();

		if ( ! $config_request ) {
			Endpoints::check_secure_token();

			$locale_or_lang_code = $request->get_param( 'lang' ) ?? '';
			$lang_code           = Helpers::apply_locale_to_rest_context( $locale_or_lang_code );

			$config_request = array(
				'per_page' => $request->get_param( 'per_page' ) ?? self::PER_PAGE,
				'page'     => $request->get_param( 'page' ) ?? 1,
				'ids'      => $request->get_param( 'ids' ) ?? '',
				'orderby'  => $request->get_param( 'orderby' ) ?? 'id',
				'order'    => $request->get_param( 'order' ) ?? 'desc',
			);

			if ( $multilanguage->is_active() ) {
				$locale_or_lang_code    = $request->get_param( 'lang' ) ?? '';
				$lang_code              = Helpers::apply_locale_to_rest_context( $locale_or_lang_code );
				$config_request['lang'] = $lang_code;
			}
		} elseif ( $multilanguage->is_active() ) {
			// Update on save: apply locale context even when config_request is provided.
			$locale_or_lang_code = $config_request['lang'] ?? '';
			Helpers::apply_locale_to_rest_context( $locale_or_lang_code );
		}

		// Retrieve the original product data.
		$products          = self::get_products( $config_request );
		$modified_products = array();

		// Process and filter product data.
		if ( ! empty( $products ) ) {

			// Include variants if requested.
			$products = self::get_variations( $products );

			foreach ( $products as $product_data ) {
				// If the product is not a valid WC product, ignore it.
				if ( ! isset( $product_data['id'] ) || empty( $product_data['id'] ) || false === wc_get_product( $product_data['id'] ) ) {
					continue;
				}

				$indexable_opt = get_post_meta( $product_data['id'], '_doofinder_for_wp_indexing_visibility', true );

				$filtered_product_data = $product_data;

				$filtered_product_data['df_indexable'] = $indexable_opt;
				$taxonomy_lookup_id                    = ( 'variation' === ( $filtered_product_data['type'] ?? '' ) && ! empty( $filtered_product_data['parent_id'] ) ) ? $filtered_product_data['parent_id'] : $filtered_product_data['id'];

				$filtered_product_data['password_protected'] = Helpers::is_password_protected( $taxonomy_lookup_id );
				$filtered_product_data                       = self::get_category_merchandising( $filtered_product_data );
				if ( isset( $filtered_product_data['categories'] ) ) {
					$filtered_product_data['categories'] = self::get_category_path( $filtered_product_data['categories'] );
				} else {
					$filtered_product_data['categories'] = array();
				}
				$filtered_product_data                      = self::get_attributes( $filtered_product_data );
				$filtered_product_data['image_link']        = self::get_image_link( $filtered_product_data['id'] );
				$filtered_product_data['images_links']      = self::get_images_links( $filtered_product_data );
				$filtered_product_data                      = self::format_prices( $filtered_product_data );
				$filtered_product_data                      = self::check_availability( $filtered_product_data );
				$filtered_product_data['description']       = self::process_content( $filtered_product_data['description'] );
				$filtered_product_data['short_description'] = self::process_content( $filtered_product_data['short_description'] );
				$filtered_product_data['tags']              = self::get_tag_names( $filtered_product_data['tags'] );
				$filtered_product_data['purchase_price']    = self::get_purchase_price( $filtered_product_data['id'] );
				$filtered_product_data                      = self::get_meta_attributes( $filtered_product_data );
				$filtered_product_data['creation_date']     = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $filtered_product_data['date_created'] ) );
				$filtered_product_data                      = array_merge( $filtered_product_data, self::get_taxonomy_attributes( $taxonomy_lookup_id ) );
				$filtered_product_data                      = self::flatten_structures( $filtered_product_data );
				$filtered_product_data                      = self::apply_legacy_aliases( $filtered_product_data, $custom_attr );
				$filtered_product_data                      = self::clean_fields( $filtered_product_data );

				$modified_products[] = $filtered_product_data;
			}
			// Merge variants into their parent products.
			$modified_products = self::merge_variants_into_parents( $modified_products );
		}
		// Discard any printed output from other plugins (e.g. woocommerce_rest_prepare_*_object) so the response is valid JSON.
		if ( ob_get_level() ) {
			ob_end_clean();
		}
		// Return the modified product data as a response.
		return new WP_REST_Response( $modified_products );
	}

	/**
	 * Prefix a field name with `custom_` when it would collide with a canonical field.
	 *
	 * An extracted field is named after its source, so without this one of them could be
	 * called `price` and overwrite the canonical field of that name.
	 *
	 * @param string $name The candidate field name.
	 * @return string The same name, or prefixed with `custom_` if it is a reserved one.
	 */
	private static function reserved_safe_name( $name ) {
		return in_array( $name, Settings::RESERVED_CUSTOM_ATTRIBUTES_NAMES, true ) ? 'custom_' . $name : $name;
	}

	/**
	 * Build the output field name of a WooCommerce attribute.
	 *
	 * Keeps the `pa_` prefix, since `pa_color` is the attribute's internal name, and URL-decodes
	 * the key because non-ASCII attribute taxonomies are stored encoded (`pa_tama%c3%b1o`).
	 *
	 * @param string $attribute_name The attribute key, as returned by `WC_Product::get_attributes()`.
	 * @return string The field name, or an empty string when the name is unusable.
	 */
	private static function attribute_field_name( $attribute_name ) {
		$name = strtolower( trim( urldecode( (string) $attribute_name ) ) );

		return '' === $name ? '' : self::reserved_safe_name( $name );
	}

	/**
	 * Build the name of a metafield, without the output prefix.
	 *
	 * The key is kept as it is stored, leading underscores included: `_sku` and `sku` are two
	 * different metafields and have to stay apart. The emitted field adds `META_PREFIX`, which
	 * is also what makes a `custom_` guard unnecessary here — no prefixed name can reach a
	 * canonical field.
	 *
	 * @param string $meta_key The meta key, as stored in `wp_postmeta`.
	 * @return string The metafield name, or an empty string when the key is unusable.
	 */
	private static function meta_field_name( $meta_key ) {
		return strtolower( trim( urldecode( (string) $meta_key ) ) );
	}

	/**
	 * Build the output field name of a metafield.
	 *
	 * @param string $meta_key The meta key, as stored in `wp_postmeta`.
	 * @return string The field name, or an empty string when the key is unusable.
	 */
	private static function meta_output_field_name( $meta_key ) {
		$name = self::meta_field_name( $meta_key );

		return '' === $name ? '' : self::META_PREFIX . $name;
	}

	/**
	 * Shape a metafield value into something indexable.
	 *
	 * @param mixed $value The raw meta value.
	 * @return mixed A scalar, a list of scalars, or a JSON string for anything nested.
	 */
	private static function format_meta_value( $value ) {
		if ( null === $value ) {
			return '';
		}

		if ( is_scalar( $value ) ) {
			return $value;
		}

		if ( is_array( $value ) && count( $value ) === count( array_filter( $value, 'is_scalar' ) ) ) {
			return array_values( $value );
		}

		return wp_json_encode( $value );
	}

	/**
	 * Get products data from our endpoint products
	 *
	 * @param array  $ids ID product we want to get data.
	 * @param string $lang Lang.
	 *
	 * @return array  Array Products
	 */
	public static function get_data( $ids, $lang ) {

		$request_params = array(
			'ids'  => implode( ',', $ids ),
			'lang' => $lang,
		);

		$items = self::custom_product_endpoint( false, $request_params )->data;

		array_walk(
			$items,
			function ( &$product ) {
				if ( is_array( $product ) && array_key_exists( '_links', $product ) ) {
					unset( $product['_links'] );
				}
			}
		);

		return $items;
	}

	/**
	 * Get every metafield of the product as a flat field, named `meta_` plus its key.
	 *
	 * `meta_data` is what WooCommerce exposes, so its own internal meta is already left out.
	 *
	 * When the same metafield appears more than once the assignment simply overwrites, so the
	 * last row wins. WooCommerce reads meta ordered by `meta_id`, so that is the most recently
	 * written value, and it is what the plugin emitted before.
	 *
	 * @param array $data The product data, including its raw `meta_data`.
	 * @return array The data with one flat field per metafield, and `meta_data` removed.
	 */
	private static function get_meta_attributes( $data ) {
		if ( empty( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			unset( $data['meta_data'] );
			return $data;
		}

		foreach ( $data['meta_data'] as $meta ) {
			$meta_data = is_object( $meta ) && method_exists( $meta, 'get_data' ) ? $meta->get_data() : (array) $meta;
			$field     = self::meta_output_field_name( $meta_data['key'] ?? '' );

			if ( '' === $field ) {
				continue;
			}

			$data[ $field ] = self::format_meta_value( $meta_data['value'] ?? '' );
		}

		unset( $data['meta_data'] );
		return $data;
	}

	/**
	 * Get the purchase price (Cost of Goods in WooCommerce) of a product.
	 *
	 * For simple products, the purchase price is stored in the _wc_cog_cost meta field.
	 * but for variable products, the purchase price is stored in the _wc_cog_cost_variable meta field.
	 *
	 * @see https://woocommerce.com/document/cost-of-goods-sold/#section-19
	 *
	 * @param int $product_id The ID of the product.
	 * @return float|null The purchase price of the product or null if not a numeric value.
	 */
	private static function get_purchase_price( $product_id ) {
		$purchase_price = get_post_meta( $product_id, '_wc_cog_cost', true );
		if ( is_numeric( $purchase_price ) ) {
			return (float) $purchase_price;
		}

		$purchase_price_for_variations = get_post_meta( $product_id, '_wc_cog_cost_variable', true );
		if ( is_numeric( $purchase_price_for_variations ) ) {
			return (float) $purchase_price_for_variations;
		}

		return null;
	}

	/**
	 * Processes product categories and adds a new `category_merchandising` field
	 * containing relative URLs for each product category.
	 *
	 * @param array $data The product data to process.
	 * @return array Product data including the new `category_merchandising` field.
	 * @throws WP_Error If there is an error retrieving term links.
	 * @since 2.7.6
	 */
	private static function get_category_merchandising( $data ) {
		$data['category_merchandising'] = array();

		// Obtain category base.
		$category_base = get_option( 'woocommerce_permalinks' );
		$category_base = isset( $category_base['category_base'] ) ? trim( $category_base['category_base'], '/' ) : 'product-category';

		if ( isset( $data['categories'] ) ) {
			foreach ( $data['categories'] as $category ) {
				if ( empty( $category['id'] ) || ! is_numeric( $category['id'] ) ) {
					continue;
				}

				$term = get_term( (int) $category['id'], self::TAXONOMY );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}

				$ancestors     = get_ancestors( $term->term_id, self::TAXONOMY );
				$ancestors     = array_reverse( $ancestors );
				$full_path_ids = array_merge( $ancestors, array( $term->term_id ) );

				$full_path = array();

				foreach ( $full_path_ids as $term_id ) {
					$term_link = get_term_link( (int) $term_id, self::TAXONOMY );
					if ( is_wp_error( $term_link ) ) {
						continue;
					}

					$components    = wp_parse_url( $term_link );
					$relative_path = isset( $components['path'] ) ? trim( $components['path'], '/' ) : '';

					// Remove category base if it exists.
					if ( $category_base && str_starts_with( $relative_path, $category_base ) ) {
						$relative_path = substr( $relative_path, strlen( $category_base ) );
						$relative_path = ltrim( $relative_path, '/' );
					}

					$segments = explode( '/', $relative_path );
					if ( ! empty( $segments ) ) {
						$full_path[] = $segments[ count( $segments ) - 1 ]; // just add the last segment.
						$path        = implode( '/', $full_path );

						if ( ! in_array( $path, $data['category_merchandising'], true ) ) {
							$data['category_merchandising'][] = $path;
						}
					}
				}
			}
		}

		return $data;
	}

	/**
	 * Get every WooCommerce attribute of the product as a flat field.
	 *
	 * Taxonomy-backed attributes are resolved to their term names.
	 *
	 * @param array $data The product data.
	 * @return array The data with one field per attribute.
	 */
	private static function get_attributes( $data ) {
		$wc_product = wc_get_product( $data['id'] );

		if ( ! is_a( $wc_product, 'WC_Product' ) ) {
			return $data;
		}

		$is_variable = 'variable' === ( $data['type'] ?? '' );

		foreach ( $wc_product->get_attributes() as $attribute_name => $attribute_data ) {
			$field = self::attribute_field_name( $attribute_name );

			if ( '' === $field || isset( $data[ $field ] ) ) {
				continue;
			}

			// On a variable parent this only holds the list of options, already in `df_variants_information`.
			if ( $is_variable && is_object( $attribute_data ) && $attribute_data->get_variation() ) {
				continue;
			}

			$options = is_string( $attribute_data ) ? array( $attribute_data ) : $attribute_data->get_slugs();
			$values  = array();

			foreach ( $options as $option ) {
				$option = urldecode( $option );

				// If it is an attribute with taxonomy, we need to get taxonomy value.
				if ( taxonomy_exists( $attribute_name ) ) {
					$term   = get_term_by( 'slug', $option, $attribute_name );
					$option = $term ? preg_replace( '/(?<!\/)\/(?!\/)/', '//', html_entity_decode( wp_strip_all_tags( $term->name ) ) ) : '';
				}

				if ( '' === $option ) {
					continue;
				}

				$values[] = $option;
			}

			if ( empty( $values ) ) {
				continue;
			}

			$data[ $field ] = ( 1 === count( $values ) ) ? $values[0] : $values;
		}

		return $data;
	}

	/**
	 * Rename the emitted fields to the names the merchant has stored.
	 *
	 * A merchant who configured a field has a name stored for it, and their search
	 * configuration points at that name.
	 *
	 * The removal happens after every name has been copied, not inside the loop: two rows may
	 * point at the same source, and dropping the key on the first would leave the second empty.
	 *
	 * @param array $product     The product array to process.
	 * @param array $custom_attr The stored name map.
	 * @return array The product with the stored names applied.
	 */
	private static function apply_legacy_aliases( $product, $custom_attr ) {
		$renamed = array();

		foreach ( $custom_attr as $attr ) {
			$alias  = $attr['field'] ?? '';
			$type   = $attr['type'] ?? '';
			$source = self::legacy_source_field_name( $attr['attribute'] ?? '', $type );

			// The stored map names the metafield, not the field it is emitted under, so the
			// prefix is added here and not in `legacy_source_field_name`.
			$emitted = 'metafield' === $type ? self::META_PREFIX . $source : $source;

			if ( '' === $alias || '' === $source || $alias === $emitted ) {
				continue;
			}

			// Do not overwrite a field that already exists under the stored name.
			if ( isset( $product[ $alias ] ) || ! isset( $product[ $emitted ] ) ) {
				continue;
			}

			$product[ $alias ] = $product[ $emitted ];
			$renamed[]         = $emitted;
		}

		foreach ( $renamed as $emitted_field ) {
			unset( $product[ $emitted_field ] );
		}

		return $product;
	}

	/**
	 * Resolve the source a stored entry refers to.
	 *
	 * The settings UI stored an identifier of its own dropdown, not a field name, so it has to
	 * be translated into the name of the thing it points at. For a metafield that is its key;
	 * the `META_PREFIX` of the emitted field is the caller's business.
	 *
	 * @param string $source The stored `attribute` value (e.g. `wc_2`, `taxonomy_series`, a meta key).
	 * @param string $type   The stored `type` value.
	 * @return string The source name, or an empty string when it cannot be resolved.
	 */
	private static function legacy_source_field_name( $source, $type ) {
		if ( 'wc_attribute' === $type && str_starts_with( $source, 'wc_' ) ) {
			$attribute_id = (int) substr( $source, strlen( 'wc_' ) );

			foreach ( wc_get_attribute_taxonomies() as $attribute_taxonomy ) {
				if ( (int) $attribute_taxonomy->attribute_id === $attribute_id ) {
					return self::attribute_field_name( wc_attribute_taxonomy_name( $attribute_taxonomy->attribute_name ) );
				}
			}

			return '';
		}

		if ( 'taxonomy' === $type ) {
			$slug = str_starts_with( $source, 'taxonomy_' ) ? substr( $source, strlen( 'taxonomy_' ) ) : $source;

			return self::reserved_safe_name( $slug );
		}

		// The dimensions entries are stored as `dimensions:length` and flattened to `length`.
		if ( 'base_attribute' === $type && str_starts_with( $source, 'dimensions:' ) ) {
			$dimension = substr( $source, strlen( 'dimensions:' ) );

			return in_array( $dimension, array( 'length', 'width', 'height' ), true )
				? self::reserved_safe_name( $dimension )
				: '';
		}

		return self::meta_field_name( $source );
	}

	/**
	 * Get the field name to report in `df_variants_information` for a variation attribute.
	 *
	 * The node has to name the fields the same way they are emitted, so the stored name wins
	 * when the merchant has one.
	 *
	 * @param array $product_attribute An attribute entry of the product REST response.
	 * @param array $custom_attr       The stored name map.
	 * @return string The field name.
	 */
	private static function variant_attribute_field_name( $product_attribute, $custom_attr ) {
		$emitted = self::attribute_field_name( $product_attribute['slug'] );

		foreach ( $custom_attr as $attr ) {
			$alias = $attr['field'] ?? '';

			if ( '' === $alias || $alias === $emitted ) {
				continue;
			}

			if ( self::legacy_source_field_name( $attr['attribute'] ?? '', $attr['type'] ?? '' ) === $emitted ) {
				return $alias;
			}
		}

		return $emitted;
	}




	/**
	 * Retrieves an array of names from a given array.
	 *
	 * @param array $elem_array The input array containing the elements.
	 *
	 * @return array An array containing only the names of the elements.
	 */
	private static function get_tag_names( $elem_array ) {
		$names = array();
		foreach ( $elem_array as $element ) {
			$names[] = self::process_content( $element['name'] );
		}
		return $names;
	}

	/**
	 * Process content by decoding HTML entities, stripping HTML tags, and replacing sequences of whitespace characters.
	 *
	 * @param string $content The content to process, including HTML markup.
	 *
	 * @return string The processed content with HTML entities decoded, HTML tags removed, and whitespace sequences replaced with a single space.
	 */
	private static function process_content( $content ) {
		$content = html_entity_decode( wp_strip_all_tags( $content ) );
		$content = preg_replace( '/[ \t\r\n]+/', ' ', $content );

		return trim( $content );
	}

	/**
	 * Retrieve a list of products with pagination.
	 *
	 * @param array $config   Config request for get products.
	 *
	 * @return array|null   An array of product data or null on failure.
	 */
	private static function get_products( $config ) {
		// Retrieve the original product data.
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'page'     => $config['page'] ?? 1,
				'per_page' => $config['per_page'] ?? self::PER_PAGE,
				'lang'     => $config['lang'] ?? '',
				'status'   => 'publish',
				'include'  => $config['ids'],
				'orderby'  => $config['orderby'] ?? 'id',
				'order'    => $config['order'] ?? 'desc',
			)
		);
		$original_response = self::with_requested_ordering(
			function () use ( $request ) {
				return rest_do_request( $request );
			}
		);
		return $original_response->data;
	}

	/**
	 * Run a callback with the catalog ordering WooCommerce derives from the request,
	 * whatever other plugins do to it.
	 *
	 * Paginating by offset needs a stable order. Plugins that sort the catalog (for example by
	 * `menu_order`) hook into `woocommerce_get_catalog_ordering_args` and also rewrite the
	 * ordering of `/wc/v3/products`, so pages overlap and some products are never returned.
	 * The arguments WooCommerce computes are saved before any other callback runs and put
	 * back after all of them.
	 *
	 * @param callable $callback The code that queries the products.
	 * @return mixed What the callback returns.
	 */
	private static function with_requested_ordering( $callback ) {
		$requested_args = null;

		$save_requested_args = function ( $args ) use ( &$requested_args ) {
			$requested_args = $args;
			return $args;
		};

		$restore_requested_args = function ( $args ) use ( &$requested_args ) {
			return null === $requested_args ? $args : $requested_args;
		};

		add_filter( 'woocommerce_get_catalog_ordering_args', $save_requested_args, PHP_INT_MIN );
		add_filter( 'woocommerce_get_catalog_ordering_args', $restore_requested_args, PHP_INT_MAX );

		try {
			return $callback();
		} finally {
			remove_filter( 'woocommerce_get_catalog_ordering_args', $save_requested_args, PHP_INT_MIN );
			remove_filter( 'woocommerce_get_catalog_ordering_args', $restore_requested_args, PHP_INT_MAX );
		}
	}

	/**
	 * Format prices of product
	 *
	 * @param array $product The product array to format prices.
	 * @return array $product with formatted prices
	 */
	private static function format_prices( $product ) {
		$wc_product = wc_get_product( $product['id'] );

		$regular_price   = self::get_regular_price( $wc_product );
		$effective_price = self::get_effective_price( $wc_product );

		/**
		 * In some niche cases, we receive a regular_price of 0 but it is not the real regular_price.
		 * For this reason, in case we have a regular_price of 0, we fall back to the effective price.
		 * The comparison is made on floats because that is what WooCommerce returns: a strict
		 * comparison against the integer 0 never matches and leaves the spurious 0 in place.
		 */
		$has_regular_price = '' !== (string) $regular_price && 0.0 !== (float) $regular_price;

		$product['regular_price'] = $regular_price;
		$product['price']         = $has_regular_price ? $regular_price : $effective_price;

		/**
		 * The sale price only travels when it differs from the price that ended up in the feed,
		 * so that a product which is not discounted does not carry the same figure twice.
		 */
		if ( empty( $effective_price ) || (float) $effective_price === (float) $product['price'] ) {
			unset( $product['sale_price'] );
		} else {
			$product['sale_price'] = $effective_price;
		}

		return $product;
	}

	/**
	 * Returns the raw price for the given product.
	 *
	 * @param \WC_Product|null $wc_product WooCommerce Product.
	 * @param string           $price_name The price name. By default 'price'.
	 *
	 * @return float|string
	 */
	private static function get_raw_price( $wc_product, $price_name = 'price' ) {
		$fn_name = "get_$price_name";
		if ( ! is_a( $wc_product, 'WC_Product' ) || ! method_exists( $wc_product, $fn_name ) ) {
			return '';
		}

		$price = $wc_product->$fn_name();
		// If sale price is empty, do not attempt to get the raw real price, as we will get the original price.
		$raw_price = 'sale_price' === $price_name && '' === $price ? '' : self::get_raw_real_price( $price, $wc_product );
		// If price is equal to 0, return an empty string.
		$raw_price = ( false === $raw_price || 0 === $raw_price ) ? '' : $raw_price;
		return $raw_price;
	}

	/**
	 * Returns the raw price for the given product with taxes or without taxes depends on the tax display.
	 *
	 * @param string      $price Type of price we want.
	 * @param \WC_Product $product WooCommerce Product.
	 *
	 * @return float|string
	 */
	private static function get_raw_real_price( $price, $product ) {
		$woocommerce_tax_display_shop = get_option( 'woocommerce_tax_display_shop', 'incl' );
		return 'incl' === $woocommerce_tax_display_shop ?
			wc_get_price_including_tax(
				$product,
				array(
					'price' => $price,
				)
			) :
			wc_get_price_excluding_tax(
				$product,
				array(
					'price' => $price,
				)
			);
	}

	/**
	 * Get the raw effective price, the one the shopper is charged: including or excluding taxes and
	 * taking into account the scheduled dates. If the current date is outside the scheduled dates
	 * range, the regular price will be returned instead.
	 *
	 * @param \WC_Product|null $product WooCommerce Product.
	 *
	 * @return float
	 */
	private static function get_effective_price( $product ) {
		return self::get_raw_price( $product, 'price' );
	}

	/**
	 * Get the raw regular price.
	 *
	 * @param \WC_Product|null $product WooCommerce Product.
	 *
	 * @return float The raw regular price including or excluding taxes (defined in WC settings).
	 */
	private static function get_regular_price( $product ) {
		return self::get_raw_price( $product, 'regular_price' );
	}

	/**
	 * Returns the image link for a given product.
	 * If the product is a variation and doesn't have an image, return the parent image link.
	 *
	 * @param array $id Product ID selected.
	 *
	 * @return string The image link.
	 */
	public static function get_image_link( $id ) {
		$post       = get_post( $id );
		$thumbnail  = new Thumbnail( $post );
		$image_link = $thumbnail->get();
		if ( empty( $image_link ) && 'product_variation' === $post->post_type ) {
			$thumbnail  = new Thumbnail( get_post( $post->post_parent ) );
			$image_link = $thumbnail->get();
		}

		// If neither the variant and the product have an image, return the WooCommerce placeholder image.
		$image_link = empty( $image_link ) ? wc_placeholder_img_src( Thumbnail::get_size() ) : $image_link;
		$image_link = self::add_base_url_if_needed( $image_link );

		return $image_link;
	}

	/**
	 * Returns an array of images links for a given product.
	 * For regular products: returns all gallery images with the main image first.
	 * For variant products: returns an array with the same content as image_link
	 *
	 * @param array $product The product array.
	 *
	 * @return array The array of images links.
	 */
	private static function get_images_links( $product ) {
		$product_id   = $product['id'];
		$images_links = array( $product['image_link'] );
		if ( isset( $product['type'] ) && 'variation' === $product['type'] ) {
			return $images_links;
		}

		$image_size         = Thumbnail::get_size();
		$gallery_ids_string = get_post_meta( $product_id, '_product_image_gallery', true );
		if ( ! empty( $gallery_ids_string ) ) {
			$gallery_ids = explode( ',', $gallery_ids_string );
			foreach ( $gallery_ids as $attachment_id ) {
				$image_src = wp_get_attachment_image_src( (int) $attachment_id, $image_size );
				if ( false === $image_src ) {
					continue;
				}

				$image_link = $image_src[0];
				$image_link = self::add_base_url_if_needed( $image_link );

				if ( ! in_array( $image_link, $images_links, true ) ) {
					$images_links[] = $image_link;
				}
			}
		}

		return $images_links;
	}

	/**
	 * Check that image link is absolute, if not, add the site url
	 *
	 * @param string $image_link URL of the image.
	 *
	 * @return string $image_link
	 */
	private static function add_base_url_if_needed( $image_link ) {
		if ( 0 === strpos( $image_link, '/' ) ) {
			$image_link = get_site_url() . $image_link;
		}
		return $image_link;
	}

	/**
	 * Field names to exchange and clean unused or empty fields
	 *
	 * @param array $product The product array to process.
	 * @return array $product without fields excluded
	 */
	private static function clean_fields( $product ) {
		$product['title'] = $product['name'];
		$product['link']  = $product['permalink'];

		foreach ( self::EXCLUDED_FIELDS as $excluded_field ) {
			unset( $product[ $excluded_field ] );
		}

		unset( $product['name'] );
		unset( $product['permalink'] );
		unset( $product['date_created'] );

		if ( empty( $product['parent_id'] ) ) {
			unset( $product['parent_id'] );
		}

		return $product;
	}

	/**
	 * Flatten the nested structures WooCommerce returns into indexable fields.
	 *
	 * Any field holding a list of objects that carry a `name` becomes the list of those names.
	 * The check is on the value, so there is no list of fields to keep in step with WooCommerce.
	 * Metafields are left out of it: their value is the merchant's own and travels as it comes.
	 *
	 * `dimensions` needs naming its parts, which cannot be read off the value, so it keeps its
	 * own case. Its key is left in place because a merchant may have a stored name for it and
	 * `apply_legacy_aliases` has to find it; what is left afterwards is dropped as excluded.
	 *
	 * @param array $product The product array to process.
	 * @return array The product with its nested structures flattened.
	 */
	private static function flatten_structures( $product ) {
		if ( ! empty( $product['dimensions'] ) && is_array( $product['dimensions'] ) ) {
			foreach ( array( 'length', 'width', 'height' ) as $dimension ) {
				if ( isset( $product['dimensions'][ $dimension ] ) && '' !== $product['dimensions'][ $dimension ] ) {
					$product[ self::reserved_safe_name( $dimension ) ] = $product['dimensions'][ $dimension ];
				}
			}
		}

		foreach ( $product as $field => $value ) {
			if ( ! is_array( $value ) || str_starts_with( (string) $field, self::META_PREFIX ) ) {
				continue;
			}

			$names = array_column( $value, 'name' );

			if ( ! empty( $names ) ) {
				$product[ $field ] = $names;
			}
		}

		return $product;
	}

	/**
	 * Check availability product
	 *
	 * @param array $product The product array to process.
	 *
	 * @return array $product with availability string type (in stock / out of stock).
	 */
	private static function check_availability( $product ) {
		if ( $product['purchasable'] && ( 'instock' === $product['stock_status'] || 'onbackorder' === $product['stock_status'] ) ) {
			$product['availability'] = 'in stock';
		} else {
			$product['availability'] = 'out of stock';
		}

		return $product;
	}


	/**
	 * Groups variants under their parent product, adds the 'variants' array to the parent,
	 * and overwrites the parent's prices and link with those of the cheapest variant.
	 *
	 * For each parent product:
	 *   - Adds the 'variants' key with all its variants.
	 *   - Updates the 'price', 'regular_price', 'sale_price', and 'link' fields with those of the
	 *     cheapest variant, as chosen by `pick_cheapest_variant()`. When no variant has a price,
	 *     the parent keeps its own prices and link.
	 *
	 * @param array $products Array of products (parents and variants).
	 * @return array Array of parent products with grouped variants and updated prices/link.
	 */
	private static function merge_variants_into_parents( $products ) {
		$parents      = array();
		$all_variants = array();

		foreach ( $products as $product ) {
			if ( 'variation' === $product['type'] && ! empty( $product['parent_id'] ) ) {
				$parent_id = (string) $product['parent_id'];
				// Save all variants by parent.
				if ( ! isset( $all_variants[ $parent_id ] ) ) {
					$all_variants[ $parent_id ] = array();
				}
				$all_variants[ $parent_id ][] = $product;
			} else {
				$parents[ $product['id'] ] = $product;
			}
		}

		// Update parents with the cheapest variant info and the array of variants.
		foreach ( $all_variants as $parent_id => $variants ) {
			if ( isset( $parents[ $parent_id ] ) ) {
				$parents[ $parent_id ]['variants'] = $variants;

				$variant = self::pick_cheapest_variant( $variants );
				if ( null === $variant ) {
					continue;
				}
				$parents[ $parent_id ]['price']         = $variant['price'];
				$parents[ $parent_id ]['regular_price'] = $variant['regular_price'] ?? $variant['price'];
				$parents[ $parent_id ]['link']          = $variant['link'];
				if ( isset( $variant['sale_price'] ) ) {
					$parents[ $parent_id ]['sale_price'] = $variant['sale_price'];
				} else {
					unset( $parents[ $parent_id ]['sale_price'] );
				}
			}
		}

		return array_values( $parents );
	}

	/**
	 * Pick the variant whose price represents the parent of a variable product.
	 *
	 * The rule is the lowest price a shopper can actually pay:
	 *   - Variants are compared by their effective price: the sale price when there is one,
	 *     otherwise the price.
	 *   - Only variants that are 'in stock' (as set by `check_availability()`, which includes
	 *     backorders) are considered. When none is, every variant is considered.
	 *   - Variants without a price are ignored, so they cannot win as a price of 0.
	 *   - Ties go to the variant with the lowest ID, so the result does not depend on the order
	 *     WooCommerce returns them in.
	 *
	 * @param array $variants The variants of one parent, already formatted.
	 * @return array|null The chosen variant, or null when no variant has a price.
	 */
	private static function pick_cheapest_variant( $variants ) {
		$priced = array();

		foreach ( $variants as $variant ) {
			$effective_price = self::get_variant_effective_price( $variant );
			if ( null !== $effective_price ) {
				$priced[] = array(
					'variant' => $variant,
					'price'   => $effective_price,
				);
			}
		}

		$in_stock = array_filter(
			$priced,
			function ( $candidate ) {
				return 'in stock' === ( $candidate['variant']['availability'] ?? '' );
			}
		);

		$candidates = ! empty( $in_stock ) ? $in_stock : $priced;
		$cheapest   = null;

		foreach ( $candidates as $candidate ) {
			if (
				null === $cheapest ||
				$candidate['price'] < $cheapest['price'] ||
				( $candidate['price'] === $cheapest['price'] && (int) $candidate['variant']['id'] < (int) $cheapest['variant']['id'] )
			) {
				$cheapest = $candidate;
			}
		}

		return null === $cheapest ? null : $cheapest['variant'];
	}

	/**
	 * Get the price a shopper pays for a variant: its sale price when it has one, otherwise its price.
	 *
	 * @param array $variant The variant, already formatted by `format_prices()`.
	 * @return float|null The effective price, or null when the variant has no usable price.
	 */
	private static function get_variant_effective_price( $variant ) {
		foreach ( array( 'sale_price', 'price' ) as $field ) {
			if ( isset( $variant[ $field ] ) && is_numeric( $variant[ $field ] ) && 0.0 < (float) $variant[ $field ] ) {
				return (float) $variant[ $field ];
			}
		}

		return null;
	}

	/**
	 * Get variations for variable products.
	 *
	 * @param array $products_data The array of product data.
	 * @return array The modified array of product data with variations.
	 */
	private static function get_variations( $products_data ) {

		$products = array();

		foreach ( $products_data as $product ) {
			$type = '';

			if ( isset( $product['type'] ) ) {
				$type = $product['type'];
			}

			$attributes = isset( $product['attributes'] ) && is_array( $product['attributes'] ) ? $product['attributes'] : array();

			if ( 'variable' === $type ) {
				$variations_data = self::process_variations( $product );

				// Setting df_variants_information when `variation attribute = true`.
				$attr_variation                     = self::get_df_variants_information( $product, $attributes );
				$product['df_variants_information'] = $attr_variation;
				$products[]                         = $product;
				$products                           = array_merge( $products, $variations_data );
			} else {
				$products[] = $product;
			}
		}
		return $products;
	}

	/**
	 * Process variations for a variable product.
	 *
	 * This function retrieves variations for a variable product, merges them with the product data,
	 * and sets the "parent_id" field.
	 *
	 * @param array $product The product data for a variable product.
	 *
	 * @return array The processed array of variations for the variable product.
	 */
	private static function process_variations( $product ) {
		$variations_data = self::request_variations( $product['id'] );

		foreach ( $variations_data as &$variation ) {
			$variation         = array_merge(
				$product,
				$variation ?? array(),
				array(
					'parent_id' => $product['id'],
					'type'      => 'variation',
				)
			);
			$variation['name'] = $product['name'];
		}
		return $variations_data;
	}

	/**
	 * Request variations for a given product ID.
	 *
	 * @param int $product_id The ID of the product.
	 * @return array The variations data.
	 */
	private static function request_variations( $product_id ) {

		$page            = 1;
		$variations_data = array();

		do {
			$request = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product_id . '/variations' );
			$request->set_query_params(
				array(
					'page'     => $page,
					'per_page' => self::PER_PAGE,
					'status'   => 'publish',
				)
			);
			$variants_response            = rest_do_request( $request );
			$variations_data              = array_merge( $variations_data, $variants_response->data );
			$variants_response_data_count = count( $variants_response->data );

			++$page;
		} while ( $variants_response_data_count >= self::PER_PAGE );

		return $variations_data;
	}

	/**
	 * Generate df_variants_information node response.
	 *
	 * @param array $product WooCommerce Product as array.
	 * @param array $attributes Product attributes.
	 *
	 * @return array df_variants_information
	 */
	private static function get_df_variants_information( $product, $attributes ) {

		$product_attributes = array_keys( wc_get_product( $product['id'] )->get_attributes() );
		$product_attributes = array_map(
			function ( $attr ) {
				return str_replace( array( 'pa_', 'wc_' ), '', $attr );
			},
			$product_attributes
		);

		$custom_attributes_mapping = Settings::get_custom_attributes();

		$variation_attributes = array();
		foreach ( $attributes as $p_attr ) {
			$slug = strtolower( str_replace( 'pa_', '', $p_attr['slug'] ) );
			if ( $p_attr['variation'] && ( in_array( $slug, $product_attributes, true ) ) ) {
				$variation_attributes[] = self::variant_attribute_field_name( $p_attr, $custom_attributes_mapping );
			}
		}
		return $variation_attributes;
	}

	/**
	 * Get the terms of every product taxonomy as a flat field.
	 *
	 * The terms of all the taxonomies are fetched in a single query: asking for them one
	 * taxonomy at a time costs one query per taxonomy per product, which grows with the number
	 * of taxonomies the shop has.
	 *
	 * For variations, pass the parent product ID so taxonomies are correctly retrieved.
	 *
	 * @param int $product_id The product (or parent) ID to look up taxonomy terms for.
	 * @return array Associative array of field => string[] term names, ready to merge into product data.
	 */
	private static function get_taxonomy_attributes( $product_id ) {
		$taxonomies = self::get_product_taxonomies();

		if ( empty( $taxonomies ) ) {
			return array();
		}

		$terms = wp_get_object_terms( $product_id, $taxonomies );

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$result = array();

		foreach ( $terms as $term ) {
			$result[ self::reserved_safe_name( $term->taxonomy ) ][] = $term->name;
		}

		return $result;
	}

	/**
	 * List the product taxonomies to emit, resolved once per request.
	 *
	 * WooCommerce's own taxonomies are left out: categories and tags have their own canonical
	 * fields, the `pa_` ones are already emitted as attributes, and the rest are internal.
	 *
	 * @return string[] The taxonomy slugs.
	 */
	private static function get_product_taxonomies() {
		static $taxonomies = null;

		if ( null !== $taxonomies ) {
			return $taxonomies;
		}

		$taxonomies = array();

		foreach ( get_object_taxonomies( 'product' ) as $slug ) {
			if ( str_starts_with( $slug, 'pa_' ) || in_array( $slug, self::EXCLUDED_TAXONOMIES, true ) ) {
				continue;
			}

			$taxonomies[] = $slug;
		}

		return $taxonomies;
	}

	/**
	 * Get the category path for a product.
	 *
	 * @param array $category_ids The array of category IDs.
	 * @return array The array of category paths.
	 */
	private static function get_category_path( $category_ids ) {

		$category_paths = array();

		foreach ( $category_ids as $category_id ) {
			$category_path = self::get_category_hierarchy( $category_id['id'] );
			if ( ! empty( $category_path ) ) {
				$category_paths[] = self::process_content( $category_path );
			}
		}
		return $category_paths;
	}

	/**
	 * Get the hierarchy of a category.
	 *
	 * @param int $category_id The ID of the category.
	 * @return string The category hierarchy.
	 */
	private static function get_category_hierarchy( $category_id ) {
		$category = get_term( $category_id, self::TAXONOMY );
		if ( is_wp_error( $category ) ) {
			return '';
		}
		$category_path = $category->name;
		$parent_id     = $category->parent;

		while ( ! empty( $parent_id ) ) {
			$parent_category = get_term( $parent_id, self::TAXONOMY );
			if ( ! is_wp_error( $parent_category ) ) {
				$category_path = $parent_category->name . ' > ' . $category_path;
				$parent_id     = $parent_category->parent;
			}
		}
		return $category_path;
	}
}
