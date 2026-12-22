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

import * as React from 'react';
import { Copy, Plus, X } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { MinecraftText } from '@/components/server/minecraft/MinecraftText';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import {
    applyFont,
    designOutput,
    designParts,
    FONTS,
    LEGACY_COLORS,
    STYLE_CODES,
    SYMBOLS,
    type ColorMode,
    type OutputFormat,
    type TextStyle,
} from '@/lib/minecraftText';
import { copyToClipboard } from '@/lib/utils';

const MAX_COLORS = 6;

export function useCopy() {
    const { t } = useTranslation();
    return (text: string) => void copyToClipboard(text, t);
}

/** One place for letters, colours, gradients and symbols, with the result for chat, plugins and configs. */
export function TextStudio() {
    const { t } = useTranslation();
    const copy = useCopy();
    const input = React.useRef<HTMLInputElement>(null);
    const [text, setText] = React.useState('Minecraft');
    const [font, setFont] = React.useState('');
    const [mode, setMode] = React.useState<ColorMode>('gradient');
    const [colors, setColors] = React.useState(['#55FFFF', '#5555FF']);
    const [styles, setStyles] = React.useState<TextStyle[]>([]);

    const design = { text: applyFont(text, font), mode, colors, styles };
    const styleNames: Record<TextStyle, string> = {
        bold: t('minecraftTools.utils.bold'),
        italic: t('minecraftTools.utils.italic'),
        underlined: t('minecraftTools.utils.underlined'),
        strikethrough: t('minecraftTools.utils.strikethrough'),
        obfuscated: t('minecraftTools.utils.obfuscated'),
    };
    const outputs: [OutputFormat, string][] = [
        ['minimessage', 'MiniMessage'],
        ['hex', '&#RRGGBB'],
        ['spigot', '&x&R&R&G&G&B&B'],
    ];

    const insert = (symbol: string) => {
        const position = input.current?.selectionStart ?? text.length;
        setText(text.slice(0, position) + symbol + text.slice(input.current?.selectionEnd ?? position));
    };

    return (
        <div className='space-y-4'>
            <PageCard title={t('minecraftTools.utils.textTitle')} description={t('minecraftTools.utils.textHint')}>
                <div className='space-y-5'>
                    <div className='rounded-md bg-neutral-900 px-4 py-6 text-center text-xl' data-testid='text-preview'>
                        <MinecraftText parts={designParts(design)} />
                    </div>
                    <div className='grid gap-3 sm:grid-cols-3'>
                        <Input
                            ref={input}
                            label={t('minecraftTools.utils.yourText')}
                            value={text}
                            maxLength={200}
                            onChange={(event) => setText(event.target.value)}
                        />
                        <Select
                            label={t('minecraftTools.utils.font')}
                            value={font}
                            onChange={(event) => setFont(event.target.value)}
                        >
                            <option value=''>{t('minecraftTools.utils.fontNormal')}</option>
                            {Object.keys(FONTS).map((item) => (
                                <option key={item} value={item}>
                                    {applyFont('Minecraft', item)}
                                </option>
                            ))}
                        </Select>
                        <Select
                            label={t('minecraftTools.utils.color')}
                            value={mode}
                            onChange={(event) => setMode(event.target.value as ColorMode)}
                        >
                            <option value='gradient'>{t('minecraftTools.utils.gradient')}</option>
                            <option value='rainbow'>{t('minecraftTools.utils.rainbow')}</option>
                            <option value='solid'>{t('minecraftTools.utils.solid')}</option>
                            <option value='none'>{t('minecraftTools.utils.noColor')}</option>
                        </Select>
                    </div>
                    {(mode === 'gradient' || mode === 'solid') && (
                        <div className='flex flex-wrap items-center gap-2'>
                            {(mode === 'solid' ? colors.slice(0, 1) : colors).map((color, index) => (
                                <div key={index} className='flex h-9 items-center gap-2 rounded-md border pr-2 pl-1'>
                                    <input
                                        type='color'
                                        value={color}
                                        aria-label={t('minecraftTools.utils.colorNumber', {
                                            number: String(index + 1),
                                        })}
                                        className='h-7 w-8 cursor-pointer rounded border-0 bg-transparent p-0'
                                        onChange={(event) =>
                                            setColors((list) =>
                                                list.map((item, i) => (i === index ? event.target.value : item)),
                                            )
                                        }
                                    />
                                    <span className='font-mono text-xs uppercase'>{color}</span>
                                    {mode === 'gradient' && colors.length > 2 && (
                                        <button
                                            type='button'
                                            aria-label={t('minecraftTools.utils.removeColor', {
                                                number: String(index + 1),
                                            })}
                                            className='text-muted-foreground hover:text-foreground'
                                            onClick={() => setColors((list) => list.filter((_, i) => i !== index))}
                                        >
                                            <X className='h-3.5 w-3.5' />
                                        </button>
                                    )}
                                </div>
                            ))}
                            {mode === 'gradient' && colors.length < MAX_COLORS && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => setColors((list) => [...list, '#FFFFFF'])}
                                >
                                    <Plus className='mr-1 h-4 w-4' />
                                    {t('minecraftTools.utils.addColor')}
                                </Button>
                            )}
                        </div>
                    )}
                    <div className='flex flex-wrap gap-2' role='group' aria-label={t('minecraftTools.utils.style')}>
                        {(Object.keys(STYLE_CODES) as TextStyle[]).map((style) => (
                            <Button
                                key={style}
                                size='sm'
                                variant={styles.includes(style) ? 'selected' : 'outline'}
                                aria-pressed={styles.includes(style)}
                                onClick={() =>
                                    setStyles((list) =>
                                        list.includes(style) ? list.filter((item) => item !== style) : [...list, style],
                                    )
                                }
                            >
                                {styleNames[style]}
                            </Button>
                        ))}
                    </div>
                    <ul className='space-y-2'>
                        {outputs.map(([format, label]) => (
                            <CopyLine key={format} label={label} value={designOutput(design, format)} onCopy={copy} />
                        ))}
                        <CopyLine label={t('minecraftTools.utils.plain')} value={design.text} onCopy={copy} />
                    </ul>
                </div>
            </PageCard>

            <div className='grid gap-4 lg:grid-cols-2'>
                <PageCard title={t('minecraftTools.utils.symbols')} description={t('minecraftTools.utils.symbolsHint')}>
                    <div className='space-y-3'>
                        {Object.entries(SYMBOLS).map(([group, symbols]) => (
                            <div key={group} className='flex flex-wrap gap-1'>
                                {[...symbols].map((symbol) => (
                                    <button
                                        key={symbol}
                                        type='button'
                                        aria-label={t('minecraftTools.utils.insertSymbol', { symbol })}
                                        onClick={() => insert(symbol)}
                                        className='hover:bg-foreground/[0.06] focus-visible:ring-primary/30 h-8 w-8 rounded-md text-lg leading-none focus-visible:ring-2 focus-visible:outline-none'
                                    >
                                        {symbol}
                                    </button>
                                ))}
                            </div>
                        ))}
                    </div>
                </PageCard>
                <PageCard title={t('minecraftTools.utils.codes')} description={t('minecraftTools.utils.codesHint')}>
                    <div className='grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-2 xl:grid-cols-4'>
                        {LEGACY_COLORS.map((color) => (
                            <button
                                key={color.code}
                                type='button'
                                title={`<${color.name}> ${color.hex}`}
                                onClick={() => copy(`&${color.code}`)}
                                className='hover:border-foreground/25 focus-visible:ring-primary/30 flex items-center gap-2 rounded-md border px-2 py-1.5 text-left focus-visible:ring-2 focus-visible:outline-none'
                            >
                                <span
                                    aria-hidden
                                    className='border-border h-4 w-4 shrink-0 rounded border'
                                    style={{ backgroundColor: color.hex }}
                                />
                                <span className='min-w-0'>
                                    <span className='block font-mono text-xs font-semibold'>&{color.code}</span>
                                    <span className='text-muted-foreground block truncate text-[11px]'>
                                        {color.name}
                                    </span>
                                </span>
                            </button>
                        ))}
                        {(Object.keys(STYLE_CODES) as TextStyle[]).map((style) => (
                            <button
                                key={style}
                                type='button'
                                onClick={() => copy(`&${STYLE_CODES[style]}`)}
                                className='hover:border-foreground/25 focus-visible:ring-primary/30 rounded-md border px-2 py-1.5 text-left focus-visible:ring-2 focus-visible:outline-none'
                            >
                                <span className='block font-mono text-xs font-semibold'>&{STYLE_CODES[style]}</span>
                                <span className='text-muted-foreground block truncate text-[11px]'>
                                    {styleNames[style]}
                                </span>
                            </button>
                        ))}
                    </div>
                </PageCard>
            </div>
        </div>
    );
}

function CopyLine({ label, value, onCopy }: { label: string; value: string; onCopy: (text: string) => void }) {
    const { t } = useTranslation();

    return (
        <li className='bg-foreground/[0.03] flex items-center gap-3 rounded-md border px-3 py-2'>
            <div className='min-w-0 flex-1'>
                <p className='text-muted-foreground text-xs'>{label}</p>
                <p className='truncate font-mono text-xs'>{value}</p>
            </div>
            <Button
                size='sm'
                variant='ghost'
                disabled={!value}
                aria-label={t('minecraftTools.utils.copyFormat', { format: label })}
                onClick={() => onCopy(value)}
            >
                <Copy className='h-4 w-4' />
            </Button>
        </li>
    );
}
