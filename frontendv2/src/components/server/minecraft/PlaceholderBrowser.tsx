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
import { Braces, Search } from 'lucide-react';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { ListPagination } from '@/components/featherui/ListPagination';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { useCopy } from '@/components/server/minecraft/TextStudio';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface Expansion {
    name: string;
    url: string | null;
    download: string | null;
    placeholders: { placeholder: string; description: string }[];
}

const PAGE_SIZE = 10;

/** Placeholders of PlaceholderAPI. A click copies one. */
export function PlaceholderBrowser({ base }: { base: string }) {
    const { t } = useTranslation();
    const copy = useCopy();
    const [list, setList] = React.useState<Expansion[] | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);
    const [search, setSearch] = React.useState('');
    const [page, setPage] = React.useState(1);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/placeholders`, { signal: controller.signal })
            .then(({ data }) => {
                setList(data.data.expansions);
                setError(null);
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.utils.loadFailed'));
            });
        return () => controller.abort();
    }, [base, attempt, t]);

    const query = search.trim().toLowerCase();
    const found = React.useMemo(() => {
        if (!list || query === '') return list ?? [];
        return list.flatMap((expansion) => {
            if (expansion.name.toLowerCase().includes(query)) return [expansion];
            const placeholders = expansion.placeholders.filter((item) =>
                `${item.placeholder} ${item.description}`.toLowerCase().includes(query),
            );
            return placeholders.length > 0 ? [{ ...expansion, placeholders }] : [];
        });
    }, [list, query]);

    if (error) return <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />;
    if (!list) return <PageLoading />;
    const pages = Math.max(1, Math.ceil(found.length / PAGE_SIZE));

    return (
        <div className='space-y-4'>
            <Input
                variant='surface'
                aria-label={t('minecraftTools.utils.searchPlaceholders')}
                placeholder={t('minecraftTools.utils.searchPlaceholders')}
                icon={<Search className='h-4 w-4' />}
                value={search}
                onChange={(event) => {
                    setSearch(event.target.value);
                    setPage(1);
                }}
            />
            <p className='text-muted-foreground text-sm'>{t('minecraftTools.utils.placeholdersHint')}</p>
            {found.length === 0 ? (
                <EmptyState title={t('minecraftTools.utils.noPlaceholders')} icon={Braces} />
            ) : (
                found.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE).map((expansion) => (
                    <PageCard
                        key={expansion.name}
                        compact
                        title={expansion.name}
                        description={expansion.download ? `/papi ecloud download ${expansion.download}` : undefined}
                    >
                        <ul className='max-h-72 space-y-1 overflow-auto'>
                            {expansion.placeholders.map((item, index) => (
                                <li key={index}>
                                    <button
                                        type='button'
                                        title={t('common.copy')}
                                        onClick={() => copy(item.placeholder)}
                                        className='hover:bg-foreground/[0.05] focus-visible:ring-primary/30 flex w-full flex-col rounded-md px-2 py-1 text-left focus-visible:ring-2 focus-visible:outline-none sm:flex-row sm:items-baseline sm:gap-3'
                                    >
                                        <span className='font-mono text-xs break-all'>{item.placeholder}</span>
                                        <span className='text-muted-foreground text-xs'>{item.description}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </PageCard>
                ))
            )}
            {pages > 1 && <ListPagination page={page} totalPages={pages} onPageChange={setPage} />}
        </div>
    );
}
