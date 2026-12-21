<?php
/**
 * Adds datalayers post type and support for mapping fieldlabels.
 *
 * @package    Openkaarten_Base_Plugin
 * @subpackage Openkaarten_Base_Plugin/Admin
 * @author     Richard Korthuis <richardkorthuis@acato.nl>
 */

namespace Openkaarten_Base_Plugin\Admin;

use geoPHP\Exception\IOException;
use geoPHP\geoPHP;

/**
 * Adds datalayers post type and support for mapping fieldlabels.
 */
class Datalayers {

	/**
	 * The CMB2 object id.
	 *
	 * @var int
	 */
	private static $cmb_object_id;

	/**
	 * The datalayer type.
	 *
	 * @var string
	 */
	private static $datalayer_type;

	/**
	 * The datalayer URL type.
	 *
	 * @var string
	 */
	private static $datalayer_url_type;

	/**
	 * The datalayer URL.
	 *
	 * @var string
	 */
	private static $datalayer_url;

	/**
	 * Whether the datalayer fetch failed.
	 *
	 * @var bool
	 */
	private static $datalayer_fetch_error = false;

	/**
	 * Per-request cache of fetched datalayer URL responses, keyed by URL.
	 *
	 * @var array<string, mixed>
	 */
	private static $datalayer_url_data_cache = [];

	/**
	 * Per-request cache of the overridden source_fields meta value, keyed by object ID, datalayer type and URL.
	 *
	 * @var array<string, mixed>
	 */
	private static $source_fields_override_cache = [];

