<?php
/**
 * Legacy iframe and gated-content shortcodes.
 *
 * @package adz-world
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}


add_shortcode( 'adzworld_iframe', 'adzworld_iframe_shortcode' );
/**
 * Render an escaped, configured iframe.
 *
 * @param array $atts Shortcode attributes.
 * @return string Iframe markup.
 */
function adzworld_iframe_shortcode( $atts ) {

	$attributes = shortcode_atts(
		array(
			'adz_url' => '',
			'height'  => 600,
			'width'   => '100%',
			'title'   => __( 'Advertisement', 'adz-world' ),
		),
		$atts
	);

	/*
	 * WordPress echoes whatever a shortcode returns, so everything in it is
	 * escaped here rather than trusted. 1.0.8 concatenated the raw attributes
	 * straight into the markup.
	 */
	$width = trim( (string) $attributes['width'] );
	$width = preg_match( '/^[0-9]+%?$/', $width ) ? $width : '100%';
	$url   = esc_url_raw( (string) $attributes['adz_url'], array( 'https' ) );
	if ( ! $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
		return '';
	}

	/*
	 * The framed page is chosen by whoever wrote the shortcode, so it is
	 * sandboxed: its JavaScript does not run in the visitor's browser.
	 */
	return sprintf(
		'<iframe src="%s" height="%d" width="%s" title="%s" loading="lazy" sandbox="%s" referrerpolicy="no-referrer"></iframe>',
		esc_url( $url, array( 'https' ) ),
		absint( $attributes['height'] ),
		esc_attr( $width ),
		esc_attr( $attributes['title'] ),
		esc_attr( adzworld_iframe_sandbox() )
	);
}

add_shortcode( 'Adzworld', 'adzworld_shortcode' );
/**
 * Gate enclosed content behind the selected local or connected-network ad.
 *
 * @param array       $atts Shortcode attributes.
 * @param string|null $content Enclosed content.
 * @return string Content and its request controls.
 */
function adzworld_shortcode( $atts, $content = null ) {

	$attributes = shortcode_atts(
		array(
			'view_more_text'   => 'view adz to read more',
			'adz_duration'     => 10,
			'adz_interval_sec' => 20,
			'adz_display'      => 'popup',
			'adz_sequence'     => '',
			'adz_template'     => 'countdown-layout.php',
		),
		$atts
	);

	$more_text        = $attributes['view_more_text'];
	$adz_duration     = absint( $attributes['adz_duration'] );
	$adz_interval_sec = absint( $attributes['adz_interval_sec'] );
	$adz_display      = $attributes['adz_display'];
	$adz_template     = $attributes['adz_template'];

	if ( '' === trim( $attributes['adz_sequence'] ) ) {
		$adz_sequence = rtrim( adzworld_get_publisher_ads(), ',' );
	} else {
		$adz_sequence = $attributes['adz_sequence'];
	}

	$output          = $content;
	$viewer_identity = adzworld_view_identity();

	$adz_views = adzworld_get_view_row( $viewer_identity, (int) get_the_ID(), 'shortcode' );

	$adz_to_serve = adzworld_check_shortcode_rotation_completed( $adz_sequence );

	ob_start();
	if ( $adz_to_serve ) {
		if ( empty( $adz_views ) ) {

			$output = '<div id="content_after_ad"><a id="show_adz" href="javascript:void(0)">' . esc_html( $more_text ) . '</a></div>';
			if ( 'page' === $adz_display ) {
				adzworld_in_page( $adz_interval_sec, $adz_duration, $adz_sequence, $adz_template, $adz_to_serve );
			} else {
				adzworld_in_popup( $adz_interval_sec, $adz_duration, $adz_sequence, $adz_template, $adz_display, $adz_to_serve, $content );
			}
		} else {

			$last_update     = strtotime( $adz_views->updated );
			$current_time    = time();
			$seconds         = $current_time - $last_update;
			$interval_in_sec = $adz_interval_sec;

			if ( $seconds >= $interval_in_sec ) {
				$output = '<div id="content_after_ad"><a id="show_adz" href="javascript:void(0)">' . esc_html( $more_text ) . '</a></div>';
				if ( 'page' === $adz_display ) {
					adzworld_in_page( $adz_interval_sec, $adz_duration, $adz_sequence, $adz_template, $adz_to_serve );
				} elseif ( 'popup' === $adz_display ) {
					adzworld_in_popup( $adz_interval_sec, $adz_duration, $adz_sequence, $adz_template, $adz_display, $adz_to_serve, $content );
				}
			} else {
				$output = $content;
			}
		}
	}

	return $output . ob_get_clean();
}

