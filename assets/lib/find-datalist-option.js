/**
 * The option a typed text stands for: the option with exactly this text, or the only one that starts with it. Several
 * options with the same beginning are ambiguous and select nothing (#3464).
 *
 * @template {{value: string}} T
 * @param {T[]} options
 * @param {string} text
 * @param {boolean} allowPrefix
 * @returns {T|null}
 */
export function findDatalistOption(options, text, allowPrefix) {
    const typed = text.trim().toLowerCase();
    if ('' === typed) {
        return null;
    }

    const normalize = (option) => option.value.trim().toLowerCase();
    const exact = options.find((option) => normalize(option) === typed);
    if (exact || !allowPrefix) {
        return exact ?? null;
    }

    const candidates = options.filter((option) => normalize(option).startsWith(typed));

    return 1 === candidates.length ? candidates[0] : null;
}
