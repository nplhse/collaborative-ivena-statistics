// Values of a GitHub repository in an entry of the plugins block.

/** Texts of the editor: GitHub only fills them when they are empty. */
export const EDITORIAL_FIELDS = ['title', 'text', 'package'];

/** Values that only come from GitHub: every request replaces them, also with an empty value. */
export const REPOSITORY_FIELDS = ['topics', 'license', 'release', 'releasedAt', 'fetchedAt'];

/** The values to write into the entry. */
export function repositoryChanges(current, fetched) {
    const changes = {};
    EDITORIAL_FIELDS.forEach((field) => {
        if ('' === (current[field] ?? '').trim() && fetched[field]) {
            changes[field] = fetched[field];
        }
    });
    REPOSITORY_FIELDS.forEach((field) => {
        changes[field] = fetched[field] ?? '';
    });

    return changes;
}

/** One line about the stored values, empty before the first request. */
export function repositorySummary(values, labels, formatDate) {
    if (!values.fetchedAt) {
        return '';
    }

    const release = [values.release, values.releasedAt && `(${formatDate(values.releasedAt)})`]
        .filter(Boolean)
        .join(' ');

    return [
        values.topics && `${labels.topics}: ${values.topics}`,
        `${labels.release}: ${release || labels.none}`,
        values.license && `${labels.license}: ${values.license}`,
        `${labels.fetchedAt}: ${formatDate(values.fetchedAt)}`,
    ]
        .filter(Boolean)
        .join(' · ');
}
