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
import { Download, ExternalLink, Search, type LucideIcon } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { ListPagination } from '@/components/featherui/ListPagination';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FallbackImg } from '@/components/ui/fallback-img';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';
import { MOD_LOADERS, pluginSourceName, softwareName } from '@/lib/minecraftTools';

export interface ContentProject {
    id: string;
    name: string;
    short_description: string | null;
    url: string;
    icon_url: string | null;
    downloads: number;
    updated_at: string | number | null;
}

export interface ContentVersion {
    id: string;
    name: string;
    game_versions: string[];
    loaders: string[];
    channel: 'release' | 'beta' | 'alpha';
    date: string | number | null;
}

interface SearchResult {
    projects: ContentProject[];
    pagination: { total_pages: number };
}

interface ContentBrowserProps {
    base: string;
    icon: LucideIcon;
    sources: string[];
    minecraftVersions: string[];
    /** Filters that fit the server, as a start. */
    defaultVersion?: string;
    defaultLoader?: string;
    canInstall: boolean;
    installHint: string;
    installLabel: string;
    /** Options of the install dialog. */
    installOptions?: React.ReactNode;
    /** Resolves to whether the dialog can close. */
    onInstall: (source: string, project: ContentProject, version: ContentVersion) => Promise<boolean>;
}

