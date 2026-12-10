<?php
/**
 * Explicitly configured advertising rotations.
 *
 * @package adz-world
 */

defined( 'ABSPATH' ) || exit;

add_shortcode( 'adz_rotation', 'adzworld_render_rotation' );
add_action( 'admin_menu', 'adzworld_rotation_admin_menu' );

if ( ! defined( 'ADZWORLD_ROTATION_MAX_SLOTS' ) ) {
	define( 'ADZWORLD_ROTATION_MAX_SLOTS', 200 );
}

// Most attribute rows accepted for one provider source.
if ( ! defined( 'ADZWORLD_PROVIDER_ATTRIBUTE_MAX' ) ) {
	define( 'ADZWORLD_PROVIDER_ATTRIBUTE_MAX', 6 );
}

/**
 * Shortcode tags another installed plugin has registered for provider sources.
 *
 * WordPress media tags and this plugin's own tags are excluded, so a source can
 * only select an existing third-party provider's shortcode.
 *
 * @return string[] Sorted shortcode tags.
 */
function adzworld_provider_shortcode_tags() {
	global $shortcode_tags;
	$excluded = array( 'audio', 'caption', 'embed', 'gallery', 'playlist', 'video', 'wp_caption' );
	$tags     = array();
	foreach ( array_keys( is_array( $shortcode_tags ) ? $shortcode_tags : array() ) as $tag ) {
		if ( is_string( $tag ) && preg_match( '/^[a-zA-Z][a-zA-Z0-9_-]{0,49}$/D', $tag )
			&& ! in_array( strtolower( $tag ), $excluded, true )
			&& 0 !== stripos( $tag, 'adzworld' ) && 0 !== strpos( $tag, 'adz_' ) ) {
			$tags[] = $tag;
		}
	}
	sort( $tags );
	return $tags;
}

/**
 * Build a provider shortcode from a selected tag and plain attribute values.
 *
 * The shortcode is generated here; the administrator never types shortcode or
 * markup. Values are plain text and cannot contain brackets, quotes or angle
 * brackets, so they cannot close the shortcode or add another one.
 *
 * @param mixed $tag        Selected registered shortcode tag.
 * @param mixed $attributes Attribute names mapped to plain values.
 * @return string|WP_Error Generated shortcode, or the validation error.
 */
function adzworld_build_provider_shortcode( $tag, $attributes ) {
	if ( ! is_string( $tag ) || ! in_array( $tag, adzworld_provider_shortcode_tags(), true ) ) {
		return new WP_Error( 'adzworld_source_tag', __( 'Choose a shortcode registered by another installed advertising plugin.', 'adz-world' ) );
	}
	if ( ! is_array( $attributes ) || count( $attributes ) > ADZWORLD_PROVIDER_ATTRIBUTE_MAX ) {
		return new WP_Error( 'adzworld_source_attributes', __( 'Too many shortcode settings were supplied.', 'adz-world' ) );
	}
	$parts = array( $tag );
	foreach ( $attributes as $name => $value ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,39}$/D', $name ) ) {
			return new WP_Error( 'adzworld_source_attribute_name', __( 'Setting names may contain only lowercase letters, numbers, underscores or hyphens.', 'adz-world' ) );
		}
		if ( ! is_scalar( $value ) || strlen( (string) $value ) > 200 || preg_match( '/[\[\]"\'<>\x00-\x1f\x7f]/', (string) $value ) ) {
			return new WP_Error( 'adzworld_source_attribute_value', __( 'Setting values must be plain text without brackets, quotes or angle brackets.', 'adz-world' ) );
		}
		$parts[] = $name . '="' . (string) $value . '"';
	}
	return '[' . implode( ' ', $parts ) . ']';
}

/**
 * Split a stored shortcode into its tag and named attributes.
 *
 * Used for sources saved by earlier versions and for the developer API. The
 * result is rebuilt by adzworld_build_provider_shortcode(), so anything that
 * builder would refuse is refused here too.
 *
 * @param mixed $shortcode Stored shortcode.
 * @return array{tag:string,attributes:array<string,string>}|WP_Error Parsed parts.
 */
function adzworld_parse_provider_shortcode( $shortcode ) {
	$invalid = new WP_Error( 'adzworld_invalid_source', __( 'A rotation source requires a registered provider shortcode and a label.', 'adz-world' ) );
	if ( ! is_string( $shortcode ) || strlen( $shortcode ) > 2000
		|| ! preg_match( '/^\[([a-zA-Z][a-zA-Z0-9_-]*)(\s[^\[\]]*)?\]$/D', $shortcode, $match ) ) {
		return $invalid;
	}
	$attributes = isset( $match[2] ) ? shortcode_parse_atts( trim( $match[2] ) ) : array();
	$attributes = is_array( $attributes ) ? $attributes : array();
	foreach ( array_keys( $attributes ) as $name ) {
		if ( ! is_string( $name ) ) {
			return $invalid;
		}
	}
	return array(
		'tag'        => $match[1],
		'attributes' => $attributes,
	);
}

/**
 * Validate one stored source and return it with its generated shortcode.
 *
 * @param mixed $source Stored source.
 * @return array|false Normalized source, or false when it is not usable.
 */
function adzworld_normalize_provider_source( $source ) {
	if ( ! is_array( $source ) || ! isset( $source['label'] ) || ! is_string( $source['label'] ) || '' === trim( $source['label'] ) ) {
		return false;
	}
	if ( isset( $source['tag'], $source['attributes'] ) ) {
		$parts = array(
			'tag'        => $source['tag'],
			'attributes' => $source['attributes'],
		);
	} elseif ( isset( $source['shortcode'] ) ) {
		$parts = adzworld_parse_provider_shortcode( $source['shortcode'] );
	} else {
		return false;
	}
	if ( is_wp_error( $parts ) ) {
		return false;
	}
	$shortcode = adzworld_build_provider_shortcode( $parts['tag'], $parts['attributes'] );
	if ( is_wp_error( $shortcode ) ) {
		return false;
	}
	return array(
		'label'      => sanitize_text_field( $source['label'] ),
		'tag'        => $parts['tag'],
		'attributes' => $parts['attributes'],
		'shortcode'  => $shortcode,
	);
}

/**
 * Register a publisher's existing shortcode as a rotation source.
 *
 * Registration is server-side: page authors cannot execute arbitrary tags or
 * change the provider's configuration through rotation attributes.
 *
 * @param string $key       Source identifier.
 * @param string $shortcode Existing provider shortcode and its configuration.
 * @param string $label     Accessible source label.
 * @return true|WP_Error Whether the source was registered.
 */
function adzworld_register_rotation_source( $key, $shortcode, $label ) {
	$source = adzworld_normalize_provider_source(
		array(
			'label'     => $label,
			'shortcode' => $shortcode,
		)
	);
	if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,49}$/D', $key ) || ! $source ) {
		return new WP_Error( 'adzworld_invalid_source', __( 'A rotation source requires a registered provider shortcode and a label.', 'adz-world' ) );
	}

	$sources = adzworld_rotation_sources();
	if ( isset( $sources[ $key ] ) ) {
		return new WP_Error( 'adzworld_duplicate_source', __( 'That rotation source is already registered.', 'adz-world' ) );
	}

	$sources[ $key ]                      = $source;
	$GLOBALS['adzworld_rotation_sources'] = $sources;

	return true;
}

/**
 * Retrieve source registrations for this request.
 *
 * Saved sources are rebuilt from their tag and plain attribute values on every
 * read, so a stored value that does not pass validation is never executed.
 *
 * @return array Registered provider sources.
 */
function adzworld_rotation_sources() {
	$saved   = get_option( 'adzworld_rotation_sources', array() );
	$saved   = is_array( $saved ) ? $saved : array();
	$checked = array();
	foreach ( $saved as $key => $source ) {
		$source = is_string( $key ) ? adzworld_normalize_provider_source( $source ) : false;
		if ( $source ) {
			$checked[ $key ] = $source;
		}
	}
	$registered = isset( $GLOBALS['adzworld_rotation_sources'] ) && is_array( $GLOBALS['adzworld_rotation_sources'] )
		? $GLOBALS['adzworld_rotation_sources'] : array();
	$networks   = function_exists( 'adzworld_network_rotation_sources' ) ? adzworld_network_rotation_sources() : array();
	return array_merge( $checked, $registered, $networks );
}

/**
 * Add the existing-source setup page.
 *
 * @return void
 */
function adzworld_rotation_admin_menu() {
	add_submenu_page(
		'edit.php?post_type=adz_ad',
		__( 'Rotation sources', 'adz-world' ),
		__( 'Rotation sources', 'adz-world' ),
		'manage_options',
		'adzworld-rotation-sources',
		'adzworld_rotation_admin_page'
	);
}

/**
 * Save or remove one explicitly configured source with independent authorization.
 *
 * @return true|WP_Error Whether the requested change succeeded.
 */
function adzworld_save_rotation_source() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'adzworld_source_forbidden', __( 'Managing advertising sources requires administrator permission.', 'adz-world' ) );
	}
	$nonce = isset( $_POST['adzworld_source_nonce'] ) && is_string( $_POST['adzworld_source_nonce'] )
		? sanitize_text_field( wp_unslash( $_POST['adzworld_source_nonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'adzworld_rotation_source' ) ) {
		return new WP_Error( 'adzworld_source_nonce', __( 'The source request could not be verified.', 'adz-world' ) );
	}
	$key = isset( $_POST['source_key'] ) && is_string( $_POST['source_key'] )
		? sanitize_key( wp_unslash( $_POST['source_key'] ) ) : '';
	if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,49}$/D', $key ) ) {
		return new WP_Error( 'adzworld_source_key', __( 'The source key must start with a letter and contain only lowercase letters, numbers, underscores or hyphens.', 'adz-world' ) );
	}
	$saved = get_option( 'adzworld_rotation_sources', array() );
	$saved = is_array( $saved ) ? $saved : array();
	if ( isset( $_POST['remove_source'] ) && 'yes' === $_POST['remove_source'] ) {
		unset( $saved[ $key ] );
	} else {
		$label = isset( $_POST['source_label'] ) && is_string( $_POST['source_label'] ) ? sanitize_text_field( wp_unslash( $_POST['source_label'] ) ) : '';
		$tag   = isset( $_POST['source_tag'] ) && is_string( $_POST['source_tag'] ) ? sanitize_text_field( wp_unslash( $_POST['source_tag'] ) ) : '';
		$names = isset( $_POST['source_attribute_name'] ) && is_array( $_POST['source_attribute_name'] )
			? array_values( map_deep( wp_unslash( $_POST['source_attribute_name'] ), 'sanitize_key' ) ) : array();
		$texts = isset( $_POST['source_attribute_value'] ) && is_array( $_POST['source_attribute_value'] )
			? array_values( map_deep( wp_unslash( $_POST['source_attribute_value'] ), 'sanitize_text_field' ) ) : array();
		if ( '' === $label ) {
			return new WP_Error( 'adzworld_source_label', __( 'A display label is required.', 'adz-world' ) );
		}
		if ( count( $names ) > ADZWORLD_PROVIDER_ATTRIBUTE_MAX ) {
			return new WP_Error( 'adzworld_source_attributes', __( 'Too many shortcode settings were supplied.', 'adz-world' ) );
		}
		$attributes = array();
		foreach ( $names as $index => $name ) {
			$value = isset( $texts[ $index ] ) && is_string( $texts[ $index ] ) ? $texts[ $index ] : '';
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			$attributes[ $name ] = $value;
		}
		$shortcode = adzworld_build_provider_shortcode( $tag, $attributes );
		if ( is_wp_error( $shortcode ) ) {
			return $shortcode;
		}
		$saved[ $key ] = array(
			'label'      => $label,
			'tag'        => $tag,
			'attributes' => $attributes,
		);
	}
	if ( get_option( 'adzworld_rotation_sources', array() ) !== $saved && ! update_option( 'adzworld_rotation_sources', $saved, false ) ) {
		return new WP_Error( 'adzworld_source_storage', __( 'The advertising source could not be saved.', 'adz-world' ) );
	}
	return true;
}

