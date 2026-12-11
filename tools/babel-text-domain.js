/**
 * Babel plugin used by webpack.config.js on the bundled @wordpress/dataviews package only (ruling
 * P9): its __(), _x(), _n() and _nx() calls use WordPress core's `default` text domain, which no
 * translation file of our bundle provides. The plugin points every such call (imported from the
 * `@wordpress/i18n` package, under any local name) at the plugin's own domain, so the texts end up in the
 * plugin's catalog (bin/i18n.sh extracts them from the built chunk) and follow the user's language.
 *
 * Options: { domain: 'devorba' }.
 */

/**
 * Position of the text domain argument, by function name.
 */
const DOMAIN_ARGUMENT = { __: 1, _x: 2, _n: 3, _nx: 4 };

/**
 * @param {Object} babel       Babel API.
 * @param {Object} babel.types Babel types.
 * @param {Object} options     Plugin options.
 * @return {Object} Babel plugin.
 */
module.exports = function textDomain( { types: t }, options = {} ) {
	const domain = options.domain;
	if ( 'string' !== typeof domain || '' === domain ) {
		throw new Error(
			'babel-text-domain: the "domain" option is required.'
		);
	}

	/**
	 * Name of the @wordpress/i18n function a callee refers to, or null.
	 *
	 * @param {Object} callee Path of the callee.
	 * @return {string|null} __, _x, _n, _nx or null.
	 */
	function i18nFunction( callee ) {
		if ( ! callee.isIdentifier() ) {
			return null;
		}
		const binding = callee.scope.getBinding( callee.node.name );
		if (
			! binding ||
			'module' !== binding.kind ||
			! binding.path.isImportSpecifier() ||
			'@wordpress/i18n' !== binding.path.parent.source.value
		) {
			return null;
		}
		const imported = binding.path.node.imported;
		const name = t.isIdentifier( imported )
			? imported.name
			: imported.value;
		return Object.prototype.hasOwnProperty.call( DOMAIN_ARGUMENT, name )
			? name
			: null;
	}

	return {
		name: 'devorba-text-domain',
		visitor: {
			CallExpression( path ) {
				const name = i18nFunction( path.get( 'callee' ) );
				if ( ! name ) {
					return;
				}
				const index = DOMAIN_ARGUMENT[ name ];
				const args = path.node.arguments;
				if ( args.length < index ) {
					// Missing arguments before the domain: leave the call as it is.
					return;
				}
				if ( args.length === index ) {
					args.push( t.stringLiteral( domain ) );
				} else {
					args[ index ] = t.stringLiteral( domain );
				}
			},
		},
	};
};
