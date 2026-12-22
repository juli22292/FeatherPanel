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

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import axios from 'axios';
import { AlertTriangle, Globe, Server } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Checkbox } from '@/components/ui/checkbox';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { minecraftToolPage, pluginSourceName, type MinecraftTool } from '@/lib/minecraftTools';
import Permissions from '@/lib/permissions';

type SpellMode = 'auto' | 'all' | 'selected';

interface ToolSettings {
    enabled: boolean;
    spell_mode: SpellMode;
    spell_ids: number[];
    providers?: string[];
}

interface ToolsResponse {
    settings: Record<MinecraftTool, ToolSettings>;
    spells: { id: number; name: string; minecraft: boolean; modded: boolean }[];
    /** Sources by tool; tools without a choice are missing. */
    providers: Partial<Record<MinecraftTool, string[]>>;
    curseforge_key_set: boolean;
    legacy_addons: string[];
}

const ENDPOINT = '/api/admin/minecraft-tools';
const LEGACY_ADDON: Partial<Record<MinecraftTool, string>> = {
    plugins: 'minecraftpluginmanger',
    datapacks: 'minecraftdatapackinstaller',
};

const toggle = <T,>(list: T[], value: T, on: boolean) => (on ? [...list, value] : list.filter((v) => v !== value));