	/**
	 * The singleton instance of this class.
	 *
	 * @access private
	 * @var    Datalayers|null $instance The singleton instance of this class.
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance of this class.
	 *
	 * @return Datalayers The singleton instance of this class.
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new Datalayers();
		}

		return self::$instance;
	}

	/**
	 * Initialize the class and set its properties.
	 *
	 * @return void
	 */
	private function __construct() {
		// Define global $cmb object id.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification is not needed here.
		if ( ! empty( $_POST['post_ID'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification is not needed here.
			self::$cmb_object_id = intval( $_POST['post_ID'] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verification is not needed here.
		if ( ! empty( $_GET['post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verification is not needed here.
			self::$cmb_object_id = intval( $_GET['post'] );
		}

		add_action( 'init', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'register_datalayer_post_type' ] );
		add_action( 'wp_trash_post', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'delete_datalayer_locations' ], 10, 1 );
		add_action( 'admin_init', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'migrate_tooltip_image_to_top_level' ] );

		// Check the post type of the CMB object, otherwise this code is also executed on other post types.
		$post_type = get_post_type( self::$cmb_object_id );
		if ( $post_type && 'owc_ok_datalayer' !== $post_type ) {
			return;
		}

		add_action( 'cmb2_admin_init', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'add_datalayer_metaboxes' ] );
		add_action( 'cmb2_admin_init', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'add_tooltip_metaboxes' ] );
		add_action( 'cmb2_admin_init', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'add_markers_metaboxes' ] );
		add_action( 'cmb2_after_form', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'cmb2_after_form_do_js_validation' ] );
		add_filter( 'cmb2_override_source_fields_meta_value', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'override_source_fields_meta_value' ], 10, 2 );
		add_action( 'cmb2_save_post_fields', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'cmb2_save_datalayer_fields' ], 10, 4 );
		add_filter( 'openkaarten_marker_color_options', [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'get_custom_marker_colors' ] );
	}

	/**
	 * Register the datalayer post type.
	 *
	 * @return void
	 */
	public static function register_datalayer_post_type() {
		$labels = [
			'name'               => _x( 'Datalayers', 'post type general name', 'openkaarten-base' ),
			'singular_name'      => _x( 'Datalayer', 'post type singular name', 'openkaarten-base' ),
			'menu_name'          => _x( 'Datalayers', 'admin menu', 'openkaarten-base' ),
			'name_admin_bar'     => _x( 'Datalayer', 'add new on admin bar', 'openkaarten-base' ),
			'add_new'            => _x( 'Add New', 'datalayer', 'openkaarten-base' ),
			'add_new_item'       => __( 'Add New Datalayer', 'openkaarten-base' ),
			'new_item'           => __( 'New Datalayer', 'openkaarten-base' ),
			'edit_item'          => __( 'Edit Datalayer', 'openkaarten-base' ),
			'view_item'          => __( 'View Datalayer', 'openkaarten-base' ),
			'all_items'          => __( 'All Datalayers', 'openkaarten-base' ),
			'search_items'       => __( 'Search Datalayers', 'openkaarten-base' ),
			'parent_item_colon'  => __( 'Parent Datalayers:', 'openkaarten-base' ),
			'not_found'          => __( 'No datalayers found.', 'openkaarten-base' ),
			'not_found_in_trash' => __( 'No datalayers found in Trash.', 'openkaarten-base' ),
		];

		$args = [
			'labels'             => $labels,
			'description'        => __( 'Description.', 'openkaarten-base' ),
			'public'             => false,
			'publicly_queryable' => false,
			'show_ui'            => true,
			'show_in_menu'       => true,
			'menu_icon'          => 'dashicons-admin-site',
			'capability_type'    => 'post',
			'has_archive'        => false,
			'hierarchical'       => false,
			'supports'           => [ 'title' ],
			'taxonomies'         => [],
		];

		register_post_type( 'owc_ok_datalayer', $args );
	}

	/**
	 * Add the datalayer metaboxes.
	 *
	 * @return void
	 */
	public static function add_datalayer_metaboxes() {
		$cmb = new_cmb2_box(
			[
				'id'           => 'datalayer_metabox',
				'title'        => __( 'Datalayer', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_datalayer_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Datalayer Type', 'openkaarten-base' ),
				'id'         => 'datalayer_type',
				'type'       => 'radio_inline',
				'options'    => [
					'fileinput' => __( 'File', 'openkaarten-base' ),
					'url'       => __( 'URL', 'openkaarten-base' ),
					'melvin'    => __( 'Melvin (NDW)', 'openkaarten-base' ),
				],
				'attributes' => [
					'data-validation' => 'required',
				],
				'default'    => 'fileinput',
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Datalayer File', 'openkaarten-base' ),
				'id'         => 'datalayer_file',
				'type'       => 'file',
				'options'    => [
					'url' => false,
				],
				'attributes' => [
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'fileinput',
				],
			]
		);

		// Check if datalayer type is set. If not, then check if the post is updated and get the datalayer type from the post.
		self::$datalayer_type = get_post_meta( self::$cmb_object_id, 'datalayer_type', true );

		if ( empty( self::$datalayer_type ) && isset( $_POST['datalayer_type'] ) && ! empty( sanitize_text_field( wp_unslash( $_POST['datalayer_type'] ) ) ) ) {
			// Check nonce.
			if ( ! isset( $_POST['openkaarten_cmb2_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['openkaarten_cmb2_nonce'] ) ), 'openkaarten_cmb2_nonce' ) ) {
				return;
			}

			if ( ! empty( sanitize_text_field( wp_unslash( $_POST['datalayer_type'] ) ) ) ) {
				self::$datalayer_type = sanitize_text_field( wp_unslash( $_POST['datalayer_type'] ) );
			}
		}

		// Check if datalayer type is set. If not, then check if the post is updated and get the datalayer type from the post.
		// If the datalayer type is set, then disable the field.
		self::$datalayer_url = get_post_meta( self::$cmb_object_id, 'datalayer_url', true );
		if ( empty( self::$datalayer_type ) && isset( $_POST['datalayer_url'] ) && ! empty( sanitize_text_field( wp_unslash( $_POST['datalayer_url'] ) ) ) ) {
			// Check nonce.
			if ( ! isset( $_POST['openkaarten_cmb2_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['openkaarten_cmb2_nonce'] ) ), 'openkaarten_cmb2_nonce' ) ) {
				return;
			}

			self::$datalayer_url = sanitize_text_field( wp_unslash( $_POST['datalayer_url'] ) );
		}

		$cmb->add_field(
			[
				'name'       => __( 'Datalayer URL', 'openkaarten-base' ),
				'id'         => 'datalayer_url',
				'type'       => 'text_url',
				'desc'       => __( 'Insert a valid URL. The URL must be accessible by the server and the output has to be a supported format: JSON, geoJSON, KML or XML.', 'openkaarten-base' ) .
								'<br /><span style="color: red;"><strong>' . __( 'Be aware: updating this field will automatically reset the title field mapping and the field mapping and will remove and re-import all locations for the import URL type datalayers.', 'openkaarten-base' ) . '</strong></span>',
				'attributes' => [
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'url',
				],
				'after'      => self::$datalayer_url ? '<p><a href="' . self::$datalayer_url . '" class="button" target="_blank">' . __( 'View source data', 'openkaarten-base' ) . '</a></p>' : '',
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Datalayer URL type', 'openkaarten-base' ),
				'id'         => 'datalayer_url_type',
				'type'       => 'radio_inline',
				'desc'       => __( 'Select import to import locations: locations will be synced automatically every hour or manually with the sync button. Select live to retrieve the datalayers from the source directly without importing them.', 'openkaarten-base' ),
				'options'    => [
					'import' => __( 'Import', 'openkaarten-base' ),
					'live'   => __( 'Live', 'openkaarten-base' ),
				],
				'default'    => 'import',
				'attributes' => [
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'url',
				],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Melvin client ID', 'openkaarten-base' ),
				'id'         => 'melvin_client_id',
				'type'       => 'text',
				'desc'       => __( 'The client ID of your Melvin service account, exactly as issued by NDW. You can request a service account at the NDW service desk.', 'openkaarten-base' ),
				'attributes' => [
					'autocomplete'           => 'off',
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'melvin',
				],
			]
		);

		$cmb->add_field(
			[
				'name'            => __( 'Melvin client secret', 'openkaarten-base' ),
				'id'              => 'melvin_client_secret',
				'type'            => 'text',
				'desc'            => __( 'The client secret of your Melvin service account. It is stored and never shown again. Leave empty to keep the current secret.', 'openkaarten-base' ),
				// Never print the stored secret back into the form.
				'escape_cb'       => '__return_empty_string',
				'sanitization_cb' => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'sanitize_melvin_client_secret' ],
				'attributes'      => [
					'type'                   => 'password',
					'autocomplete'           => 'new-password',
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'melvin',
				],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Melvin area ID', 'openkaarten-base' ),
				'id'         => 'melvin_area_ids',
				'type'       => 'text',
				'desc'       => sprintf(
					/* translators: %s: link to the public Melvin map. */
					__( 'The number Melvin uses for your area, for example 466 for Hoeksche Waard. This is not the CBS municipality code. To find it, open %s, filter on your municipality and copy the number after "areas=" in the address bar. Separate multiple areas with commas.', 'openkaarten-base' ),
					'<a href="https://melvin.ndw.nu/public" target="_blank" rel="noopener">melvin.ndw.nu/public</a>'
				),
				'attributes' => [
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'melvin',
				],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Melvin days ahead', 'openkaarten-base' ),
				'id'         => 'melvin_days',
				'type'       => 'text',
				'desc'       => __( 'The number of days ahead to show roadworks and events for, starting today. A whole number from 1. The roadworks and events are imported every hour.', 'openkaarten-base' ),
				'default'    => Melvin::DEFAULT_DAYS,
				'attributes' => [
					'type'                   => 'number',
					'min'                    => 1,
					'step'                   => 1,
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => 'melvin',
				],
			]
		);

		$cmb = new_cmb2_box(
			[
				'id'           => 'datalayer_import_metabox',
				'title'        => __( 'Datalayer Import', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_import_sync_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name' => __( 'Datalayer Import', 'openkaarten-base' ),
				'id'   => 'datalayer_import_sync',
				'type' => 'import_sync',
			]
		);

		if ( ! self::$cmb_object_id ) {
			return;
		}

		$cmb = new_cmb2_box(
			[
				'id'           => 'title_field_mapping_metabox',
				'title'        => __( 'Title field mapping', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
			]
		);

		self::$datalayer_type     = get_post_meta( $cmb->object_id(), 'datalayer_type', true );
		self::$datalayer_url_type = get_post_meta( $cmb->object_id(), 'datalayer_url_type', true ) ? : 'import';

		$source_fields = self::get_datalayer_source_fields( self::$cmb_object_id );

		if ( is_wp_error( $source_fields ) ) {
			// Add error message via admin notice.
			Helper::add_error_message( $source_fields->get_error_message() );
			self::$datalayer_fetch_error = true;

			return;
		}

		// Stop here if we can't get the source fields.
		if ( empty( $source_fields ) ) {
			$source_fields = [ 'title' ];
		}

		$source_fields_for_title_mapping = array_map(
			function ( $field ) {
				return '{' . $field . '}';
			},
			$source_fields
		);

		$cmb = new_cmb2_box(
			[
				'id'           => 'title_field_mapping_metabox',
				'title'        => __( 'Title field mapping', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_title_mapping_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Title field mapping', 'openkaarten-base' ),
				'id'         => 'title_field_mapping',
				'type'       => 'text',
				// translators: %s: source fields.
				'desc'       => sprintf( __( 'Use the source fields to compose the title of a location. Place the fields in {brackets}. You can use the following fields for this datalayer:<br />%s.', 'openkaarten-base' ), implode( ', ', $source_fields_for_title_mapping ) ) .
								'<br />' . __( 'Use dot notation for nested values, e.g. {payment.cost}.', 'openkaarten-base' ) .
								'<br /><span style="color: red;"><strong>' . __( 'Be aware: updating this field will automatically sync all items!', 'openkaarten-base' ) . '</strong></span>',
				'attributes' => [
					'required'               => 'required',
					'data-conditional-id'    => 'datalayer_type',
					'data-conditional-value' => wp_json_encode( [ 'fileinput', 'url', 'melvin' ] ),
				],
				'default'    => ! empty( $source_fields_for_title_mapping ) ? $source_fields_for_title_mapping[0] : '',
			]
		);

		$cmb = new_cmb2_box(
			[
				'id'           => 'field_mapping_metabox',
				'title'        => __( 'Field mapping', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
			]
		);

		$group_field_id = $cmb->add_field(
			[
				'id'           => 'source_fields',
				'type'         => 'group',
				'repeatable'   => false,
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
				'before_group' => '<p><input type="checkbox" id="show_check_all" name="show_check_all" value="1" /><label for="show_check_all">' . __( 'Check all show checkboxes', 'openkaarten-base' ) . '</label><br />
								   <input type="checkbox" id="required_check_all" name="required_check_all" value="1" /><label for="required_check_all">' . __( 'Check all required checkboxes', 'openkaarten-base' ) . '</label></p>',
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name'       => __( 'Label from JSON', 'openkaarten-base' ),
				'id'         => 'field_type',
				'type'       => 'select',
				'options'    => [
					'text'        => __( 'Text', 'openkaarten-base' ),
					'textarea'    => __( 'Textarea', 'openkaarten-base' ),
					'wysiwyg'     => __( 'WYSIWYG', 'openkaarten-base' ),
					'text_time'   => __( 'Timepicker', 'openkaarten-base' ),
					'text_date'   => __( 'Datepicker', 'openkaarten-base' ),
					'text_url'    => __( 'URL', 'openkaarten-base' ),
					'text_number' => __( 'Number', 'openkaarten-base' ),
				],
				'show_on_cb' => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name'       => __( 'Label from source', 'openkaarten-base' ),
				'id'         => 'field_label',
				'type'       => 'text',
				'attributes' => [
					'readonly' => true,
				],
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name' => __( 'Display label', 'openkaarten-base' ),
				'id'   => 'field_display_label',
				'type' => 'text',
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name' => __( 'Show', 'openkaarten-base' ),
				'id'   => 'field_show',
				'type' => 'checkbox',
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name' => __( 'Required', 'openkaarten-base' ),
				'id'   => 'field_required',
				'type' => 'checkbox',
			]
		);
	}

	/**
	 * Add the tooltip metaboxes.
	 *
	 * @return void
	 */
	public static function add_tooltip_metaboxes() {
		$cmb = new_cmb2_box(
			[
				'id'           => 'tooltip_metabox',
				'title'        => __( 'Tooltip configuration', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name'            => __( 'Image URL', 'openkaarten-base' ),
				'id'              => 'tooltip_image_url',
				'type'            => 'text',
				'sanitization_cb' => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'sanitize_tooltip_image_url' ],
			]
		);

		$cmb->add_field(
			[
				'name'            => __( 'Image Alt Text', 'openkaarten-base' ),
				'id'              => 'tooltip_image_alt_text',
				'type'            => 'text',
				'sanitization_cb' => 'sanitize_text_field',
			]
		);

		$cmb->add_field(
			[
				'id'         => 'tooltip',
				'type'       => 'flexible',
				'options'    => [
					'sortable' => true,
				],
				'show_on_cb' => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_field_mapping_metabox' ],
				'layouts'    => [
					'title'  => [
						'title'  => __( 'Title', 'openkaarten-base' ),
						'fields' => [
							[
								'type' => 'text',
								'name' => __( 'Title', 'openkaarten-base' ),
								'id'   => 'title',
							],
						],
					],
					'meta'   => [
						'title'  => __( 'Meta', 'openkaarten-base' ),
						'fields' => [
							[
								'type' => 'text',
								'name' => __( 'Meta', 'openkaarten-base' ),
								'id'   => 'meta',
							],
						],
					],
					'text'   => [
						'title'  => __( 'Text', 'openkaarten-base' ),
						'fields' => [
							[
								'type' => 'textarea',
								'name' => __( 'Text', 'openkaarten-base' ),
								'id'   => 'text',
							],
						],
					],
					'button' => [
						'title'  => __( 'Button', 'openkaarten-base' ),
						'fields' => [
							[
								'type' => 'text',
								'name' => __( 'Button Text', 'openkaarten-base' ),
								'id'   => 'button_text',
							],
							[
								'type' => 'text',
								'name' => __( 'Button URL', 'openkaarten-base' ),
								'id'   => 'button_url',
							],
						],
					],
				],
			]
		);
	}

	/**
	 * Returns an array of predefined marker-color options.
	 *
	 * This function provides an associative array of marker-color class names as keys
	 * and their corresponding color names as values. Intended for use in CMB2
	 * select fields or other UI elements that require consistent color options.
	 *
	 * @return array Associative array of marker-color class names and their and their labels.
	 */
	public static function get_marker_color_options() {
		$default_colors = [
			'marker-black'       => __( 'Black', 'openkaarten-base' ),
			'marker-blue'        => __( 'Blue', 'openkaarten-base' ),
			'marker-brown'       => __( 'Brown', 'openkaarten-base' ),
			'marker-darkgray'    => __( 'Dark Gray', 'openkaarten-base' ),
			'marker-deep-purple' => __( 'Deep Purple', 'openkaarten-base' ),
			'marker-gray'        => __( 'Gray', 'openkaarten-base' ),
			'marker-green'       => __( 'Green', 'openkaarten-base' ),
			'marker-navy-blue'   => __( 'Navy Blue', 'openkaarten-base' ),
			'marker-orange'      => __( 'Orange', 'openkaarten-base' ),
			'marker-purple'      => __( 'Purple', 'openkaarten-base' ),
			'marker-red'         => __( 'Red', 'openkaarten-base' ),
			'marker-turquoise'   => __( 'Turquoise', 'openkaarten-base' ),
		];

		return apply_filters( 'openkaarten_marker_color_options', $default_colors );
	}

	/**
	 * Returns an associative array mapping the predefined marker-color class
	 * names to their hex color values.
	 *
	 * This mirrors get_marker_color_options() but provides the actual hex values,
	 * so the color-picker swatches and any place that needs to render a preset
	 * class as a real color can share a single source of truth.
	 *
	 * @return array Associative array of marker-color class names and their hex values.
	 */
	public static function get_marker_color_palette() {
		$default_palette = [
			'marker-black'       => '#000000',
			'marker-blue'        => '#0072B2',
			'marker-brown'       => '#A0522D',
			'marker-darkgray'    => '#555555',
			'marker-deep-purple' => '#4B0082',
			'marker-gray'        => '#757575',
			'marker-green'       => '#328725',
			'marker-navy-blue'   => '#001D5F',
			'marker-orange'      => '#F4801B',
			'marker-purple'      => '#792487',
			'marker-red'         => '#9F0000',
			'marker-turquoise'   => '#3B7BA0',
			'marker-yellow'      => '#7E7722',
		];

		return apply_filters( 'openkaarten_marker_color_palette', $default_palette );
	}

	/**
	 * Check whether a value is a valid hex color (#rgb or #rrggbb).
	 *
	 * @param mixed $value The value to check.
	 *
	 * @return bool Whether the value is a hex color.
	 */
	public static function is_hex_color( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value );
	}

	/**
	 * Resolve a stored marker-color value to a hex color.
	 *
	 * Accepts either a custom hex value (e.g. '#ff5733'), which is returned as-is,
	 * or a predefined marker-color class name (e.g. 'marker-blue'), which is looked
	 * up in the color palette. Returns an empty string when the value can't be resolved.
	 *
	 * @param string $value The stored marker-color value (hex or class name).
	 *
	 * @return string The resolved hex color, or an empty string.
	 */
	public static function resolve_marker_color_hex( $value ) {
		if ( empty( $value ) ) {
			return '';
		}

		if ( self::is_hex_color( $value ) ) {
			return $value;
		}

		$palette = self::get_marker_color_palette();

		return isset( $palette[ $value ] ) ? $palette[ $value ] : '';
	}

	/**
	 * Customize the available marker color options for map markers.
	 *
	 * This function allows additional marker colors to be added or existing ones to be modified
	 * via the 'openkaarten_marker_color_options' filter.
	 *
	 * @param array $colors Existing array of marker-color class names and their labels.
	 *
	 * @return array Modified array of marker colors.
	 */
	public static function get_custom_marker_colors( array $colors ): array {
		$colors['marker-yellow'] = __( 'Yellow', 'openkaarten-base' );

		return $colors;
	}


	/**
	 * Add the markers metaboxes.
	 *
	 * @return void
	 */
	public static function add_markers_metaboxes() {
		if ( ! self::$cmb_object_id ) {
			return;
		}

		if ( self::$datalayer_fetch_error ) {
			return;
		}

		$prefix = 'datalayer_markers_';

		$cmb = new_cmb2_box(
			[
				'id'           => $prefix . 'metabox',
				'title'        => __( 'Datalayer markers', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_markers_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name'             => __( 'Default marker icon', 'openkaarten-base' ),
				'desc'             => __( 'Select the default icon for the marker for the whole datalayer.', 'openkaarten-base' ),
				'id'               => 'default_marker_icon',
				'type'             => 'select',
				'show_option_none' => true,
				'options_cb'       => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'cmb2_marker_icons_options' ],
			]
		);

		$cmb->add_field(
			[
				'name'    => __( 'Default marker color', 'openkaarten-base' ),
				'desc'    => __( 'Select the default color for the marker for the whole datalayer.', 'openkaarten-base' ),
				'id'      => 'default_marker_color',
				'type'    => 'select',
				'default' => 'marker-blue', // default 'Blue'.
				'options' => self::get_marker_color_options(),
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Default custom marker color', 'openkaarten-base' ),
				'desc'       => __( 'Optional. Pick a custom color to override the selected default marker color above.', 'openkaarten-base' ),
				'id'         => 'default_marker_color_custom',
				'type'       => 'colorpicker',
				'attributes' => [
					'data-colorpicker' => wp_json_encode(
						[
							'palettes' => array_values( self::get_marker_color_palette() ),
						]
					),
				],
			]
		);

		$cmb->add_field(
			[
				'name'       => __( 'Field to customize marker on', 'openkaarten-base' ),
				'desc'       => __( 'Select the field that determines what marker should be shown.', 'openkaarten-base' ),
				'id'         => 'marker_field',
				'type'       => 'select',
				'options_cb' => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'cmb2_get_source_fields_options' ],
			]
		);

		$group_field_id = $cmb->add_field(
			[
				'id'         => 'markers',
				'type'       => 'group',
				'repeatable' => true,
				'options'    => [
					'group_title'   => __( 'Marker {#}', 'openkaarten-base' ),
					'add_button'    => __( 'Add Marker', 'openkaarten-base' ),
					'remove_button' => __( 'Remove Marker', 'openkaarten-base' ),
					'sortable'      => true,
					'closed'        => true,
				],
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name' => __( 'Field value', 'openkaarten-base' ),
				'desc' => __( 'The value that should be matched to the field. If the value matches, this marker should be used.', 'openkaarten-base' ),
				'id'   => 'field_value',
				'type' => 'text',
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name'             => __( 'Icon', 'openkaarten-base' ),
				'desc'             => __( 'Select the icon for the marker.', 'openkaarten-base' ),
				'id'               => 'marker_icon',
				'type'             => 'select',
				'show_option_none' => true,
				'options_cb'       => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'cmb2_marker_icons_options' ],
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name'    => __( 'Marker color', 'openkaarten-base' ),
				'desc'    => __( 'Select the color for the marker.', 'openkaarten-base' ),
				'id'      => 'marker_color',
				'type'    => 'select',
				'default' => 'marker-black', // Default 'Black'.
				'options' => self::get_marker_color_options(),
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name'       => __( 'Custom marker color', 'openkaarten-base' ),
				'desc'       => __( 'Optional. Pick a custom color to override the selected marker color above.', 'openkaarten-base' ),
				'id'         => 'marker_color_custom',
				'type'       => 'colorpicker',
				'attributes' => [
					'data-colorpicker' => wp_json_encode(
						[
							'palettes' => array_values( self::get_marker_color_palette() ),
						]
					),
				],
			]
		);

		$cmb->add_group_field(
			$group_field_id,
			[
				'name' => __( 'Marker preview', 'openkaarten-base' ),
				'id'   => 'marker_preview',
				'type' => 'markerpreview',
			]
		);

		$prefix = 'datalayer_locations_';

		$cmb = new_cmb2_box(
			[
				'id'           => $prefix . 'metabox',
				'title'        => __( 'Datalayer locations', 'openkaarten-base' ),
				'object_types' => [ 'owc_ok_datalayer' ],
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_locations_metabox' ],
			]
		);

		$cmb->add_field(
			[
				'name'         => __( 'Locations', 'openkaarten-base' ),
				'id'           => $prefix . 'locations',
				'type'         => 'openstreetmap',
				'none_value'   => __( 'No locations attached', 'openkaarten-base' ),
				'show_in_rest' => true,
				'before_field' => '<p><strong>' . __( 'The following locations are attached to this datalayer:', 'openkaarten-base' ) . '</strong></p>',
				'show_on_cb'   => [ 'Openkaarten_Base_Plugin\Admin\Datalayers', 'show_locations_metabox' ],
			]
		);
	}

	/**
	 * Get the OpenGemeenten icons.
	 *
	 * @return array The OpenGemeenten icons.
	 */
	public static function get_icons() {
		$icons = [];
		foreach ( glob( plugin_dir_path( dirname( __DIR__ ) ) . 'opengemeenten-iconenset/Regular/*.svg' ) as $icon ) {
			$icon           = basename( $icon );
			$icon           = str_replace( '.svg', '', $icon );
			$icons[ $icon ] = $icon;
		}
		return $icons;
	}

	/**
	 * Check if the current screen is the correct CMB2 screen.
	 *
	 * @return bool
	 */
	public static function is_correct_cmb2_screen() {
		// Get the current screen object.
		$screen = get_current_screen();

		// Check if we are on the edit screen of a specific custom post type.
		if ( 'owc_ok_datalayer' === $screen->post_type && 'post' === $screen->base ) {
			return true;
		}

		return false;
	}

	/**
	 * Show the datalayer metabox.
	 *
	 * @return bool
	 */
	public static function show_datalayer_metabox() {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		return true;
	}

	/**
	 * Show the title mapping metabox.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return bool
	 */
	public static function show_title_mapping_metabox( $cmb ) {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		return self::has_datalayer_source( $cmb->object_id() );
	}

	/**
	 * Show the field mapping metabox.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return bool
	 */
	public static function show_field_mapping_metabox( $cmb ) {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		return self::has_datalayer_source( $cmb->object_id() );
	}

	/**
	 * Show the import sync metabox.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return bool
	 */
	public static function show_import_sync_metabox( $cmb ) {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		if ( 'live' === self::$datalayer_url_type ) {
			return false;
		}

		// Check if title field mapping is done.
		$title_field_mapping = get_post_meta( $cmb->object_id(), 'title_field_mapping', true );

		return in_array( self::$datalayer_type, [ 'url', 'melvin' ], true ) && 'import' === self::$datalayer_url_type && ! empty( $title_field_mapping );
	}

	/**
	 * Show the markers metabox.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return bool
	 */
	public static function show_markers_metabox( $cmb ) {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		return self::has_datalayer_source( $cmb->object_id() );
	}

	/**
	 * Show the locations metabox.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return bool
	 */
	public static function show_locations_metabox( $cmb ) {
		if ( ! self::is_correct_cmb2_screen() ) {
			return false;
		}

		if ( self::$datalayer_fetch_error ) {
			return false;
		}

		if ( 'live' === self::$datalayer_url_type ) {
			return true;
		}

		$title_field_mapping = get_post_meta( $cmb->object_id(), 'title_field_mapping', true );

		return self::has_datalayer_source( $cmb->object_id() ) && ! empty( $title_field_mapping );
	}

	/**
	 * Check if the source of the selected datalayer type is filled in.
	 *
	 * @param int $object_id The object ID.
	 *
	 * @return bool
	 */
	private static function has_datalayer_source( $object_id ) {
		switch ( self::$datalayer_type ) {
			case 'url':
				return ! empty( get_post_meta( $object_id, 'datalayer_url', true ) );
			case 'melvin':
				return ! empty( get_post_meta( $object_id, 'melvin_area_ids', true ) );
			case 'fileinput':
			default:
				return ! empty( get_post_meta( $object_id, 'datalayer_file', true ) );
		}
	}

	/**
	 * Get the datalayers for the dropdown.
	 *
	 * @param string $value The value.
	 * @param int    $object_id The object ID.
	 *
	 * @return mixed
	 */
	public static function override_source_fields_meta_value( $value, $object_id ) {
		// Only set the default if the original value has not been overridden,
		// and if there is no existing value.
		if ( 'cmb2_field_no_override_val' !== $value ) {
			return $value;
		}

		$source_fields = get_post_meta( $object_id, 'source_fields', true );

		if ( $source_fields ) {
			return $value;
		}

		// CMB2 applies this filter for every read of the (repeatable group) field, so compute the result only once per request.
		$cache_key = $object_id . '|' . self::$datalayer_type . '|' . self::$datalayer_url;
		if ( ! array_key_exists( $cache_key, self::$source_fields_override_cache ) ) {
			self::$source_fields_override_cache[ $cache_key ] = self::compute_source_fields_override_value( $value, $object_id );
		}

		return self::$source_fields_override_cache[ $cache_key ];
	}

	/**
	 * Build the default source_fields value from the datalayer file or URL.
	 *
	 * @param mixed $value The original (non-overridden) value.
	 * @param int   $object_id The object ID.
	 *
	 * @return mixed
	 */
	private static function compute_source_fields_override_value( $value, $object_id ) {
		$file_contents = self::get_datalayer_data( $object_id, self::$datalayer_type );

		if ( ! $file_contents ) {
			return $value;
		}

		// Check if data is a WP_Error.
		if ( is_wp_error( $file_contents ) ) {
			// Add error message via admin notice.
			Helper::add_error_message( $file_contents->get_error_message() );
			self::$datalayer_fetch_error = true;

			return [];
		}

		// Melvin always has the same fields, also when it has no situations at the moment.
		if ( 'melvin' === self::$datalayer_type ) {
			return array_map(
				function ( $field ) {
					return [
						'field_label'         => $field,
						'field_display_label' => $field,
						'field_show'          => in_array( $field, Melvin::CARD_FIELDS, true ) ? 'on' : false,
					];
				},
				Melvin::FIELDS
			);
		}

		try {
			$data = geoPHP::load( $file_contents );

			if ( empty( $data->getComponents() ) ) {
				return $value;
			}

			$datalayer_properties = $data->getComponents()[0]->getData();

			if ( empty( $datalayer_properties ) ) {
				// Fallback to get the properties from the $geom directly instead of the components. This is needed for some GeoJSON files that don't have the properties in the components, but directly in the geometry.
				$datalayer_properties = $data->getData();
			}

			// If there are still no properties, return the default value.
			if ( empty( $datalayer_properties ) ) {
				return $value;
			}

			$repeater = [];

			foreach ( $datalayer_properties as $key => $val ) {
				$repeater[] = [
					'field_label'         => $key,
					'field_display_label' => $key,
					'field_show'          => false,
				];
			}

			return $repeater;
		} catch ( IOException $e ) {
			// Add error message via admin notice.
			Helper::add_error_message( esc_html__( 'The geo file is not valid and can\'t be parsed.', 'openkaarten-base' ) );
			self::$datalayer_fetch_error = true;

			return $value;
		}
	}

	/**
	 * Documentation in the wiki:
	 *
	 * @link https://github.com/WebDevStudios/CMB2/wiki/Plugin-code-to-add-JS-validation-of-%22required%22-fields
	 *
	 * @return void
	 */
	public static function cmb2_after_form_do_js_validation() {
		static $added = false;

		// Only add this to the page once (not for every metabox).
		if ( $added ) {
			return;
		}

		$added = true;
		?>
		<script type="text/javascript">
			jQuery(document).ready(function ($) {

				$form = $(document.getElementById('post'));
				$htmlbody = $('html, body');
				$toValidate = $('[data-validation]');

				if (!$toValidate.length) {
					return;
				}

				function checkValidation(evt) {
					var labels = [];
					var $first_error_row = null;
					var $row = null;

					function add_required($row) {
						$row.css({'background-color': 'rgb(255, 170, 170)'});
						$first_error_row = $first_error_row ? $first_error_row : $row;
						labels.push($row.find('.cmb-th label').text());
					}

					function remove_required($row) {
						$row.css({background: ''});
					}

					$toValidate.each(function () {
						var $this = $(this);
						var val = $this.val();
						$row = $this.parents('.cmb-row');

						if ($this.is('[type="button"]') || $this.is('.cmb2-upload-file-id')) {
							return true;
						}

						if ('required' === $this.data('validation')) {
							if ($row.is('.cmb-type-file-list')) {

								var has_LIs = $row.find('ul.cmb-attach-list li').length > 0;

								if (!has_LIs) {
									add_required($row);
								} else {
									remove_required($row);
								}

							} else {
								if (!val) {
									add_required($row);
								} else {
									remove_required($row);
								}
							}
						}

					});

					if ($first_error_row) {
						evt.preventDefault();
						// phpcs:ignore WordPressVIPMinimum.JS.AlertDebug
						alert('<?php esc_html_e( 'The following fields are required and highlighted below:', 'openkaarten-base' ); ?> ' + labels.join(', '));
						$htmlbody.animate({
							scrollTop: ($first_error_row.offset().top - 200)
						}, 1000);
					}
				}

				$form.on('submit', checkValidation);
			});
		</script>
		<?php
	}

	/**
	 * Get the raw source data of a datalayer.
	 *
	 * @param int    $object_id The object ID.
	 * @param string $datalayer_type The datalayer type.
	 * @param string $override_datalayer_url The overridden datalayer URL. This is used when calling the function from the update_post_meta hook for the datalayer URL field.
	 *
	 * @return string|false|\WP_Error
	 */
	public static function get_datalayer_data( $object_id, $datalayer_type, $override_datalayer_url = '' ) {
		switch ( $datalayer_type ) {
			case 'url':
				return self::fetch_datalayer_url_data( $object_id, $override_datalayer_url );
			case 'melvin':
				return Melvin::fetch_datalayer_data( $object_id );
			case 'fileinput':
			default:
				$file = get_attached_file( get_post_meta( $object_id, 'datalayer_file_id', true ) );

				if ( empty( $file ) ) {
					return false;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- We need to read the file contents.
				return file_get_contents( $file );
		}
	}

	/**
	 * Keep the stored Melvin client secret when the field is submitted empty, since the form never shows it.
	 *
	 * @param string      $value The submitted value.
	 * @param array       $field_args The field arguments.
	 * @param \CMB2_Field $field The field object.
	 *
	 * @return string
	 */
	public static function sanitize_melvin_client_secret( $value, $field_args, $field ) {
		$value = trim( (string) $value );

		// The field is also submitted, hidden, for the other datalayer types, where a password manager may have filled it in.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CMB2 verifies the nonce before it sanitizes the fields.
		$is_melvin = isset( $_POST['datalayer_type'] ) && 'melvin' === sanitize_text_field( wp_unslash( $_POST['datalayer_type'] ) );

		if ( '' === $value || ! $is_melvin ) {
			return get_post_meta( $field->object_id, 'melvin_client_secret', true );
		}

		return $value;
	}

	/**
	 * Fetch the data from an external source URL.
	 *
	 * @param int    $datalayer_id The datalayer ID.
	 * @param string $override_datalayer_url The overridden datalayer URL. This is used when calling the function from the update_post_meta hook for the datalayer URL field.
	 *
	 * @return mixed
	 */
	public static function fetch_datalayer_url_data( $datalayer_id = false, $override_datalayer_url = '' ) {
		$url = $override_datalayer_url ? : self::$datalayer_url;

		// Get URL when running the cron.
		if ( defined( 'DOING_CRON' ) && DOING_CRON && $datalayer_id ) {
			$url = get_post_meta( $datalayer_id, 'datalayer_url', true );
		}

		// The edit screen requests the same URL several times per page load; fetch it only once per request.
		if ( ! array_key_exists( $url, self::$datalayer_url_data_cache ) ) {
			self::$datalayer_url_data_cache[ $url ] = self::remote_fetch_datalayer_url( $url );
		}

		return self::$datalayer_url_data_cache[ $url ];
	}

	/**
	 * Perform the remote request for a datalayer URL.
	 *
	 * @param string $url The datalayer URL.
	 *
	 * @return mixed
	 */
	private static function remote_fetch_datalayer_url( $url ) {
		$response = wp_remote_get( $url );

		// Check if response is a WP_Error.
		if ( is_wp_error( $response ) ) {
			// Return an error message.
			return $response->get_error_message();
		}

		// Check if response is not a 200 OK.
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			// Return an error message.
			return new \WP_Error( 'error', __( 'Can\'t fetch datalayer URL.', 'openkaarten-base' ) );
		}

		$body = wp_remote_retrieve_body( $response );

		if ( ! $body ) {
			return new \WP_Error( 'no_data', __( 'No data found.', 'openkaarten-base' ) );
		}

		return $body;
	}

	/**
	 * Get the source fields from the datalayer URL.
	 *
	 * @param int|string $object_id The object ID.
	 * @param string     $override_datalayer_type The overridden datalayer type. This is used when calling the function from the update_post_meta hook for the datalayer URL field.
	 * @param string     $override_datalayer_url_type The overridden datalayer URL type. This is used when calling the function from the update_post_meta hook for the datalayer URL field.
	 * @param string     $override_datalayer_url The overridden datalayer URL. This is used when calling the function from the update_post_meta hook for the datalayer URL field.
	 *
	 * @return array|\WP_Error
	 */
	public static function get_datalayer_source_fields( $object_id, $override_datalayer_type = false, $override_datalayer_url_type = false, $override_datalayer_url = '' ) {
		$datalayer_type     = $override_datalayer_type ? : self::$datalayer_type;
		$datalayer_url_type = $override_datalayer_url_type ? : self::$datalayer_url_type;

		// First try to retrieve the source fields from the postmeta. But only do this if the datalayer type is not 'live'.
		if ( 'live' !== $datalayer_url_type ) {
			$source_fields = get_post_meta( $object_id, 'source_fields', true );

			if ( ! empty( $source_fields ) ) {
				// Get all field labels from the source_fields array.
				$source_fields = array_map(
					function ( $field ) {
						return $field['field_label'];
					},
					$source_fields
				);

				return $source_fields;
			}
		}

		// If no source fields are set, get the source fields from the datalayer file.
		$data = self::get_datalayer_data( $object_id, $datalayer_type, $override_datalayer_url );

		if ( ! $data ) {
			return [];
		}

		// Check if data is a WP_Error.
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( 'melvin' === $datalayer_type ) {
			return Melvin::FIELDS;
		}

		$source_fields = [];

		// Check if data is valid GeoJSON and if we can parse it. If not, a IOException will be thrown.
		try {
			$geom = geoPHP::load( $data );

			$components = $geom->getComponents();
			if ( empty( $components ) || empty( $components[0] ) ) {
				return [];
			}

			$components_properties = $components[0]->getData();
			if ( $components_properties ) {
				foreach ( $components_properties as $key => $val ) {
					$source_fields[] = $key;
				}
			} else {
				// Fallback to get the properties from the $geom directly instead of the components. This is needed for some GeoJSON files that don't have the properties in the components, but directly in the geometry.
				$geom_properties = $geom->getData();
				if ( $geom_properties ) {
					foreach ( $geom_properties as $key => $val ) {
						$source_fields[] = $key;
					}
				}
			}
		} catch ( IOException $e ) {
			return new \WP_Error( 'error', esc_html__( 'The geo file is not valid and can\'t be parsed.', 'openkaarten-base' ) );
		}

		return $source_fields;
	}

	/**
	 * Sanitize the tooltip image URL field.
	 *
	 * If the value is a source-field token (e.g. `{image_url}`), sanitize as plain text
	 * so the braces survive; otherwise sanitize as a URL.
	 *
	 * @param mixed $value The submitted value.
	 *
	 * @return string The sanitized value.
	 */
	public static function sanitize_tooltip_image_url( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		if ( preg_match( '/^\{[^{}]+\}$/', trim( $value ) ) ) {
			return sanitize_text_field( $value );
		}

		return esc_url_raw( $value );
	}

	/**
	 * Save the datalayer fields.
	 *
	 * @param int    $object_id The object ID.
	 * @param string $cmb_id The CMB ID.
	 * @param array  $updated The updated fields.
	 * @param \CMB2  $cmb The CMB2 object.
	 *
	 * @return void
	 */
	public static function cmb2_save_datalayer_fields( $object_id, $cmb_id, $updated, $cmb ) {
		// Melvin always has the same fields, so a new Melvin datalayer starts with a tooltip and marker. The source fields are stored once the setup is done; after that an emptied tooltip stays empty.
		if ( 'datalayer_metabox' === $cmb_id && 'melvin' === get_post_meta( $object_id, 'datalayer_type', true ) && ! metadata_exists( 'post', $object_id, 'source_fields' ) ) {
			add_post_meta( $object_id, 'tooltip', Melvin::DEFAULT_TOOLTIP, true );
			add_post_meta( $object_id, 'default_marker_color', Melvin::DEFAULT_MARKER_COLOR, true );
			add_post_meta( $object_id, 'default_marker_icon', Melvin::DEFAULT_MARKER_ICON, true );
		}

		if ( 'field_mapping_metabox' === $cmb_id ) {
			$source_fields = $cmb->get_field( 'source_fields' )->value();

			if ( ! empty( $source_fields ) ) {
				foreach ( $source_fields as $field ) {
					if ( ! empty( $field['field_label'] ) && ! empty( $field['field_display_label'] ) ) {
						update_post_meta( $object_id, 'field_' . $field['field_label'], $field['field_display_label'] );
					}
					if ( ! empty( $field['field_show'] ) ) {
						update_post_meta( $object_id, 'field_' . $field['field_label'] . '_show', 'on' === $field['field_show'] );
					}
					if ( ! empty( $field['field_required'] ) ) {
						update_post_meta( $object_id, 'field_' . $field['field_label'] . '_required', 'on' === $field['field_required'] );
					}
					if ( ! empty( $field['field_type'] ) ) {
						update_post_meta( $object_id, 'field_' . $field['field_label'] . '_type', $field['field_type'] );
					}
				}
			}
		}
	}

	/**
	 * Delete all locations attached to the datalayer.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public static function delete_datalayer_locations( $post_id ) {
		// Check if post type is datalayer.
		if ( 'owc_ok_datalayer' !== get_post_type( $post_id ) ) {
			return;
		}

		// Remove all fields attached to the datalayer.
		$fields = get_post_meta( $post_id );
		foreach ( $fields as $key => $value ) {
			if ( strpos( $key, 'field_' ) === 0 ) {
				delete_post_meta( $post_id, $key );
			}
		}

		// Remove all locations attached to the datalayer.
		$locations = get_posts(
			[
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'post_type'      => 'owc_ok_location',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Meta key is needed here.
				'meta_key'       => 'location_datalayer_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Meta value is needed here.
				'meta_value'     => $post_id,
			]
		);

		if ( ! $locations ) {
			return;
		}

		foreach ( $locations as $location ) {
			wp_delete_post( $location, true );

			// Remove all fields attached to the location.
			$fields = get_post_meta( $location );
			foreach ( $fields as $key => $value ) {
				if ( strpos( $key, 'field_' ) === 0 ) {
					delete_post_meta( $location, $key );
				}
			}
		}
	}

	/**
	 * One-shot migration: lift the image entry out of the `tooltip` flexible field
	 * into the top-level `tooltip_image_url` / `tooltip_image_alt_text` meta keys,
	 * and remove all image entries from the `tooltip` array.
	 *
	 * @return void
	 */
	public static function migrate_tooltip_image_to_top_level() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_option( 'openkaarten_base_tooltip_image_migrated' ) ) {
			return;
		}

		$datalayers = get_posts(
			[
				'post_type'      => 'owc_ok_datalayer',
				'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'future', 'trash' ],
				'posts_per_page' => -1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Necessary to scope the migration to posts that actually have tooltip data.
				'meta_query'     => [
					[
						'key'     => 'tooltip',
						'compare' => 'EXISTS',
					],
				],
			]
		);

		foreach ( $datalayers as $datalayer_id ) {
			$tooltip = get_post_meta( $datalayer_id, 'tooltip', true );

			if ( ! is_array( $tooltip ) || empty( $tooltip ) ) {
				continue;
			}

			$image_url      = '';
			$image_alt_text = '';
			$remaining      = [];
			$found_image    = false;

			foreach ( $tooltip as $entry ) {
				if ( is_array( $entry ) && isset( $entry['layout'] ) && 'image' === $entry['layout'] ) {
					if ( ! $found_image ) {
						$image_url      = $entry['image_url'] ?? '';
						$image_alt_text = $entry['image_alt_text'] ?? '';
						$found_image    = true;
					}
					continue;
				}
				$remaining[] = $entry;
			}

			if ( ! $found_image ) {
				continue;
			}

			if ( '' !== $image_url ) {
				update_post_meta( $datalayer_id, 'tooltip_image_url', $image_url );
			}
			if ( '' !== $image_alt_text ) {
				update_post_meta( $datalayer_id, 'tooltip_image_alt_text', $image_alt_text );
			}

			update_post_meta( $datalayer_id, 'tooltip', array_values( $remaining ) );
		}

		update_option( 'openkaarten_base_tooltip_image_migrated', 1, false );
	}

	/**
	 * Get the source fields options.
	 *
	 * @param \CMB2 $cmb The CMB2 object.
	 *
	 * @return array The source fields options.
	 */
	public static function cmb2_get_source_fields_options( $cmb ) {
		$source_fields = get_post_meta( $cmb->object_id(), 'source_fields', true );
		$options       = [];
		if ( $source_fields ) {
			foreach ( $source_fields as $field ) {
				$options[ $field['field_label'] ] = $field['field_display_label'];
			}
		}

		return $options;
	}

	/**
	 * Get the marker icons options.
	 *
	 * @return array The marker icons options.
	 */
	public static function cmb2_marker_icons_options() {
		$icons   = self::get_icons();
		$options = [];
		if ( $icons ) {
			foreach ( $icons as $icon ) {
				$options[ $icon ] = $icon;
			}
		}

		return $options;
	}

	/**
	 * Get the datalayers from the datalayer post type.
	 *
	 * @param array $query_args The query arguments.
	 *
	 * @return array
	 */
	public static function cmb2_dropdown_datalayers( $query_args ) {

		$args = wp_parse_args(
			$query_args,
			[
				'post_type'   => 'owc_ok_datalayer',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);

		$posts = get_posts( $args );

		$post_options = [];
		if ( $posts ) {
			foreach ( $posts as $post ) {
				$post_options[ $post->ID ] = $post->post_title;
			}
		}

		return $post_options;
	}
}
