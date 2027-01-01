/**
 * Build config for the Fennec admin screens. In the source repository it runs
 * with `npm run build`. The plugin zip has a copy in source-build/tooling/; the
 * "Source code" section of readme.txt has the steps for the free plugin's two bundles.
 *
 * Extends @wordpress/scripts so React and every @wordpress/* package load from
 * WordPress core as script dependencies (never bundled). Our own shared code is
 * external too: `@fennec/admin-ui` is the Fennec admin design system
 * (packages/fennec-admin-ui, script handle `fennec-admin-ui`), and
 * `@fennec/forms-builder` is the Forms builder's public API for add-ons
 * (script handle `fennec-forms-builder-app`).
 *
 * Each entry writes `index.js`, `index.css`, `index-rtl.css` and
 * `index.asset.json` (dependencies + content hash) next to its source.
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );

const ROOT = path.resolve( __dirname, '..' );

const FENNEC_EXTERNALS = {
	'@fennec/admin-ui': { global: [ 'fennec', 'adminUI' ], handle: 'fennec-admin-ui' },
	'@fennec/forms-builder': { global: [ 'fennecForms', 'builder' ], handle: 'fennec-forms-builder-app' },
};

const base = Array.isArray( defaultConfig ) ? defaultConfig[ 0 ] : defaultConfig;

// Keep CSS extraction, RTL and SCRIPT_DEBUG; drop block.json/PHP copying (no blocks here).
const keptPlugins = base.plugins.filter(
	( plugin ) => ! [ 'DependencyExtractionWebpackPlugin', 'CopyPlugin', 'PhpFilePathsPlugin' ].includes( plugin.constructor.name )
);

function app( name, entry, outputDir, library ) {
	return {
		...base,
		name,
		entry: { index: path.resolve( ROOT, entry ) },
		output: {
			...base.output,
			path: path.resolve( ROOT, outputDir ),
			filename: '[name].js',
			library,
		},
		plugins: [
			...keptPlugins,
			new DependencyExtractionWebpackPlugin( {
				outputFormat: 'json',
				requestToExternal( request ) {
					return FENNEC_EXTERNALS[ request ]?.global;
				},
				requestToHandle( request ) {
					return FENNEC_EXTERNALS[ request ]?.handle;
				},
			} ),
		],
	};
}

module.exports = [
	app( 'fennec-admin-ui', 'packages/fennec-admin-ui/src/index.js', 'packages/fennec-admin-ui/build', {
		name: [ 'fennec', 'adminUI' ],
		type: 'window',
	} ),
	app( 'fennec-forms-builder', 'plugins/fennec-forms/assets/builder/src/index.js', 'plugins/fennec-forms/assets/builder/build', {
		name: [ 'fennecForms', 'builder' ],
		type: 'window',
	} ),
	app( 'fennec-forms-pro-builder', 'plugins/fennec-forms-pro/assets/builder/src/index.js', 'plugins/fennec-forms-pro/assets/builder/build' ),
];
