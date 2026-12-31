/** A line holding only `<br />`, which is how Milkdown saves an empty paragraph. */
export const EMPTY_LINE = /^<br\s*\/?>$/i

/** Drop Milkdown's empty-paragraph lines, for previews that show markdown as plain text. */
export const withoutEmptyLines = (markdown) => (markdown || '')
    .split('\n')
    .filter(line => !EMPTY_LINE.test(line.trim()))
    .join('\n')
