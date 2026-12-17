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

export function mailPlainText(html: string) {
    const template = document.createElement('template');
    template.innerHTML = html;
    template.content.querySelectorAll('head, title, script, style, template').forEach((node) => node.remove());
    const nodes = document.createTreeWalker(template.content, NodeFilter.SHOW_TEXT);
    for (let text = nodes.nextNode(); text; text = nodes.nextNode()) {
        text.nodeValue = text.nodeValue?.replace(/\s/g, ' ') ?? '';
    }
    for (const link of template.content.querySelectorAll('a[href]')) {
        const label = link.textContent?.trim();
        const url = link.getAttribute('href')?.trim();
        if (url && url !== label) link.append(label ? ' (' + url + ')' : url);
    }
    for (const cell of template.content.querySelectorAll('td, th')) cell.append(' ');
    for (const line of template.content.querySelectorAll('tr, li')) line.after('\n');
    for (const block of template.content.querySelectorAll('p, div, h1, h2, h3, h4, h5, h6')) {
        block.before('\n\n');
        block.after('\n\n');
    }
    for (const br of template.content.querySelectorAll('br')) br.replaceWith('\n');
    return (template.content.textContent || '')
        .split('\n')
        .map((line) => line.replace(/\s+/g, ' ').trim())
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}
