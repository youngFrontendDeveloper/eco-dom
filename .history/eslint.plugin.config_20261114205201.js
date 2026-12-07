import globals from './dev-tools/node_modules/globals/index.js';

export default [
  {
    ignores: ['**/node_modules/**'],
  },
  {
    files: ['wp-content/plugins/wp-consent-manager/**/*.js'],
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: 'script',
      globals: {
        ...globals.browser,
        ...globals.jquery,
        wp: 'readonly',
      },
    },
    rules: {
      'no-undef': 'error',
      'no-unreachable': 'error',
      'no-dupe-keys': 'error',
      eqeqeq: ['error', 'always'],
      'no-unused-vars': ['warn', { args: 'none', caughtErrors: 'none' }],
    },
  },
];