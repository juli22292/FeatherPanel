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
import { AlertTriangle, Check, Download, Info, PackagePlus, Search } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { MinecraftToolGate } from '@/components/server/MinecraftToolGate';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { FallbackImg } from '@/components/ui/fallback-img';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';

const TYPES = ['datapacks', 'craftingtweaks', 'resourcepacks'] as const;
type PackType = (typeof TYPES)[number];

interface Pack {
    name: string;
    display?: string;
    description?: string;
    version?: string;
    incompatible?: string[];
}

interface PackCategory {
    category: string;
    packs?: Pack[];
    /** Resource packs group some categories one level deeper. */
    categories?: PackCategory[];
}

interface Options {
    worlds: { name: string }[];
    versions: string[];
    version: string;
    detected: string | null;
}

/** Descriptions from Vanilla Tweaks contain simple HTML; show them as plain text. */
const plainText = (html: string | undefined) =>
    (html ?? '')
        .replace(/<br\s*\/?>/gi, ' ')
        .replace(/<[^>]*>/g, '')
        .replace(/&quot;/g, '"')
        .replace(/&#0?39;/g, "'")
        .replace(/&amp;/g, '&')
        .trim();

const flatten = (categories: PackCategory[]): PackCategory[] =>
    categories.flatMap((item) => [item, ...flatten(item.categories ?? [])]);

export default function MinecraftDatapacksPage() {
    const { uuidShort } = useParams<{ uuidShort: string }>();

    return (
        <MinecraftToolGate uuidShort={uuidShort} tool='datapacks' icon={PackagePlus}>
            <DatapackInstaller uuidShort={uuidShort} />
        </MinecraftToolGate>
    );
}

function DatapackInstaller({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const canInstall = hasPermission('file.create');
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-datapacks`;

    const [options, setOptions] = React.useState<Options | null>(null);
    const [type, setType] = React.useState<PackType>('datapacks');
    const [version, setVersion] = React.useState('');
    const [world, setWorld] = React.useState('');
    const [search, setSearch] = React.useState('');
    const [categories, setCategories] = React.useState<PackCategory[] | null>(null);
    const [selected, setSelected] = React.useState<Record<string, string[]>>({});
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);
    const [installing, setInstalling] = React.useState(false);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/options`, { signal: controller.signal })
            .then(({ data }) => {
                const next = data.data as Options;
                setOptions(next);
                setVersion((current) => current || next.version);
                setWorld((current) => current || (next.worlds[0]?.name ?? ''));
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.datapacks.loadFailed'));
            });
        return () => controller.abort();
    }, [base, t, attempt]);

    React.useEffect(() => {
        if (!version) return;
        const controller = new AbortController();
        const load = async () => {
            setCategories(null);
            setSelected({});
            setError(null);
            try {
                const { data } = await axios.get(`${base}/packs`, {
                    params: { type, version },
                    signal: controller.signal,
                });
                setCategories(flatten(data.data.categories as PackCategory[]));
            } catch (e) {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.datapacks.loadFailed'));
            }
        };
        void load();
        return () => controller.abort();
    }, [base, type, version, attempt, t]);

    const toggle = (category: string, name: string) =>
        setSelected((current) => {
            const list = current[category] ?? [];
            const next = list.includes(name) ? list.filter((item) => item !== name) : [...list, name];
            const result = { ...current, [category]: next };
            if (next.length === 0) delete result[category];
            return result;
        });

    const install = async () => {
        setInstalling(true);
        try {
            const { data } = await axios.post(`${base}/install`, { type, version, world, packs: selected });
            toast.success(
                t(
                    type === 'resourcepacks'
                        ? 'minecraftTools.datapacks.resourceInstalled'
                        : 'minecraftTools.datapacks.installed',
                    { directory: data.data.directory },
                ),
            );
            setSelected({});
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.datapacks.installFailed'));
        } finally {
            setInstalling(false);
        }
    };

    const chosen = Object.values(selected).flat();
    const needsWorld = type !== 'resourcepacks';
    const query = search.trim().toLowerCase();
    const visible = (categories ?? [])
        .map((item) => ({
            name: item.category,
            packs: (item.packs ?? []).filter(
                (pack) =>
                    !query ||
                    (pack.display || pack.name).toLowerCase().includes(query) ||
                    plainText(pack.description).toLowerCase().includes(query),
            ),
        }))
        .filter((item) => item.packs.length > 0);

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.datapacks.title')}
                description={t('minecraftTools.datapacks.description')}
            />

            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-4'>
                <Select
                    label={t('minecraftTools.datapacks.type')}
                    value={type}
                    disabled={installing}
                    onChange={(event) => setType(event.target.value as PackType)}
                >
                    {TYPES.map((item) => (
                        <option key={item} value={item}>
                            {t(`minecraftTools.datapacks.types.${item}`)}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.datapacks.version')}
                    value={version}
                    disabled={!options || installing}
                    onChange={(event) => setVersion(event.target.value)}
                >
                    {(options?.versions ?? []).map((item) => (
                        <option key={item} value={item}>
                            {item}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t('minecraftTools.datapacks.world')}
                    value={world}
                    disabled={!options || !needsWorld || installing}
                    onChange={(event) => setWorld(event.target.value)}
                >
                    {(options?.worlds ?? []).map((item) => (
                        <option key={item.name} value={item.name}>
                            {item.name}
                        </option>
                    ))}
                </Select>
                <Input
                    label={t('minecraftTools.datapacks.search')}
                    icon={<Search className='h-4 w-4' />}
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                />
            </div>

            {options && needsWorld && options.worlds.length === 0 && (
                <Notice>{t('minecraftTools.datapacks.noWorlds')}</Notice>
            )}
            {options?.detected && !options.versions.includes(options.detected) && (
                <Notice>{t('minecraftTools.datapacks.versionNotSupported', { version: options.detected })}</Notice>
            )}
            {!needsWorld && <Notice>{t('minecraftTools.datapacks.resourceHint')}</Notice>}

            {error ? (
                <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />
            ) : categories === null ? (
                <PageLoading />
            ) : visible.length === 0 ? (
                <EmptyState title={t('minecraftTools.datapacks.empty')} icon={PackagePlus} />
            ) : (
                visible.map((category) => (
                    <PageCard key={category.name} title={category.name} icon={PackagePlus}>
                        <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-3'>
                            {category.packs.map((pack) => {
                                const isSelected = selected[category.name]?.includes(pack.name) ?? false;
                                const conflicts = (pack.incompatible ?? []).filter((name) => chosen.includes(name));
                                return (
                                    <button
                                        key={pack.name}
                                        type='button'
                                        aria-pressed={isSelected}
                                        disabled={!canInstall || installing}
                                        onClick={() => toggle(category.name, pack.name)}
                                        className={cn(
                                            'flex min-w-0 items-start gap-3 rounded-lg border p-3 text-left transition-colors',
                                            isSelected
                                                ? 'border-primary bg-primary/10'
                                                : 'border-border hover:bg-foreground/[0.05]',
                                        )}
                                    >
                                        <span className='fp-icon-tile flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-md'>
                                            <FallbackImg
                                                src={`${base}/image?${new URLSearchParams({ type, version, pack: pack.name })}`}
                                                loading='lazy'
                                                className='h-full w-full object-contain'
                                                fallback={<PackagePlus className='text-muted-foreground h-5 w-5' />}
                                            />
                                        </span>
                                        <span className='min-w-0 flex-1'>
                                            <span className='flex items-center gap-2 text-sm font-medium'>
                                                <span className='truncate'>{pack.display || pack.name}</span>
                                                {isSelected && (
                                                    <Check className='text-primary h-4 w-4 shrink-0' aria-hidden />
                                                )}
                                            </span>
                                            <span className='text-muted-foreground mt-0.5 line-clamp-3 text-xs'>
                                                {plainText(pack.description)}
                                            </span>
                                            {isSelected && conflicts.length > 0 && (
                                                <span className='mt-1 flex items-start gap-1 text-xs text-amber-700 dark:text-amber-400'>
                                                    <AlertTriangle className='mt-0.5 h-3 w-3 shrink-0' aria-hidden />
                                                    {t('minecraftTools.datapacks.incompatible', {
                                                        packs: conflicts.join(', '),
                                                    })}
                                                </span>
                                            )}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    </PageCard>
                ))
            )}

            {canInstall && chosen.length > 0 && (
                <div className='fp-surface-solid sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 shadow-lg'>
                    <span className='text-sm font-medium'>
                        {t('minecraftTools.datapacks.selected', { count: String(chosen.length) })}
                    </span>
                    <div className='flex gap-2'>
                        <Button variant='outline' disabled={installing} onClick={() => setSelected({})}>
                            {t('common.clear')}
                        </Button>
                        <Button loading={installing} disabled={needsWorld && !world} onClick={() => void install()}>
                            <Download className='mr-2 h-4 w-4' />
                            {t('minecraftTools.datapacks.install')}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

function Notice({ children }: { children: React.ReactNode }) {
    return (
        <div className='border-border bg-foreground/[0.03] flex items-start gap-3 rounded-lg border p-3 text-sm'>
            <Info className='text-muted-foreground mt-0.5 h-4 w-4 shrink-0' aria-hidden />
            <p>{children}</p>
        </div>
    );
}
