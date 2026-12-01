/**
 * Splits a category label into lines of about 18 characters at spaces, so long speciality names stay readable (#1022).
 *
 * @param {unknown} value
 * @returns {string|string[]}
 */
export function wrapAxisLabel(value, width = 18) {
    const text = String(value ?? '');
    if (text.length <= width) {
        return text;
    }

    const lines = [];
    let line = '';
    text.split(/\s+/).forEach((word) => {
        if ('' !== line && (line + ' ' + word).length > width) {
            lines.push(line);
            line = word;
        } else {
            line = '' === line ? word : line + ' ' + word;
        }
    });
    if ('' !== line) {
        lines.push(line);
    }

    return lines;
}