/**
 * Sources an administrator may place in a named rotation.
 *
 * @return array<string,string>
 */
function adzworld_rotation_slot_choices() {
	$choices = array(
		'intro' => __( 'adz invitation and user hub', 'adz-world' ),
	);
	$ads     = get_posts(
		array(
			'fields'           => 'ids',
			'numberposts'      => -1,
			'order'            => 'ASC',
			'orderby'          => 'title',
			'post_status'      => 'publish',
			'post_type'        => 'adz_ad',
			'suppress_filters' => false,
		)
	);
	foreach ( $ads as $ad_id ) {
		$choices[ 'ad:' . $ad_id ] = sprintf(
			/* translators: 1: advertisement id, 2: advertisement title. */
			__( 'Local adz #%1$d — %2$s', 'adz-world' ),
			$ad_id,
			get_the_title( $ad_id )
		);
	}
	foreach ( adzworld_rotation_sources() as $key => $source ) {
		$choices[ 'source:' . $key ] = sprintf(
			/* translators: %s: advertising source label. */
			__( 'Provider — %s', 'adz-world' ),
			$source['label']
		);
	}
	return $choices;
}

/**
 * Display, controls, and size saved on one rotation.
 *
 * A missing or unknown value becomes the rotation default: flat carousel,
 * arrows and dots, and a fluid frame. The page shortcode does not carry these.
 *
 * @param mixed $rotation Stored rotation.
 * @return array{display:string,controls:string,size:string}
 */
function adzworld_rotation_presentation( $rotation ) {
	$rotation  = is_array( $rotation ) ? $rotation : array();
	$formats   = adzworld_rotation_display_formats();
	$sizes     = adzworld_rotation_size_presets();
	$display   = isset( $rotation['display'] ) && is_string( $rotation['display'] ) && isset( $formats[ $rotation['display'] ] )
		? $rotation['display'] : 'flat';
	$controls  = isset( $rotation['controls'] ) && is_string( $rotation['controls'] )
		&& in_array( $rotation['controls'], array( 'arrows', 'dots', 'both', 'none' ), true )
		? $rotation['controls'] : 'both';
	$size      = isset( $rotation['size'] ) && is_string( $rotation['size'] ) && isset( $sizes[ $rotation['size'] ] )
		? $rotation['size'] : '';
	$countdown = isset( $rotation['countdown'] ) ? absint( $rotation['countdown'] ) : 0;
	if ( $countdown > 600 ) {
		$countdown = 600;
	}
	return array(
		'display'   => $display,
		'controls'  => $controls,
		'size'      => $size,
		'countdown' => $countdown,
	);
}

/**
 * The countdown line for one rotation slot.
 *
 * The number is display only. Reaching zero does not remove the slot.
 *
 * @param int $seconds Starting seconds.
 * @return string Markup, or an empty string when no countdown is set.
 */
function adzworld_rotation_countdown_markup( $seconds ) {
	$seconds = absint( $seconds );
	if ( $seconds < 1 || $seconds > 600 ) {
		return '';
	}

	return '<p class="adzworld-countdown" data-adzworld-countdown="' . esc_attr( (string) $seconds ) . '"><span data-adzworld-countdown-num>'
		. esc_html( (string) $seconds ) . '</span> ' . esc_html__( 'seconds', 'adz-world' ) . '</p>';
}

/**
 * Accept one slot token.
 *
 * A saved rotation may repeat the same slot. `r:` is one level: the target
 * rotation must exist in `$rotations` and must not itself contain `r:`.
 * A catalogue network may be named before its account is connected.
 *
 * @param mixed                $slot      Candidate slot reference.
 * @param array<string,string> $choices   Invitation, local adz, and connected sources.
 * @param array<string,mixed>  $rotations Rotations visible to this check.
 * @param string               $owner     Rotation that would contain the slot.
 * @return string Valid reference, or an empty string.
 */
function adzworld_accept_rotation_slot( $slot, $choices, $rotations, $owner ) {
	$slot = is_scalar( $slot ) ? sanitize_text_field( (string) $slot ) : '';
	if ( isset( $choices[ $slot ] ) ) {
		return $slot;
	}
	if ( preg_match( '/^source:network_([a-z0-9_-]{1,40})$/D', $slot, $network ) ) {
		$key = $network[1];
		if ( function_exists( 'adzworld_network_catalog' ) && isset( adzworld_network_catalog()[ $key ] ) ) {
			return 'source:network_' . $key;
		}
		if ( function_exists( 'adzworld_network_row' ) && is_array( adzworld_network_row( $key ) ) ) {
			return 'source:network_' . $key;
		}
	}
	if ( ! preg_match( '/^r:([a-z][a-z0-9_-]{0,49})$/D', $slot, $nested ) ) {
		return '';
	}
	$target = $nested[1];
	if ( $target === $owner || ! isset( $rotations[ $target ] ) || ! is_array( $rotations[ $target ] ) ) {
		return '';
	}
	$inner = isset( $rotations[ $target ]['slots'] ) && is_array( $rotations[ $target ]['slots'] )
		? $rotations[ $target ]['slots'] : array();
	foreach ( $inner as $inner_slot ) {
		if ( is_string( $inner_slot ) && 0 === strpos( $inner_slot, 'r:' ) ) {
			return '';
		}
	}
	return 'r:' . $target;
}

/**
 * Validate one stored rotation slot against currently available content.
 *
 * @param mixed                     $slot    Candidate slot reference.
 * @param array<string,string>|null $choices Available choices, when already loaded.
 * @return string Valid reference, or an empty string.
 */
function adzworld_sanitize_rotation_slot( $slot, $choices = null ) {
	$choices = is_array( $choices ) ? $choices : adzworld_rotation_slot_choices();
	return adzworld_accept_rotation_slot( $slot, $choices, array(), '' );
}

/**
 * Sanitize all named rotation definitions.
 *
 * @param mixed $raw Stored rotations.
 * @return array<string,array<string,mixed>>
 */
function adzworld_sanitize_named_rotations( $raw ) {
	$clean   = array();
	$choices = adzworld_rotation_slot_choices();
	if ( ! is_array( $raw ) ) {
		return $clean;
	}
	$draft = array();
	foreach ( array_slice( $raw, 0, 50, true ) as $key => $rotation ) {
		$key = sanitize_key( (string) $key );
		if ( '' === $key || ! is_array( $rotation ) || isset( $draft[ $key ] ) ) {
			continue;
		}
		$name      = isset( $rotation['name'] ) ? sanitize_text_field( $rotation['name'] ) : '';
		$slots     = isset( $rotation['slots'] ) && is_array( $rotation['slots'] ) ? array_values( $rotation['slots'] ) : array();
		$slots     = array_slice( $slots, 0, ADZWORLD_ROTATION_MAX_SLOTS );
		$responses = isset( $rotation['responses'] ) && is_array( $rotation['responses'] ) ? array_values( $rotation['responses'] ) : array();
		if ( '' === $name || empty( $slots ) ) {
			continue;
		}
		$draft[ $key ] = array(
			'name'         => $name,
			'slots'        => $slots,
			'responses'    => $responses,
			'presentation' => adzworld_rotation_presentation( $rotation ),
		);
	}
	foreach ( $draft as $key => $rotation ) {
		$clean_slots     = array();
		$clean_responses = array();
		foreach ( $rotation['slots'] as $index => $slot ) {
			$slot = adzworld_accept_rotation_slot( $slot, $choices, $draft, $key );
			if ( '' !== $slot ) {
				$clean_slots[]     = $slot;
				$clean_responses[] = adzworld_sanitize_slot_response( isset( $rotation['responses'][ $index ] ) ? $rotation['responses'][ $index ] : array() );
			}
		}
		if ( empty( $clean_slots ) ) {
			continue;
		}
		$clean[ $key ] = array_merge(
			array(
				'name'      => $rotation['name'],
				'slots'     => $clean_slots,
				'responses' => $clean_responses,
			),
			$rotation['presentation']
		);
	}
	foreach ( $clean as $key => $rotation ) {
		$slots     = array();
		$responses = array();
		foreach ( $rotation['slots'] as $index => $slot ) {
			if ( is_string( $slot ) && 0 === strpos( $slot, 'r:' ) ) {
				$target = substr( $slot, 2 );
				if ( ! isset( $clean[ $target ] ) ) {
					continue;
				}
				$deeper = false;
				foreach ( $clean[ $target ]['slots'] as $inner_slot ) {
					if ( is_string( $inner_slot ) && 0 === strpos( $inner_slot, 'r:' ) ) {
						$deeper = true;
					}
				}
				if ( $deeper ) {
					continue;
				}
			}
			$slots[]     = $slot;
			$responses[] = $rotation['responses'][ $index ];
		}
		if ( empty( $slots ) ) {
			unset( $clean[ $key ] );
			continue;
		}
		$clean[ $key ]['slots']     = $slots;
		$clean[ $key ]['responses'] = $responses;
	}
	return $clean;
}

