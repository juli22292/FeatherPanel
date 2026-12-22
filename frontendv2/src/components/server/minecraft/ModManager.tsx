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

'use client';

import * as React from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { ArrowUpCircle, ExternalLink, Puzzle, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { ContentBrowser, ProjectIcon } from '@/components/server/minecraft/ContentBrowser';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { MOD_LOADERS, pluginSourceName, softwareName } from '@/lib/minecraftTools';

interface Options {
    sources: string[];
    minecraft_versions: string[];
    loader: string | null;
    software: string | null;
    minecraft: string | null;
}

interface Mod {
    file: string;
    enabled: boolean;
    size: number;
    name: string | null;
    source: string | null;
    project_id: string | null;
    version_name: string | null;
    icon_url: string | null;
    url: string | null;
    status: 'known' | 'closed' | 'unknown';
    update: { version_id: string; version_name: string } | null;
}

export function ModManager({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-mods`;
    const [tab, setTab] = React.useState('installed');
    const [options, setOptions] = React.useState<Options | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [dependencies, setDependencies] = React.useState(true);

    const load = React.useCallback(async () => {
        setError(null);
        try {
            const { data } = await axios.get(`${base}/options`);
            setOptions(data.data);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.content.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);

    const install = async (source: string, projectId: string, versionId: string) => {
        try {
            const { data } = await axios.post(`${base}/install`, {
                source,
                project_id: projectId,
                version_id: versionId,
                dependencies,
            });
            const files = data.data.files as string[];
            toast.success(
                files.length > 1
                    ? t('minecraftTools.mods.installedMany', { file: files[0], count: String(files.length - 1) })
                    : t('minecraftTools.mods.installedToast', { file: files[0] }),
            );
            return true;
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.mods.installFailed'));
            return false;
        }
    };

    // Plugin servers and plain ones ignore the mods folder.
    const wrongSoftware = options?.software && !MOD_LOADERS.includes(options.software);

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.mods.title')}
                description={t('minecraftTools.mods.description')}
            />
            {wrongSoftware && options.software && (
                <p role='note' className='rounded-lg border border-amber-500/25 bg-amber-500/10 p-4 text-sm'>
                    {t('minecraftTools.mods.wrongSoftware', { software: softwareName(options.software) })}
                </p>
            )}
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    <TabsTrigger value='installed'>{t('minecraftTools.content.installed')}</TabsTrigger>
                    <TabsTrigger value='browse'>{t('minecraftTools.content.browse')}</TabsTrigger>
                </TabsList>
                <TabsContent value='installed' className='mt-4'>
                    <InstalledMods
                        base={base}
                        uuidShort={uuidShort}
                        onUpdate={(mod) =>
                            install(mod.source ?? '', mod.project_id ?? '', mod.update?.version_id ?? '')
                        }
                    />
                </TabsContent>
                <TabsContent value='browse' className='mt-4'>
                    {error ? (
                        <ErrorState message={error} onRetry={() => void load()} />
                    ) : !options ? (
                        <PageLoading />
                    ) : (
                        <ContentBrowser
                            base={base}
                            icon={Puzzle}
                            sources={options.sources}
                            minecraftVersions={options.minecraft_versions}
                            defaultVersion={options.minecraft ?? ''}
                            defaultLoader={options.loader ?? ''}
                            canInstall={hasPermission('file.create')}
                            installHint={t('minecraftTools.mods.installHint')}
                            installLabel={t('minecraftTools.content.install')}
                            installOptions={
                                <label className='flex items-center gap-2 text-sm'>
                                    <Checkbox
                                        aria-label={t('minecraftTools.mods.dependencies')}
                                        checked={dependencies}
                                        onCheckedChange={setDependencies}
                                    />
                                    {t('minecraftTools.mods.dependencies')}
                                </label>
                            }
                            onInstall={(source, project, version) => install(source, project.id, version.id)}
                        />
                    )}
                </TabsContent>
            </Tabs>
        </div>
    );
}

interface InstalledModsProps {
    base: string;
    uuidShort: string;
    onUpdate: (mod: Mod) => Promise<boolean>;
}

function InstalledMods({ base, uuidShort, onUpdate }: InstalledModsProps) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const canDelete = hasPermission('file.delete');
    const canUpdate = canDelete && hasPermission('file.create');
    const canToggle = hasPermission('file.update');

    const [mods, setMods] = React.useState<Mod[] | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [busy, setBusy] = React.useState<string | null>(null);
    const [confirm, setConfirm] = React.useState<Mod | null>(null);

    const load = React.useCallback(async () => {
        setError(null);
        try {
            const { data } = await axios.get(`${base}/installed`);
            setMods(data.data.mods);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.content.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);

    const toggle = async (mod: Mod, enabled: boolean) => {
        setBusy(mod.file);
        try {
            const { data } = await axios.post(`${base}/toggle`, { file: mod.file, enabled });
            const file = data.data.file as string;
            setMods(
                (list) => list?.map((item) => (item.file === mod.file ? { ...item, file, enabled } : item)) ?? null,
            );
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.mods.toggleFailed'));
        } finally {
            setBusy(null);
        }
    };

    const update = async (mod: Mod) => {
        setBusy(mod.file);
        if (await onUpdate(mod)) await load();
        setBusy(null);
    };

    const remove = async (mod: Mod) => {
        setBusy(mod.file);
        try {
            await axios.post(`${base}/delete`, { file: mod.file });
            toast.success(t('minecraftTools.mods.deleted', { file: mod.file }));
            setMods((list) => list?.filter((item) => item.file !== mod.file) ?? null);
            setConfirm(null);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.mods.deleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    if (error) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!mods) return <PageLoading />;
    if (mods.length === 0) {
        return (
            <EmptyState
                title={t('minecraftTools.mods.nothingInstalled')}
                description={t('minecraftTools.mods.nothingInstalledHint')}
                icon={Puzzle}
            />
        );
    }

    return (
        <>
            <PageCard
                title={t('minecraftTools.mods.installedCount', { count: String(mods.length) })}
                description={t('minecraftTools.mods.installedHint')}
                icon={Puzzle}
            >
                <ul className='divide-border/50 divide-y' data-testid='installed-mods'>
                    {mods.map((mod) => (
                        <li
                            key={mod.file}
                            className='flex flex-col gap-3 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center'
                        >
                            <div className='flex min-w-0 flex-1 items-center gap-3'>
                                <ProjectIcon src={mod.icon_url} icon={Puzzle} />
                                <div className='min-w-0'>
                                    <div className='flex min-w-0 items-center gap-2'>
                                        <p className='truncate text-sm font-medium'>{mod.name ?? mod.file}</p>
                                        {mod.source ? (
                                            <Badge variant='outline'>{pluginSourceName(mod.source)}</Badge>
                                        ) : mod.status === 'closed' ? (
                                            <Badge variant='outline' title={t('minecraftTools.mods.closedSourceHint')}>
                                                {t('minecraftTools.plugins.closedSource')}
                                            </Badge>
                                        ) : null}
                                        {!mod.enabled && (
                                            <Badge variant='secondary'>{t('minecraftTools.mods.disabled')}</Badge>
                                        )}
                                    </div>
                                    <p className='text-muted-foreground truncate text-xs'>
                                        {[mod.name ? mod.file : null, mod.version_name, formatBytes(mod.size)]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                            </div>
                            <div className='flex shrink-0 flex-wrap items-center gap-2'>
                                {mod.url && (
                                    <Button asChild size='sm' variant='ghost'>
                                        <a href={mod.url} target='_blank' rel='noopener noreferrer'>
                                            <ExternalLink className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.content.openSite')}
                                        </a>
                                    </Button>
                                )}
                                {mod.update && canUpdate && (
                                    <Button
                                        size='sm'
                                        disabled={busy !== null}
                                        loading={busy === mod.file && confirm === null}
                                        onClick={() => void update(mod)}
                                    >
                                        <ArrowUpCircle className='mr-2 h-4 w-4 shrink-0' />
                                        <span className='max-w-48 truncate'>
                                            {t('minecraftTools.content.updateTo', { version: mod.update.version_name })}
                                        </span>
                                    </Button>
                                )}
                                {canDelete && (
                                    <Button
                                        size='sm'
                                        variant='destructive'
                                        disabled={busy !== null}
                                        aria-label={t('minecraftTools.mods.deleteTitle', { file: mod.file })}
                                        onClick={() => setConfirm(mod)}
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
                                )}
                                <Switch
                                    aria-label={t('minecraftTools.mods.toggle', { name: mod.name ?? mod.file })}
                                    checked={mod.enabled}
                                    disabled={!canToggle || busy !== null}
                                    onCheckedChange={(enabled) => void toggle(mod, enabled)}
                                />
                            </div>
                        </li>
                    ))}
                </ul>
            </PageCard>
            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={t('minecraftTools.mods.deleteTitle', { file: confirm?.file ?? '' })}
                description={t('minecraftTools.mods.deleteHint')}
                confirmLabel={t('common.delete')}
                cancelLabel={t('common.cancel')}
                loading={busy !== null}
                onConfirm={() => (confirm ? remove(confirm) : undefined)}
            />
        </>
    );
}
