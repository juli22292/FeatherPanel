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
import { AlertTriangle, ArrowUpCircle, Boxes, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { ContentBrowser } from '@/components/server/minecraft/ContentBrowser';
import { InstallProgress, InstallStatus, useInstallPolling } from '@/components/server/minecraft/InstallProgress';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Checkbox } from '@/components/ui/checkbox';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';
import { pluginSourceName, softwareName } from '@/lib/minecraftTools';

interface Install {
    id: number;
    source: string;
    project_id: string;
    version_id: string;
    name: string;
    version_name: string;
    minecraft: string | null;
    loader: string | null;
    status: string;
    error: string | null;
    files: number;
    skipped: { name: string; url: string | null }[];
    created_at: string;
}

interface Overview {
    sources: string[];
    minecraft_versions: string[];
    job: Install | null;
    installed: (Install & { update: { id: string; name: string } | null }) | null;
    history: Install[];
}

export function ModpackManager({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission, refreshServer } = useServerPermissions(uuidShort);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-modpacks`;
    const canInstall =
        hasPermission('file.create') && hasPermission('file.delete') && hasPermission('settings.reinstall');

    const [tab, setTab] = React.useState('browse');
    const [data, setData] = React.useState<Overview | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [deleteFiles, setDeleteFiles] = React.useState(false);
    const [confirmUpdate, setConfirmUpdate] = React.useState(false);
    const [updating, setUpdating] = React.useState(false);

    const load = React.useCallback(async () => {
        try {
            const { data: response } = await axios.get(base);
            setData(response.data);
            setError(null);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.content.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);
    useInstallPolling(Boolean(data?.job), load);

    const install = async (source: string, projectId: string, versionId: string, clean: boolean) => {
        try {
            const { data: response } = await axios.post(`${base}/install`, {
                source,
                project_id: projectId,
                version_id: versionId,
                delete_files: clean,
            });
            toast.success(t('minecraftTools.modpacks.started'));
            const java = response.data.java;
            if (!java.ready) toast.warning(t('minecraftTools.install.javaHint', { java: String(java.java) }));
            setDeleteFiles(false);
            setTab('installed');
            await Promise.all([load(), refreshServer()]);
            return true;
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.modpacks.installFailed'));
            return false;
        }
    };

    if (error && !data) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!data) return <PageLoading />;
    const { installed, job } = data;

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.modpacks.title')}
                description={t('minecraftTools.modpacks.description')}
            />
            {job && <InstallProgress uuidShort={uuidShort} name={job.name} />}
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    <TabsTrigger value='browse'>{t('minecraftTools.content.browse')}</TabsTrigger>
                    <TabsTrigger value='installed'>{t('minecraftTools.content.installed')}</TabsTrigger>
                </TabsList>
                <TabsContent value='browse' className='mt-4'>
                    <ContentBrowser
                        base={base}
                        icon={Boxes}
                        sources={data.sources}
                        minecraftVersions={data.minecraft_versions}
                        canInstall={canInstall && !job}
                        installHint={t('minecraftTools.modpacks.installHint')}
                        installLabel={t('minecraftTools.modpacks.installNow')}
                        installOptions={
                            <div className='space-y-3'>
                                <label className='flex items-start gap-2 text-sm'>
                                    <Checkbox
                                        aria-label={t('minecraftTools.modpacks.deleteFiles')}
                                        checked={deleteFiles}
                                        onCheckedChange={setDeleteFiles}
                                    />
                                    <span>{t('minecraftTools.modpacks.deleteFiles')}</span>
                                </label>
                                <InstallWarning
                                    text={t(
                                        deleteFiles
                                            ? 'minecraftTools.modpacks.warningAll'
                                            : 'minecraftTools.modpacks.warningMods',
                                    )}
                                />
                            </div>
                        }
                        onInstall={(source, project, version) => install(source, project.id, version.id, deleteFiles)}
                    />
                </TabsContent>
                <TabsContent value='installed' className='mt-4 space-y-4'>
                    {installed ? (
                        <InstalledModpack
                            base={base}
                            install={installed}
                            canDelete={hasPermission('file.delete') && !job}
                            onUpdate={canInstall && !job && installed.update ? () => setConfirmUpdate(true) : undefined}
                            onRemoved={load}
                        />
                    ) : (
                        !job && (
                            <EmptyState
                                title={t('minecraftTools.modpacks.nothingInstalled')}
                                description={t('minecraftTools.modpacks.nothingInstalledHint')}
                                icon={Boxes}
                            />
                        )
                    )}
                    {data.history.length > 0 && <History items={data.history} />}
                </TabsContent>
            </Tabs>
            <ConfirmDialog
                open={confirmUpdate}
                onOpenChange={setConfirmUpdate}
                title={t('minecraftTools.content.updateTo', { version: installed?.update?.name ?? '' })}
                description={t('minecraftTools.modpacks.warningMods')}
                destructive={false}
                confirmLabel={t('minecraftTools.modpacks.installNow')}
                cancelLabel={t('common.cancel')}
                loading={updating}
                onConfirm={async () => {
                    if (!installed?.update) return;
                    setUpdating(true);
                    if (await install(installed.source, installed.project_id, installed.update.id, false))
                        setConfirmUpdate(false);
                    setUpdating(false);
                }}
            />
        </div>
    );
}

function InstallWarning({ text }: { text: string }) {
    return (
        <p role='note' className='flex gap-2 rounded-md border border-amber-500/25 bg-amber-500/10 p-3 text-sm'>
            <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400' aria-hidden />
            {text}
        </p>
    );
}

const describe = (install: Install) =>
    [
        install.version_name,
        install.minecraft ? `Minecraft ${install.minecraft}` : null,
        install.loader ? softwareName(install.loader) : null,
        pluginSourceName(install.source),
    ]
        .filter(Boolean)
        .join(' · ');

interface InstalledModpackProps {
    base: string;
    install: Install & { update: { id: string; name: string } | null };
    canDelete: boolean;
    onUpdate?: () => void;
    onRemoved: () => Promise<void>;
}

function InstalledModpack({ base, install, canDelete, onUpdate, onRemoved }: InstalledModpackProps) {
    const { t } = useTranslation();
    const [open, setOpen] = React.useState(false);
    const [files, setFiles] = React.useState(true);
    const [busy, setBusy] = React.useState(false);

    const remove = async () => {
        setBusy(true);
        try {
            await axios.delete(`${base}/installs/${install.id}`, { params: files ? { files: '1' } : {} });
            toast.success(t('minecraftTools.modpacks.removed', { name: install.name }));
            setOpen(false);
            await onRemoved();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.modpacks.removeFailed'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <PageCard
            title={install.name}
            description={describe(install)}
            icon={Boxes}
            action={
                <div className='flex flex-wrap gap-2'>
                    {onUpdate && install.update && (
                        <Button size='sm' onClick={onUpdate}>
                            <ArrowUpCircle className='mr-2 h-4 w-4' />
                            <span className='max-w-48 truncate'>
                                {t('minecraftTools.content.updateTo', { version: install.update.name })}
                            </span>
                        </Button>
                    )}
                    {canDelete && (
                        <Button size='sm' variant='destructive' onClick={() => setOpen(true)}>
                            <Trash2 className='mr-2 h-4 w-4' />
                            {t('minecraftTools.modpacks.remove')}
                        </Button>
                    )}
                </div>
            }
        >
            <p className='text-muted-foreground text-sm'>
                {install.files > 0
                    ? t('minecraftTools.modpacks.fileCount', { count: String(install.files) })
                    : t('minecraftTools.modpacks.serverPack')}
            </p>
            {install.skipped.length > 0 && (
                <div className='mt-3 space-y-2'>
                    <InstallWarning text={t('minecraftTools.modpacks.skipped')} />
                    <ul className='text-muted-foreground max-h-48 list-disc space-y-1 overflow-auto pl-5 text-xs break-all'>
                        {install.skipped.map((file) => (
                            <li key={file.name}>
                                {file.url ? (
                                    <a href={file.url} target='_blank' rel='noopener noreferrer' className='underline'>
                                        {file.name}
                                    </a>
                                ) : (
                                    file.name
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t('minecraftTools.modpacks.removeTitle', { name: install.name })}
                description={t('minecraftTools.modpacks.removeHint')}
                confirmLabel={t('minecraftTools.modpacks.remove')}
                cancelLabel={t('common.cancel')}
                loading={busy}
                onConfirm={remove}
            >
                <label className='flex items-center gap-2 text-sm'>
                    <Checkbox
                        aria-label={t('minecraftTools.modpacks.removeFiles')}
                        checked={files}
                        onCheckedChange={setFiles}
                    />
                    {t('minecraftTools.modpacks.removeFiles')}
                </label>
            </ConfirmDialog>
        </PageCard>
    );
}

function History({ items }: { items: Install[] }) {
    const { t, locale } = useTranslation();

    return (
        <PageCard title={t('minecraftTools.install.history')}>
            <ul className='divide-border/50 divide-y'>
                {items.map((install) => (
                    <li key={install.id} className='flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0'>
                        <div className='min-w-0'>
                            <p className='truncate text-sm font-medium'>{install.name}</p>
                            <p className='text-muted-foreground truncate text-xs'>{describe(install)}</p>
                            {install.error && (
                                <p className='text-destructive mt-1 text-xs break-words'>{install.error}</p>
                            )}
                        </div>
                        <div className='flex shrink-0 flex-col items-end gap-1'>
                            <InstallStatus status={install.status} />
                            <span className='text-muted-foreground text-xs'>
                                {formatRelativeTime(install.created_at, { locale })}
                            </span>
                        </div>
                    </li>
                ))}
            </ul>
        </PageCard>
    );
}
