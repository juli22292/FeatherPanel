/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

/** Text helpers of the Minecraft Utils: colour codes, gradients, letters and the chat font. */

export const LEGACY_COLORS: { code: string; name: string; hex: string }[] = [
    { code: '0', name: 'black', hex: '#000000' },
    { code: '1', name: 'dark_blue', hex: '#0000AA' },
    { code: '2', name: 'dark_green', hex: '#00AA00' },
    { code: '3', name: 'dark_aqua', hex: '#00AAAA' },
    { code: '4', name: 'dark_red', hex: '#AA0000' },
    { code: '5', name: 'dark_purple', hex: '#AA00AA' },
    { code: '6', name: 'gold', hex: '#FFAA00' },
    { code: '7', name: 'gray', hex: '#AAAAAA' },
    { code: '8', name: 'dark_gray', hex: '#555555' },
    { code: '9', name: 'blue', hex: '#5555FF' },
    { code: 'a', name: 'green', hex: '#55FF55' },
    { code: 'b', name: 'aqua', hex: '#55FFFF' },
    { code: 'c', name: 'red', hex: '#FF5555' },
    { code: 'd', name: 'light_purple', hex: '#FF55FF' },
    { code: 'e', name: 'yellow', hex: '#FFFF55' },
    { code: 'f', name: 'white', hex: '#FFFFFF' },
];

export type TextStyle = 'bold' | 'italic' | 'underlined' | 'strikethrough' | 'obfuscated';

export const STYLE_CODES: Record<TextStyle, string> = {
    bold: 'l',
    italic: 'o',
    underlined: 'n',
    strikethrough: 'm',
    obfuscated: 'k',
};

export interface TextPart {
    text: string;
    color: string | null;
    styles: TextStyle[];
}

