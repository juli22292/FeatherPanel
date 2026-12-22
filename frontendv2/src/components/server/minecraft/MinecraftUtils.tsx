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
import { ErrorState } from '@/components/featherui/ErrorState';
import { PageLoading } from '@/components/featherui/PageLoading';
import { MotdEditor } from '@/components/server/minecraft/MotdEditor';
import { PlaceholderBrowser } from '@/components/server/minecraft/PlaceholderBrowser';
import { TextStudio } from '@/components/server/minecraft/TextStudio';
import { VoteTester } from '@/components/server/minecraft/VoteTester';
import { WorldManager } from '@/components/server/minecraft/WorldManager';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ScrollableTabsList } from '@/components/ui/scrollable-tabs-list';
import { Tabs, TabsContent, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';

export interface UtilsOverview {
    motd: string | null;
    max_players: number;
    has_properties: boolean;
    has_icon: boolean;
    main_world: string;
    worlds: { name: string }[];
    running: boolean;
    ports: number[];
}

export function MinecraftUtils({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-utils`;
    const canRead = hasPermission('file.read-content');
    const [data, setData] = React.useState<UtilsOverview | null>(null);
    const [error, setError] = React.useState<string | null>(null);

    const load = React.useCallback(async () => {
        try {
            const { data: response } = await axios.get(base);
            setData(response.data);
            setError(null);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.utils.loadFailed'));
        }
    }, [base, t]);

    React.useEffect(() => {
        if (canRead) void load();
    }, [load, canRead]);

    // The text tools work without the server; only these tabs wait for it.
    const withData = (render: (overview: UtilsOverview) => React.ReactNode) =>
        error ? <ErrorState message={error} onRetry={() => void load()} /> : data ? render(data) : <PageLoading />;

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.utils.title')}
                description={t('minecraftTools.utils.description')}
            />
            <Tabs defaultValue='text'>
                <ScrollableTabsList>
                    <TabsTrigger value='text'>{t('minecraftTools.utils.text')}</TabsTrigger>
                    {canRead && <TabsTrigger value='motd'>{t('minecraftTools.utils.motd')}</TabsTrigger>}
                    {canRead && <TabsTrigger value='worlds'>{t('minecraftTools.utils.worlds')}</TabsTrigger>}
                    <TabsTrigger value='placeholders'>{t('minecraftTools.utils.placeholders')}</TabsTrigger>
                    {canRead && hasPermission('control.console') && (
                        <TabsTrigger value='vote'>{t('minecraftTools.utils.vote')}</TabsTrigger>
                    )}
                </ScrollableTabsList>
                <TabsContent value='text' className='mt-4'>
                    <TextStudio />
                </TabsContent>
                <TabsContent value='motd' className='mt-4'>
                    {withData((overview) => (
                        <MotdEditor base={base} uuidShort={uuidShort} overview={overview} onSaved={load} />
                    ))}
                </TabsContent>
                <TabsContent value='worlds' className='mt-4'>
                    {withData((overview) => (
                        <WorldManager base={base} uuidShort={uuidShort} overview={overview} onChanged={load} />
                    ))}
                </TabsContent>
                <TabsContent value='placeholders' className='mt-4'>
                    <PlaceholderBrowser base={base} />
                </TabsContent>
                <TabsContent value='vote' className='mt-4'>
                    {withData((overview) => (
                        <VoteTester base={base} ports={overview.ports} />
                    ))}
                </TabsContent>
            </Tabs>
        </div>
    );
}
