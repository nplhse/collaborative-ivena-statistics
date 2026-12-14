/*
 * A search field that Turbo keeps across frame reloads (`data-turbo-permanent`, #954) does not see changes made by
 * other navigations. After each frame render it is compared with the search the response shows.
 *
 * - `keep`: the field already shows the response's search, or the user typed on since the last submit (their pending
 *   submit follows; overwriting the field would lose what they typed).
 * - `take`: something else changed the search, for example removing the search badge; the field takes its value.
 */
export function keptSearchFieldAction({ fieldValue, submittedValue, responseValue }) {
    if (fieldValue === responseValue || fieldValue !== submittedValue) {
        return 'keep';
    }

    return 'take';
}

export function searchValueFromUrl(url, name, base) {
    return new URL(url, base).searchParams.get(name) ?? '';
}
