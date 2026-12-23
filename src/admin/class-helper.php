<?php
/**
 * Helper class with several functions.
 *
 * @package    Openkaarten_Base_Plugin
 * @subpackage Openkaarten_Base_Plugin/Admin
 * @author     Eyal Beker <eyal@acato.nl>
 */

namespace Openkaarten_Base_Plugin\Admin;

use Openkaarten_Base_Plugin\Conversion;

/**
 * Helper class with several functions.
 */
class Helper {

	/**
	 * The singleton instance of this class.
	 *
	 * @access private
	 * @var    Helper|null $instance The singleton instance of this class.
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance of this class.
	 *
	 * @return Helper The singleton instance of this class.
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new Helper();
		}

		return self::$instance;
	}

	/**
	 * Add an error message to the admin.
	 *
	 * @param string $message The error message.
	 *
	 * @return void
	 */
	public static function add_error_message( $message ) {
		add_action(
			'admin_notices',
			function () use ( $message ) {
				?>
			<div class="notice notice-error is-dismissible">
				<p><?php echo esc_html( $message ); ?></p>
			</div>
				<?php
			}
		);
	}

	/**
	 * Get the feature collection from a datalayer.
	 *
	 * @param int $datalayer_id The datalayer ID.
	 *
	 * @return string The feature collection.
	 */
	public static function get_feature_collection_from_datalayer( $datalayer_id ) {
		global $wpdb;

		$datalayer          = get_post( $datalayer_id );
		$datalayer_type     = get_post_meta( $datalayer_id, 'datalayer_type', true );
		$datalayer_url_type = get_post_meta( $datalayer_id, 'datalayer_url_type', true );

		if ( 'url' === $datalayer_type && 'live' === $datalayer_url_type ) {

			$datalayer_url = get_post_meta( $datalayer_id, 'datalayer_url', true );

		} else {

			// Create a custom query to get the location ID's, order by title ASC, where the geometry exists and the location_datalayer_id is equal to the object ID.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom query is required here.
			$datalayer_locations_db = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			LEFT JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id
            WHERE p.post_type = 'owc_ok_location'
              AND p.post_status = 'publish'
              AND pm.meta_key = 'geometry'
              AND pm.meta_value IS NOT NULL
              AND pm2.meta_key = 'location_datalayer_id'
              AND pm2.meta_value = %s
            ORDER BY p.post_title ASC",
					$datalayer_id
				)
			);
		}

		$datalayer_locations = [];

		foreach ( $datalayer_locations_db as $location_db ) {
			$location = self::prepare_location( $location_db->ID );
			if ( $location ) {
				$datalayer_locations[] = $location;
			}
		}

		// Create a feature collection to parse the locations to a geoPHP object.
		$feature_collection = [
			'type'     => 'FeatureCollection',
			'id'       => $datalayer_id,
			'title'    => $datalayer->post_title,
			'features' => $datalayer_locations,
		];

		$feature_collection = wp_json_encode( $feature_collection );

		return $feature_collection;
	}

	/**
	 * Prepare a location for the feature collection.
	 *
	 * @param int    $location_id The location ID.
	 * @param string $projection  The projection.
	 *
	 * @return array The location data.
	 */
	public static function prepare_location( $location_id, $projection = false ) {
		$location = get_post( $location_id );

		// Retrieve the geometry based on the type of request.
		$geometry_json = get_post_meta( $location_id, 'geometry', true );

		if ( ! $geometry_json ) {
			return [];
		}

		$item_data          = json_decode( $geometry_json, true );
		$item_data['id']    = $location_id;
		$item_data['title'] = get_the_title( $location_id );

		unset( $item_data['properties'] );

		$dataset_id = get_post_meta( $location_id, 'location_datalayer_id', true );

		// Add location title based on the post title.
		$location_title                   = $location->post_title;
		$item_data['properties']['title'] = $location_title;

		// Get all cmb2 fields for the dataset post type.
		$source_fields = get_post_meta( $dataset_id, 'source_fields', true );
		if ( ! empty( $source_fields ) ) {
			foreach ( $source_fields as $source_field ) {
				// Include only fields that are set to show.
				if ( ! isset( $source_field['field_show'] ) || 'on' !== $source_field['field_show'] ) {
					continue;
				}

				// Check if post meta is object, then convert it to an array.
				$field_value = get_post_meta( $location_id, 'field_' . $source_field['field_label'], true );
				if ( is_object( $field_value ) ) {
					$field_value = (array) $field_value;
				}
				$item_data['properties'][ $source_field['field_display_label'] ] = $field_value;
			}
		}

		// Get tooltip information.
		$item_data['properties']['tooltip'] = Locations::get_location_tooltip( $dataset_id, $location_id );

		// Check if the post has a featured image and add it to the item data.
		if ( get_the_post_thumbnail_url( $location_id, 'large' ) ) {
			$thumb_image                               = get_the_post_thumbnail_url( $location_id, 'large' );
			$thumb_id                                  = get_post_thumbnail_id( $location_id );
			$item_data['properties']['post_thumbnail'] = self::create_image_output( $thumb_id, $thumb_image );
		}

		// Get marker information.
		$item_marker                                = Locations::get_location_marker( $dataset_id, $location_id );
		$item_data['properties']['marker']['color'] = $item_marker['color'];
		$item_data['properties']['marker']['icon']  = Locations::get_location_marker_url( $item_marker['icon'] );
		// In new versions of the Frontend plugin, we use icon_name, but for backwards compatibility we also keep icon.
		$item_data['properties']['marker']['icon_name'] = $item_marker['icon'];

		if ( isset( $projection ) ) {
			$item_data = Conversion::convert_coordinates( $item_data, $projection );
		}

		return $item_data;
	}

	/**
	 * Create image output.
	 *
	 * @param int    $id The attachment ID.
	 * @param string $image The image URL.
	 *
	 * @return array The image data.
	 */
	public static function create_image_output( $id, $image ) {
		$attachment_meta = wp_get_attachment_metadata( $id );
		$attachment      = get_post( $id );

		if ( ! $attachment_meta || ! $attachment ) {
			return [];
		}

		$output = [
			'id'          => $id,
			'url'         => $image,
			'width'       => $attachment_meta['width'],
			'height'      => $attachment_meta['height'],
			'filesize'    => $attachment_meta['filesize'],
			'alt'         => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'     => wp_get_attachment_caption( $id ),
			'description' => $attachment->post_content,
		];

		return $output;
	}

	/**
	 * Replace the {field} tokens in a text with the values of the source fields.
	 *
	 * A token can point to a nested value with dot notation, to any depth, e.g. {payment.cost}
	 * or {location.address}. Numeric segments select an item of a list, e.g. {units.0.floor}.
	 * A token that exactly matches a field name always wins, so field names that contain
	 * a dot keep working.
	 *
	 * Tokens whose (first) field is unknown are left untouched. Tokens that point to a known
	 * field but to a missing, array or object value are replaced by an empty string.
	 *
	 * @param string $text   The text with the tokens.
	 * @param array  $fields The source field values, keyed by field name.
	 *
	 * @return string The text with the tokens replaced.
	 */
	public static function replace_source_field_tokens( $text, $fields ) {
		if ( ! is_string( $text ) || '' === $text || false === strpos( $text, '{' ) || empty( $fields ) ) {
			return $text;
		}

		return preg_replace_callback(
			'/\{([^{}]+)\}/',
			function ( $matches ) use ( $fields ) {
				return self::resolve_source_field_token( $matches[1], $fields ) ?? $matches[0];
			},
			$text
		);
	}

	/**
	 * Check whether a text has a source field token that does not resolve to a value.
	 *
	 * A token counts as empty when its (first) field is unknown, for example because
	 * the field is not set to show, or when it resolves to an empty string.
	 *
	 * @param string $text   The text with the tokens.
	 * @param array  $fields The source field values, keyed by field name.
	 *
	 * @return bool True if at least one token is empty, false otherwise.
	 */
	public static function has_empty_source_field_token( $text, $fields ) {
		if ( ! is_string( $text ) || ! preg_match_all( '/\{([^{}]+)\}/', $text, $matches ) ) {
			return false;
		}

		foreach ( $matches[1] as $token ) {
			$value = self::resolve_source_field_token( $token, is_array( $fields ) ? $fields : [] );

			if ( null === $value || '' === trim( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve a single source field token to its formatted value.
	 *
	 * @param string $token  The token, without braces, e.g. 'slug' or 'payment.cost'.
	 * @param array  $fields The source field values, keyed by field name.
	 *
	 * @return string|null The formatted value, or null if the (first) field is unknown.
	 */
	public static function resolve_source_field_token( $token, $fields ) {
		if ( array_key_exists( $token, $fields ) ) {
			return self::format_source_field_value( $fields[ $token ] );
		}

		$segments = explode( '.', $token );
		if ( count( $segments ) < 2 || ! array_key_exists( $segments[0], $fields ) ) {
			return null;
		}

		$value = self::get_nested_value( $fields[ $segments[0] ], array_slice( $segments, 1 ) );

		return self::format_source_field_value( $value );
	}

	/**
	 * Get a nested value from an array or object by following a path of keys.
	 *
	 * @param mixed    $data The array or object to search in.
	 * @param string[] $path The keys to follow, from the outside in.
	 *
	 * @return mixed|null The value, or null if the path doesn't exist.
	 */
	public static function get_nested_value( $data, $path ) {
		foreach ( $path as $key ) {
			if ( is_array( $data ) && array_key_exists( $key, $data ) ) {
				$data = $data[ $key ];
			} elseif ( is_object( $data ) && property_exists( $data, $key ) ) {
				$data = $data->{$key};
			} else {
				return null;
			}
		}

		return $data;
	}

	/**
	 * Format a source field value for use in a text.
	 *
	 * Booleans become 'true' or 'false', like they are stored on import. Arrays, objects
	 * and null become an empty string.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The formatted value.
	 */
	public static function format_source_field_value( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		return '';
	}
}
