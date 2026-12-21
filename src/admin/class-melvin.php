<?php
/**
 * Fetches roadworks and events from the NDW Melvin GeoJSON API.
 *
 * @package    Openkaarten_Base_Plugin
 * @subpackage Openkaarten_Base_Plugin/Admin
 */

namespace Openkaarten_Base_Plugin\Admin;

/**
 * Fetches roadworks and events from the NDW Melvin GeoJSON API.
 */
class Melvin {

	/**
	 * The Keycloak token endpoint.
	 *
	 * @var string
	 */
	const TOKEN_URL = 'https://iam.ndw.nu/auth/realms/ndw/protocol/openid-connect/token';

	/**
	 * The Melvin export endpoint.
	 *
	 * @var string
	 */
	const EXPORT_URL = 'https://melvin.ndw.nu/melvinservice/rest/export';

	/**
	 * The page of a situation on the public map of Melvin, followed by its Melvin number.
	 *
	 * @var string
	 */
	const SITUATION_URL = 'https://melvin.ndw.nu/public/situation/';

	/**
	 * The number of days ahead to fetch situations for, when the datalayer doesn't set it.
	 *
	 * @var int
	 */
	const DEFAULT_DAYS = 7;

	/**
	 * The properties of a situation on the map. These are always the same, also when Melvin has no situations to derive them from.
	 *
	 * @var string[]
	 */
	const FIELDS = [
		'title',
		'displayId',
		'addition',
		'eventName',
		'eventType',
		'activityType',
		'workType',
		'workObject',
		'impact',
		'impactDescription',
		'delay',
		'location_road',
		'location_city',
		'location_district',
		'roadAuthority_name',
		'startDate',
		'endDate',
		'period',
		'url',
		'urlDescription',
		'melvinUrl',
	];

	/**
	 * The fields that are shown by default, because the default tooltip uses them.
	 *
	 * @var string[]
	 */
	const CARD_FIELDS = [ 'title', 'period', 'addition', 'impactDescription', 'melvinUrl' ];

	/**
	 * The tooltip of a new Melvin datalayer. A row without a value is left off the card.
	 *
	 * @var array[]
	 */
	const DEFAULT_TOOLTIP = [
		[
			'layout' => 'title',
			'title'  => '{title}',
		],
		[
			'layout' => 'meta',
			'meta'   => '{period}',
		],
		[
			'layout' => 'text',
			'text'   => '{addition}',
		],
		[
			'layout' => 'text',
			'text'   => '{impactDescription}',
		],
		[
			'layout'      => 'button',
			'button_text' => 'Meer informatie',
			'button_url'  => '{melvinUrl}',
		],
	];

	/**
	 * The marker colour of a new Melvin datalayer.
	 *
	 * @var string
	 */
	const DEFAULT_MARKER_COLOR = 'marker-orange';

	/**
	 * The marker icon of a new Melvin datalayer.
	 *
	 * @var string
	 */
	const DEFAULT_MARKER_ICON = 'Werkzaamheden';

	/**
	 * The codes Melvin uses for the traffic impact, with the labels Melvin shows for them. The traffic impact can also be typed in by hand.
	 *
	 * @var string[]
	 */
	const TRAFFIC_IMPACTS = [
		'NONE'                      => '',
		'OTHER'                     => 'Anders',
		'REDUCED_NUMBER_OF_LANES'   => 'Verminderd aantal rijstroken beschikbaar',
		'ROAD_CLOSED_BOTH_WAYS'     => 'Weg dicht in beide richtingen',
		'ROAD_CLOSED_ONE_DIRECTION' => 'Weg dicht in één richting',
		'SLOW_TRAFFIC_RESTRICTION'  => 'Beperking voor langzaam verkeer',
		'SPEED_REDUCTION'           => 'Snelheidsbeperking',
	];

	/**
	 * The fetched data per datalayer and its settings, so an admin page load only calls Melvin once.
	 *
	 * @var array
	 */
	private static $data = [];

