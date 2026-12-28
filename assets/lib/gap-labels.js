/**
 * Texts of the points a chart leaves empty: hidden values and values that do not exist (#2996), null for the others.
 *
 * @param {(string | null)[] | undefined} suppressedLabels
 * @param {(string | null)[] | undefined} absentLabels
 * @returns {(string | null)[]}
 */
export function mergeGapLabels(suppressedLabels, absentLabels) {
    const suppressed = Array.isArray(suppressedLabels) ? suppressedLabels : [];
    const absent = Array.isArray(absentLabels) ? absentLabels : [];

    return Array.from(
        { length: Math.max(suppressed.length, absent.length) },
        (_value, index) => suppressed[index] ?? absent[index] ?? null,
    );
}
