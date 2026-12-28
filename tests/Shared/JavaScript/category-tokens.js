// The tokens of domain-colours.css for `node --test`, which has no browser (#2995). The values are made up.
const TOKENS = {
    '--app-urgency-1': [200, 0, 0],
    '--app-urgency-2': [240, 160, 0],
    '--app-urgency-2-outline': [130, 80, 0],
    '--app-urgency-3': [0, 130, 0],
};

export function stubCategoryTokens() {
    globalThis.getComputedStyle = (element) => ({
        getPropertyValue: (name) => (TOKENS[name] ? `oklch(${name})` : ''),
        color: element.style?.color,
    });
    globalThis.document = {
        documentElement: {},
        body: { appendChild: () => {} },
        createElement: (tag) => {
            if (tag !== 'canvas') {
                return { style: {}, remove: () => {} };
            }
            const context = {
                fillRect: () => {},
                getImageData: () => ({ data: TOKENS[context.fillStyle.slice(4, -1)] }),
            };

            return { getContext: () => context };
        },
    };
}

export function removeCategoryTokens() {
    delete globalThis.getComputedStyle;
    delete globalThis.document;
}
