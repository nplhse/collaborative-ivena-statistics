/**
 * Round steps for a value axis with a calculated end (#3452). An axis without a calculated end uses the ApexCharts
 * option `forceNiceScale` instead.
 *
 * @param {number} minimum the step must not be smaller
 * @returns {number} the next of 1, 2, 5, 10, 20, 25, 50, 100, 200, 250 and so on; below 1 it is 0.1, 0.2 or 0.5
 */
export function roundStep(minimum) {
    const power = 10 ** Math.floor(Math.log10(minimum));
    // 2.5 has more decimals than the other steps, so it starts at 25.
    const factors = power >= 10 ? [1, 2, 2.5, 5, 10] : [1, 2, 5, 10];

    return power * factors.find((factor) => factor * power >= minimum);
}

/**
 * @param {number} maximum the axis reaches at least this value
 * @param {number} mostSteps
 * @returns {{min: number, max: number, tickAmount: number}} the ApexCharts options of the axis
 */
export function roundAxis(maximum, mostSteps) {
    const step = roundStep(maximum / mostSteps);
    const tickAmount = Math.ceil(maximum / step - 1e-9);

    return { min: 0, max: tickAmount * step, tickAmount };
}
