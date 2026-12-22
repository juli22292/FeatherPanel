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
import axios from 'axios';
import { AlignCenter, ImageUp, Server, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { MinecraftText } from '@/components/server/minecraft/MinecraftText';
import type { UtilsOverview } from '@/components/server/minecraft/MinecraftUtils';
import { FallbackImg } from '@/components/ui/fallback-img';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { filesApi } from '@/lib/files-api';
import {
    centerLine,
    fromSectionCodes,
    LEGACY_COLORS,
    parseLegacy,
    STYLE_CODES,
    toSectionCodes,
    type TextStyle,
} from '@/lib/minecraftText';

const ICON = 'server-icon.png';
const ICON_SIZE = 64;

interface MotdEditorProps {
    base: string;
    uuidShort: string;
    overview: UtilsOverview;
    onSaved: () => Promise<void>;
}

/** Message and icon in the server list of the game, with a preview. */
export function MotdEditor({ base, uuidShort, overview, onSaved }: MotdEditorProps) {
    const { t } = useTranslation();
    const { hasPermission, server } = useServerPermissions(uuidShort);
    const canSave = hasPermission('file.update') && overview.has_properties;
    const canUpload = hasPermission('file.create');
    const [lines, setLines] = React.useState(() => {
        const [first = '', second = ''] = fromSectionCodes(overview.motd ?? 'A Minecraft Server').split('\n');
        return [first, second];
    });
    const [active, setActive] = React.useState(0);
    const [saving, setSaving] = React.useState(false);
    const [icon, setIcon] = React.useState<string | null>(null);
    const [iconBusy, setIconBusy] = React.useState(false);
    const fields = [React.useRef<HTMLInputElement>(null), React.useRef<HTMLInputElement>(null)];
    const file = React.useRef<HTMLInputElement>(null);

    React.useEffect(() => {
        if (!overview.has_icon) return;
        let current = true;
        filesApi
            .getDownloadUrl(uuidShort, `/${ICON}`)
            .then((url) => current && setIcon(url))
            // Without the picture the preview shows a placeholder.
            .catch(() => undefined);
        return () => {
            current = false;
        };
    }, [overview.has_icon, uuidShort]);

    const setLine = (index: number, value: string) =>
        setLines((list) => list.map((line, i) => (i === index ? value : line)));
    const insert = (code: string) => {
        const field = fields[active].current;
        const position = field?.selectionStart ?? lines[active].length;
        setLine(active, lines[active].slice(0, position) + code + lines[active].slice(position));
        field?.focus();
    };

    const save = async (event: React.FormEvent) => {
        event.preventDefault();
        setSaving(true);
        try {
            const { data } = await axios.post(`${base}/motd`, {
                motd: toSectionCodes(lines[1] ? lines.join('\n') : lines[0]),
            });
            toast.success(data.data.running ? t('minecraftTools.utils.savedRestart') : t('minecraftTools.utils.saved'));
            await onSaved();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const uploadIcon = async (picture: File | undefined) => {
        if (!picture) return;
        setIconBusy(true);
        try {
            const png = await toIcon(picture);
            await filesApi.uploadFile(uuidShort, '/', png);
            setIcon(URL.createObjectURL(png));
            toast.success(t('minecraftTools.utils.iconSaved'));
            await onSaved();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.iconFailed'));
        } finally {
            setIconBusy(false);
        }
    };

    const removeIcon = async () => {
        setIconBusy(true);
        try {
            await filesApi.deleteFiles(uuidShort, '/', [ICON]);
            setIcon(null);
            await onSaved();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.iconFailed'));
        } finally {
            setIconBusy(false);
        }
    };

    return (
        <div className='space-y-4'>
            <PageCard title={t('minecraftTools.utils.preview')} description={t('minecraftTools.utils.previewHint')}>
                <div className='flex max-w-2xl gap-3 rounded-md bg-neutral-900 p-3' data-testid='motd-preview'>
                    <div className='flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded bg-neutral-800'>
                        <FallbackImg
                            src={icon}
                            className='h-16 w-16 [image-rendering:pixelated]'
                            fallback={<Server className='h-7 w-7 text-neutral-500' />}
                        />
                    </div>
                    <div className='min-w-0 flex-1 overflow-hidden'>
                        <div className='flex justify-between gap-3 font-mono text-sm text-white'>
                            <span className='truncate'>{server?.name}</span>
                            <span className='shrink-0 text-neutral-400'>0/{overview.max_players}</span>
                        </div>
                        {lines.map((line, index) => (
                            <div key={index} className='h-5 truncate text-sm leading-5'>
                                <MinecraftText parts={parseLegacy(line)} className='whitespace-pre text-[#AAAAAA]' />
                            </div>
                        ))}
                    </div>
                </div>
            </PageCard>
            <form onSubmit={(event) => void save(event)} data-fp-save-shortcut>
                <PageCard title={t('minecraftTools.utils.motd')} description={t('minecraftTools.utils.motdHint')}>
                    <div className='space-y-4'>
                        {lines.map((line, index) => (
                            <div key={index} className='flex items-end gap-2'>
                                <Input
                                    ref={fields[index]}
                                    label={t('minecraftTools.utils.line', { number: String(index + 1) })}
                                    value={line}
                                    maxLength={450}
                                    disabled={!canSave}
                                    onFocus={() => setActive(index)}
                                    onChange={(event) => setLine(index, event.target.value)}
                                />
                                <Button
                                    type='button'
                                    variant='outline'
                                    size='icon'
                                    className='shrink-0'
                                    disabled={!canSave || !line.trim()}
                                    aria-label={t('minecraftTools.utils.center', { number: String(index + 1) })}
                                    title={t('minecraftTools.utils.center', { number: String(index + 1) })}
                                    onClick={() => setLine(index, centerLine(line))}
                                >
                                    <AlignCenter className='h-4 w-4' />
                                </Button>
                            </div>
                        ))}
                        {canSave && (
                            <div className='flex flex-wrap gap-1.5'>
                                {LEGACY_COLORS.map((color) => (
                                    <button
                                        key={color.code}
                                        type='button'
                                        title={`&${color.code}`}
                                        aria-label={t('minecraftTools.utils.insertSymbol', {
                                            symbol: `&${color.code}`,
                                        })}
                                        onClick={() => insert(`&${color.code}`)}
                                        className='border-border focus-visible:ring-primary/40 h-7 w-7 rounded-md border focus-visible:ring-2 focus-visible:outline-none'
                                        style={{ backgroundColor: color.hex }}
                                    />
                                ))}
                                {(Object.keys(STYLE_CODES) as TextStyle[]).map((style) => (
                                    <Button
                                        key={style}
                                        type='button'
                                        size='sm'
                                        variant='outline'
                                        className='h-7 px-2 font-mono text-xs'
                                        onClick={() => insert(`&${STYLE_CODES[style]}`)}
                                    >
                                        &{STYLE_CODES[style]}
                                    </Button>
                                ))}
                            </div>
                        )}
                        {lines.some((line) => /&#[0-9a-f]{6}/i.test(line)) && (
                            <p className='text-muted-foreground text-sm'>{t('minecraftTools.utils.hexHint')}</p>
                        )}
                        {!overview.has_properties && (
                            <p className='text-muted-foreground text-sm'>{t('minecraftTools.utils.noProperties')}</p>
                        )}
                        {canSave && (
                            <Button type='submit' loading={saving}>
                                {t('common.saveChanges')}
                            </Button>
                        )}
                    </div>
                </PageCard>
            </form>
            {canUpload && (
                <PageCard title={t('minecraftTools.utils.icon')} description={t('minecraftTools.utils.iconHint')}>
                    <div className='flex flex-wrap gap-2'>
                        <input
                            ref={file}
                            type='file'
                            accept='image/*'
                            className='hidden'
                            data-testid='icon-upload'
                            onChange={(event) => {
                                void uploadIcon(event.target.files?.[0]);
                                event.target.value = '';
                            }}
                        />
                        <Button variant='outline' loading={iconBusy} onClick={() => file.current?.click()}>
                            {!iconBusy && <ImageUp className='mr-2 h-4 w-4' />}
                            {t('minecraftTools.utils.chooseImage')}
                        </Button>
                        {overview.has_icon && hasPermission('file.delete') && (
                            <Button variant='destructive' disabled={iconBusy} onClick={() => void removeIcon()}>
                                <Trash2 className='mr-2 h-4 w-4' />
                                {t('minecraftTools.utils.removeIcon')}
                            </Button>
                        )}
                    </div>
                </PageCard>
            )}
        </div>
    );
}

/** The game only takes a PNG of 64 × 64 pixels: cut the middle of the picture and scale it. */
async function toIcon(picture: File): Promise<File> {
    const image = await createImageBitmap(picture);
    const side = Math.min(image.width, image.height);
    const canvas = document.createElement('canvas');
    canvas.width = ICON_SIZE;
    canvas.height = ICON_SIZE;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('No canvas');
    context.imageSmoothingQuality = 'high';
    context.drawImage(
        image,
        (image.width - side) / 2,
        (image.height - side) / 2,
        side,
        side,
        0,
        0,
        ICON_SIZE,
        ICON_SIZE,
    );
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'));
    if (!blob) throw new Error('No image');
    return new File([blob], ICON, { type: 'image/png' });
}