/** Search in Modrinth, CurseForge and Feed The Beast, shared by the mod and the modpack manager. */
export function ContentBrowser(props: ContentBrowserProps) {
    const { base, icon: Icon, sources, minecraftVersions, defaultVersion = '', defaultLoader = '', canInstall } = props;
    const { t, locale } = useTranslation();
    const [source, setSource] = React.useState(sources[0] ?? '');
    const [text, setText] = React.useState('');
    const [query, setQuery] = React.useState('');
    const [version, setVersion] = React.useState(minecraftVersions.includes(defaultVersion) ? defaultVersion : '');
    const [loader, setLoader] = React.useState(defaultLoader);
    const [sort, setSort] = React.useState('relevance');
    const [page, setPage] = React.useState(1);
    const [result, setResult] = React.useState<SearchResult | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);
    const [selected, setSelected] = React.useState<ContentProject | null>(null);

    // Feed The Beast has no filters.
    const filters = source !== 'ftb';
    const params = React.useMemo(
        () => ({ source, minecraft_version: filters ? version : '', loader: filters ? loader : '' }),
        [source, version, loader, filters],
    );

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
                    params: { ...params, query, sort, page },
                    signal: controller.signal,
                });
                setResult(data.data as SearchResult);
                setLoading(false);
            } catch (e) {
                if (axios.isCancel(e)) return;
                setError(getApiErrorMessage(e, t, 'minecraftTools.content.loadFailed'));
                setLoading(false);
            }
        };
        void search();
        return () => controller.abort();
    }, [base, source, params, query, sort, page, attempt, t]);

    if (sources.length === 0) return <EmptyState title={t('minecraftTools.content.noSources')} icon={Icon} />;

    const change = (set: (value: string) => void) => (event: React.ChangeEvent<HTMLSelectElement>) => {
        set(event.target.value);
        setPage(1);
    };
    const projects = result?.projects ?? [];

    return (
        <div className='space-y-4'>
            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-5'>
                <Input
                    label={t('minecraftTools.content.search')}
                    icon={<Search className='h-4 w-4' />}
                    value={text}
                    maxLength={100}
                    onChange={(event) => setText(event.target.value)}
                />
                <Select label={t('minecraftTools.content.source')} value={source} onChange={change(setSource)}>
                    {sources.map((item) => (
                        <option key={item} value={item}>
                            {pluginSourceName(item)}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.content.version')}
                    value={filters ? version : ''}
                    disabled={!filters}
                    onChange={change(setVersion)}
                >
                    <option value=''>{t('minecraftTools.content.anyVersion')}</option>
                    {minecraftVersions.map((item) => (
                        <option key={item} value={item}>
                            {item}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.content.loader')}
                    value={filters ? loader : ''}
                    disabled={!filters}
                    onChange={change(setLoader)}
                >
                    <option value=''>{t('minecraftTools.content.anyLoader')}</option>
                    {MOD_LOADERS.map((item) => (
                        <option key={item} value={item}>
                            {softwareName(item)}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.content.sort')}
                    value={sort}
                    disabled={!filters}
                    onChange={change(setSort)}
                >
                    <option value='relevance'>{t('minecraftTools.content.sortRelevance')}</option>
                    <option value='downloads'>{t('minecraftTools.content.sortDownloads')}</option>
                    <option value='updated'>{t('minecraftTools.content.sortUpdated')}</option>
                </Select>
            </div>

            {error ? (
                <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />
            ) : loading && !result ? (
                <PageLoading />
            ) : projects.length === 0 ? (
                <EmptyState
                    title={t('minecraftTools.content.empty')}
                    description={t('minecraftTools.content.emptyHint')}
                    icon={Icon}
                />
            ) : (
                <>
                    <ul
                        className='grid gap-3 md:grid-cols-2 xl:grid-cols-3'
                        aria-busy={loading}
                        data-testid='content-results'
                    >
                        {projects.map((project) => (
                            <li key={project.id} className='fp-surface-solid flex flex-col gap-3 rounded-lg border p-4'>
                                <div className='flex min-w-0 items-start gap-3'>
                                    <ProjectIcon src={project.icon_url} icon={Icon} />
                                    <div className='min-w-0'>
                                        <h3 className='truncate text-sm font-semibold'>{project.name}</h3>
                                        <p className='text-muted-foreground mt-0.5 line-clamp-2 text-xs'>
                                            {project.short_description}
                                        </p>
                                    </div>
                                </div>
                                <p className='text-muted-foreground mt-auto text-xs'>
                                    {[
                                        project.downloads > 0
                                            ? t('minecraftTools.content.downloads', {
                                                  count: compactNumber(project.downloads, locale),
                                              })
                                            : null,
                                        project.updated_at
                                            ? t('minecraftTools.content.updated', {
                                                  time: formatRelativeTime(project.updated_at, { locale }),
                                              })
                                            : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                <div className='flex items-center justify-end gap-2'>
                                    <Button asChild size='sm' variant='ghost'>
                                        <a href={project.url} target='_blank' rel='noopener noreferrer'>
                                            <ExternalLink className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.content.openSite')}
                                        </a>
                                    </Button>
                                    {canInstall && (
                                        <Button size='sm' onClick={() => setSelected(project)}>
                                            <Download className='mr-2 h-4 w-4' />
                                            {t('minecraftTools.content.install')}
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
                    {...props}
                    params={params}
                    project={selected}
                    onClose={() => setSelected(null)}
                />
            )}
        </div>
    );
}

export function ProjectIcon({ src, icon: Icon }: { src: string | null; icon: LucideIcon }) {
    return (
        <div className='fp-icon-tile flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-md'>
            <FallbackImg
                src={src}
                loading='lazy'
                referrerPolicy='no-referrer'
                className='h-full w-full object-cover'
                fallback={<Icon className='text-muted-foreground h-5 w-5' />}
            />
        </div>
    );
}

const compactNumber = (value: number, locale: string) =>
    new Intl.NumberFormat(locale || 'en', { notation: 'compact', maximumFractionDigits: 1 }).format(value);

interface InstallDialogProps extends ContentBrowserProps {
    params: { source: string; minecraft_version: string; loader: string };
    project: ContentProject;
    onClose: () => void;
}

function InstallDialog(props: InstallDialogProps) {
    const { base, params, project, installHint, installLabel, installOptions, onInstall, onClose } = props;
    const { t } = useTranslation();
    const [versions, setVersions] = React.useState<ContentVersion[] | null>(null);
    const [versionId, setVersionId] = React.useState('');
    const [error, setError] = React.useState<string | null>(null);
    const [installing, setInstalling] = React.useState(false);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/versions`, { params: { ...params, project_id: project.id }, signal: controller.signal })
            .then(({ data }) => {
                const list = data.data.versions as ContentVersion[];
                setVersions(list);
                setVersionId((list.find((item) => item.channel === 'release') ?? list[0])?.id ?? '');
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.content.loadFailed'));
            });
        return () => controller.abort();
    }, [base, params, project.id, t]);

    const chosen = versions?.find((item) => item.id === versionId);
    const install = async () => {
        if (!chosen) return;
        setInstalling(true);
        const done = await onInstall(params.source, project, chosen);
        setInstalling(false);
        if (done) onClose();
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !installing && onClose()}>
            <DialogHeader>
                <DialogTitle>{t('minecraftTools.content.chooseVersion', { name: project.name })}</DialogTitle>
                <DialogDescription>{installHint}</DialogDescription>
            </DialogHeader>
            <div className='space-y-4 py-4'>
                {error ? (
                    <p role='alert' className='text-destructive text-sm'>
                        {error}
                    </p>
                ) : versions === null ? (
                    <PageLoading />
                ) : versions.length === 0 ? (
                    <p className='text-muted-foreground text-sm'>{t('minecraftTools.content.noVersions')}</p>
                ) : (
                    <>
                        <div className='space-y-2'>
                            <Select
                                label={t('minecraftTools.content.projectVersion')}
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
                            {chosen && (
                                <div className='text-muted-foreground flex flex-wrap items-center gap-2 text-xs'>
                                    {chosen.channel !== 'release' && (
                                        <Badge className='bg-amber-500/10 text-amber-600'>
                                            {t('minecraftTools.content.preview')}
                                        </Badge>
                                    )}
                                    <span className='line-clamp-2'>
                                        {[
                                            chosen.game_versions.length > 0
                                                ? `Minecraft ${chosen.game_versions.join(', ')}`
                                                : null,
                                            chosen.loaders.map(softwareName).join(', '),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </div>
                            )}
                        </div>
                        {installOptions}
                    </>
                )}
            </div>
            <DialogFooter>
                <Button variant='outline' onClick={onClose} disabled={installing}>
                    {t('common.cancel')}
                </Button>
                <Button onClick={() => void install()} disabled={!chosen} loading={installing}>
                    {installLabel}
                </Button>
            </DialogFooter>
        </Dialog>
    );
}
