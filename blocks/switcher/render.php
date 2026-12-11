<?php
/**
 * Server-side render of the devorba/switcher block. An attribute the block does not set (none, in
 * blocks saved before the switcher settings existed, whose values were the defaults) takes its
 * value from Settings → Language switcher.
 *
 * @var array $attributes Block attributes (provided by Switcher::render_block()).
 *
 * @package DeVorba
 */

defined( 'ABSPATH' ) || exit;

$devorba_args = array();
foreach ( array( 'layout' => 'style', 'skipMissing' => 'skip_missing', 'flags' => 'flags', 'names' => 'names', 'showCurrent' => 'current', 'dropdownOpen' => 'open' ) as $devorba_attr => $devorba_arg ) {
	if ( isset( $attributes[ $devorba_attr ] ) ) {
		$devorba_args[ $devorba_arg ] = $attributes[ $devorba_attr ];
	}
}

echo devorba_language_switcher( $devorba_args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Switcher::render().