	/**
	 * Fetch the situations of a datalayer as a GeoJSON feature collection.
	 *
	 * @param int $datalayer_id The datalayer ID.
	 *
	 * @return string|\WP_Error
	 */
	public static function fetch_datalayer_data( $datalayer_id ) {
		// The settings are part of the key, so data fetched before a save is not reused for the import after it.
		$key = $datalayer_id;
		foreach ( [ 'melvin_client_id', 'melvin_client_secret', 'melvin_area_ids', 'melvin_days' ] as $meta_key ) {
			$key .= '|' . get_post_meta( $datalayer_id, $meta_key, true );
		}
		$key = md5( $key );

		if ( ! isset( self::$data[ $key ] ) ) {
			self::$data[ $key ] = self::fetch_situations( $datalayer_id );
		}

		return self::$data[ $key ];
	}

	/**
	 * Fetch the situations from the Melvin export endpoint.
	 *
	 * @param int $datalayer_id The datalayer ID.
	 *
	 * @return string|\WP_Error
	 */
	private static function fetch_situations( $datalayer_id ) {
		$client_id     = get_post_meta( $datalayer_id, 'melvin_client_id', true );
		$client_secret = get_post_meta( $datalayer_id, 'melvin_client_secret', true );
		// Re-index, since wp_parse_id_list() keeps the keys of duplicates and json_encode() would turn the gaps into an object.
		$area_ids = array_values( array_filter( wp_parse_id_list( get_post_meta( $datalayer_id, 'melvin_area_ids', true ) ) ) );

		if ( empty( $client_id ) || empty( $client_secret ) || empty( $area_ids ) ) {
			return new \WP_Error( 'melvin_settings', __( 'Fill in the Melvin client ID, client secret and area ID.', 'openkaarten-base' ) );
		}

		$token = self::get_access_token( $client_id, $client_secret );

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$days = (int) get_post_meta( $datalayer_id, 'melvin_days', true );
		if ( $days < 1 ) {
			$days = self::DEFAULT_DAYS;
		}

		$response = wp_remote_post(
			self::EXPORT_URL,
			[
				'timeout' => 30,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				],
				'body'    => wp_json_encode(
					[
						'startPeriod'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
						'endPeriod'      => gmdate( 'Y-m-d\TH:i:s\Z', time() + $days * DAY_IN_SECONDS ),
						'areaIds'        => $area_ids,
						// Without this Melvin adds a wide margin around the area and returns the neighbouring municipalities as well.
						'areaBuffer'     => 0,
						// Only what Melvin shows on its own public map: published, final situations.
						'published'      => true,
						'statuses'       => [ 'FINAL' ],
						'includeDetours' => false,
					]
				),
			]
		);

		if ( 401 === wp_remote_retrieve_response_code( $response ) ) {
			delete_transient( self::get_token_transient_key( $client_id ) );
		}

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'melvin_export', __( 'Can\'t fetch the situations from Melvin.', 'openkaarten-base' ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! isset( $data['features'] ) || ! is_array( $data['features'] ) ) {
			return new \WP_Error( 'melvin_export', __( 'Melvin returned an invalid response.', 'openkaarten-base' ) );
		}

