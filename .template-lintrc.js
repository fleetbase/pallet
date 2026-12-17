'use strict';

module.exports = {
    extends: 'recommended',
    rules: {
        'no-invalid-interactive': 'off',
        'no-yield-only': 'off',
        // a card's own header is not a landmark of the page
        'no-duplicate-landmark-elements': 'off',
        // `@args.x` reads what a flow was opened with; only a bare `@args` is reserved
        'no-capital-arguments': 'off',
        'table-groups': 'off',
        'link-href-attributes': 'off',
        'require-input-label': 'off',
        'no-invalid-role': 'off',
        'no-positive-tabindex': 'off',
        'require-presentational-children': 'off',
    },
};