const STYLE_BY_CODE = Object.fromEntries(
    Object.entries(STYLE_CODES).map(([style, code]) => [code, style as TextStyle]),
);
const CODE = /[&§](?:#([0-9a-f]{6})|x((?:[&§][0-9a-f]){6})|([0-9a-fk-or]))/gi;

/** Splits text with & or § codes, &#RRGGBB and &x&R&R&G&G&B&B into coloured parts. */
export function parseLegacy(text: string): TextPart[] {
    const parts: TextPart[] = [];
    let color: string | null = null;
    let styles: TextStyle[] = [];
    let last = 0;
    const push = (value: string) => {
        if (value) parts.push({ text: value, color, styles });
    };
    for (const match of text.matchAll(CODE)) {
        push(text.slice(last, match.index));
        last = match.index + match[0].length;
        const code = match[3]?.toLowerCase();
        if (code && STYLE_BY_CODE[code]) {
            styles = [...styles.filter((style) => style !== STYLE_BY_CODE[code]), STYLE_BY_CODE[code]];
            continue;
        }
        // A colour (or r) also ends the styles before it.
        styles = [];
        if (match[1]) color = `#${match[1].toUpperCase()}`;
        else if (match[2]) color = `#${match[2].replace(/[&§]/g, '').toUpperCase()}`;
        else color = LEGACY_COLORS.find((item) => item.code === code)?.hex ?? null;
    }
    push(text.slice(last));
    return parts;
}

/** &-codes as the game stores them. Hex colours become §x§R§R§G§G§B§B. */
export const toSectionCodes = (text: string): string =>
    text
        .replace(/[&§]#([0-9a-f]{6})/gi, (_, hex: string) => `§x${[...hex].map((digit) => `§${digit}`).join('')}`)
        .replace(/&(?=[0-9a-fk-orx])/gi, '§');

export const fromSectionCodes = (text: string): string =>
    text
        .replace(/§x((?:§[0-9a-f]){6})/gi, (_, digits: string) => `&#${digits.replaceAll('§', '')}`)
        .replace(/§(?=[0-9a-fk-or])/gi, '&');

const channels = (hex: string) => [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16));
const toHex = (values: number[]) =>
    `#${values.map((value) => Math.round(value).toString(16).padStart(2, '0')).join('')}`.toUpperCase();

/** One colour per position, evenly spread over the given colours. */
export function gradient(colors: string[], length: number): string[] {
    if (colors.length === 0) return [];
    return Array.from({ length }, (_, index) => {
        const position = length < 2 ? 0 : (index / (length - 1)) * (colors.length - 1);
        const start = Math.min(Math.floor(position), Math.max(0, colors.length - 2));
        const from = channels(colors[start]);
        const to = channels(colors[start + 1] ?? colors[start]);
        return toHex(from.map((value, i) => value + (to[i] - value) * (position - start)));
    });
}

export function rainbow(length: number): string[] {
    return Array.from({ length }, (_, index) => {
        const hue = index / Math.max(1, length);
        const channel = (shift: number) => {
            const k = (shift + hue * 6) % 6;
            return 255 * (1 - Math.max(0, Math.min(k, 4 - k, 1)));
        };
        return toHex([channel(5), channel(3), channel(1)]);
    });
}

export type ColorMode = 'none' | 'solid' | 'gradient' | 'rainbow';
export type OutputFormat = 'minimessage' | 'hex' | 'spigot';

export interface TextDesign {
    text: string;
    mode: ColorMode;
    colors: string[];
    styles: TextStyle[];
}

/** Coloured letters for the preview. */
export function designParts({ text, mode, colors, styles }: TextDesign): TextPart[] {
    if (mode === 'none') return [{ text, color: null, styles }];
    if (mode === 'solid') return [{ text, color: colors[0].toUpperCase(), styles }];
    const letters = [...text];
    const shades = mode === 'rainbow' ? rainbow(letters.length) : gradient(colors, letters.length);
    return letters.map((letter, index) => ({ text: letter, color: shades[index], styles }));
}

/** The design as text for plugins and configs. */
export function designOutput(design: TextDesign, format: OutputFormat): string {
    const { text, mode, colors, styles } = design;
    if (text === '') return '';
    if (format === 'minimessage') {
        const open = styles.map((style) => `<${style}>`).join('');
        const close = [...styles]
            .reverse()
            .map((style) => `</${style}>`)
            .join('');
        const inner = open + text.replace(/([\\<])/g, '\\$1') + close;
        if (mode === 'none') return inner;
        if (mode === 'solid') return `<${colors[0].toUpperCase()}>${inner}</${colors[0].toUpperCase()}>`;
        if (mode === 'rainbow') return `<rainbow>${inner}</rainbow>`;
        return `<gradient:${colors.map((color) => color.toUpperCase()).join(':')}>${inner}</gradient>`;
    }
    const codes = styles.map((style) => `&${STYLE_CODES[style]}`).join('');
    return designParts(design)
        .map((part) => {
            // Spaces show no colour, so they do not need the long code (unless a line runs through them).
            if (part.text === ' ' && !styles.includes('underlined') && !styles.includes('strikethrough')) return ' ';
            if (!part.color) return codes + part.text;
            const digits = part.color.slice(1);
            const color = format === 'hex' ? `&#${digits}` : `&x${[...digits].map((digit) => `&${digit}`).join('')}`;
            return color + codes + part.text;
        })
        .join('');
}

const LOWER = 'abcdefghijklmnopqrstuvwxyz';
const UPPER = LOWER.toUpperCase();
const DIGITS = '0123456789';

function letters(lower: string | number, upper: string | number, digits?: string | number): Record<string, string> {
    const map: Record<string, string> = {};
    const add = (from: string, to: string | number) => {
        const target = typeof to === 'string' ? [...to] : [...from].map((_, i) => String.fromCodePoint(to + i));
        [...from].forEach((letter, index) => (map[letter] = target[index]));
    };
    add(LOWER, lower);
    add(UPPER, upper);
    if (digits !== undefined) add(DIGITS, digits);
    return map;
}

/** Unicode alphabets the game can show, by the name of their translation. */
export const FONTS: Record<string, Record<string, string>> = {
    smallCaps: letters('ᴀʙᴄᴅᴇꜰɢʜɪᴊᴋʟᴍɴᴏᴘǫʀꜱᴛᴜᴠᴡxʏᴢ', 'ᴀʙᴄᴅᴇꜰɢʜɪᴊᴋʟᴍɴᴏᴘǫʀꜱᴛᴜᴠᴡxʏᴢ'),
    bold: letters(0x1d5ee, 0x1d5d4, 0x1d7ec),
    serif: letters(0x1d41a, 0x1d400, 0x1d7ce),
    italic: letters(0x1d622, 0x1d608),
    script: letters(0x1d4ea, 0x1d4d0),
    gothic: letters(0x1d586, 0x1d56c),
    double: letters(0x1d552, '𝔸𝔹ℂ𝔻𝔼𝔽𝔾ℍ𝕀𝕁𝕂𝕃𝕄ℕ𝕆ℙℚℝ𝕊𝕋𝕌𝕍𝕎𝕏𝕐ℤ', 0x1d7d8),
    mono: letters(0x1d68a, 0x1d670, 0x1d7f6),
    circled: letters(0x24d0, 0x24b6, '⓪①②③④⑤⑥⑦⑧⑨'),
    wide: letters(0xff41, 0xff21, 0xff10),
    superscript: letters('ᵃᵇᶜᵈᵉᶠᵍʰⁱʲᵏˡᵐⁿᵒᵖᑫʳˢᵗᵘᵛʷˣʸᶻ', 'ᴬᴮᶜᴰᴱᶠᴳᴴᴵᴶᴷᴸᴹᴺᴼᴾQᴿˢᵀᵁⱽᵂˣʸᶻ', '⁰¹²³⁴⁵⁶⁷⁸⁹'),
};

export const applyFont = (text: string, font: string): string =>
    FONTS[font] ? [...text].map((letter) => FONTS[font][letter] ?? letter).join('') : text;

export const SYMBOLS: Record<string, string> = {
    stars: '★☆✦✧✩✪✫✬✭✮✯✰⋆✶✷✸✹❂❉❋',
    arrows: '→←↑↓↔↕➜➤➥➦»«›‹▶◀▲▼⇒⇐',
    hearts: '❤♥♡❥❣☠☯☮✿❀❁✾☘☼☀☁☂☃❄',
    marks: '✔✓✘✖✕✚✛✜✠•●○◆◇■□▪▫◉◎',
    lines: '│┃┆┇┊┋─━┄┅┈┉═║╔╗╚╝█▓▒░',
    game: '⚔⛏🏹🔱🗡🛡⚒⚓⚡⚙⚑⚐♛♔♚♕♜♞☄⌛',
    chars: '©®™€£¥§¶†‡…‰№℃∞≈≠±÷×',
};

/** Width of a letter in the default font of the game, in pixels with the gap after it. */
function letterWidth(letter: string): number {
    if ("i!,.:;|'".includes(letter)) return 2;
    if ('l`'.includes(letter)) return 3;
    if ('It[] "*(){}'.includes(letter)) return letter === ' ' || 'It[]'.includes(letter) ? 4 : 5;
    if ('fk<>'.includes(letter)) return 5;
    if ('@~'.includes(letter)) return 7;
    return 6;
}

/** Usable width of one line in the server list. */
const MOTD_WIDTH = 266;

/** Adds spaces in front so that the line sits in the middle of the server list. */
export function centerLine(line: string): string {
    const trimmed = line.trim();
    const width = parseLegacy(trimmed).reduce(
        (sum, part) =>
            sum +
            [...part.text].reduce((w, letter) => w + letterWidth(letter) + (part.styles.includes('bold') ? 1 : 0), 0),
        0,
    );
    return ' '.repeat(Math.max(0, Math.floor((MOTD_WIDTH - width) / 2 / 4))) + trimmed;
}
