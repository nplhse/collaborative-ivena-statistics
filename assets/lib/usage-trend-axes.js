/**
 * Y axes of the usage trend chart on the admin dashboard (#2112). DAU, WAU and MAU share one axis while they are
 * close together. Once MAU outgrows them, it moves to its own axis on the right, so DAU and WAU stay readable.
 */

/**
 * MAU gets its own axis when its largest value is more than this many times the largest DAU or WAU value, i.e. when
 * the WAU line would use less than a quarter of a shared axis.
 */
export const MAU_OWN_AXIS_RATIO = 4;

/**
 * @param {Array<number|null>|undefined} values
 *
 * @returns {number} the largest counted value, 0 without one (days without a value are null)
 */
function largest(values) {
    return (values ?? []).reduce(
        (max, value) => (typeof value === 'number' && value > max ? value : max),
        0,
    );
}

/**
 * @param {{dau?: Array<number|null>, wau?: Array<number|null>, mau?: Array<number|null>}} data
 *
 * @returns {boolean}
 */
export function needsOwnMauAxis(data) {
    const shared = Math.max(largest(data.dau), largest(data.wau));

    return largest(data.mau) > shared * MAU_OWN_AXIS_RATIO;
}

/**
 * The ApexCharts `yaxis` option: one shared axis, or the shared axis for DAU and WAU on the left and an axis titled
 * with the MAU series name on the right. The axis text keeps the colour of the chart theme (`assets/styles/charts.css`).
 *
 * @param {{dau?: Array<number|null>, wau?: Array<number|null>, mau?: Array<number|null>}} data
 * @param {{dau: string, wau: string, mau: string}} names series names, as ApexCharts matches axes by name
 * @param {(value: number) => string} formatter
 *
 * @returns {object|object[]}
 */
export function usageTrendYAxes(data, names, formatter) {
    const scale = { min: 0, forceNiceScale: true, labels: { formatter } };

    if (!needsOwnMauAxis(data)) {
        return scale;
    }

    return [
        { ...scale, seriesName: [names.dau, names.wau] },
        {
            ...scale,
            seriesName: names.mau,
            opposite: true,
            title: { text: names.mau },
        },
    ];
}
