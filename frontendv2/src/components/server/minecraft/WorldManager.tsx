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
import { Archive, Download, Globe2, MoreHorizontal, Pencil, Plus, Star, Trash2, Upload } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import type { UtilsOverview } from '@/components/server/minecraft/MinecraftUtils';
import { Badge } from '@/components/ui/badge';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { filesApi } from '@/lib/files-api';

const NAME = /^[A-Za-z0-9_][A-Za-z0-9 _.-]*$/;

interface WorldManagerProps {
    base: string;
    uuidShort: string;
    overview: UtilsOverview;
    onChanged: () => Promise<void>;
}

type Prompt = { kind: 'create' } | { kind: 'rename' | 'delete' | 'main'; world: string };

/** The worlds in the server folder. Moving or deleting files needs a stopped server. */
export function WorldManager({ base, uuidShort, overview, onChanged }: WorldManagerProps) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const canUpdate = hasPermission('file.update');
    const canArchive = hasPermission('file.archive');
    const canUpload = hasPermission('file.create') && canArchive;
    const input = React.useRef<HTMLInputElement>(null);
    const [prompt, setPrompt] = React.useState<Prompt | null>(null);
    const [busy, setBusy] = React.useState(false);
    const [progress, setProgress] = React.useState<number | null>(null);
    const [name, setName] = React.useState('');
    const [seed, setSeed] = React.useState('');
    const [type, setType] = React.useState('minecraft:normal');

    const run = async (action: () => Promise<void>, success: string) => {
        setBusy(true);
        try {
            await action();
            toast.success(success);
            setPrompt(null);
            await onChanged();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.worldFailed'));
        } finally {
            setBusy(false);
        }
    };
    const open = (next: Prompt) => {
        setName(next.kind === 'rename' ? next.world : '');
        setSeed('');
        setPrompt(next);
    };
    const taken = overview.worlds.some((world) => world.name.toLowerCase() === name.trim().toLowerCase());
    const validName = NAME.test(name.trim()) && !taken;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!prompt || !validName) return;
        const target = name.trim();
        if (prompt.kind === 'create') {
            void run(async () => {
                await axios.post(`${base}/world`, { name: target, create: true, seed, type });
            }, t('minecraftTools.utils.worldCreated'));
        } else if (prompt.kind === 'rename') {
            void run(async () => {
                await filesApi.renameFile(uuidShort, '/', [{ from: prompt.world, to: target }]);
                if (prompt.world === overview.main_world) await axios.post(`${base}/world`, { name: target });
            }, t('minecraftTools.utils.worldRenamed'));
        }
    };

    const upload = async (file: File | undefined) => {
        if (!file) return;
        if (!/\.(zip|tar\.gz|tgz)$/i.test(file.name)) {
            toast.error(t('minecraftTools.utils.uploadInvalid'));
            return;
        }
        setProgress(0);
        try {
            await filesApi.uploadFile(uuidShort, '/', file, setProgress);
            await filesApi.decompressFile(uuidShort, '/', file.name);
            if (hasPermission('file.delete')) await filesApi.deleteFiles(uuidShort, '/', [file.name], true);
            toast.success(t('minecraftTools.utils.worldUploaded'));
            await onChanged();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.worldFailed'));
        } finally {
            setProgress(null);
        }
    };

    const download = async (world: string) => {
        try {
            window.location.assign(await filesApi.downloadDirectory(uuidShort, `/${world}`));
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.utils.worldFailed'));
        }
    };

    const backup = (world: string) => {
        const file = `${world}-${new Date().toISOString().slice(0, 16).replace(/[T:]/g, '-')}`;
        void run(
            () => filesApi.compressFiles(uuidShort, '/', [world], file),
            t('minecraftTools.utils.worldSaved', { file }),
        );
    };

    return (
        <PageCard
            title={t('minecraftTools.utils.worldsTitle', { count: String(overview.worlds.length) })}
            description={t('minecraftTools.utils.worldsHint')}
            action={
                <div className='flex flex-wrap gap-2'>
                    {canUpload && (
                        <>
                            <input
                                ref={input}
                                type='file'
                                accept='.zip,.gz,.tgz'
                                className='hidden'
                                onChange={(event) => {
                                    void upload(event.target.files?.[0]);
                                    event.target.value = '';
                                }}
                            />
                            <Button
                                size='sm'
                                variant='outline'
                                loading={progress !== null}
                                onClick={() => input.current?.click()}
                            >
                                {progress === null && <Upload className='mr-2 h-4 w-4' />}
                                {progress === null
                                    ? t('minecraftTools.utils.uploadWorld')
                                    : `${Math.round(progress)} %`}
                            </Button>
                        </>
                    )}
                    {canUpdate && overview.has_properties && (
                        <Button size='sm' onClick={() => open({ kind: 'create' })}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('minecraftTools.utils.newWorld')}
                        </Button>
                    )}
                </div>
            }
        >
            {overview.running && (
                <p className='text-muted-foreground mb-4 text-sm'>{t('minecraftTools.utils.stopFirst')}</p>
            )}
            {overview.worlds.length === 0 ? (
                <EmptyState
                    title={t('minecraftTools.utils.noWorlds')}
                    description={t('minecraftTools.utils.noWorldsHint')}
                    icon={Globe2}
                />
            ) : (
                <ul className='divide-border/50 divide-y' data-testid='worlds'>
                    {overview.worlds.map((world) => (
                        <li
                            key={world.name}
                            className='flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0'
                        >
                            <div className='flex min-w-0 items-center gap-3'>
                                <Globe2 className='text-muted-foreground h-4 w-4 shrink-0' aria-hidden />
                                <span className='truncate text-sm font-medium'>{world.name}</span>
                                {world.name === overview.main_world && (
                                    <Badge className='bg-emerald-500/10 text-emerald-600'>
                                        {t('minecraftTools.utils.mainWorld')}
                                    </Badge>
                                )}
                            </div>
                            <DropdownMenu>
                                <DropdownMenuTrigger
                                    as={Button}
                                    variant='ghost'
                                    size='icon'
                                    disabled={busy}
                                    aria-label={t('minecraftTools.players.actionsFor', { name: world.name })}
                                >
                                    <MoreHorizontal className='h-4 w-4' />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent>
                                    {canUpdate && overview.has_properties && world.name !== overview.main_world && (
                                        <DropdownMenuItem onClick={() => open({ kind: 'main', world: world.name })}>
                                            <Star className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.utils.makeMain')}
                                        </DropdownMenuItem>
                                    )}
                                    {hasPermission('file.read-content') && (
                                        <DropdownMenuItem onClick={() => void download(world.name)}>
                                            <Download className='mr-2 h-4 w-4' />
                                            {t('common.download')}
                                        </DropdownMenuItem>
                                    )}
                                    {canArchive && (
                                        <DropdownMenuItem onClick={() => backup(world.name)}>
                                            <Archive className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.utils.saveCopy')}
                                        </DropdownMenuItem>
                                    )}
                                    {canUpdate && !overview.running && (
                                        <DropdownMenuItem onClick={() => open({ kind: 'rename', world: world.name })}>
                                            <Pencil className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.utils.rename')}
                                        </DropdownMenuItem>
                                    )}
                                    {hasPermission('file.delete') && !overview.running && (
                                        <DropdownMenuItem
                                            className='text-destructive'
                                            onClick={() => open({ kind: 'delete', world: world.name })}
                                        >
                                            <Trash2 className='mr-2 h-4 w-4' />
                                            {t('common.delete')}
                                        </DropdownMenuItem>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </li>
                    ))}
                </ul>
            )}

            {(prompt?.kind === 'create' || prompt?.kind === 'rename') && (
                <Dialog open onOpenChange={(isOpen) => !isOpen && !busy && setPrompt(null)}>
                    <form onSubmit={submit}>
                        <DialogHeader>
                            <DialogTitle>
                                {prompt.kind === 'create'
                                    ? t('minecraftTools.utils.newWorld')
                                    : t('minecraftTools.utils.renameTitle', { name: prompt.world })}
                            </DialogTitle>
                            <DialogDescription>
                                {prompt.kind === 'create'
                                    ? t('minecraftTools.utils.newWorldHint')
                                    : t('minecraftTools.utils.renameHint')}
                            </DialogDescription>
                        </DialogHeader>
                        <div className='space-y-4 py-4'>
                            <Input
                                label={t('minecraftTools.utils.worldName')}
                                value={name}
                                maxLength={64}
                                required
                                error={
                                    name.trim() !== '' &&
                                    !validName &&
                                    !(prompt.kind === 'rename' && name.trim() === prompt.world)
                                        ? taken
                                            ? t('minecraftTools.utils.worldTaken')
                                            : t('minecraftTools.utils.worldNameInvalid')
                                        : undefined
                                }
                                onChange={(event) => setName(event.target.value)}
                            />
                            {prompt.kind === 'create' && (
                                <>
                                    <Input
                                        label={t('minecraftTools.utils.seed')}
                                        value={seed}
                                        maxLength={100}
                                        onChange={(event) => setSeed(event.target.value)}
                                    />
                                    <Select
                                        label={t('minecraftTools.utils.worldType')}
                                        value={type}
                                        onChange={(event) => setType(event.target.value)}
                                    >
                                        <option value='minecraft:normal'>{t('minecraftTools.utils.typeNormal')}</option>
                                        <option value='minecraft:flat'>{t('minecraftTools.utils.typeFlat')}</option>
                                        <option value='minecraft:large_biomes'>
                                            {t('minecraftTools.utils.typeLarge')}
                                        </option>
                                        <option value='minecraft:amplified'>
                                            {t('minecraftTools.utils.typeAmplified')}
                                        </option>
                                    </Select>
                                </>
                            )}
                        </div>
                        <DialogFooter>
                            <Button type='button' variant='outline' onClick={() => setPrompt(null)} disabled={busy}>
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' loading={busy} disabled={!validName}>
                                {prompt.kind === 'create' ? t('common.create') : t('minecraftTools.utils.rename')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Dialog>
            )}
            <ConfirmDialog
                open={prompt?.kind === 'delete' || prompt?.kind === 'main'}
                onOpenChange={(isOpen) => !isOpen && setPrompt(null)}
                title={
                    prompt?.kind === 'main'
                        ? t('minecraftTools.utils.mainTitle', { name: prompt.world })
                        : t('minecraftTools.utils.deleteTitle', {
                              name: prompt?.kind === 'delete' ? prompt.world : '',
                          })
                }
                description={
                    prompt?.kind === 'main' ? t('minecraftTools.utils.mainHint') : t('minecraftTools.utils.deleteHint')
                }
                destructive={prompt?.kind === 'delete'}
                confirmLabel={prompt?.kind === 'main' ? t('minecraftTools.utils.makeMain') : t('common.delete')}
                cancelLabel={t('common.cancel')}
                loading={busy}
                onConfirm={() => {
                    if (prompt?.kind === 'main') {
                        return run(async () => {
                            await axios.post(`${base}/world`, { name: prompt.world });
                        }, t('minecraftTools.utils.savedRestart'));
                    }
                    if (prompt?.kind === 'delete') {
                        return run(
                            () => filesApi.deleteFiles(uuidShort, '/', [prompt.world]),
                            t('minecraftTools.utils.worldDeleted'),
                        );
                    }
                }}
            />
        </PageCard>
    );
}
