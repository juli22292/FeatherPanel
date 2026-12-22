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
import { MoreHorizontal, Plus, RefreshCw, Search, User, Users } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Input } from '@/components/featherui/Input';
import { ListPagination } from '@/components/featherui/ListPagination';
import { PageCard } from '@/components/featherui/PageCard';
import { PageLoading } from '@/components/featherui/PageLoading';
import { StatBand } from '@/components/featherui/StatBand';
import { PlayerDetails } from '@/components/server/minecraft/PlayerDetails';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { FallbackImg } from '@/components/ui/fallback-img';
import { Select } from '@/components/ui/select-native';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';

export interface Player {
    uuid: string | null;
    name: string | null;
    online: boolean;
    op: boolean;
    whitelisted: boolean;
    banned: boolean;
    ban_reason: string | null;
    last_seen: number | null;
}

interface PlayerList {
    players: Player[];
    total: number;
    banned_ips: { ip: string; reason: string | null }[];
    whitelist: boolean;
    running: boolean;
    online: number;
    max_players: number;
    proxy: boolean;
}

type Filter = 'all' | 'online' | 'op' | 'whitelisted' | 'banned';
type Action =
    | 'op'
    | 'deop'
    | 'whitelist-add'
    | 'whitelist-remove'
    | 'whitelist-on'
    | 'whitelist-off'
    | 'ban'
    | 'pardon'
    | 'ban-ip'
    | 'pardon-ip'
    | 'kick'
    | 'message'
    | 'teleport'
    | 'gamemode';

/** An action that asks for something first. */
interface Prompt {
    action: Action;
    name?: string;
}

const PAGE_SIZE = 25;
const GAMEMODES = ['survival', 'creative', 'adventure', 'spectator'] as const;

