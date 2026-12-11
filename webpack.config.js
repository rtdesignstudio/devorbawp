/**
 * Build of the admin app (build/admin/) and of the react-jsx-runtime copy for WordPress 6.5
 * (build/vendor/), which registers no `react-jsx-runtime` script (added in 6.6).
 */
const path = require( 'path' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

/**
 * The stylesheet of @wordpress/dataviews is bundled with the package (imported from
 * src/admin/index.js), not a `wp-dataviews/...` script dependency.
 *
 * @param {string} request Module request.
 * @return {false|undefined} false keeps the request in the bundle; undefined uses the defaults.
 */
function requestToExternal( request ) {
	return request.startsWith( '@wordpress/dataviews/build-style/' )
		? false
		: undefined;
}

const admin = {
	...defaultConfig,
	entry: {
		'admin/index': path.resolve( __dirname, 'src/admin/index.js' ),
	},
	output: {
		...defaultConfig.output,
		// Chunks loaded on demand (the field and string lists, DataViews) sit next to the bundle.
		chunkFilename: 'admin/[name].js?ver=[chunkhash]',
		// Both compilations write to build/: this one must not remove the other's files.
		clean: { keep: /^(fonts|images|vendor)\// },
	},
	// The DataViews chunk is large on purpose and loaded only by the screens that list data.
	performance: {
		...defaultConfig.performance,
		assetFilter: ( name ) =>
			/\.(js|css)(\?|$)/.test( name ) &&
			! name.startsWith( 'admin/dataviews.' ),
	},
	optimization: {
		...defaultConfig.optimization,
		splitChunks: {
			...defaultConfig.optimization.splitChunks,
			cacheGroups: {
				...defaultConfig.optimization.splitChunks.cacheGroups,
				defaultVendors: false,
				// The packages of the lists loaded on demand (DataViews and its dependencies): one
				// named chunk, shared by the field list (Settings) and the string list (Strings).
				dataviews: {
					test: /[\\/]node_modules[\\/]/,
					name: 'dataviews',
					chunks: 'async',
					enforce: true,
				},
			},
		},
	},
	module: {
		...defaultConfig.module,
		rules: [
			...defaultConfig.module.rules,
			// The package says it has no side effects: its stylesheet would be dropped.
			{
				test: /[\\/]@wordpress[\\/]dataviews[\\/]build-style[\\/]style\.css$/,
				sideEffects: true,
			},
			// Ruling P9: the texts of the bundled package (and of the packages it bundles) use
			// core's `default` text domain, for which our bundle has no translations. They are moved
			// to the plugin's domain here and extracted from the built chunk by bin/i18n.sh.
			{
				test: /\.m?js$/,
				include: path.resolve(
					__dirname,
					'node_modules/@wordpress/dataviews'
				),
				use: {
					loader: require.resolve( 'babel-loader' ),
					options: {
						babelrc: false,
						configFile: false,
						cacheDirectory: false,
						compact: false,
						plugins: [
							[
								require.resolve( './tools/babel-text-domain' ),
								{ domain: 'devorba' },
							],
						],
					},
				},
			},
		],
	},
	plugins: defaultConfig.plugins.map( ( plugin ) =>
		plugin &&
		plugin.constructor.name === DependencyExtractionWebpackPlugin.name
			? new DependencyExtractionWebpackPlugin( { requestToExternal } )
			: plugin
	),
};

const jsxRuntime = {
	name: 'react-jsx-runtime',
	mode: defaultConfig.mode,
	entry: { 'react-jsx-runtime': 'react/jsx-runtime' },
	output: {
		path: path.resolve( __dirname, 'build/vendor' ),
		filename: '[name].js',
		library: { name: 'ReactJSXRuntime', type: 'window' },
		clean: true,
	},
	externals: { react: 'React' },
};

module.exports = [ admin, jsxRuntime ];
