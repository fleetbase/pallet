/** What options make: every combination of their values, the name of one, the code a value has in a SKU. */

/** Zinc → ZIN, Powder-coated black → PCB, 300 mm → 300. The same rule the server uses for a value that has no code yet. */
export function codeOf(value) {
    const number = /\d+/.exec(value ?? '');
    if (number) {
        return number[0];
    }

    const words = String(value ?? '')
        .normalize('NFKD')
        .replace(/\p{M}+/gu, '')
        .toUpperCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter(Boolean);
    return words.length > 1
        ? words
              .map((word) => word[0])
              .join('')
              .slice(0, 3)
        : (words[0] ?? '').slice(0, 3);
}

/** One text for one set of values, whatever order its keys are in. */
export const keyOf = (values) =>
    JSON.stringify(
        Object.entries(values ?? {})
            .map(([name, value]) => [name, String(value).toLowerCase()])
            .sort(([one], [other]) => (one < other ? -1 : 1))
    );

/** Every combination of the options’ values, the first option changing slowest: `[{ Finish: 'Zinc', Length: '300 mm' }]`. */
export const combinationsOf = (options) =>
    options.filter((option) => option.values.length).reduce((rows, option) => rows.flatMap((row) => option.values.map(({ value }) => ({ ...row, [option.name]: value }))), [{}]);

export const nameOf = (options, values) =>
    options
        .map((option) => values[option.name])
        .filter(Boolean)
        .join(' · ');

/** `{SKU}-{Finish}-{Length}` */
export const patternOf = (options) => ['{SKU}', ...options.map((option) => `{${option.name}}`)].join('-');

/** A SKU from a pattern: {SKU} is the product’s, {Option name} the code of that option’s value. */
export function skuOf(pattern, sku, options, values) {
    const codes = Object.fromEntries(
        options.map((option) => [option.name.toLowerCase(), option.values.find(({ value }) => value === values[option.name])?.code || codeOf(values[option.name])])
    );
    return pattern
        .replace(/\{([^}]*)\}/g, (whole, name) => (name.trim().toLowerCase() === 'sku' ? (sku ?? '') : (codes[name.trim().toLowerCase()] ?? whole)))
        .replace(/^-+|-+$/g, '')
        .trim();
}

/** The names in a pattern that stand for nothing, so the screen can say so. */
export const strangersIn = (pattern, options) =>
    [...pattern.matchAll(/\{([^}]*)\}/g)].map(([, name]) => name.trim()).filter((name) => !['sku', ...options.map((option) => option.name.toLowerCase())].includes(name.toLowerCase()));