/** Admin settings of one built-in Minecraft tool: on/off, its servers and (where there is a choice) its sources. */
export function MinecraftToolSettings({ tool }: { tool: MinecraftTool }) {
    const { t } = useTranslation();
    const { hasPermission } = useSession();
    const canEdit = hasPermission(Permissions.ADMIN_SETTINGS_EDIT) || hasPermission(Permissions.ADMIN_ROOT);
    const page = minecraftToolPage(tool);

    const [data, setData] = useState<ToolsResponse | null>(null);
    const [form, setForm] = useState<ToolSettings | null>(null);
    const [apiKey, setApiKey] = useState('');
    const [removeKey, setRemoveKey] = useState(false);
    const [filter, setFilter] = useState('');
    const [loadError, setLoadError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const load = useCallback(async () => {
        setLoadError(null);
        try {
            const { data: response } = await axios.get<{ data: ToolsResponse }>(ENDPOINT);
            setData(response.data);
            setForm(response.data.settings[tool]);
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'minecraftTools.admin.loadFailed'));
        }
    }, [t, tool]);

    useEffect(() => {
        void load();
    }, [load]);

    const sources = data?.providers[tool];
    const legacyAddon = LEGACY_ADDON[tool];

    const change = (patch: Partial<ToolSettings>) =>
        setForm((current) => (current ? { ...current, ...patch } : current));

    async function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!form || !canEdit || saving) return;
        if (form.spell_mode === 'selected' && form.spell_ids.length === 0) {
            toast.error(t('minecraftTools.admin.pickSpells'));
            return;
        }
        const key = removeKey ? '' : apiKey.trim() || undefined;
        setSaving(true);
        try {
            const { data: response } = await axios.put<{
                data: Pick<ToolsResponse, 'settings' | 'curseforge_key_set'>;
            }>(`${ENDPOINT}/${tool}`, {
                ...form,
                ...(sources && key !== undefined ? { curseforge_api_key: key } : {}),
            });
            setForm(response.data.settings[tool]);
            setData((current) => (current ? { ...current, ...response.data } : current));
            setApiKey('');
            setRemoveKey(false);
            toast.success(t('minecraftTools.admin.saved'));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'minecraftTools.admin.saveFailed'));
        } finally {
            setSaving(false);
        }
    }

    const header = <PageHeader title={t(page.adminLabel)} description={t(page.adminDescription)} icon={page.icon} />;

    if (loadError) {
        return (
            <div className='space-y-6'>
                {header}
                <ErrorState message={loadError} onRetry={() => void load()} />
            </div>
        );
    }
    if (!data || !form) {
        return (
            <div className='space-y-6'>
                {header}
                <PageLoading />
            </div>
        );
    }

    const query = filter.trim().toLowerCase();
    const spells = query ? data.spells.filter((spell) => spell.name.toLowerCase().includes(query)) : data.spells;
    const disabled = !canEdit || saving;

    return (
        <div className='space-y-6'>
            {header}

            {legacyAddon && data.legacy_addons.includes(legacyAddon) && (
                <div className='flex items-start gap-3 rounded-lg border border-amber-500/25 bg-amber-500/10 p-4 text-sm'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400' aria-hidden />
                    <p>{t('minecraftTools.admin.legacy')}</p>
                </div>
            )}

            <form onSubmit={(event) => void save(event)} className='space-y-6' data-fp-save-shortcut>
                <PageCard title={t('minecraftTools.admin.general')} icon={Server}>
                    <div className='space-y-5'>
                        <div className='flex items-start justify-between gap-4'>
                            <div>
                                <p id='mc-tool-enabled' className='text-sm font-medium'>
                                    {t('minecraftTools.admin.enabled')}
                                </p>
                                <p className='text-muted-foreground text-sm'>{t('minecraftTools.admin.enabledHint')}</p>
                            </div>
                            <Switch
                                aria-labelledby='mc-tool-enabled'
                                checked={form.enabled}
                                disabled={disabled}
                                onCheckedChange={(enabled) => change({ enabled })}
                            />
                        </div>
                        <Select
                            label={t('minecraftTools.admin.servers')}
                            value={form.spell_mode}
                            disabled={disabled}
                            onChange={(event) => change({ spell_mode: event.target.value as SpellMode })}
                        >
                            <option value='auto'>{t('minecraftTools.admin.modeAuto')}</option>
                            <option value='all'>{t('minecraftTools.admin.modeAll')}</option>
                            <option value='selected'>{t('minecraftTools.admin.modeSelected')}</option>
                        </Select>
                        {form.spell_mode === 'auto' && (
                            <p className='text-muted-foreground text-sm'>
                                {tool === 'mods'
                                    ? t('minecraftTools.admin.autoHintMods', {
                                          count: String(data.spells.filter((spell) => spell.modded).length),
                                      })
                                    : t('minecraftTools.admin.autoHint', {
                                          count: String(data.spells.filter((spell) => spell.minecraft).length),
                                      })}
                            </p>
                        )}
                        {form.spell_mode === 'selected' && (
                            <div className='space-y-3'>
                                <Input
                                    label={t('minecraftTools.admin.filterSpells')}
                                    value={filter}
                                    onChange={(event) => setFilter(event.target.value)}
                                />
                                <div className='border-border grid max-h-72 gap-2 overflow-auto rounded-md border p-3 sm:grid-cols-2'>
                                    {spells.map((spell) => (
                                        <label key={spell.id} className='flex min-w-0 items-center gap-2 text-sm'>
                                            <Checkbox
                                                aria-label={spell.name}
                                                checked={form.spell_ids.includes(spell.id)}
                                                disabled={disabled}
                                                onCheckedChange={(on) =>
                                                    change({ spell_ids: toggle(form.spell_ids, spell.id, on) })
                                                }
                                            />
                                            <span className='truncate'>{spell.name}</span>
                                        </label>
                                    ))}
                                    {spells.length === 0 && (
                                        <p className='text-muted-foreground text-sm'>
                                            {t('minecraftTools.admin.noSpells')}
                                        </p>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                </PageCard>

                {sources && (
                    <PageCard
                        title={t('minecraftTools.admin.sources')}
                        description={t('minecraftTools.admin.sourcesHint')}
                        icon={Globe}
                    >
                        <div className='space-y-5'>
                            <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-3'>
                                {sources.map((provider) => (
                                    <label key={provider} className='flex items-center gap-2 text-sm font-medium'>
                                        <Checkbox
                                            aria-label={pluginSourceName(provider)}
                                            checked={form.providers?.includes(provider) ?? false}
                                            disabled={disabled}
                                            onCheckedChange={(on) =>
                                                change({ providers: toggle(form.providers ?? [], provider, on) })
                                            }
                                        />
                                        {pluginSourceName(provider)}
                                    </label>
                                ))}
                            </div>
                            <Input
                                type='password'
                                autoComplete='off'
                                label={t('minecraftTools.admin.apiKey')}
                                description={t(
                                    data.curseforge_key_set
                                        ? 'minecraftTools.admin.apiKeySet'
                                        : 'minecraftTools.admin.apiKeyHint',
                                )}
                                value={apiKey}
                                maxLength={255}
                                disabled={disabled || removeKey}
                                onChange={(event) => setApiKey(event.target.value)}
                            />
                            {data.curseforge_key_set && (
                                <label className='flex items-center gap-2 text-sm'>
                                    <Checkbox
                                        aria-label={t('minecraftTools.admin.apiKeyRemove')}
                                        checked={removeKey}
                                        disabled={disabled}
                                        onCheckedChange={setRemoveKey}
                                    />
                                    {t('minecraftTools.admin.apiKeyRemove')}
                                </label>
                            )}
                        </div>
                    </PageCard>
                )}

                {canEdit && (
                    <Button type='submit' loading={saving}>
                        {t('common.saveChanges')}
                    </Button>
                )}
            </form>
        </div>
    );
}
