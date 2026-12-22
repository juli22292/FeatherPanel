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

import type { CSSProperties } from 'react';
import type { TextPart } from '@/lib/minecraftText';
import { cn } from '@/lib/utils';

/** Text the way the game draws it: coloured parts on a dark background. */
export function MinecraftText({ parts, className }: { parts: TextPart[]; className?: string }) {
    return (
        <span className={cn('font-mono break-words whitespace-pre-wrap text-white', className)}>
            {parts.map((part, index) => {
                const lines = [
                    part.styles.includes('underlined') && 'underline',
                    part.styles.includes('strikethrough') && 'line-through',
                ].filter(Boolean);
                const style: CSSProperties = {
                    color: part.color ?? undefined,
                    fontWeight: part.styles.includes('bold') ? 700 : undefined,
                    fontStyle: part.styles.includes('italic') ? 'italic' : undefined,
                    textDecoration: lines.length > 0 ? lines.join(' ') : undefined,
                    filter: part.styles.includes('obfuscated') ? 'blur(2px)' : undefined,
                };
                return (
                    <span key={index} style={style}>
                        {part.text}
                    </span>
                );
            })}
        </span>
    );
}
