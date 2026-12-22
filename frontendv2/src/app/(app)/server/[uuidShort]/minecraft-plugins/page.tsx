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
import { useParams } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import { ArrowUpCircle, Blocks, Download, ExternalLink, Search, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { ListPagination } from '@/components/featherui/ListPagination';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { MinecraftToolGate } from '@/components/server/MinecraftToolGate';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Badge } from '@/components/ui/badge';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FallbackImg } from '@/components/ui/fallback-img';
import { Select } from '@/components/ui/select-native';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { pluginSourceName } from '@/lib/minecraftTools';

interface PluginResult {
    id: string;
    name: string;
    short_description: string | null;
    url: string;
    icon_url: string | null;
    /** Set when the plugin can only be downloaded on its own site (paid or external). */
    external_url: string | null;
}

interface PluginVersion {
    id: string;
    name: string;
    game_versions: string[];
}

interface InstalledPlugin {
    /** Only plugins with a known published version have one: they can be updated and deleted here. */
    id: number | null;
    file: string;
    name: string | null;
    /** null until the file was checked. */
    status: 'managed' | 'listed' | 'closed' | 'unknown' | null;
    provider: string | null;
    version_name: string | null;
    url: string | null;
    update: { version_id: string; version_name: string } | null;
    checked: boolean;
}

interface SearchResult {
    plugins: PluginResult[];
    pagination: { current_page: number; per_page: number; total: number; total_pages: number };
}

const LOADERS = ['paper', 'spigot', 'bukkit', 'purpur', 'folia', 'velocity', 'bungeecord', 'waterfall'];

export default function MinecraftPluginsPage() {
    const { uuidShort } = useParams<{ uuidShort: string }>();

    return (
        <MinecraftToolGate uuidShort={uuidShort} tool='plugins' icon={Blocks}>
            <PluginManager uuidShort={uuidShort} />
        </MinecraftToolGate>
    );
}