export function PlayerManager({ uuidShort }: { uuidShort: string }) {
    const { t, locale } = useTranslation();
    const { hasPermission } = useServerPermissions(uuidShort);
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/minecraft-players`;

    const [data, setData] = React.useState<PlayerList | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [refreshing, setRefreshing] = React.useState(false);
    const [filter, setFilter] = React.useState<Filter>('all');
    const [search, setSearch] = React.useState('');
    const [page, setPage] = React.useState(1);
    const [busy, setBusy] = React.useState(false);
    const [prompt, setPrompt] = React.useState<Prompt | null>(null);
    const [selected, setSelected] = React.useState<Player | null>(null);

    const load = React.useCallback(async () => {
        setRefreshing(true);
        try {
            const { data: response } = await axios.get(base);
            setData(response.data);
            setError(null);
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.players.loadFailed'));
        } finally {
            setRefreshing(false);
        }
    }, [base, t]);

    React.useEffect(() => {
        void load();
    }, [load]);

    if (error && !data) return <ErrorState message={error} onRetry={() => void load()} />;
    if (!data) return <PageLoading />;

    // A running server gets commands, a stopped one changed files.
    const canAct = hasPermission(data.running ? 'control.console' : 'file.update');

    const run = async (action: Action, values: { name?: string; ip?: string; text?: string } = {}) => {
        setBusy(true);
        try {
            const { data: response } = await axios.post(`${base}/action`, { action, ...values });
            toast.success(
                response.data.live ? t('minecraftTools.players.sent') : t('minecraftTools.players.savedOffline'),
            );
            // The server needs a moment to write its lists.
            if (response.data.live) await new Promise((resolve) => setTimeout(resolve, 1200));
            await load();
            return true;
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'minecraftTools.players.actionFailed'));
            return false;
        } finally {
            setBusy(false);
        }
    };

    const query = search.trim().toLowerCase();
    const matching = data.players.filter(
        (player) =>
            (filter === 'all' || player[filter]) &&
            (query === '' || player.name?.toLowerCase().includes(query) || player.uuid?.includes(query)),
    );
    const pages = Math.max(1, Math.ceil(matching.length / PAGE_SIZE));
    const shown = matching.slice((Math.min(page, pages) - 1) * PAGE_SIZE, Math.min(page, pages) * PAGE_SIZE);
    const count = (key: 'op' | 'whitelisted' | 'banned') => String(data.players.filter((player) => player[key]).length);
    const show = (value: Filter) => () => {
        setFilter((current) => (current === value ? 'all' : value));
        setPage(1);
    };

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('minecraftTools.players.title')}
                description={t('minecraftTools.players.description')}
                actions={
                    <Button variant='outline' size='sm' loading={refreshing} onClick={() => void load()}>
                        {!refreshing && <RefreshCw className='mr-2 h-4 w-4' />}
                        {t('common.refresh')}
                    </Button>
                }
            />
            {data.proxy && (
                <p role='note' className='rounded-lg border border-amber-500/25 bg-amber-500/10 p-4 text-sm'>
                    {t('minecraftTools.players.proxy')}
                </p>
            )}
            <StatBand
                items={[
                    {
                        key: 'online',
                        label: t('minecraftTools.players.online'),
                        value: data.running ? `${data.online} / ${data.max_players}` : '0',
                        sub: data.running ? undefined : t('minecraftTools.players.serverOffline'),
                        onClick: show('online'),
                        active: filter === 'online',
                    },
                    {
                        key: 'ops',
                        label: t('minecraftTools.players.operators'),
                        value: count('op'),
                        onClick: show('op'),
                        active: filter === 'op',
                    },
                    {
                        key: 'whitelist',
                        label: t('minecraftTools.players.whitelist'),
                        value: count('whitelisted'),
                        onClick: show('whitelisted'),
                        active: filter === 'whitelisted',
                    },
                    {
                        key: 'banned',
                        label: t('minecraftTools.players.banned'),
                        value: count('banned'),
                        onClick: show('banned'),
                        active: filter === 'banned',
                    },
                ]}
            />

            <PageCard
                title={t('minecraftTools.players.listTitle', { count: String(matching.length) })}
                description={
                    data.running ? t('minecraftTools.players.listHint') : t('minecraftTools.players.listHintOffline')
                }
                action={
                    canAct && (
                        <Button size='sm' onClick={() => setPrompt({ action: 'whitelist-add' })}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('minecraftTools.players.addPlayer')}
                        </Button>
                    )
                }
            >
                <div className='mb-4 grid gap-3 sm:grid-cols-[1fr_14rem]'>
                    <Input
                        aria-label={t('minecraftTools.players.search')}
                        placeholder={t('minecraftTools.players.search')}
                        icon={<Search className='h-4 w-4' />}
                        value={search}
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setPage(1);
                        }}
                    />
                    <Select
                        aria-label={t('minecraftTools.players.filter')}
                        value={filter}
                        onChange={(event) => {
                            setFilter(event.target.value as Filter);
                            setPage(1);
                        }}
                    >
                        <option value='all'>{t('minecraftTools.players.all')}</option>
                        <option value='online'>{t('minecraftTools.players.online')}</option>
                        <option value='op'>{t('minecraftTools.players.operators')}</option>
                        <option value='whitelisted'>{t('minecraftTools.players.whitelist')}</option>
                        <option value='banned'>{t('minecraftTools.players.banned')}</option>
                    </Select>
                </div>
                {shown.length === 0 ? (
                    <EmptyState
                        title={t('minecraftTools.players.empty')}
                        description={t('minecraftTools.players.emptyHint')}
                        icon={Users}
                    />
                ) : (
                    <ul className='divide-border/50 divide-y' data-testid='players'>
                        {shown.map((player) => (
                            <li
                                key={player.uuid ?? player.name}
                                className='flex items-center gap-3 py-2.5 first:pt-0 last:pb-0'
                            >
                                <button
                                    type='button'
                                    disabled={!player.uuid}
                                    onClick={() => setSelected(player)}
                                    className='focus-visible:ring-primary/30 flex min-w-0 flex-1 items-center gap-3 rounded-md text-left focus-visible:ring-2 focus-visible:outline-none'
                                >
                                    <PlayerHead player={player} />
                                    <span className='min-w-0'>
                                        <span className='flex flex-wrap items-center gap-1.5'>
                                            <span className='truncate text-sm font-medium'>
                                                {player.name ?? t('minecraftTools.players.unknownName')}
                                            </span>
                                            {player.online && (
                                                <Badge className='bg-emerald-500/10 text-emerald-600'>
                                                    {t('minecraftTools.players.onlineBadge')}
                                                </Badge>
                                            )}
                                            {player.op && (
                                                <Badge variant='outline'>{t('minecraftTools.players.opBadge')}</Badge>
                                            )}
                                            {player.whitelisted && (
                                                <Badge variant='outline'>
                                                    {t('minecraftTools.players.whitelistBadge')}
                                                </Badge>
                                            )}
                                            {player.banned && (
                                                <Badge variant='destructive'>
                                                    {t('minecraftTools.players.bannedBadge')}
                                                </Badge>
                                            )}
                                        </span>
                                        <span className='text-muted-foreground block truncate text-xs'>
                                            {player.banned && player.ban_reason
                                                ? player.ban_reason
                                                : player.last_seen && !player.online
                                                  ? t('minecraftTools.players.lastSeen', {
                                                        time: formatRelativeTime(player.last_seen * 1000, { locale }),
                                                    })
                                                  : player.uuid}
                                        </span>
                                    </span>
                                </button>
                                {canAct && player.name && (
                                    <PlayerMenu
                                        player={player}
                                        busy={busy}
                                        onRun={(action) => void run(action, { name: player.name ?? '' })}
                                        onPrompt={(action) => setPrompt({ action, name: player.name ?? '' })}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {pages > 1 && <ListPagination page={Math.min(page, pages)} totalPages={pages} onPageChange={setPage} />}
            </PageCard>

            <PageCard
                title={t('minecraftTools.players.access')}
                description={t('minecraftTools.players.accessHint')}
                action={
                    canAct && (
                        <Button size='sm' variant='outline' onClick={() => setPrompt({ action: 'ban-ip' })}>
                            {t('minecraftTools.players.banIp')}
                        </Button>
                    )
                }
            >
                <div className='flex items-start justify-between gap-4'>
                    <div>
                        <p id='mc-whitelist' className='text-sm font-medium'>
                            {t('minecraftTools.players.whitelistOn')}
                        </p>
                        <p className='text-muted-foreground text-sm'>{t('minecraftTools.players.whitelistHint')}</p>
                    </div>
                    <Switch
                        aria-labelledby='mc-whitelist'
                        checked={data.whitelist}
                        disabled={!canAct || busy}
                        onCheckedChange={(on) => void run(on ? 'whitelist-on' : 'whitelist-off')}
                    />
                </div>
                {data.banned_ips.length > 0 && (
                    <ul className='divide-border/50 mt-4 divide-y border-t'>
                        {data.banned_ips.map((entry) => (
                            <li key={entry.ip} className='flex items-center justify-between gap-3 py-2.5 last:pb-0'>
                                <div className='min-w-0'>
                                    <p className='font-mono text-sm'>{entry.ip}</p>
                                    <p className='text-muted-foreground truncate text-xs'>{entry.reason}</p>
                                </div>
                                {canAct && (
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        disabled={busy}
                                        onClick={() => void run('pardon-ip', { ip: entry.ip })}
                                    >
                                        {t('minecraftTools.players.unban')}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </PageCard>

            {prompt && (
                <ActionDialog
                    prompt={prompt}
                    running={data.running}
                    busy={busy}
                    onRun={async (action, values) => {
                        if (await run(action, values)) setPrompt(null);
                    }}
                    onClose={() => setPrompt(null)}
                />
            )}
            {selected?.uuid && (
                <PlayerDetails
                    key={selected.uuid}
                    base={base}
                    uuid={selected.uuid}
                    name={selected.name}
                    onClose={() => setSelected(null)}
                />
            )}
        </div>
    );
}

export function PlayerHead({ player }: { player: Pick<Player, 'name' | 'uuid'> }) {
    return (
        <span className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-md'>
            <FallbackImg
                src={player.name ? `https://minotar.net/avatar/${encodeURIComponent(player.name)}/36` : null}
                loading='lazy'
                referrerPolicy='no-referrer'
                className='h-full w-full object-cover'
                fallback={<User className='text-muted-foreground h-4 w-4' />}
            />
        </span>
    );
}

