<?php
/**
 * PSR-4-like autoloader: DeVorba\Core\FieldModes -> includes/core/class-field-modes.php
 *
 * @package DeVorba
 */

namespace DeVorba;

/**
 * Map a class name to its file path, or null for classes outside the DeVorba namespace.
 */
function autoload_path( string $class ): ?string {
	$prefix = 'DeVorba\\';
	if ( 0 !== strpos( $class, $prefix ) ) {
		return null;
	}
	$parts = explode( '\\', substr( $class, strlen( $prefix ) ) );
	$name  = array_pop( $parts );
	$kebab = static function ( string $s ): string {
		return strtolower( preg_replace( '/(?<=[a-z0-9])(?=[A-Z])/', '-', $s ) );
	};
	$dirs = array_map( $kebab, $parts );
	$file = 'class-' . $kebab( $name ) . '.php';
	return __DIR__ . '/' . ( $dirs ? implode( '/', $dirs ) . '/' : '' ) . $file;
}

spl_autoload_register(
	static function ( string $class ): void {
		$path = autoload_path( $class );
		if ( null !== $path && is_readable( $path ) ) {
			require_once $path;
		}
	}
);
