export default {
  extends: ['stylelint-config-standard'],
  rules: {
    // WordPress styles may intentionally use vendor-specific declarations.
    'property-no-vendor-prefix': null,
    'value-no-vendor-prefix': null,
    'selector-class-pattern': null,
    'custom-property-pattern': null,
    'no-descending-specificity': null
  }
};