		return wp_json_encode(
			[
				'type'     => 'FeatureCollection',
				'features' => self::map_features( $data['features'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			]
		);
	}

	/**
	 * Get an access token, reusing a cached one while it is valid.
	 *
	 * @param string $client_id     The client ID of the Melvin service account.
	 * @param string $client_secret The client secret of the Melvin service account.
	 *
	 * @return string|\WP_Error
	 */
	private static function get_access_token( $client_id, $client_secret ) {
		$transient_key = self::get_token_transient_key( $client_id );
		$token         = get_transient( $transient_key );

		if ( $token ) {
			return $token;
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			[
				'timeout' => 15,
				'body'    => [
					'grant_type'    => 'client_credentials',
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
				],
			]
		);

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || empty( $data['access_token'] ) ) {
			return new \WP_Error( 'melvin_login', __( 'Can\'t log in to Melvin. Check the client ID and client secret, and whether NDW has given this service account access.', 'openkaarten-base' ) );
		}

		set_transient( $transient_key, $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 0 ) - 60 ) );

		return $data['access_token'];
	}

	/**
	 * Get the transient key for the access token of a Melvin service account.
	 *
	 * @param string $client_id The client ID of the Melvin service account.
	 *
	 * @return string
	 */
	private static function get_token_transient_key( $client_id ) {
		return 'openkaarten_melvin_token_' . md5( $client_id );
	}

	/**
	 * Turn the features of a Melvin export into the features that are shown on the map.
	 *
	 * @param array  $features    The features of the Melvin export.
	 * @param string $date_format The format for the start and end date.
	 *
	 * @return array
	 */
	public static function map_features( array $features, $date_format ) {
		$mapped = [];

		foreach ( $features as $feature ) {
			$properties = $feature['properties'] ?? [];

			// Each situation also has separate features for its restrictions and detours.
			if ( empty( $feature['geometry'] ) || ! is_array( $properties ) || ! in_array( $properties['type'] ?? '', [ 'SITUATION', 'EXTERNAL_SITUATION' ], true ) ) {
				continue;
			}

			$mapped[] = [
				'type'       => 'Feature',
				'geometry'   => $feature['geometry'],
				'properties' => self::map_properties( self::text( $feature['id'] ?? '' ), $properties, $date_format ),
			];
		}

		return $mapped;
	}

	/**
	 * Pick the situation properties that may be shown on a public map.
	 *
	 * Melvin also returns the names and contact details of road authority staff and contractors, internal remarks and
	 * attachments. Properties are therefore picked one by one, so a property Melvin adds later is not published by accident.
	 * Every property is always present, since the source fields of a datalayer are read from its first feature.
	 *
	 * @param string $id          The Melvin ID of the situation.
	 * @param array  $properties  The situation properties.
	 * @param string $date_format The format for the start and end date.
	 *
	 * @return array
	 */
	private static function map_properties( $id, array $properties, $date_format ) {
		$location   = (array) ( $properties['location'] ?? [] );
		$display_id = ( 'MELVIN' === ( $properties['source'] ?? '' ) ? 'M' : '' ) . $id;
		$road       = self::text( $location['road'] ?? '' );
		$city       = self::text( $location['city'] ?? '' );
		$event_name = self::text( $properties['eventName'] ?? '' );
		$place      = implode( ', ', array_filter( [ $road, $city ] ) );

		$mapped = [
			'title'     => $event_name ? : ( $place ? : $display_id ),
			'displayId' => $display_id,
		];

		foreach ( [ 'addition', 'eventName', 'eventType', 'activityType', 'workType', 'workObject', 'impact', 'impactDescription', 'delay' ] as $key ) {
			$mapped[ $key ] = self::text( $properties[ $key ] ?? '' );
		}

		$mapped['impactDescription'] = self::TRAFFIC_IMPACTS[ $mapped['impactDescription'] ] ?? $mapped['impactDescription'];

		$mapped['location_road']      = $road;
		$mapped['location_city']      = $city;
		$mapped['location_district']  = self::text( $location['district'] ?? '' );
		$mapped['roadAuthority_name'] = self::text( $properties['roadAuthority']['name'] ?? '' );

		$periods     = array_filter( (array) ( $properties['periods'] ?? [] ), 'is_array' );
		$start_dates = array_filter( array_column( $periods, 'startDate' ) );
		$end_dates   = array_filter( array_column( $periods, 'endDate' ) );

		// The dates are ISO 8601 in UTC, so they sort as strings. A period without an end date is open-ended.
		$mapped['startDate'] = $start_dates ? wp_date( $date_format, strtotime( min( $start_dates ) ) ) : '';
		$mapped['endDate']   = $end_dates && count( $end_dates ) === count( $periods ) ? wp_date( $date_format, strtotime( max( $end_dates ) ) ) : '';

		$mapped['period'] = '';
		if ( $mapped['startDate'] ) {
			$mapped['period'] = $mapped['endDate'] ? 'Van ' . $mapped['startDate'] . ' tot ' . $mapped['endDate'] : 'Vanaf ' . $mapped['startDate'];
		}

		$url = self::text( $properties['url'] ?? '' );

		// The link is entered by hand in Melvin and ends up in a link on the map.
		$mapped['url']            = preg_match( '#^https?://#i', $url ) ? $url : '';
		$mapped['urlDescription'] = self::text( $properties['urlDescription'] ?? '' );

		// Melvin has no page for the situations it takes over from other sources.
		$mapped['melvinUrl'] = 'MELVIN' === ( $properties['source'] ?? '' ) && ctype_digit( $id ) ? self::SITUATION_URL . $id : '';

		return $mapped;
	}

	/**
	 * Get a value as trimmed text. Lists and objects become an empty text.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	private static function text( $value ) {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