/**
 * Read named rotations.
 *
 * @return array<string,array<string,mixed>>
 */
function adzworld_named_rotations() {
	return adzworld_sanitize_named_rotations( get_option( 'adzworld_named_rotations', array() ) );
}

/**
 * Starter rotation shown until an administrator saves the first rotation.
 *
 * @return array<string,mixed>
 */
function adzworld_starter_rotation() {
	$slots = array_keys( adzworld_rotation_slot_choices() );
	return array_merge(
		array(
			'name'  => __( 'Main rotation', 'adz-world' ),
			'slots' => empty( $slots ) ? array( 'intro' ) : $slots,
		),
		adzworld_rotation_presentation( array() )
	);
}

/**
 * Return the slot list for a named rotation.
 *
 * @param string $name Rotation key.
 * @return array<int,string>
 */
function adzworld_named_rotation_slots( $name ) {
	$name      = sanitize_key( $name );
	$rotations = adzworld_named_rotations();
	return isset( $rotations[ $name ] ) ? $rotations[ $name ]['slots'] : array();
}

/**
 * Save one named rotation.
 *
 * @return void
 */
function adzworld_save_named_rotation() {
	check_admin_referer( 'adzworld_save_named_rotation', 'adzworld_rotation_nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator permission is required.', 'adz-world' ), '', array( 'response' => 403 ) );
	}
	$key      = isset( $_POST['rotation_key'] ) && is_string( $_POST['rotation_key'] ) ? sanitize_key( wp_unslash( $_POST['rotation_key'] ) ) : '';
	$original = isset( $_POST['original_rotation_key'] ) && is_string( $_POST['original_rotation_key'] ) ? sanitize_key( wp_unslash( $_POST['original_rotation_key'] ) ) : '';
	$name     = isset( $_POST['rotation_name'] ) && is_string( $_POST['rotation_name'] ) ? sanitize_text_field( wp_unslash( $_POST['rotation_name'] ) ) : '';
	$slots    = isset( $_POST['rotation_slots'] ) && is_array( $_POST['rotation_slots'] ) ? map_deep( wp_unslash( $_POST['rotation_slots'] ), 'sanitize_text_field' ) : array();
	$modes    = isset( $_POST['rotation_response_mode'] ) && is_array( $_POST['rotation_response_mode'] ) ? array_values( map_deep( wp_unslash( $_POST['rotation_response_mode'] ), 'sanitize_key' ) ) : array();
	$texts    = isset( $_POST['rotation_response_text'] ) && is_array( $_POST['rotation_response_text'] ) ? array_values( map_deep( wp_unslash( $_POST['rotation_response_text'] ), 'sanitize_text_field' ) ) : array();
	$posted   = array(
		'display'   => isset( $_POST['rotation_display'] ) && is_string( $_POST['rotation_display'] ) ? sanitize_key( wp_unslash( $_POST['rotation_display'] ) ) : '',
		'controls'  => isset( $_POST['rotation_controls'] ) && is_string( $_POST['rotation_controls'] ) ? sanitize_key( wp_unslash( $_POST['rotation_controls'] ) ) : '',
		'size'      => isset( $_POST['rotation_size'] ) && is_string( $_POST['rotation_size'] ) ? sanitize_text_field( wp_unslash( $_POST['rotation_size'] ) ) : '',
		'countdown' => isset( $_POST['rotation_countdown'] ) && is_string( $_POST['rotation_countdown'] ) ? sanitize_text_field( wp_unslash( $_POST['rotation_countdown'] ) ) : '0',
	);
	$stored   = adzworld_named_rotations();
	$error    = '';
	$delete   = isset( $_POST['delete_rotation'] ) && is_string( $_POST['delete_rotation'] ) ? sanitize_text_field( wp_unslash( $_POST['delete_rotation'] ) ) : '';

	if ( '1' === $delete && '' !== $original ) {
		unset( $stored[ $original ] );
		update_option( 'adzworld_named_rotations', $stored, false );
		set_transient( 'adzworld_rotation_notice_' . get_current_user_id(), __( 'Rotation deleted.', 'adz-world' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( adzworld_desk_url( 'rotation' ) );
		exit;
	}
	if ( '' === $key || ! preg_match( '/^[a-z][a-z0-9_-]{0,49}$/D', $key ) ) {
		$error = __( 'The rotation key must begin with a letter and use only lowercase letters, numbers, underscores, or hyphens.', 'adz-world' );
	} elseif ( '' === $name ) {
		$error = __( 'A rotation name is required.', 'adz-world' );
	} elseif ( count( $slots ) > ADZWORLD_ROTATION_MAX_SLOTS ) {
		$error = sprintf(
			/* translators: %d: maximum number of slots. */
			__( 'A rotation can contain up to %d slots.', 'adz-world' ),
			ADZWORLD_ROTATION_MAX_SLOTS
		);
	} else {
		$choices         = adzworld_rotation_editor_choices( $key, $stored );
		$clean_slots     = array();
		$clean_responses = array();
		foreach ( array_values( $slots ) as $index => $slot ) {
			$slot = adzworld_accept_rotation_slot( $slot, $choices, $stored, $key );
			if ( '' !== $slot ) {
				$clean_slots[]     = $slot;
				$clean_responses[] = adzworld_sanitize_slot_response(
					array(
						'mode' => isset( $modes[ $index ] ) ? $modes[ $index ] : 'default',
						'text' => isset( $texts[ $index ] ) ? $texts[ $index ] : '',
					)
				);
			}
		}
		if ( empty( $clean_slots ) || count( $clean_slots ) !== count( $slots ) ) {
			$error = __( 'Every rotation slot must refer to an available invitation, local adz, or provider source.', 'adz-world' );
		}
	}
	if ( '' !== $error ) {
		set_transient( 'adzworld_rotation_error_' . get_current_user_id(), $error, MINUTE_IN_SECONDS );
		wp_safe_redirect( adzworld_desk_url( 'rotation' ) );
		exit;
	}
	if ( '' !== $original && $original !== $key ) {
		unset( $stored[ $original ] );
	}
	$stored[ $key ] = array_merge(
		array(
			'name'      => $name,
			'slots'     => $clean_slots,
			'responses' => $clean_responses,
		),
		adzworld_rotation_presentation( $posted )
	);
	$stored         = adzworld_sanitize_named_rotations( $stored );
	update_option( 'adzworld_named_rotations', $stored, false );
	set_transient( 'adzworld_rotation_notice_' . get_current_user_id(), __( 'Rotation saved.', 'adz-world' ), MINUTE_IN_SECONDS );
	wp_safe_redirect( add_query_arg( 'rotation', $key, adzworld_desk_url( 'rotation' ) ) );
	exit;
}
add_action( 'admin_post_adzworld_save_named_rotation', 'adzworld_save_named_rotation' );

/**
 * Render the live content for one administrator rotation slot.
 *
 * @param string $slot Valid slot reference.
 * @return string
 */
function adzworld_admin_rotation_slot_preview( $slot ) {
	$slot = adzworld_accept_rotation_slot( $slot, adzworld_rotation_slot_choices(), adzworld_named_rotations(), '' );
	if ( '' === $slot ) {
		return '<p role="alert">' . esc_html__( 'This slot is no longer available.', 'adz-world' ) . '</p>';
	}
	if ( 'intro' === $slot ) {
		ob_start();
		echo '<div class="adz-panel"><h3 class="adz-panel__title">' . esc_html__( 'Advertising by invitation', 'adz-world' ) . '</h3>';
		adzworld_render_intro( 'full' );
		echo '</div>';
		$content = (string) ob_get_clean();
	} elseif ( 0 === strpos( $slot, 'ad:' ) ) {
		$content = adzworld_local_ad_slide( get_post( (int) substr( $slot, 3 ) ) );
	} elseif ( 0 === strpos( $slot, 'r:' ) ) {
		$target  = substr( $slot, 2 );
		$saved   = adzworld_named_rotations();
		$label   = isset( $saved[ $target ]['name'] ) ? (string) $saved[ $target ]['name'] : $target;
		$content = '<p class="adzworld-match-label">' . esc_html(
			sprintf(
				/* translators: %s: saved rotation name. */
				__( 'Saved rotation: %s', 'adz-world' ),
				$label
			)
		) . '</p>';
	} else {
		$key     = substr( $slot, 7 );
		$sources = adzworld_rotation_sources();
		if ( ! isset( $sources[ $key ] ) ) {
			$content = '<div class="adzworld-provider-placeholder"><p>' . esc_html( $key ) . '</p><p>'
				. esc_html__( 'This provider unit is not connected yet.', 'adz-world' ) . '</p></div>';
		} else {
			$content = '<div class="adzworld-provider">' . do_shortcode( $sources[ $key ]['shortcode'] ) . '</div>'
				. '<p class="adzworld-match-label">' . esc_html( $sources[ $key ]['label'] ) . '</p>';
		}
	}
	return '<div class="adzworld-rotation adzworld-admin-slot-preview">' . $content . '</div>';
}

/**
 * Refresh one administrator preview without changing the saved rotation.
 *
 * @return void
 */
function adzworld_refresh_admin_rotation_slot() {
	check_ajax_referer( 'adzworld_refresh_rotation_slot', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Administrator permission is required.', 'adz-world' ) ), 403 );
	}
	$slot = isset( $_POST['slot'] ) && is_string( $_POST['slot'] ) ? sanitize_text_field( wp_unslash( $_POST['slot'] ) ) : '';
	$slot = adzworld_accept_rotation_slot( $slot, adzworld_rotation_slot_choices(), adzworld_named_rotations(), '' );
	if ( '' === $slot ) {
		wp_send_json_error( array( 'message' => __( 'That rotation slot is not available.', 'adz-world' ) ), 400 );
	}
	wp_send_json_success( array( 'html' => adzworld_admin_rotation_slot_preview( $slot ) ) );
}
add_action( 'wp_ajax_adzworld_refresh_rotation_slot', 'adzworld_refresh_admin_rotation_slot' );

/**
 * Render one editable vertical rotation slot.
 *
 * @param int                  $index    Zero-based position.
 * @param string               $slot     Slot reference.
 * @param array<string,string> $choices  Available choices.
 * @param string               $form_id  Save form id.
 * @param array                $response Slot response setting.
 * @return void
 */
function adzworld_admin_rotation_slot_row( $index, $slot, $choices, $form_id, $response = array() ) {
	$response = adzworld_sanitize_slot_response( $response );
	echo '<article class="adzworld-admin-slot" data-adzworld-admin-slot><header><strong data-adzworld-slot-number>';
	printf(
		/* translators: %d: rotation slot number. */
		esc_html__( 'Slot %d', 'adz-world' ),
		absint( $index + 1 )
	);
	echo '</strong><div class="adzworld-admin-slot__actions"><button type="button" class="button" data-adzworld-slot-up aria-label="' . esc_attr__( 'Move slot up', 'adz-world' ) . '">&#8593;</button>';
	echo '<button type="button" class="button" data-adzworld-slot-down aria-label="' . esc_attr__( 'Move slot down', 'adz-world' ) . '">&#8595;</button>';
	echo '<button type="button" class="button" data-adzworld-slot-remove>' . esc_html__( 'Remove', 'adz-world' ) . '</button></div></header>';
	echo '<label>' . esc_html__( 'Slot content', 'adz-world' ) . '<select name="rotation_slots[]" form="' . esc_attr( $form_id ) . '" data-adzworld-slot-select>';
	foreach ( $choices as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $slot, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></label>';
	echo '<div class="adzworld-admin-slot__response"><label>' . esc_html__( 'After a reader responds', 'adz-world' ) . '<select name="rotation_response_mode[]" form="' . esc_attr( $form_id ) . '">';
	foreach ( adzworld_slot_response_modes() as $mode => $mode_label ) {
		echo '<option value="' . esc_attr( $mode ) . '"' . selected( $response['mode'], $mode, false ) . '>' . esc_html( $mode_label ) . '</option>';
	}
	echo '</select></label><label>' . esc_html__( 'This slot’s own message', 'adz-world' ) . '<input type="text" maxlength="300" name="rotation_response_text[]" form="' . esc_attr( $form_id )
		. '" value="' . esc_attr( $response['text'] ) . '" placeholder="' . esc_attr( adzworld_default_response_message() ) . '"></label></div>';
	echo '<div class="adzworld-admin-slot__preview" data-adzworld-slot-preview><div data-adzworld-slot-preview-body>';
	echo wp_kses_post( adzworld_admin_rotation_slot_preview( $slot ) );
	echo '</div><button type="button" class="button" data-adzworld-refresh-slot>' . esc_html__( 'Refresh this adzad preview', 'adz-world' ) . '</button><span class="spinner" data-adzworld-slot-spinner></span></div></article>';
}

/**
 * Slot choices for the rotation editor, including other rotations and
 * catalogue networks that are not connected yet.
 *
 * @param string              $owner     Rotation being edited.
 * @param array<string,mixed> $rotations Saved rotations.
 * @return array<string,string>
 */
function adzworld_rotation_editor_choices( $owner, $rotations ) {
	$choices = adzworld_rotation_slot_choices();
	foreach ( $rotations as $rotation_key => $rotation ) {
		if ( $rotation_key === $owner || ! is_array( $rotation ) ) {
			continue;
		}
		$deeper = false;
		$slots  = isset( $rotation['slots'] ) && is_array( $rotation['slots'] ) ? $rotation['slots'] : array();
		foreach ( $slots as $slot ) {
			if ( is_string( $slot ) && 0 === strpos( $slot, 'r:' ) ) {
				$deeper = true;
			}
		}
		if ( $deeper ) {
			continue;
		}
		$label                           = isset( $rotation['name'] ) && is_string( $rotation['name'] ) && '' !== $rotation['name']
			? $rotation['name'] : (string) $rotation_key;
		$choices[ 'r:' . $rotation_key ] = sprintf(
			/* translators: %s: saved rotation name. */
			__( 'Rotation — %s', 'adz-world' ),
			$label
		);
	}
	if ( function_exists( 'adzworld_network_catalog' ) ) {
		foreach ( adzworld_network_catalog() as $id => $network ) {
			$token = 'source:network_' . $id;
			if ( isset( $choices[ $token ] ) ) {
				continue;
			}
			$choices[ $token ] = sprintf(
				/* translators: %s: advertising network name. */
				__( 'Not connected — %s', 'adz-world' ),
				isset( $network['label'] ) ? (string) $network['label'] : (string) $id
			);
		}
	}
	if ( function_exists( 'adzworld_network_rows' ) ) {
		foreach ( adzworld_network_rows() as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			$token = 'source:network_' . $row['id'];
			if ( isset( $choices[ $token ] ) ) {
				continue;
			}
			$label             = isset( $row['label'] ) && is_string( $row['label'] ) && '' !== $row['label']
				? $row['label'] : __( 'New network', 'adz-world' );
			$choices[ $token ] = sprintf(
				/* translators: %s: advertising network name. */
				__( 'Not connected — %s', 'adz-world' ),
				$label
			);
		}
	}
	return $choices;
}

/**
 * Render the administrator's source registration and shortcode instructions.
 *
 * @return void
 */
function adzworld_rotation_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator permission is required.', 'adz-world' ), '', array( 'response' => 403 ) );
	}
	$rotations = adzworld_named_rotations();
	$requested = adzworld_query_key( 'rotation' );
	if ( 'new' === $requested ) {
		$key      = '';
		$rotation = array(
			'name'  => __( 'New rotation', 'adz-world' ),
			'slots' => array( 'intro' ),
		);
	} elseif ( isset( $rotations[ $requested ] ) ) {
		$key      = $requested;
		$rotation = $rotations[ $requested ];
	} elseif ( ! empty( $rotations ) ) {
		$key      = array_key_first( $rotations );
		$rotation = $rotations[ $key ];
	} else {
		$key      = 'main';
		$rotation = adzworld_starter_rotation();
	}
	$rotation = array_merge( $rotation, adzworld_rotation_presentation( $rotation ) );
	$form_id  = 'adzworld-rotation-editor';
	$choices  = adzworld_rotation_editor_choices( $key, $rotations );
	$notice   = 'adzworld_rotation_notice_' . get_current_user_id();
	$error    = 'adzworld_rotation_error_' . get_current_user_id();

	echo '<div class="wrap adzworld-rotation-admin"><h2>' . esc_html__( 'Rotations', 'adz-world' ) . '</h2>';
	if ( get_transient( $notice ) ) {
		echo '<div class="notice notice-success"><p>' . esc_html( get_transient( $notice ) ) . '</p></div>';
		delete_transient( $notice );
	}
	if ( get_transient( $error ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( get_transient( $error ) ) . '</p></div>';
		delete_transient( $error );
	}
	echo '<p>' . esc_html__( 'Each named rotation is an ordered vertical list of actual adz slots. Local adz, the invitation hub, and enabled provider units render below. Provider delivery still depends on that provider approving and returning an ad for this administrator page.', 'adz-world' ) . '</p>';
	echo '<nav class="adzworld-rotation-picker" aria-label="' . esc_attr__( 'Named rotations', 'adz-world' ) . '">';
	foreach ( $rotations as $rotation_key => $saved_rotation ) {
		echo '<a class="button' . ( $rotation_key === $key ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( 'rotation', $rotation_key, adzworld_desk_url( 'rotation' ) ) ) . '">' . esc_html( $saved_rotation['name'] ) . '</a> ';
	}
	echo '<a class="button" href="' . esc_url( add_query_arg( 'rotation', 'new', adzworld_desk_url( 'rotation' ) ) ) . '">' . esc_html__( 'Add rotation', 'adz-world' ) . '</a></nav>';
	echo '<form id="' . esc_attr( $form_id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="adzworld_save_named_rotation"><input type="hidden" name="original_rotation_key" value="' . esc_attr( $key ) . '">';
	wp_nonce_field( 'adzworld_save_named_rotation', 'adzworld_rotation_nonce' );
	echo '</form><section class="adzworld-rotation-meta"><p><label for="adzworld-rotation-name">' . esc_html__( 'Rotation name', 'adz-world' ) . '</label><br><input id="adzworld-rotation-name" name="rotation_name" form="' . esc_attr( $form_id ) . '" value="' . esc_attr( $rotation['name'] ) . '" maxlength="100" required></p>';
	echo '<p><label for="adzworld-rotation-key">' . esc_html__( 'Rotation key', 'adz-world' ) . '</label><br><input id="adzworld-rotation-key" name="rotation_key" form="' . esc_attr( $form_id ) . '" value="' . esc_attr( $key ) . '" maxlength="50" pattern="[a-z][a-z0-9_-]{0,49}" required></p>';
	echo '<p><label for="adzworld-rotation-display">' . esc_html__( 'Display format', 'adz-world' ) . '</label><br><select id="adzworld-rotation-display" name="rotation_display" form="' . esc_attr( $form_id ) . '">';
	$grouped = array();
	foreach ( adzworld_rotation_display_formats() as $format => $meta ) {
		$grouped[ $meta['group'] ][ $format ] = $meta;
	}
	foreach ( $grouped as $group => $members ) {
		echo '<optgroup label="' . esc_attr( $group ) . '">';
		foreach ( $members as $format => $meta ) {
			echo '<option value="' . esc_attr( $format ) . '"' . selected( $rotation['display'], $format, false ) . '>' . esc_html( $meta['label'] ) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select></p>';
	echo '<p><label for="adzworld-rotation-controls">' . esc_html__( 'Controls', 'adz-world' ) . '</label><br><select id="adzworld-rotation-controls" name="rotation_controls" form="' . esc_attr( $form_id ) . '">';
	foreach (
		array(
			'both'   => __( 'Arrows and dots', 'adz-world' ),
			'arrows' => __( 'Arrows', 'adz-world' ),
			'dots'   => __( 'Dots', 'adz-world' ),
			'none'   => __( 'None', 'adz-world' ),
		) as $control => $control_label
	) {
		echo '<option value="' . esc_attr( $control ) . '"' . selected( $rotation['controls'], $control, false ) . '>' . esc_html( $control_label ) . '</option>';
	}
	echo '</select></p>';
	echo '<p><label for="adzworld-rotation-size">' . esc_html__( 'Size', 'adz-world' ) . '</label><br><select id="adzworld-rotation-size" name="rotation_size" form="' . esc_attr( $form_id ) . '">';
	echo '<option value="">' . esc_html__( 'Fluid', 'adz-world' ) . '</option>';
	foreach ( adzworld_rotation_size_presets() as $size => $meta ) {
		echo '<option value="' . esc_attr( $size ) . '"' . selected( $rotation['size'], $size, false ) . '>' . esc_html( $meta['label'] . ' (' . $size . ')' ) . '</option>';
	}
	echo '</select></p>';
	echo '<p><label for="adzworld-rotation-countdown">' . esc_html__( 'Countdown seconds', 'adz-world' ) . '</label><br>';
	echo '<input id="adzworld-rotation-countdown" name="rotation_countdown" form="' . esc_attr( $form_id ) . '" inputmode="numeric" maxlength="3" value="'
		. esc_attr( (string) adzworld_rotation_presentation( $rotation )['countdown'] ) . '"></p>';
	echo '<p>' . esc_html__( 'Parameter rotation_countdown. 0 shows no countdown. A number from 1 to 600 shows that countdown at the top of each slot on the page. At zero the slot stays. This does not open the countdown popup and does not remove the adzad.', 'adz-world' ) . '</p>';
	if ( '' !== $key && isset( $rotations[ $key ] ) ) {
		echo '<p class="adzworld-rotation-shortcode"><span>' . esc_html__( 'Widget shortcode', 'adz-world' ) . '</span><br><code>[adz_rotation name=&quot;' . esc_html( $key ) . '&quot;]</code></p>';
	}
	echo '</section><div class="adzworld-admin-slots" data-adzworld-admin-slots>';
	foreach ( $rotation['slots'] as $index => $slot ) {
		$response = isset( $rotation['responses'][ $index ] ) ? $rotation['responses'][ $index ] : array();
		adzworld_admin_rotation_slot_row( $index, $slot, $choices, $form_id, $response );
	}
	echo '</div><template id="adzworld-slot-template">';
	adzworld_admin_rotation_slot_row( 0, array_key_first( $choices ), $choices, $form_id );
	echo '</template><p class="adzworld-rotation-controls"><button type="button" class="button" data-adzworld-add-slot>' . esc_html__( 'Add slot', 'adz-world' ) . '</button> ';
	echo '<button type="submit" class="button button-primary" form="' . esc_attr( $form_id ) . '">' . esc_html__( 'Save rotation', 'adz-world' ) . '</button></p>';
	if ( '' !== $key && isset( $rotations[ $key ] ) ) {
		echo '<p><label><input type="checkbox" name="delete_rotation" value="1" form="' . esc_attr( $form_id ) . '"> ' . esc_html__( 'Delete this rotation when saving', 'adz-world' ) . '</label></p>';
	}
	echo '<p>' . sprintf(
		/* translators: %d: maximum number of slots. */
		esc_html__( 'Rotations support up to %d ordered slots.', 'adz-world' ),
		absint( ADZWORLD_ROTATION_MAX_SLOTS )
	) . '</p>';
	adzworld_admin_format_gallery( $rotation['display'] );
	echo '</div>';
}

/**
 * The display format reference on the Rotation screen.
 *
 * The list is generated from the allowlist. The selected format is the one
 * saved on this rotation. The page shortcode does not name a format.
 *
 * @param string $selected Display key saved on the rotation being edited.
 * @return void
 */
function adzworld_admin_format_gallery( $selected = '' ) {
	$formats = adzworld_rotation_display_formats();
	$sizes   = adzworld_rotation_size_presets();
	$grouped = array();
	foreach ( $formats as $format => $meta ) {
		$grouped[ $meta['group'] ][ $format ] = $meta;
	}

	echo '<section class="adzworld-format-gallery">';
	echo '<h2>' . esc_html__( 'Display formats', 'adz-world' ) . '</h2>';
	echo '<p class="adzworld-format-intro">' . esc_html__( 'The display format, the controls, and the size are saved on this rotation. The page shortcode names the rotation and does not repeat them.', 'adz-world' ) . '</p>';

	foreach ( $grouped as $group => $members ) {
		echo '<h3 class="adzworld-format-group">' . esc_html( $group ) . '</h3>';
		echo '<ul class="adzworld-format-list">';
		foreach ( $members as $format => $meta ) {
			$current = $format === $selected ? ' is-selected' : '';
			echo '<li class="adzworld-format' . esc_attr( $current ) . '">';
			echo '<span class="adzworld-format-swatch adzworld-format-swatch--' . esc_attr( $format ) . '" aria-hidden="true"></span>';
			echo '<span class="adzworld-format-body">';
			echo '<strong class="adzworld-format-name">' . esc_html( $meta['label'] ) . '</strong>';
			echo '<span class="adzworld-format-note">' . esc_html( $meta['note'] ) . '</span>';
			echo '</span></li>';
		}
		echo '</ul>';
	}

	echo '<h3 class="adzworld-format-group">' . esc_html__( 'Fixed sizes', 'adz-world' ) . '</h3>';
	echo '<p class="adzworld-format-intro">' . esc_html__( 'Choose a size on this rotation to hold the frame to a standard creative size. Each one caps its width at the space available, so a wide size in a narrow column shrinks instead of overflowing. Fluid is the empty size, which is what responsive provider units expect.', 'adz-world' ) . '</p>';
	echo '<table class="adzworld-format-sizes"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'Size', 'adz-world' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Name', 'adz-world' ) . '</th>';
	echo '</tr></thead><tbody>';
	foreach ( $sizes as $size => $meta ) {
		echo '<tr>';
		echo '<td><code>' . esc_html( $size ) . '</code></td>';
		echo '<td>' . esc_html( $meta['label'] ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
	echo '</section>';
}

/**
 * Validate the ordered, weighted slot specification without inserting content.
 *
 * @param string $specification Comma-separated ad:ID:weight, source:key:weight, r:key:weight or intro:weight entries.
 * @return array|WP_Error Validated slots.
 */
function adzworld_parse_rotation( $specification ) {
	if ( ! is_string( $specification ) || '' === trim( $specification ) || strlen( $specification ) > 20000 ) {
		return new WP_Error( 'adzworld_rotation_empty', __( 'The rotation needs an explicit slot list.', 'adz-world' ) );
	}

	$slots   = array();
	$total   = 0;
	$sources = adzworld_rotation_sources();
	foreach ( explode( ',', $specification ) as $entry ) {
		$parts = explode( ':', trim( $entry ) );
		$type  = array_shift( $parts );
		$value = 'intro' === $type ? '' : array_shift( $parts );
		$raw   = empty( $parts ) ? '1' : array_shift( $parts );
		if ( ! empty( $parts ) || ! is_string( $raw ) || ! preg_match( '/^[1-9][0-9]{0,2}$/D', $raw ) ) {
			return new WP_Error( 'adzworld_rotation_weight', __( 'Each slot weight must be an integer from 1 to 100.', 'adz-world' ) );
		}
		$weight = (int) $raw;
		if ( $weight > 100 || count( $slots ) >= ADZWORLD_ROTATION_MAX_SLOTS || $total + $weight > 20000 ) {
			return new WP_Error( 'adzworld_rotation_limit', __( 'The rotation exceeds its slot or weight limit.', 'adz-world' ) );
		}
		$placeholder = false;
		if ( 'ad' === $type ) {
			if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) || is_wp_error( adzworld_local_ad_response( $value ) ) ) {
				return new WP_Error( 'adzworld_rotation_ad', __( 'A selected ad is not publicly available.', 'adz-world' ) );
			}
		} elseif ( 'source' === $type ) {
			$known       = is_string( $value ) && isset( $sources[ $value ]['shortcode'] ) && is_string( $sources[ $value ]['shortcode'] )
				&& preg_match( '/^\[([a-zA-Z][a-zA-Z0-9_-]*)\b[^\]]*\]$/D', $sources[ $value ]['shortcode'], $match )
				&& shortcode_exists( $match[1] ) && 'adz_rotation' !== $match[1];
			$placeholder = ! $known && is_string( $value ) && preg_match( '/^[a-z][a-z0-9_-]{0,49}$/D', $value )
				&& ! empty( $GLOBALS['adzworld_manual_placeholder'] ) && current_user_can( 'manage_options' );
			if ( ! $known && ! $placeholder ) {
				return new WP_Error( 'adzworld_rotation_source', __( 'A selected advertising source is not registered.', 'adz-world' ) );
			}
		} elseif ( 'r' === $type ) {
			$key       = is_string( $value ) ? sanitize_key( $value ) : '';
			$rotations = function_exists( 'adzworld_named_rotations' ) ? adzworld_named_rotations() : array();
			if ( '' === $key || ! isset( $rotations[ $key ] ) ) {
				return new WP_Error( 'adzworld_rotation_name', __( 'The named rotation is not available.', 'adz-world' ) );
			}
			foreach ( $rotations[ $key ]['slots'] as $inner_slot ) {
				if ( is_string( $inner_slot ) && 0 === strpos( $inner_slot, 'r:' ) ) {
					return new WP_Error( 'adzworld_rotation_type', __( 'A rotation slot cannot contain another rotation.', 'adz-world' ) );
				}
			}
			$value = $key;
		} elseif ( 'intro' !== $type ) {
			return new WP_Error( 'adzworld_rotation_type', __( 'The rotation contains an unknown slot type.', 'adz-world' ) );
		}
		$slots[] = array(
			'type'        => $type,
			'value'       => $value,
			'weight'      => $weight,
			'placeholder' => $placeholder,
			'position'    => count( $slots ),
		);
		$total  += $weight;
	}

	/*
	 * The invitation is always the first carousel position. The configured
	 * order of every advertising slot remains stable after it.
	 */
	$invitations = array();
	$advertising = array();
	foreach ( $slots as $slot ) {
		if ( 'intro' === $slot['type'] ) {
			$invitations[] = $slot;
		} else {
			$advertising[] = $slot;
		}
	}
	$slots = array_merge( $invitations, $advertising );
	return $slots;
}

/**
 * Load the common rotation presentation assets.
 *
 * @return void
 */
function adzworld_enqueue_rotation_assets() {
	$style_path  = dirname( __DIR__ ) . '/assets/rotation.css';
	$script_path = dirname( __DIR__ ) . '/assets/rotation.js';
	$tide_path   = dirname( __DIR__ ) . '/assets/ratings-slider-tide.css';
	$ember_path  = dirname( __DIR__ ) . '/assets/ratings-slider-ember.css';
	wp_enqueue_style(
		'adzworld-rotation',
		plugins_url( 'assets/rotation.css', dirname( __DIR__ ) . '/adz-world.php' ),
		array(),
		(string) filemtime( $style_path )
	);
	wp_enqueue_style(
		'adzworld-ratings-slider-tide',
		plugins_url( 'assets/ratings-slider-tide.css', dirname( __DIR__ ) . '/adz-world.php' ),
		array( 'adzworld-rotation' ),
		(string) filemtime( $tide_path )
	);
	wp_enqueue_style(
		'adzworld-ratings-slider-ember',
		plugins_url( 'assets/ratings-slider-ember.css', dirname( __DIR__ ) . '/adz-world.php' ),
		array( 'adzworld-rotation' ),
		(string) filemtime( $ember_path )
	);
	wp_enqueue_script(
		'adzworld-rotation',
		plugins_url( 'assets/rotation.js', dirname( __DIR__ ) . '/adz-world.php' ),
		array(),
		(string) filemtime( $script_path ),
		true
	);
	wp_localize_script(
		'adzworld-rotation',
		'adzworldRotation',
		array(
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'taboolaBase'     => 'https://cdn.taboola.com/libtrc/',
			'preferenceNonce' => wp_create_nonce( 'adzworld_preference' ),
			'feedbackNonce'   => wp_create_nonce( 'adzworld_feedback' ),
			'bands'           => adzworld_rating_bands(),
		)
	);
}

/**
 * Load the vertical rotation editor only on its administrator tab.
 *
 * @return void
 */
function adzworld_rotation_admin_assets() {
	if ( ! function_exists( 'adzworld_desk_tab' ) || 'rotation' !== adzworld_desk_tab() ) {
		return;
	}
	adzworld_enqueue_rotation_assets();
	$path = dirname( __DIR__ ) . '/assets/admin-rotation.js';
	wp_enqueue_script(
		'adzworld-admin-rotation',
		plugins_url( 'assets/admin-rotation.js', dirname( __DIR__ ) . '/adz-world.php' ),
		array( 'adzworld-rotation' ),
		(string) filemtime( $path ),
		true
	);
	wp_localize_script(
		'adzworld-admin-rotation',
		'adzworldAdminRotation',
		array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'adzworld_refresh_rotation_slot' ),
			'maxSlots' => ADZWORLD_ROTATION_MAX_SLOTS,
			'labels'   => array(
				'loading' => __( 'Refreshing…', 'adz-world' ),
				'refresh' => __( 'Refresh this adzad preview', 'adz-world' ),
				'failed'  => __( 'The preview could not be refreshed.', 'adz-world' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'adzworld_rotation_admin_assets', 20 );

/**
 * Resolve one random draw against the configured integer weights.
 *
 * @param array $slots Validated rotation slots.
 * @param int   $draw Draw between one and the total weight.
 * @return array|WP_Error Selected slot or an out-of-range error.
 */
function adzworld_rotation_weighted_slot( $slots, $draw ) {
	if ( is_int( $draw ) && $draw > 0 ) {
		foreach ( $slots as $slot ) {
			$draw -= $slot['weight'];
			if ( $draw <= 0 ) {
				return $slot;
			}
		}
	}
	return new WP_Error( 'adzworld_rotation_draw', __( 'The advertising rotation draw is outside its configured range.', 'adz-world' ) );
}

/**
 * Render one local adz creative or an honest empty-result state.
 *
 * The editor content and featured image are the advertisement itself. The
 * excerpt is matching information and is never displayed as an advertisement.
 *
 * @param WP_Post $ad   adz post.
 * @param string  $link Click target. Empty uses the destination saved on the adz.
 * @return string adz slide content.
 */
function adzworld_local_ad_slide( $ad, $link = '' ) {
	if ( ! $ad instanceof WP_Post ) {
		return '';
	}

	$content   = wp_kses_post( $ad->post_content );
	$thumbnail = get_the_post_thumbnail( $ad, 'large', array( 'class' => 'adzworld-creative__image' ) );
	$creative  = trim( $thumbnail . $content );
	if ( '' !== $link && function_exists( 'adzworld_internal_link_markup' ) ) {
		$creative = adzworld_internal_link_markup( $creative, $link );
	} elseif ( function_exists( 'adzworld_internal_link_creative' ) ) {
		$creative = adzworld_internal_link_creative( $creative, $ad->ID );
	}

	if ( '' === $creative ) {
		return '<div class="adzworld-creative adzworld-creative--empty" role="status"><p>'
			. esc_html__( 'No matching adz is available yet.', 'adz-world' ) . '</p></div>';
	}

	return '<div class="adzworld-creative">' . $creative . '</div>';
}

/**
 * Whether one local adz contains an advertisement creative.
 *
 * @param WP_Post|null $ad Advertisement post.
 * @return bool
 */
function adzworld_local_ad_has_creative( $ad ) {
	return $ad instanceof WP_Post
		&& ( '' !== trim( wp_strip_all_tags( $ad->post_content ) )
			|| has_post_thumbnail( $ad )
			|| (bool) preg_match( '/<(?:img|picture|video|audio|iframe|svg)\b/i', $ad->post_content ) );
}

/**
 * Duplicate configured local adz into the number of slots requested per category.
 *
 * A duplicate is an intentional placeholder until category search supplies a
 * distinct result for that slot. The category and slot index remain stable so
 * the interface can return to the exact result the visitor selected.
 *
 * @param array $slots Configured rotation slots.
 * @param array $pref  Current preference hierarchy.
 * @return array Expanded rotation slots.
 */
function adzworld_expand_category_slots( $slots, $pref ) {
	$expanded = array();

	foreach ( $slots as $slot ) {
		if ( 'ad' !== $slot['type'] ) {
			$expanded[] = $slot;
			continue;
		}

		$category = adzworld_ad_category( get_post( (int) $slot['value'] ), $pref );
		$count    = in_array( $category, $pref['categories'], true )
			? adzworld_category_slot_count( $pref, $category )
			: 1;

		for ( $index = 0; $index < $count; ++$index ) {
			$copy                        = $slot;
			$copy['category']            = $category;
			$copy['category_slot']       = $index;
			$copy['category_slot_count'] = $count;
			$expanded[]                  = $copy;
		}
	}

	return $expanded;
}

/**
 * Render the compact category and sub-ad selector inside one category slide.
 *
 * @param string $category     Category represented by the slide.
 * @param int    $count        Number of category slots.
 * @param int    $current_slot Current zero-based slot.
 * @return string Category slot controls.
 */
function adzworld_category_slot_control( $category, $count, $current_slot ) {
	if ( '' === $category ) {
		return '';
	}

	$count        = max( 1, min( ADZWORLD_CATEGORY_MAX_SLOTS, (int) $count ) );
	$current_slot = max( 0, min( $count - 1, (int) $current_slot ) );
	$label        = sprintf(
		/* translators: %s: category name. */
		__( '%s adz slots', 'adz-world' ),
		$category
	);

	$markup = '<div class="adzworld-category-slots"><div class="adzworld-category-slots__heading">'
		. '<button type="button" class="adzworld-category-slots__category" data-adzworld-category-first="' . esc_attr( $category ) . '">'
		. esc_html( $category ) . '</button>'
		. '<button type="button" class="adzworld-category-slots__add" data-adzworld-add-category-slot="' . esc_attr( $category ) . '" aria-label="'
		. esc_attr(
			sprintf(
				/* translators: %s: category name. */
				__( 'Add another %s adz slot', 'adz-world' ),
				$category
			)
		) . '"><span aria-hidden="true">+</span></button></div>';

	if ( $count > 1 ) {
		$markup .= '<div class="adzworld-category-slots__positions" aria-label="' . esc_attr( $label ) . '">';
		for ( $index = 0; $index < $count; ++$index ) {
			$markup .= '<button type="button" data-adzworld-category-slot-category="' . esc_attr( $category ) . '" data-adzworld-category-slot="'
				. esc_attr( (string) $index ) . '" aria-pressed="' . ( $index === $current_slot ? 'true' : 'false' ) . '" aria-label="'
				. esc_attr(
					sprintf(
						/* translators: 1: category name, 2: slot number. */
						__( 'Show %1$s adz %2$d', 'adz-world' ),
						$category,
						$index + 1
					)
				) . '"><span class="screen-reader-text">' . esc_html( (string) ( $index + 1 ) ) . '</span></button>';
		}
		$markup .= '</div>';
	}

	return $markup . '<span class="adzworld-category-slots__status" data-adzworld-category-slot-status role="status" aria-live="polite"></span></div>';
}

/**
 * Display formats a rotation may be rendered in.
 *
 * Every format is presentation only: the markup, the slot ordering, the
 * preference matching and the escaping are identical in all of them. A format
 * is a modifier class on the container, so adding one changes a stylesheet and
 * this allowlist and touches no security surface.
 *
 * Keys are emitted as `adzworld-rotation--<key>` and must stay restricted to
 * lowercase letters, digits and hyphens.
 *
 * @return array<string,array{label:string,group:string,note:string}>
 */
function adzworld_rotation_display_formats() {
	return array(
		'single'      => array(
			'label' => __( 'Single', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'One slot per page view. The next view shows the next slot, then the list repeats.', 'adz-world' ),
		),
		'flat'        => array(
			'label' => __( 'Flat carousel', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'Slides move sideways in a straight line.', 'adz-world' ),
		),
		'3d'          => array(
			'label' => __( '3D carousel', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'The active slot faces the reader; neighbours angle away.', 'adz-world' ),
		),
		'coverflow'   => array(
			'label' => __( 'Coverflow', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'Neighbours stay visible at the edges, scaled back.', 'adz-world' ),
		),
		'fade'        => array(
			'label' => __( 'Crossfade', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'Slots occupy one frame and fade between each other.', 'adz-world' ),
		),
		'stack'       => array(
			'label' => __( 'Card stack', 'adz-world' ),
			'group' => __( 'Carousel', 'adz-world' ),
			'note'  => __( 'Layered cards; the depth shows how many remain.', 'adz-world' ),
		),
		'filmstrip'   => array(
			'label' => __( 'Filmstrip', 'adz-world' ),
			'group' => __( 'Multiple', 'adz-world' ),
			'note'  => __( 'A scrollable strip that snaps to each slot.', 'adz-world' ),
		),
		'grid'        => array(
			'label' => __( 'Grid', 'adz-world' ),
			'group' => __( 'Multiple', 'adz-world' ),
			'note'  => __( 'All slots at once, reflowing by available width.', 'adz-world' ),
		),
		'banner'      => array(
			'label' => __( 'Banner', 'adz-world' ),
			'group' => __( 'Banner', 'adz-world' ),
			'note'  => __( 'One wide horizontal strip, for above or below content.', 'adz-world' ),
		),
		'billboard'   => array(
			'label' => __( 'Billboard', 'adz-world' ),
			'group' => __( 'Banner', 'adz-world' ),
			'note'  => __( 'A taller full-width banner for the top of a page.', 'adz-world' ),
		),
		'inline-card' => array(
			'label' => __( 'In-article card', 'adz-world' ),
			'group' => __( 'Widget', 'adz-world' ),
			'note'  => __( 'A bordered card sized to the text column it sits in.', 'adz-world' ),
		),
		'sidebar'     => array(
			'label' => __( 'Sidebar widget', 'adz-world' ),
			'group' => __( 'Widget', 'adz-world' ),
			'note'  => __( 'A narrow card for a sidebar or widget area.', 'adz-world' ),
		),
		'rail-left'   => array(
			'label' => __( 'Left rail', 'adz-world' ),
			'group' => __( 'Vertical', 'adz-world' ),
			'note'  => __( 'A vertical bar that sticks to the left of the viewport.', 'adz-world' ),
		),
		'rail-right'  => array(
			'label' => __( 'Right rail', 'adz-world' ),
			'group' => __( 'Vertical', 'adz-world' ),
			'note'  => __( 'A vertical bar that sticks to the right of the viewport.', 'adz-world' ),
		),
		'skyscraper'  => array(
			'label' => __( 'Skyscraper', 'adz-world' ),
			'group' => __( 'Vertical', 'adz-world' ),
			'note'  => __( 'A tall in-flow column, for a wide sidebar.', 'adz-world' ),
		),
		'dock-bottom' => array(
			'label' => __( 'Bottom dock', 'adz-world' ),
			'group' => __( 'Anchored', 'adz-world' ),
			'note'  => __( 'A dismissible bar anchored to the bottom of the viewport.', 'adz-world' ),
		),
		'dock-top'    => array(
			'label' => __( 'Top dock', 'adz-world' ),
			'group' => __( 'Anchored', 'adz-world' ),
			'note'  => __( 'A dismissible bar anchored to the top of the viewport.', 'adz-world' ),
		),
		'corner'      => array(
			'label' => __( 'Corner card', 'adz-world' ),
			'group' => __( 'Anchored', 'adz-world' ),
			'note'  => __( 'A dismissible card that settles in the bottom corner.', 'adz-world' ),
		),
	);
}

/**
 * Standard advertising sizes a rotation frame can be fixed to.
 *
 * These are the common IAB and Google Ad Manager fixed sizes publishers are
 * given creative for. The dimensions live in the stylesheet, one class per
 * size, because a size written into a style attribute would be an inline
 * style; this allowlist only names them.
 *
 * An empty size means the frame is fluid and takes the width it is given,
 * which is what responsive network units expect.
 *
 * @return array<string,array{label:string,width:int,height:int}>
 */
function adzworld_rotation_size_presets() {
	return array(
		'300x250' => array(
			'label'  => __( 'Medium rectangle', 'adz-world' ),
			'width'  => 300,
			'height' => 250,
		),
		'336x280' => array(
			'label'  => __( 'Large rectangle', 'adz-world' ),
			'width'  => 336,
			'height' => 280,
		),
		'250x250' => array(
			'label'  => __( 'Square', 'adz-world' ),
			'width'  => 250,
			'height' => 250,
		),
		'200x200' => array(
			'label'  => __( 'Small square', 'adz-world' ),
			'width'  => 200,
			'height' => 200,
		),
		'180x150' => array(
			'label'  => __( 'Small rectangle', 'adz-world' ),
			'width'  => 180,
			'height' => 150,
		),
		'728x90'  => array(
			'label'  => __( 'Leaderboard', 'adz-world' ),
			'width'  => 728,
			'height' => 90,
		),
		'970x90'  => array(
			'label'  => __( 'Super leaderboard', 'adz-world' ),
			'width'  => 970,
			'height' => 90,
		),
		'970x250' => array(
			'label'  => __( 'Billboard', 'adz-world' ),
			'width'  => 970,
			'height' => 250,
		),
		'468x60'  => array(
			'label'  => __( 'Full banner', 'adz-world' ),
			'width'  => 468,
			'height' => 60,
		),
		'234x60'  => array(
			'label'  => __( 'Half banner', 'adz-world' ),
			'width'  => 234,
			'height' => 60,
		),
		'300x600' => array(
			'label'  => __( 'Half page', 'adz-world' ),
			'width'  => 300,
			'height' => 600,
		),
		'160x600' => array(
			'label'  => __( 'Wide skyscraper', 'adz-world' ),
			'width'  => 160,
			'height' => 600,
		),
		'120x600' => array(
			'label'  => __( 'Skyscraper', 'adz-world' ),
			'width'  => 120,
			'height' => 600,
		),
		'320x50'  => array(
			'label'  => __( 'Mobile banner', 'adz-world' ),
			'width'  => 320,
			'height' => 50,
		),
		'320x100' => array(
			'label'  => __( 'Large mobile banner', 'adz-world' ),
			'width'  => 320,
			'height' => 100,
		),
	);
}

/**
 * Position of this rotation for the current browser, then advance one step.
 *
 * The list repeats: after the last slot the next view is the first slot.
 * The same slot repeated in the list is served again on the following step.
 *
 * @param string $key   Rotation key.
 * @param int    $count Number of slots.
 * @return int Zero-based slot index.
 */
function adzworld_rotation_cycle_index( $key, $count ) {
	$count = (int) $count;
	if ( $count < 1 ) {
		return 0;
	}
	if ( '' === adzworld_view_identity() ) {
		return wp_rand( 0, $count - 1 );
	}
	$name  = 'adzworld_pos_' . substr( hash( 'sha256', $key ), 0, 16 );
	$raw   = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '0';
	$index = absint( $raw ) % $count;
	if ( ! headers_sent() ) {
		setcookie(
			$name,
			(string) ( ( $index + 1 ) % $count ),
			array(
				'expires'  => 0,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
	$_COOKIE[ $name ] = (string) ( ( $index + 1 ) % $count );
	return $index;
}

/**
 * Render only administrator-selected content with accessible navigation.
 *
 * The shortcode names a saved rotation. Display, controls, size, and the
 * slot list are read from that rotation. A carousel repeats in the browser.
 * Single mode advances one slot per page view and then repeats.
 *
 * @param array $attributes Shortcode attributes.
 * @return string Rotation markup or an explicit configuration error.
 */
function adzworld_render_rotation( $attributes ) {
	static $depth = 0;
	if ( $depth >= 2 ) {
		return '<p role="alert">' . esc_html__( 'Nested advertising rotations are not supported.', 'adz-world' ) . '</p>';
	}
	++$depth;
	try {
		return adzworld_render_rotation_level( $attributes );
	} finally {
		--$depth;
	}
}

/**
 * Render one rotation level. The public function owns the depth guard.
 *
 * @param array $attributes Shortcode attributes.
 * @return string
 */
function adzworld_render_rotation_level( $attributes ) {
	$attributes = shortcode_atts(
		array(
			'name' => '',
		),
		$attributes,
		'adz_rotation'
	);
	$name       = sanitize_key( $attributes['name'] );
	$rotations  = adzworld_named_rotations();
	if ( '' === $name || ! isset( $rotations[ $name ] ) ) {
		return '<p class="adzworld-rotation-error" role="alert">' . esc_html__( 'The named rotation is not available.', 'adz-world' ) . '</p>';
	}
	$rotation                = $rotations[ $name ];
	$presentation            = adzworld_rotation_presentation( $rotation );
	$attributes['slots']     = implode( ',', $rotation['slots'] );
	$attributes['display']   = $presentation['display'];
	$attributes['controls']  = $presentation['controls'];
	$attributes['size']      = $presentation['size'];
	$attributes['countdown'] = $presentation['countdown'];
	$attributes['label']     = $rotation['name'];
	$attributes['name']      = $name;
	$slots                   = adzworld_parse_rotation( $attributes['slots'] );
	if ( is_wp_error( $slots ) ) {
		return '<p class="adzworld-rotation-error" role="alert">' . esc_html( $slots->get_error_message() ) . '</p>';
	}
	$formats = adzworld_rotation_display_formats();
	$sizes   = adzworld_rotation_size_presets();
	if ( ! isset( $formats[ $attributes['display'] ] )
		|| ! in_array( $attributes['controls'], array( 'arrows', 'dots', 'both', 'none' ), true )
		|| ( '' !== $attributes['size'] && ! isset( $sizes[ $attributes['size'] ] ) ) ) {
		return '<p class="adzworld-rotation-error" role="alert">' . esc_html__( 'The rotation display, size or controls setting is not supported.', 'adz-world' ) . '</p>';
	}
	$display   = $attributes['display'];
	$controls  = $attributes['controls'];
	$size      = $attributes['size'];
	$countdown = isset( $attributes['countdown'] ) ? absint( $attributes['countdown'] ) : 0;
	$pref      = adzworld_preference_with_catalog( adzworld_current_preference() );
	if ( adzworld_has_preference( $pref ) ) {
		foreach ( $slots as $index => $candidate ) {
			$slots[ $index ]['order'] = $index;
			$slots[ $index ]['score'] = 'ad' === $candidate['type']
				? adzworld_score_ad( (int) $candidate['value'], $pref )
				: 0;
		}
		usort(
			$slots,
			static function ( $first, $second ) {
				if ( 'intro' === $first['type'] || 'intro' === $second['type'] ) {
					return 'intro' === $first['type'] ? -1 : 1;
				}
				if ( $first['score'] === $second['score'] ) {
					return $first['order'] <=> $second['order'];
				}

				return $second['score'] <=> $first['score'];
			}
		);
	}
	if ( 'single' === $display ) {
		$index = adzworld_rotation_cycle_index( $attributes['name'], count( $slots ) );
		$slots = array( $slots[ $index ] );
	} else {
		$slots = adzworld_expand_category_slots( $slots, $pref );
	}

	adzworld_enqueue_rotation_assets();
	$id        = wp_unique_id( 'adzworld-rotation-' );
	$sources   = adzworld_rotation_sources();
	$slides    = '';
	$dots      = '';
	$adz_index = 0;
	foreach ( $slots as $index => $slot ) {
		$slide_id      = $id . '-slide-' . $index;
		$category      = isset( $slot['category'] ) ? (string) $slot['category'] : '';
		$category_slot = isset( $slot['category_slot'] ) ? (int) $slot['category_slot'] : 0;
		$slot_count    = isset( $slot['category_slot_count'] ) ? (int) $slot['category_slot_count'] : 1;
		if ( 'intro' === $slot['type'] ) {
			$html = adzworld_rotation_introduction( $slide_id );
		} elseif ( 'ad' === $slot['type'] ) {
			$ad = get_post( (int) $slot['value'] );
			if ( '' === $category ) {
				$category = adzworld_ad_category( $ad, $pref );
			}
			$has_creative = adzworld_local_ad_has_creative( $ad );
			$title_row    = function_exists( 'adzworld_internal_title_row' ) ? adzworld_internal_title_row( $ad ) : '';
			$provider     = defined( 'ADZWORLD_INTERNAL_PROVIDER_KEY' )
				? adzworld_internal_sanitize_provider( get_post_meta( $ad->ID, ADZWORLD_INTERNAL_PROVIDER_KEY, true ) )
				: '';
			$category_url = function_exists( 'adzworld_affiliate_category_url' ) ? adzworld_affiliate_category_url( $pref, $category ) : '';
			$creative_url = defined( 'ADZWORLD_INTERNAL_URL_KEY' ) ? get_post_meta( $ad->ID, ADZWORLD_INTERNAL_URL_KEY, true ) : '';
			if ( '' === $creative_url ) {
				$creative_url = $category_url;
			}
			$showcase = '';
			if ( in_array( $category, $pref['categories'], true ) && function_exists( 'adzworld_affiliate_showcase' ) ) {
				$showcase = adzworld_affiliate_showcase( $pref, $category, $title_row, $provider );
			}
			if ( $has_creative ) {
				$html = adzworld_local_ad_slide( $ad, $creative_url );
			} else {
				$html = '';
			}
			if ( '' !== $showcase ) {
				$html        .= $showcase;
				$has_creative = true;
			} elseif ( ! $has_creative ) {
					$html = adzworld_local_ad_slide( $ad );
			} else {
				$html .= adzworld_audience_message( 'adz' );
				if ( '' !== $title_row ) {
					$html = '<div class="adzworld-results__title">' . esc_html( $title_row ) . '</div>' . $html;
				}
			}
			if ( in_array( $category, $pref['categories'], true ) ) {
				$html .= adzworld_category_slot_control( $category, $slot_count, $category_slot );
			}
			$html .= adzworld_feedback_control( 'ad-' . $ad->ID, $category, $has_creative, false, $provider );
			if ( '' === $provider && function_exists( 'adzworld_affiliate_category_search_link' ) ) {
				$html .= adzworld_affiliate_category_search_link( $pref, $category );
			}
		} elseif ( 'r' === $slot['type'] ) {
			$inner = adzworld_render_rotation(
				array(
					'name' => $slot['value'],
				)
			);
			$html  = '<div class="adzworld-nested-rotation">' . $inner . '</div>'
				. '<p class="adzworld-match-label">' . esc_html( $slot['value'] ) . '</p>';
		} elseif ( ! empty( $slot['placeholder'] ) ) {
			$html = '<div class="adzworld-provider-placeholder"><p>' . esc_html( (string) $slot['value'] ) . '</p><p>'
				. esc_html__( 'This provider unit is not connected yet. The shortcode already names it.', 'adz-world' ) . '</p></div>';
		} else {
			$category = isset( $pref['active_category'] ) ? (string) $pref['active_category'] : '';
			$html     = '<div class="adzworld-provider" aria-label="' . esc_attr( $sources[ $slot['value'] ]['label'] ) . '">'
				. do_shortcode( $sources[ $slot['value'] ]['shortcode'] ) . '</div>'
				. adzworld_audience_message( 'adz' )
				. '<p class="adzworld-match-label">' . esc_html( $sources[ $slot['value'] ]['label'] ) . '</p>'
				. adzworld_feedback_control( 'source-' . $slot['value'], $category );
		}
		$category_attribute = '' !== $category ? ' data-adzworld-category="' . esc_attr( $category ) . '"' : '';
		$slot_attribute     = '' !== $category ? ' data-adzworld-category-slot="' . esc_attr( (string) $category_slot ) . '"' : '';
		$journey_attribute  = ' data-adzworld-rotation="' . esc_attr( $name ) . '" data-adzworld-slot="' . esc_attr( (string) ( $index + 1 ) )
			. '" data-adzworld-slot-position="' . esc_attr( (string) $slot['position'] ) . '" data-adzworld-ad="' . esc_attr( adzworld_rotation_slot_ad( $slot ) ) . '"';
		$notice             = 'r' === $slot['type'] ? '' : '<p class="adzworld-response" role="status" aria-live="polite" hidden></p>' . adzworld_rotation_notice();
		$slides            .= '<section class="adzworld-slide" id="' . esc_attr( $slide_id ) . '"' . $category_attribute . $slot_attribute . $journey_attribute . ' role="group" aria-roledescription="'
			. esc_attr__( 'slide', 'adz-world' ) . '" aria-label="' . esc_attr( ( $index + 1 ) . ' / ' . count( $slots ) ) . '">' . adzworld_rotation_countdown_markup( $countdown ) . $html . $notice . '</section>';
		if ( 'intro' === $slot['type'] ) {
			$dot_class = ' class="adzworld-hub-position"';
			$dot_label = __( 'Show your adz hub', 'adz-world' );
		} elseif ( 'r' === $slot['type'] ) {
			++$adz_index;
			$dot_class = ' class="adzworld-live-position"';
			/* translators: %d: adz position, excluding the user hub. */
			$dot_label = sprintf( __( 'Show rotation %d, which answers refinements', 'adz-world' ), $adz_index );
		} else {
			++$adz_index;
			$dot_class = '';
			/* translators: %d: adz position, excluding the user hub. */
			$dot_label = sprintf( __( 'Show adz %d', 'adz-world' ), $adz_index );
		}
		$dots .= '<button type="button"' . $dot_class . ' data-adzworld-position="' . esc_attr( $index ) . '" aria-controls="' . esc_attr( $slide_id ) . '" aria-label="'
			. esc_attr( $dot_label ) . '"><span class="screen-reader-text">' . esc_html( $dot_label ) . '</span></button>';
	}
	$navigation = '';
	if ( count( $slots ) > 1 && in_array( $controls, array( 'arrows', 'both' ), true ) ) {
		$navigation .= '<button class="adzworld-previous" type="button" data-adzworld-step="-1"><span aria-hidden="true">&#8249;</span><span class="screen-reader-text">'
			. esc_html__( 'Previous', 'adz-world' ) . '</span></button>'
			. '<button class="adzworld-next" type="button" data-adzworld-step="1"><span aria-hidden="true">&#8250;</span><span class="screen-reader-text">'
			. esc_html__( 'Next', 'adz-world' ) . '</span></button>';
	}
	if ( count( $slots ) > 1 && in_array( $controls, array( 'dots', 'both' ), true ) ) {
		$navigation .= '<div class="adzworld-dots">' . $dots . '</div>';
	}
	$classes = 'adzworld-rotation adzworld-rotation--' . $display;
	if ( '' !== $size ) {
		$classes .= ' adzworld-rotation--size-' . $size;
	}

	/*
	 * Formats that place every slot on screen at once. The script reads this to
	 * keep sibling slots visible instead of hiding them; every other format
	 * keeps the one-at-a-time behaviour unchanged.
	 */
	$multiple = in_array( $display, array( 'grid', 'filmstrip', 'coverflow', 'stack' ), true ) ? ' data-adzworld-multiple="1"' : '';

	/*
	 * The anchored formats cover part of the viewport, so each one carries a
	 * dismiss control. Without it a reader has no way to clear the frame, which
	 * is the usual complaint about docked and corner advertising.
	 */
	$dismiss = '';
	if ( in_array( $display, array( 'dock-bottom', 'dock-top', 'corner' ), true ) ) {
		$dismiss = '<button class="adzworld-dismiss" type="button" data-adzworld-dismiss="1">'
			. '<span aria-hidden="true">&#215;</span><span class="screen-reader-text">'
			. esc_html__( 'Dismiss this advertising', 'adz-world' ) . '</span></button>';
	}

	return '<div class="' . esc_attr( $classes ) . '" id="' . esc_attr( $id )
		. '"' . $multiple . ' role="region" aria-label="' . esc_attr( $attributes['label'] ) . '"><div class="adzworld-carousel"><div class="adzworld-slides">' . $slides
		. '</div><div class="adzworld-navigation" hidden>' . $navigation . '</div>' . $dismiss . '</div></div>';
}

/**
 * The adz identifier a slide shows before any product carousel moves.
 *
 * Product carousels name each product on its own slide, and the script sends
 * the product on screen instead of this identifier.
 *
 * @param array $slot Parsed slot.
 * @return string hub, ad-ID, source-key, or an empty string.
 */
function adzworld_rotation_slot_ad( $slot ) {
	if ( 'intro' === $slot['type'] ) {
		return 'hub';
	}
	if ( 'ad' === $slot['type'] ) {
		return 'ad-' . absint( $slot['value'] );
	}
	if ( 'source' === $slot['type'] ) {
		return sanitize_key( 'source-' . $slot['value'] );
	}

	return '';
}

/**
 * The (i) note on one adz panel.
 *
 * The same note is on every slide. It states what this install stores, and
 * which placed services collect on their own.
 *
 * @return string
 */
function adzworld_rotation_notice() {
	$id      = wp_unique_id( 'adzworld-notice-' );
	$content = '';
	$em_dash = ' — ';
	$pilcrow = '¶ ';

	foreach ( adzworld_notice_paragraphs() as $paragraph ) {
		$separator = strpos( $paragraph, $em_dash );
		if ( 0 === strpos( $paragraph, $pilcrow ) && false !== $separator ) {
			$heading  = substr( $paragraph, 0, $separator );
			$body     = substr( $paragraph, $separator + strlen( $em_dash ) );
			$content .= '<p><strong>' . esc_html( $heading ) . '</strong> — ' . esc_html( $body ) . '</p>';
			continue;
		}
		$content .= '<p>' . esc_html( $paragraph ) . '</p>';
	}

	return '<div class="adzworld-notice"><button type="button" class="adzworld-notice__mark" aria-label="'
		. esc_attr__( 'How adz are served here', 'adz-world' ) . '" aria-describedby="' . esc_attr( $id ) . '">'
		. '<span aria-hidden="true">i</span></button><div class="adzworld-notice__text" id="' . esc_attr( $id ) . '" role="note">'
		. $content . '</div></div>';
}

/**
 * Render an optional, local-only preference introduction.
 *
 * @param string $id Unique element prefix.
 * @return string Introduction form.
 */
function adzworld_rotation_introduction( $id ) {
	unset( $id );
	$preference = adzworld_preference_with_catalog( adzworld_current_preference() );
	ob_start();
	adzworld_render_preference_panel( $preference, adzworld_has_preference( $preference ), 'full' );
	return (string) ob_get_clean();
}
