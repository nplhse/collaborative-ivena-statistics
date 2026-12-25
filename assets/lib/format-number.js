// Shares, counts and factors in the language of the page, by the rules of the design guidelines (#2998).
// The PHP side is LocaleNumberFormat and ShareFormatter; tests/Fixtures/NumberFormat/cases.json holds the cases both
// must pass. Charts, axes and tooltips use the short form of the rounding limits ("< 0,1 %").

const LOWER_LIMIT = 0.05;
const UPPER_LIMIT = 99.95;

function pageLocale(locale) {
    if (typeof locale === 'string' && locale !== '') {
        return locale;
    }

    const lang = typeof document !== 'undefined' ? document.documentElement?.lang : '';

    return typeof lang === 'string' && lang !== '' ? lang : 'en';
}

// Rounded half up first, like PHP's round(); Intl rounds half to even on some values.
function roundOneDecimal(value) {
    return Math.round((value + Number.EPSILON) * 10) / 10 + 0;
}

function plainShare(percent, locale, dropZeroFraction = false) {
    return new Intl.NumberFormat(pageLocale(locale), {
        style: 'percent',
        minimumFractionDigits: dropZeroFraction ? 0 : 1,
        maximumFractionDigits: 1,
    }).format(roundOneDecimal(percent) / 100);
}

/**
 * @param {number} percent the share in percent, 0 to 100
 * @param {string} [locale] defaults to the language of the page
 * @param {{dropZeroFraction?: boolean}} [options] dropZeroFraction: "25 %" instead of "25,0 %", for axis ticks
 * @returns {string} for example "55,6 %", "< 0,1 %" or "> 99,9 %"
 */
export function formatShare(percent, locale, { dropZeroFraction = false } = {}) {
    if (percent > 0 && percent < LOWER_LIMIT) {
        return `<\u00a0${plainShare(0.1, locale)}`;
    }

    if (percent >= UPPER_LIMIT && percent < 100) {
        return `>\u00a0${plainShare(99.9, locale)}`;
    }

    return plainShare(percent, locale, dropZeroFraction);
}

/**
 * A difference between two shares in percentage points; the rounding limits do not apply.
 *
 * @param {number} points
 * @param {string} [locale]
 * @returns {string} for example "+1,2 %", "-0,4 %" or "0,0 %"
 */
export function formatShareChange(points, locale) {
    return new Intl.NumberFormat(pageLocale(locale), {
        style: 'percent',
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
        signDisplay: 'exceptZero',
    }).format(roundOneDecimal(points) / 100);
}

/**
 * @param {number} value
 * @param {string} [locale]
 * @returns {string} for example "1.240"
 */
export function formatCount(value, locale) {
    return new Intl.NumberFormat(pageLocale(locale), { maximumFractionDigits: 0 }).format(
        Math.round(value) + 0,
    );
}

/**
 * @param {number} value
 * @param {string} [locale]
 * @returns {string} with at most one decimal, for example "1.240" or "12,5"
 */
export function formatDecimal(value, locale) {
    return new Intl.NumberFormat(pageLocale(locale), { maximumFractionDigits: 1 }).format(
        roundOneDecimal(value),
    );
}

/**
 * @param {number} value
 * @param {string} [locale]
 * @returns {string} for example "1,8×"
 */
export function formatFactor(value, locale) {
    return `${new Intl.NumberFormat(pageLocale(locale), {
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
    }).format(roundOneDecimal(value))}×`;
}