/**
 * Render inline gated-ad controls.
 *
 * @param int    $adz_interval_min Minimum interval in seconds (legacy name).
 * @param int    $adz_duration Countdown seconds.
 * @param string $adz_sequence Configured sequence.
 * @param string $adz_template Template filename.
 * @param mixed  $adz_to_serve Selected ad identifier.
 */
function adzworld_in_page( $adz_interval_min, $adz_duration, $adz_sequence = '', $adz_template = 'countdown-layout.php', $adz_to_serve = '' ) {
	adzworld_legacy_request(
		array(
			'mode'     => 'gate',
			'seconds'  => absint( $adz_duration ),
			'continue' => __( 'Continue reading >>', 'adz-world' ),
			'request'  => adzworld_legacy_request_fields( 'shortcode', get_the_ID(), $adz_interval_min, 'infinite', $adz_to_serve, '', $adz_sequence, 'page', $adz_template ),
			'close'    => adzworld_legacy_close_fields( 'shortcode', get_the_ID(), $adz_interval_min, 'infinite', '' ),
		)
	);
}
/**
 * Render popup gated-ad controls and the enclosed content.
 *
 * @param int    $adz_interval_min Minimum interval in seconds (legacy name).
 * @param int    $adz_duration Countdown seconds.
 * @param string $adz_sequence Configured sequence.
 * @param string $adz_template Template filename.
 * @param string $adz_display Presentation kind.
 * @param mixed  $adz_to_serve Selected ad identifier.
 * @param string $content Enclosed content.
 */
function adzworld_in_popup( $adz_interval_min, $adz_duration, $adz_sequence, $adz_template, $adz_display, $adz_to_serve, $content ) {
	?>
	<div id="show_overlay" class="adz_overlay">
		<div class="adz_popup">


			<div class="content">

			</div>

		</div>
	</div>
	<?php
	adzworld_legacy_request(
		array(
			'mode'     => 'gate-popup',
			'seconds'  => absint( $adz_duration ),
			'continue' => __( 'Continue reading >>', 'adz-world' ),
			'content'  => (string) $content,
			'request'  => adzworld_legacy_request_fields( 'shortcode', get_the_ID(), $adz_interval_min, 'infinite', $adz_to_serve, '', $adz_sequence, $adz_display, $adz_template, true ),
			'close'    => adzworld_legacy_close_fields( 'shortcode', get_the_ID(), $adz_interval_min, 'infinite', '', true ),
		)
	);
}

/**
 * Select the next ad for the current shortcode's rotation.
 *
 * @param string $sequence Comma-separated ad identifiers.
 * @return string|false Selected identifier, or false when complete.
 */
function adzworld_check_shortcode_rotation_completed( $sequence ) {

	$publisher_rotations_stats = get_post_meta( get_the_ID(), 'adz_rotation_shortcode', true );

	if ( empty( $publisher_rotations_stats['un_served'] ) ) {
		delete_post_meta( get_the_ID(), 'adz_rotation_shortcode' );
	}
	$publisher_rotations_stats = get_post_meta( get_the_ID(), 'adz_rotation_shortcode', true );
	if ( ! $publisher_rotations_stats ) {
		$sequence_array = explode( ',', $sequence );
		$return         = array_shift( $sequence_array );

	} elseif ( ! empty( $publisher_rotations_stats['un_served'] ) ) {

		$return = array_shift( $publisher_rotations_stats['un_served'] );

	} else {
		$return = false;
	}
	return $return;
}
