/**
 * @param {string} dataUri
 * @param {string} filename
 */
export function downloadDataUri(dataUri, filename) {
    const link = document.createElement('a');
    link.download = filename;
    link.href = dataUri;
    link.click();
}

/**
 * @param {string} title
 * @param {string} extension
 */
export function buildExportFilename(title, extension) {
    // German umlauts become two letters (#2356); other accents lose their mark.
    const slug = String(title ?? '')
        .toLowerCase()
        .replace(/ä/g, 'ae')
        .replace(/ö/g, 'oe')
        .replace(/ü/g, 'ue')
        .replace(/ß/g, 'ss')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');

    const base = slug || 'analysis-export';
    const date = new Date().toISOString().slice(0, 10);

    return `${base}-${date}.${extension}`;
}
