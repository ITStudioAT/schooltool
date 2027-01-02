const ignored = /[\s\p{Z}\u0085\u200B\uFEFF\u00AD]/u
const hyphen = /[-\u2010\u2011]/u
const letter = /\p{L}/u

function comparableCharacters(text) {
    const characters = []
    let offset = 0
    for (const character of text) {
        const start = offset
        offset += character.length
        if (!ignored.test(character)) characters.push({ character, start, end: offset })
    }

    return characters.filter(({ character }, index) => !hyphen.test(character)
        || !letter.test(characters[index - 1]?.character ?? '')
        || !letter.test(characters[index + 1]?.character ?? ''))
}

function splitAtDifference(text, characters, prefix, suffix) {
    const endIndex = characters.length - suffix
    if (prefix >= endIndex) return { before: text, changed: '', after: '' }

    const start = characters[prefix].start
    const end = characters[endIndex - 1].end
    return { before: text.slice(0, start), changed: text.slice(start, end), after: text.slice(end) }
}

export function webUntisTopicDifference(schooltool, webUntis) {
    const left = comparableCharacters(schooltool)
    const right = comparableCharacters(webUntis)
    const shortest = Math.min(left.length, right.length)
    let prefix = 0
    while (prefix < shortest && left[prefix].character === right[prefix].character) prefix++

    let suffix = 0
    while (suffix < shortest - prefix
        && left[left.length - suffix - 1].character === right[right.length - suffix - 1].character) suffix++

    return {
        schooltool: splitAtDifference(schooltool, left, prefix, suffix),
        webUntis: splitAtDifference(webUntis, right, prefix, suffix),
    }
}