function PluginManager({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const [tab, setTab] = React.useState('browse');
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-plugins`;

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.plugins.title')}
                description={t('minecraftTools.plugins.description')}
            />
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    <TabsTrigger value='browse'>{t('minecraftTools.plugins.browse')}</TabsTrigger>
                    <TabsTrigger value='installed'>{t('minecraftTools.plugins.installed')}</TabsTrigger>
                </TabsList>
                <TabsContent value='browse' className='mt-4'>
                    <BrowsePlugins base={base} uuidShort={uuidShort} />
                </TabsContent>
                <TabsContent value='installed' className='mt-4'>
                    <InstalledPlugins base={base} uuidShort={uuidShort} />
                </TabsContent>
            </Tabs>
        </div>
    );
}

function BrowsePlugins({ base, uuidShort }: { base: string; uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const canInstall = hasPermission('file.create');

    const [options, setOptions] = React.useState<{ providers: string[]; minecraft_versions: string[] } | null>(null);
    const [source, setSource] = React.useState('');
    const [text, setText] = React.useState('');
    const [query, setQuery] = React.useState('');
    const [version, setVersion] = React.useState('');
    const [loader, setLoader] = React.useState('');
    const [page, setPage] = React.useState(1);
    const [result, setResult] = React.useState<SearchResult | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);
    const [selected, setSelected] = React.useState<PluginResult | null>(null);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/options`, { signal: controller.signal })
            .then(({ data }) => {
                setOptions(data.data);
                setSource((current) => current || (data.data.providers[0] ?? ''));
                if (data.data.providers.length === 0) setLoading(false);
            })
            .catch((e) => {
                if (axios.isCancel(e)) return;
                setError(getApiErrorMessage(e, t, 'minecraftTools.plugins.loadFailed'));
                setLoading(false);
            });
        return () => controller.abort();
    }, [base, t, attempt]);

    // Search while typing, but not on every key.
    React.useEffect(() => {
        const timer = setTimeout(() => {
            setQuery(text.trim());
            setPage(1);
        }, 400);
        return () => clearTimeout(timer);
    }, [text]);

    React.useEffect(() => {
        if (!source) return;
        const controller = new AbortController();
        const search = async () => {
            setLoading(true);
            setError(null);
            try {
                const { data } = await axios.get(`${base}/search`, {
                    params: { provider: source, query, minecraft_version: version, loader, page },
                    signal: controller.signal,
                });
                setResult(data.data as SearchResult);
                setLoading(false);
            } catch (e) {
                if (axios.isCancel(e)) return;
                setError(getApiErrorMessage(e, t, 'minecraftTools.plugins.loadFailed'));
                setLoading(false);
            }
        };
        void search();
        return () => controller.abort();
    }, [base, source, query, version, loader, page, attempt, t]);

    // Only these sites can filter their search; the others filter in the version list.
    const filtersVersion = source === 'modrinth' || source === 'curseforge';
    const filtersLoader = source === 'modrinth' || source === 'hangar';
    const plugins = result?.plugins ?? [];

    if (options && options.providers.length === 0) {
        return <EmptyState title={t('minecraftTools.plugins.noSources')} icon={Blocks} />;
    }

    return (
        <div className='space-y-4'>
            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-4'>
                <Input
                    label={t('minecraftTools.plugins.search')}
                    icon={<Search className='h-4 w-4' />}
                    value={text}
                    maxLength={100}
                    onChange={(event) => setText(event.target.value)}
                />
                <Select
                    label={t('minecraftTools.plugins.source')}
                    value={source}
                    disabled={!options}
                    onChange={(event) => {
                        setSource(event.target.value);
                        setPage(1);
                    }}
                >
                    {(options?.providers ?? []).map((provider) => (
                        <option key={provider} value={provider}>
                            {pluginSourceName(provider)}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.plugins.version')}
                    value={version}
                    disabled={!options || (!filtersVersion && source !== 'hangar')}
                    onChange={(event) => {
                        setVersion(event.target.value);
                        setPage(1);
                    }}
                >
                    <option value=''>{t('minecraftTools.plugins.anyVersion')}</option>
                    {(options?.minecraft_versions ?? []).map((item) => (
                        <option key={item} value={item}>
                            {item}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.plugins.loader')}
                    value={loader}
                    disabled={!options || !filtersLoader}
                    onChange={(event) => {
                        setLoader(event.target.value);
                        setPage(1);
                    }}
                >
                    <option value=''>{t('minecraftTools.plugins.anyLoader')}</option>
                    {LOADERS.map((item) => (
                        <option key={item} value={item}>
                            {item.charAt(0).toUpperCase() + item.slice(1)}
                        </option>
                    ))}
                </Select>
            </div>

            {error ? (
                <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />
            ) : loading && !result ? (
                <PageLoading />
            ) : plugins.length === 0 ? (
                <EmptyState
                    title={t('minecraftTools.plugins.empty')}
                    description={t('minecraftTools.plugins.emptyHint')}
                    icon={Blocks}
                />
            ) : (
                <>
                    <ul
                        className='grid gap-3 md:grid-cols-2 xl:grid-cols-3'
                        aria-busy={loading}
                        data-testid='plugin-results'
                    >
                        {plugins.map((plugin) => (
                            <li key={plugin.id} className='fp-surface-solid flex flex-col gap-3 rounded-lg border p-4'>
                                <div className='flex min-w-0 items-start gap-3'>
                                    <div className='fp-icon-tile flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-md'>
                                        <FallbackImg
                                            src={plugin.icon_url}
                                            loading='lazy'
                                            referrerPolicy='no-referrer'
                                            className='h-full w-full object-cover'
                                            fallback={<Blocks className='text-muted-foreground h-5 w-5' />}
                                        />
                                    </div>
                                    <div className='min-w-0'>
                                        <h3 className='truncate text-sm font-semibold'>{plugin.name}</h3>
                                        <p className='text-muted-foreground mt-0.5 line-clamp-2 text-xs'>
                                            {plugin.short_description}
                                        </p>
                                    </div>
                                </div>
                                <div className='mt-auto flex items-center justify-end gap-2'>
                                    <Button asChild size='sm' variant='ghost'>
                                        <a
                                            href={plugin.external_url ?? plugin.url}
                                            target='_blank'
                                            rel='noopener noreferrer'
                                        >
                                            <ExternalLink className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.plugins.openSite')}
                                        </a>
                                    </Button>
                                    {canInstall && !plugin.external_url && (
                                        <Button size='sm' onClick={() => setSelected(plugin)}>
                                            <Download className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.plugins.install')}
                                        </Button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                    {result && result.pagination.total_pages > 1 && (
                        <ListPagination
                            page={page}
                            totalPages={result.pagination.total_pages}
                            disabled={loading}
                            onPageChange={setPage}
                        />
                    )}
                </>
            )}

            {selected && (
                <InstallDialog
                    key={selected.id}
                    base={base}
                    source={source}
                    plugin={selected}
                    minecraftVersion={filtersVersion || source === 'hangar' ? version : ''}
                    loader={filtersLoader ? loader : ''}
                    onClose={() => setSelected(null)}
                />
            )}
        </div>
    );
}

interface InstallDialogProps {
    base: string;
    source: string;
    plugin: PluginResult;
    minecraftVersion: string;
    loader: string;
    onClose: () => void;
}

function InstallDialog({ base, source, plugin, minecraftVersion, loader, onClose }: InstallDialogProps) {
    const { t } = useTranslation();
    const [versions, setVersions] = React.useState<PluginVersion[] | null>(null);
    const [versionId, setVersionId] = React.useState('');
    const [error, setError] = React.useState<string | null>(null);
    const [installing, setInstalling] = React.useState(false);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/versions`, {
                params: { provider: source, plugin_id: plugin.id, minecraft_version: minecraftVersion, loader },
                signal: controller.signal,
            })
            .then(({ data }) => {
                const list = data.data.versions as PluginVersion[];
                setVersions(list);
                setVersionId(list[0]?.id ?? '');
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.plugins.loadFailed'));
            });
        return () => controller.abort();
    }, [base, source, plugin.id, minecraftVersion, loader, t]);

    const install = async () => {
        setInstalling(true);
        try {
            const { data } = await axios.post(`${base}/install`, {
                provider: source,
                plugin_id: plugin.id,
                version_id: versionId,
            });
            toast.success(t('minecraftTools.plugins.installedToast', { file: data.data.file }));
            onClose();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.plugins.installFailed'));
        } finally {
            setInstalling(false);
        }
    };

    const chosen = versions?.find((item) => item.id === versionId);

    return (
        <Dialog open onOpenChange={(open) => !open && !installing && onClose()}>
            <DialogHeader>
                <DialogTitle>{t('minecraftTools.plugins.chooseVersion', { name: plugin.name })}</DialogTitle>
                <DialogDescription>{t('minecraftTools.plugins.chooseVersionHint')}</DialogDescription>
            </DialogHeader>
            <div className='py-4'>
                {error ? (
                    <p role='alert' className='text-destructive text-sm'>
                        {error}
                    </p>
                ) : versions === null ? (
                    <PageLoading />
                ) : versions.length === 0 ? (
                    <p className='text-muted-foreground text-sm'>{t('minecraftTools.plugins.noVersions')}</p>
                ) : (
                    <div className='space-y-2'>
                        <Select
                            label={t('minecraftTools.plugins.pluginVersion')}
                            value={versionId}
                            disabled={installing}
                            onChange={(event) => setVersionId(event.target.value)}
                        >
                            {versions.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </Select>
                        {chosen && chosen.game_versions.length > 0 && (
                            <p className='text-muted-foreground line-clamp-3 text-xs'>
                                {t('minecraftTools.plugins.version')}: {chosen.game_versions.join(', ')}
                            </p>
                        )}
                    </div>
                )}
            </div>
            <DialogFooter>
                <Button variant='outline' onClick={onClose} disabled={installing}>
                    {t('common.cancel')}
                </Button>
                <Button onClick={() => void install()} disabled={!versionId} loading={installing}>
                    {t('minecraftTools.plugins.install')}
                </Button>
            </DialogFooter>
        </Dialog>
    );
}

function InstalledPlugins({ base, uuidShort }: { base: string; uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const canDelete = hasPermission('file.delete');
    const canUpdate = canDelete && hasPermission('file.create');
    const canCheck = hasPermission('file.read-content');

    const [data, setData] = React.useState<InstalledPlugin[] | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [busy, setBusy] = React.useState<number | null>(null);
    const [confirm, setConfirm] = React.useState<InstalledPlugin | null>(null);

    const load = React.useCallback(async () => {
        setError(null);
        try {
            const { data: response } = await axios.get(`${base}/installed`);
            setData(response.data.plugins);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.plugins.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);

    // The panel has to read every new file once to know it, so they are checked one after another.
    const next = canCheck ? data?.find((plugin) => !plugin.checked)?.file : undefined;
    React.useEffect(() => {
        if (!next) return;
        const controller = new AbortController();
        const settle = (plugin: Partial<InstalledPlugin>) =>
            setData((current) =>
                current
                    ? current.map((item) => (item.file === next ? { ...item, ...plugin, checked: true } : item))
                    : current,
            );
        axios
            .post(`${base}/installed/check`, { file: next }, { signal: controller.signal })
            .then(({ data: response }) => settle(response.data.plugin))
            .catch((e) => {
                if (!axios.isCancel(e)) settle({ status: 'unknown' });
            });
        return () => controller.abort();
    }, [base, next]);

    const update = async (plugin: InstalledPlugin) => {
        if (!plugin.update) return;
        setBusy(plugin.id);
        try {
            const { data: response } = await axios.post(`${base}/installed/${plugin.id}/update`, {
                version_id: plugin.update.version_id,
            });
            toast.success(t('minecraftTools.plugins.installedToast', { file: response.data.file }));
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.plugins.installFailed'));
        } finally {
            setBusy(null);
        }
    };

    const remove = async (plugin: InstalledPlugin) => {
        setBusy(plugin.id);
        try {
            await axios.delete(`${base}/installed/${plugin.id}`);
            toast.success(t('minecraftTools.plugins.deleted', { file: plugin.file }));
            setConfirm(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.plugins.deleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    if (error) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!data) return <PageLoading />;

    return (
        <div className='space-y-4'>
            {data.length === 0 ? (
                <EmptyState
                    title={t('minecraftTools.plugins.nothingInstalled')}
                    description={t('minecraftTools.plugins.nothingInstalledHint')}
                    icon={Blocks}
                />
            ) : (
                <PageCard
                    title={t('minecraftTools.plugins.installedCount', { count: String(data.length) })}
                    description={t('minecraftTools.plugins.installedHint')}
                    icon={Blocks}
                >
                    <ul className='divide-border/50 divide-y' data-testid='installed-plugins'>
                        {data.map((plugin) => (
                            <li
                                key={plugin.file}
                                className='flex flex-col gap-3 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between'
                            >
                                <div className='min-w-0'>
                                    <div className='flex min-w-0 items-center gap-2'>
                                        <p className='truncate text-sm font-medium'>{plugin.name ?? plugin.file}</p>
                                        <PluginOrigin plugin={plugin} checking={canCheck && !plugin.checked} />
                                    </div>
                                    <p className='text-muted-foreground truncate text-xs'>
                                        {[
                                            plugin.name ? plugin.file : null,
                                            plugin.version_name
                                                ? t('minecraftTools.plugins.installedVersion', {
                                                      version: plugin.version_name,
                                                  })
                                                : null,
                                            plugin.update && !canUpdate
                                                ? t('minecraftTools.plugins.updateAvailable')
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                <div className='flex shrink-0 flex-wrap gap-2'>
                                    {plugin.url && (
                                        <Button asChild size='sm' variant='ghost'>
                                            <a href={plugin.url} target='_blank' rel='noopener noreferrer'>
                                                <ExternalLink className='mr-2 h-4 w-4' />
                                                {t('minecraftTools.plugins.openSite')}
                                            </a>
                                        </Button>
                                    )}
                                    {plugin.update && canUpdate && (
                                        <Button
                                            size='sm'
                                            className='max-w-full'
                                            loading={busy === plugin.id && confirm === null}
                                            disabled={busy !== null}
                                            onClick={() => void update(plugin)}
                                        >
                                            <ArrowUpCircle className='mr-2 h-4 w-4 shrink-0' />
                                            <span className='max-w-56 truncate'>
                                                {t('minecraftTools.plugins.updateTo', {
                                                    version: plugin.update.version_name,
                                                })}
                                            </span>
                                        </Button>
                                    )}
                                    {plugin.id !== null && canDelete && (
                                        <Button
                                            size='sm'
                                            variant='destructive'
                                            disabled={busy !== null}
                                            onClick={() => setConfirm(plugin)}
                                        >
                                            <Trash2 className='mr-2 h-4 w-4' />
                                            {t('common.delete')}
                                        </Button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </PageCard>
            )}

            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={t('minecraftTools.plugins.deleteTitle', { file: confirm?.file ?? '' })}
                description={t('minecraftTools.plugins.deleteHint')}
                confirmLabel={t('common.delete')}
                cancelLabel={t('common.cancel')}
                loading={busy !== null}
                onConfirm={() => (confirm ? remove(confirm) : undefined)}
            />
        </div>
    );
}

/** Where an installed plugin comes from. */
function PluginOrigin({ plugin, checking }: { plugin: InstalledPlugin; checking: boolean }) {
    const { t } = useTranslation();

    if (plugin.provider) {
        return (
            <Badge variant='outline' className='shrink-0'>
                {pluginSourceName(plugin.provider)}
            </Badge>
        );
    }
    if (checking) {
        return (
            <Badge variant='outline' className='shrink-0'>
                {t('minecraftTools.plugins.checking')}
            </Badge>
        );
    }
    return plugin.status === 'closed' ? (
        <Badge variant='secondary' className='shrink-0' title={t('minecraftTools.plugins.closedSourceHint')}>
            {t('minecraftTools.plugins.closedSource')}
        </Badge>
    ) : (
        <Badge variant='outline' className='shrink-0'>
            {t('minecraftTools.plugins.unknownSource')}
        </Badge>
    );
}
