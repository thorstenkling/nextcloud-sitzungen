module.exports = {
	extends: [
		'@nextcloud',
	],
	overrides: [
		{
			// The @nextcloud config parses vue script blocks with babel;
			// use the typescript parser for our lang="ts" script blocks.
			files: ['**/*.vue'],
			parserOptions: {
				parser: '@typescript-eslint/parser',
			},
			settings: {
				// same resolvers as the config's typescript override, so
				// extensionless imports of .ts modules resolve from vue files
				'import/resolver': {
					typescript: {
						alwaysTryTypes: true,
					},
					node: {
						paths: ['src'],
						extensions: ['.(m|c)?js', '.ts', '.tsx', '.vue'],
					},
				},
			},
			rules: {
				// the node resolver cannot resolve .ts imports from vue files
				'n/no-missing-import': 'off',
				// same as the config's typescript override
				'import/extensions': 'off',
			},
		},
	],
	rules: {
		'jsdoc/require-jsdoc': 'off',
		'vue/first-attribute-linebreak': 'off',
	},
}
