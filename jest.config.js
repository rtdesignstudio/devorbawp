/**
 * Jest (npm test): the @wordpress/scripts unit config, limited to src/ and tools/ so the WordPress copies
 * in .dev/ are never scanned, with the jest-dom matchers. @wordpress/dataviews/wp is published as
 * an ES module: Babel transforms it like the sources.
 */
module.exports = {
	...require( '@wordpress/scripts/config/jest-unit.config' ),
	roots: [ '<rootDir>/src', '<rootDir>/tools' ],
	setupFilesAfterEnv: [ '@testing-library/jest-dom' ],
	transformIgnorePatterns: [ '/node_modules/(?!@wordpress/dataviews/)' ],
};