interface PlayerMenuProps {
    player: Player;
    busy: boolean;
    onRun: (action: Action) => void;
    onPrompt: (action: Action) => void;
}

function PlayerMenu({ player, busy, onRun, onPrompt }: PlayerMenuProps) {
    const { t } = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                as={Button}
                variant='ghost'
                size='icon'
                disabled={busy}
                aria-label={t('minecraftTools.players.actionsFor', { name: player.name ?? '' })}
            >
                <MoreHorizontal className='h-4 w-4' />
            </DropdownMenuTrigger>
            <DropdownMenuContent>
                {player.online && (
                    <>
                        <DropdownMenuItem onClick={() => onPrompt('message')}>
                            {t('minecraftTools.players.message')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onClick={() => onPrompt('teleport')}>
                            {t('minecraftTools.players.teleport')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onClick={() => onPrompt('gamemode')}>
                            {t('minecraftTools.players.gamemode')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onClick={() => onPrompt('kick')}>
                            {t('minecraftTools.players.kick')}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                    </>
                )}
                <DropdownMenuItem onClick={() => onRun(player.op ? 'deop' : 'op')}>
                    {player.op ? t('minecraftTools.players.deop') : t('minecraftTools.players.op')}
                </DropdownMenuItem>
                <DropdownMenuItem onClick={() => onRun(player.whitelisted ? 'whitelist-remove' : 'whitelist-add')}>
                    {player.whitelisted
                        ? t('minecraftTools.players.whitelistRemove')
                        : t('minecraftTools.players.whitelistAdd')}
                </DropdownMenuItem>
                <DropdownMenuItem onClick={() => (player.banned ? onRun('pardon') : onPrompt('ban'))}>
                    {player.banned ? t('minecraftTools.players.unban') : t('minecraftTools.players.ban')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

interface ActionDialogProps {
    prompt: Prompt;
    running: boolean;
    busy: boolean;
    onRun: (action: Action, values: { name?: string; ip?: string; text?: string }) => Promise<void>;
    onClose: () => void;
}

/** Asks for the reason, message, target or name an action needs. */
function ActionDialog({ prompt, running, busy, onRun, onClose }: ActionDialogProps) {
    const { t } = useTranslation();
    const [action, setAction] = React.useState(prompt.action);
    const [name, setName] = React.useState(prompt.name ?? '');
    const [ip, setIp] = React.useState('');
    const [text, setText] = React.useState(prompt.action === 'gamemode' ? 'survival' : '');
    const isNew = prompt.name === undefined && prompt.action !== 'ban-ip';
    const needsReason = ['ban', 'ban-ip', 'kick'].includes(action);

    const titles: Partial<Record<Action, string>> = {
        ban: t('minecraftTools.players.banTitle', { name }),
        kick: t('minecraftTools.players.kickTitle', { name }),
        message: t('minecraftTools.players.messageTitle', { name }),
        teleport: t('minecraftTools.players.teleportTitle', { name }),
        gamemode: t('minecraftTools.players.gamemodeTitle', { name }),
        'ban-ip': t('minecraftTools.players.banIp'),
    };
    const modes: Record<(typeof GAMEMODES)[number], string> = {
        survival: t('minecraftTools.players.survival'),
        creative: t('minecraftTools.players.creative'),
        adventure: t('minecraftTools.players.adventure'),
        spectator: t('minecraftTools.players.spectator'),
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        void onRun(action, action === 'ban-ip' ? { ip: ip.trim(), text } : { name: name.trim(), text });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <form onSubmit={submit}>
                <DialogHeader>
                    <DialogTitle>{isNew ? t('minecraftTools.players.addPlayer') : titles[action]}</DialogTitle>
                    <DialogDescription>
                        {running ? t('minecraftTools.players.liveHint') : t('minecraftTools.players.offlineHint')}
                    </DialogDescription>
                </DialogHeader>
                <div className='space-y-4 py-4'>
                    {isNew && (
                        <>
                            <Input
                                label={t('minecraftTools.players.name')}
                                value={name}
                                maxLength={17}
                                required
                                onChange={(event) => setName(event.target.value)}
                            />
                            <Select
                                label={t('minecraftTools.players.whatToDo')}
                                value={action}
                                onChange={(event) => setAction(event.target.value as Action)}
                            >
                                <option value='whitelist-add'>{t('minecraftTools.players.whitelistAdd')}</option>
                                <option value='op'>{t('minecraftTools.players.op')}</option>
                                <option value='ban'>{t('minecraftTools.players.ban')}</option>
                            </Select>
                        </>
                    )}
                    {action === 'ban-ip' && (
                        <Input
                            label={t('minecraftTools.players.ip')}
                            value={ip}
                            maxLength={45}
                            required
                            onChange={(event) => setIp(event.target.value)}
                        />
                    )}
                    {needsReason && (
                        <Input
                            label={t('minecraftTools.players.reason')}
                            value={text}
                            maxLength={200}
                            onChange={(event) => setText(event.target.value)}
                        />
                    )}
                    {action === 'message' && (
                        <Input
                            label={t('minecraftTools.players.message')}
                            value={text}
                            maxLength={200}
                            required
                            onChange={(event) => setText(event.target.value)}
                        />
                    )}
                    {action === 'teleport' && (
                        <Input
                            label={t('minecraftTools.players.target')}
                            description={t('minecraftTools.players.targetHint')}
                            placeholder='0 80 0'
                            value={text}
                            maxLength={60}
                            required
                            onChange={(event) => setText(event.target.value)}
                        />
                    )}
                    {action === 'gamemode' && (
                        <Select
                            label={t('minecraftTools.players.gamemode')}
                            value={text}
                            onChange={(event) => setText(event.target.value)}
                        >
                            {GAMEMODES.map((mode) => (
                                <option key={mode} value={mode}>
                                    {modes[mode]}
                                </option>
                            ))}
                        </Select>
                    )}
                </div>
                <DialogFooter>
                    <Button type='button' variant='outline' onClick={onClose} disabled={busy}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type='submit'
                        loading={busy}
                        variant={['ban', 'ban-ip'].includes(action) ? 'destructive' : 'default'}
                    >
                        {t('minecraftTools.players.confirm')}
                    </Button>
                </DialogFooter>
            </form>
        </Dialog>
    );
}
