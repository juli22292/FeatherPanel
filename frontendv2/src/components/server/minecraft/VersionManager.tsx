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
import { FileArchive, RotateCcw, Upload } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ErrorState } from '@/components/featherui/ErrorState';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { StatBand } from '@/components/featherui/StatBand';
import { InstallProgress, InstallStatus, useInstallPolling } from '@/components/server/minecraft/InstallProgress';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Badge } from '@/components/ui/badge';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';
import { filesApi } from '@/lib/files-api';
import { formatBytes } from '@/lib/format';
import { softwareName } from '@/lib/minecraftTools';
import { cn } from '@/lib/utils';

interface Install {
    id: number;
    kind: string;
    software: string;
    name: string;
    version: string | null;
    build: string | null;
    status: string;
    error: string | null;
    created_at: string;
}

interface Overview {
    software: string[];
    needs_reinstall: string[];
    current: { software: string | null; minecraft: string | null };
    jar: string;
    jars: { name: string; size: number; modified: string | number | null; active: boolean }[];
    previous_jar: string;
    job: Install | null;
    history: Install[];
}

interface Build {
    id: string;
    name: string;
    channel: 'release' | 'beta' | 'alpha';
    date: string | number | null;
    changes: string[];
}

export function VersionManager({ uuidShort }: { uuidShort: string }) {
    const { t, locale } = useTranslation();
    const { hasPermission, refreshServer } = useServerPermissions(uuidShort);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-versions`;
    const canInstall = hasPermission('file.create') && hasPermission('file.delete');
    const canSwitch = hasPermission('file.update') && hasPermission('file.delete');

    const [data, setData] = React.useState<Overview | null>(null);
    const [error, setError] = React.useState<string | null>(null);

    const load = React.useCallback(async () => {
        try {
            const { data: response } = await axios.get(base);
            setData(response.data);
            setError(null);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.versions.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);
    useInstallPolling(Boolean(data?.job), load);

    if (error && !data) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!data) return <PageLoading />;
    const { current, job } = data;

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.versions.title')}
                description={t('minecraftTools.versions.description')}
            />
            {job && <InstallProgress uuidShort={uuidShort} name={describe(job)} />}
            <StatBand
                items={[
                    {
                        key: 'software',
                        label: t('minecraftTools.versions.software'),
                        value: current.software ? softwareName(current.software) : t('minecraftTools.versions.unknown'),
                    },
                    {
                        key: 'version',
                        label: t('minecraftTools.versions.minecraftVersion'),
                        value: current.minecraft ?? t('minecraftTools.versions.unknown'),
                    },
                    {
                        key: 'jar',
                        label: t('minecraftTools.versions.startFile'),
                        value: <span className='text-base break-all'>{data.jar}</span>,
                    },
                ]}
            />
            {canInstall && !job && (
                <InstallCard
                    base={base}
                    data={data}
                    canReinstall={hasPermission('settings.reinstall')}
                    onDone={async () => {
                        await Promise.all([load(), refreshServer()]);
                    }}
                />
            )}
            {canSwitch && !job && (
                <JarCard
                    base={base}
                    uuidShort={uuidShort}
                    data={data}
                    canUpload={hasPermission('file.create')}
                    onDone={load}
                />
            )}
            {data.history.length > 0 && (
                <PageCard title={t('minecraftTools.install.history')}>
                    <ul className='divide-border/50 divide-y'>
                        {data.history.map((install) => (
                            <li
                                key={install.id}
                                className='flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0'
                            >
                                <div className='min-w-0'>
                                    <p className='truncate text-sm font-medium'>
                                        {install.software === 'custom'
                                            ? t('minecraftTools.versions.ownJar', { file: install.version ?? '' })
                                            : describe(install)}
                                    </p>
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
            )}
        </div>
    );
}

const describe = (install: Install) =>
    install.kind === 'modpack'
        ? install.name
        : [softwareName(install.software), install.version, install.build !== install.version ? install.build : null]
              .filter(Boolean)
              .join(' · ');

interface InstallCardProps {
    base: string;
    data: Overview;
    canReinstall: boolean;
    onDone: () => Promise<void>;
}

function InstallCard({ base, data, canReinstall, onDone }: InstallCardProps) {
    const { t, locale } = useTranslation();
    const [software, setSoftware] = React.useState(
        data.current.software && data.software.includes(data.current.software) ? data.current.software : 'paper',
    );
    const [versions, setVersions] = React.useState<string[] | null>(null);
    const [version, setVersion] = React.useState('');
    const [builds, setBuilds] = React.useState<Build[] | null>(null);
    const [java, setJava] = React.useState<number | null>(null);
    const [build, setBuild] = React.useState('');
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);
    const [confirm, setConfirm] = React.useState(false);
    const [installing, setInstalling] = React.useState(false);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/list`, { params: { software }, signal: controller.signal })
            .then(({ data: response }) => {
                const list = response.data.versions as string[];
                setVersions(list);
                setVersion(list.find((item) => !/pre|rc|snapshot/i.test(item)) ?? list[0] ?? '');
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.versions.loadFailed'));
            });
        return () => controller.abort();
    }, [base, software, attempt, t]);

    React.useEffect(() => {
        if (!version) return;
        const controller = new AbortController();
        axios
            .get(`${base}/list`, { params: { software, version }, signal: controller.signal })
            .then(({ data: response }) => {
                const list = response.data.builds as Build[];
                setBuilds(list);
                setJava(response.data.java);
                setBuild((list.find((item) => item.channel === 'release') ?? list[0])?.id ?? '');
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.versions.loadFailed'));
            });
        return () => controller.abort();
        // The version always changes together with (or after) the software.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [base, version, attempt, t]);

    const pickSoftware = (value: string) => {
        if (value === software) return;
        setSoftware(value);
        setVersions(null);
        setVersion('');
        setBuilds(null);
        setError(null);
    };

    const chosen = builds?.find((item) => item.id === build);
    const viaScript = data.needs_reinstall.includes(software);

    const install = async () => {
        setInstalling(true);
        try {
            const { data: response } = await axios.post(`${base}/install`, { software, version, build });
            const result = response.data;
            toast.success(
                result.running ? t('minecraftTools.versions.started') : t('minecraftTools.versions.installedToast'),
            );
            if (!result.java.ready)
                toast.warning(t('minecraftTools.install.javaHint', { java: String(result.java.java) }));
            setConfirm(false);
            await onDone();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.versions.installFailed'));
        } finally {
            setInstalling(false);
        }
    };

    return (
        <PageCard title={t('minecraftTools.versions.change')} description={t('minecraftTools.versions.changeHint')}>
            <div className='space-y-5'>
                <div
                    role='radiogroup'
                    aria-label={t('minecraftTools.versions.software')}
                    className='grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5'
                >
                    {data.software.map((item) => (
                        <button
                            key={item}
                            type='button'
                            role='radio'
                            aria-checked={software === item}
                            onClick={() => pickSoftware(item)}
                            className={cn(
                                'focus-visible:ring-primary/30 rounded-lg border px-3 py-2.5 text-left transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                software === item
                                    ? 'border-primary bg-primary/5'
                                    : 'border-border hover:border-foreground/25',
                            )}
                        >
                            <span className='block text-sm font-semibold'>{softwareName(item)}</span>
                            <span className='text-muted-foreground block text-xs'>
                                {t(KIND_KEYS[item] ?? 'minecraftTools.versions.kindVanilla')}
                            </span>
                        </button>
                    ))}
                </div>

                {error ? (
                    <ErrorState
                        message={error}
                        onRetry={() => {
                            setError(null);
                            setAttempt((n) => n + 1);
                        }}
                    />
                ) : (
                    <div className='grid gap-3 sm:grid-cols-2'>
                        <Select
                            label={t('minecraftTools.versions.version')}
                            value={version}
                            disabled={!versions}
                            onChange={(event) => {
                                setVersion(event.target.value);
                                setBuilds(null);
                            }}
                        >
                            {!versions && <option value=''>{t('common.loading')}</option>}
                            {versions?.map((item) => (
                                <option key={item} value={item}>
                                    {item}
                                </option>
                            ))}
                        </Select>
                        <Select
                            label={t('minecraftTools.versions.build')}
                            value={build}
                            disabled={!builds}
                            onChange={(event) => setBuild(event.target.value)}
                        >
                            {!builds && <option value=''>{t('common.loading')}</option>}
                            {builds?.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                    {item.channel !== 'release' ? ` (${t('minecraftTools.content.preview')})` : ''}
                                </option>
                            ))}
                        </Select>
                    </div>
                )}

                {chosen && !error && (
                    <div className='text-muted-foreground space-y-2 text-sm'>
                        <p>
                            {[
                                chosen.date
                                    ? t('minecraftTools.versions.published', {
                                          time: formatRelativeTime(chosen.date, { locale }),
                                      })
                                    : null,
                                java ? t('minecraftTools.versions.needsJava', { java: String(java) }) : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                        {chosen.changes.length > 0 && (
                            <div>
                                <p className='text-foreground text-sm font-medium'>
                                    {t('minecraftTools.versions.changes')}
                                </p>
                                <ul className='mt-1 max-h-40 list-disc space-y-1 overflow-auto pl-5 text-xs'>
                                    {chosen.changes.map((change, index) => (
                                        <li key={index}>{change}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                )}

                {viaScript && !canReinstall ? (
                    <p className='text-muted-foreground text-sm'>{t('minecraftTools.versions.noReinstall')}</p>
                ) : (
                    <Button disabled={!chosen || Boolean(error)} onClick={() => setConfirm(true)}>
                        {t('minecraftTools.versions.install')}
                    </Button>
                )}
            </div>
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('minecraftTools.versions.confirmTitle', { name: `${softwareName(software)} ${version}` })}
                description={
                    viaScript
                        ? t('minecraftTools.versions.confirmScript')
                        : t('minecraftTools.versions.confirmJar', { file: data.previous_jar })
                }
                destructive={false}
                confirmLabel={t('minecraftTools.versions.install')}
                cancelLabel={t('common.cancel')}
                loading={installing}
                onConfirm={install}
            >
                <p className='text-sm'>{t('minecraftTools.versions.backupHint')}</p>
            </ConfirmDialog>
        </PageCard>
    );
}

/** What the software is made for, as a hint under its name. */
const KIND_KEYS: Record<string, string> = {
    paper: 'minecraftTools.versions.kindPlugins',
    purpur: 'minecraftTools.versions.kindPlugins',
    folia: 'minecraftTools.versions.kindPlugins',
    spigot: 'minecraftTools.versions.kindPlugins',
    fabric: 'minecraftTools.versions.kindMods',
    quilt: 'minecraftTools.versions.kindMods',
    neoforge: 'minecraftTools.versions.kindMods',
    forge: 'minecraftTools.versions.kindMods',
    velocity: 'minecraftTools.versions.kindProxy',
};

interface JarCardProps {
    base: string;
    uuidShort: string;
    data: Overview;
    canUpload: boolean;
    onDone: () => Promise<void>;
}

function JarCard({ base, uuidShort, data, canUpload, onDone }: JarCardProps) {
    const { t, locale } = useTranslation();
    const input = React.useRef<HTMLInputElement>(null);
    const [progress, setProgress] = React.useState<number | null>(null);
    const [selected, setSelected] = React.useState<string | null>(null);
    const [busy, setBusy] = React.useState(false);

    const upload = async (file: File | undefined) => {
        if (!file) return;
        if (!/\.jar$/i.test(file.name) || file.name === data.jar) {
            toast.error(t('minecraftTools.versions.uploadInvalid', { file: data.jar }));
            return;
        }
        setProgress(0);
        try {
            await filesApi.uploadFile(uuidShort, '/', file, setProgress);
            toast.success(t('minecraftTools.versions.uploaded', { file: file.name }));
            await onDone();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.versions.uploadFailed'));
        } finally {
            setProgress(null);
        }
    };

    const use = async () => {
        setBusy(true);
        try {
            await axios.post(`${base}/jar`, { file: selected });
            toast.success(t('minecraftTools.versions.jarChanged'));
            setSelected(null);
            await onDone();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.versions.jarFailed'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <PageCard
            title={t('minecraftTools.versions.jars')}
            description={t('minecraftTools.versions.jarsHint')}
            action={
                canUpload && (
                    <>
                        <input
                            ref={input}
                            type='file'
                            accept='.jar'
                            className='hidden'
                            data-testid='jar-upload'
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
                            <Upload className='mr-2 h-4 w-4' />
                            {progress === null ? t('minecraftTools.versions.upload') : `${Math.round(progress)} %`}
                        </Button>
                    </>
                )
            }
        >
            {data.jars.length === 0 ? (
                <p className='text-muted-foreground text-sm'>{t('minecraftTools.versions.noJars')}</p>
            ) : (
                <ul className='divide-border/50 divide-y'>
                    {data.jars.map((jar) => (
                        <li
                            key={jar.name}
                            className='flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0'
                        >
                            <div className='flex min-w-0 items-center gap-3'>
                                <FileArchive className='text-muted-foreground h-4 w-4 shrink-0' aria-hidden />
                                <div className='min-w-0'>
                                    <p className='truncate text-sm font-medium'>{jar.name}</p>
                                    <p className='text-muted-foreground text-xs'>
                                        {[
                                            formatBytes(jar.size),
                                            jar.modified ? formatRelativeTime(jar.modified, { locale }) : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                            </div>
                            {jar.active ? (
                                <Badge className='bg-emerald-500/10 text-emerald-600'>
                                    {t('minecraftTools.versions.active')}
                                </Badge>
                            ) : (
                                <Button size='sm' variant='outline' onClick={() => setSelected(jar.name)}>
                                    {jar.name === data.previous_jar && <RotateCcw className='mr-2 h-4 w-4' />}
                                    {jar.name === data.previous_jar
                                        ? t('minecraftTools.versions.rollback')
                                        : t('minecraftTools.versions.useJar')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <ConfirmDialog
                open={selected !== null}
                onOpenChange={(open) => !open && setSelected(null)}
                title={t('minecraftTools.versions.useJarTitle', { file: selected ?? '' })}
                description={t('minecraftTools.versions.confirmJar', { file: data.previous_jar })}
                destructive={false}
                confirmLabel={t('minecraftTools.versions.useJar')}
                cancelLabel={t('common.cancel')}
                loading={busy}
                onConfirm={use}
            />
        </PageCard>
    );
}
