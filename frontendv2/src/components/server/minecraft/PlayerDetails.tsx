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
import { Check } from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Dialog, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FallbackImg } from '@/components/ui/fallback-img';
import { Progress } from '@/components/ui/progress';
import { Select } from '@/components/ui/select-native';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';

interface Item {
    slot?: number;
    id: string;
    count: number;
    name: string | null;
    damage: number;
    enchantments: Record<string, number>;
}

type EquipmentSlot = 'head' | 'chest' | 'legs' | 'feet' | 'offhand';

interface Details {
    world: string;
    worlds: string[];
    data: {
        health: number;
        food: number;
        level: number;
        level_progress: number;
        gamemode: 'survival' | 'creative' | 'adventure' | 'spectator';
        position: [number, number, number] | null;
        dimension: string;
        first_played: number | null;
        last_played: number | null;
        inventory: Item[];
        equipment: Partial<Record<EquipmentSlot, Item>>;
        ender_chest: Item[];
    } | null;
    statistics: Record<Statistic, number> | null;
    advancements: { id: string; done: boolean; date: string | null }[];
}

type Statistic =
    | 'playtime_seconds'
    | 'deaths'
    | 'mob_kills'
    | 'player_kills'
    | 'jumps'
    | 'distance_meters'
    | 'blocks_mined'
    | 'items_crafted';

interface PlayerDetailsProps {
    base: string;
    uuid: string;
    name: string | null;
    onClose: () => void;
}

/** Everything the world saved about one player. Read only. */
export function PlayerDetails({ base, uuid, name, onClose }: PlayerDetailsProps) {
    const { t } = useTranslation();
    const [world, setWorld] = React.useState('');
    const [details, setDetails] = React.useState<Details | null>(null);
    const [error, setError] = React.useState<string | null>(null);
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        const controller = new AbortController();
        axios
            .get(`${base}/details`, { params: { uuid, world }, signal: controller.signal })
            .then(({ data }) => {
                setDetails(data.data);
                setError(null);
            })
            .catch((e) => {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'minecraftTools.players.detailsFailed'));
            });
        return () => controller.abort();
    }, [base, uuid, world, attempt, t]);

    const data = details?.data;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()} className='max-w-3xl'>
            <DialogHeader>
                <DialogTitle>{name ?? t('minecraftTools.players.unknownName')}</DialogTitle>
                <DialogDescription className='break-all'>{uuid}</DialogDescription>
            </DialogHeader>
            <div className='max-h-[70dvh] overflow-y-auto pt-4 pr-1'>
                {error ? (
                    <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />
                ) : !details ? (
                    <PageLoading />
                ) : (
                    <Tabs defaultValue='overview'>
                        <div className='flex flex-wrap items-center justify-between gap-3'>
                            <TabsList>
                                <TabsTrigger value='overview'>{t('minecraftTools.players.overview')}</TabsTrigger>
                                <TabsTrigger value='inventory'>{t('minecraftTools.players.inventory')}</TabsTrigger>
                                <TabsTrigger value='advancements'>
                                    {t('minecraftTools.players.advancements')}
                                </TabsTrigger>
                            </TabsList>
                            {details.worlds.length > 1 && (
                                <Select
                                    aria-label={t('minecraftTools.players.world')}
                                    value={details.world}
                                    onChange={(event) => setWorld(event.target.value)}
                                    className='w-40'
                                >
                                    {details.worlds.map((item) => (
                                        <option key={item} value={item}>
                                            {item}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </div>
                        <p className='text-muted-foreground mt-2 text-xs'>{t('minecraftTools.players.savedHint')}</p>
                        <TabsContent value='overview' className='mt-4 space-y-5'>
                            {data ? <Vitals data={data} /> : <NoData />}
                            {details.statistics && <Statistics values={details.statistics} />}
                        </TabsContent>
                        <TabsContent value='inventory' className='mt-4 space-y-5'>
                            {data ? <Inventory data={data} /> : <NoData />}
                        </TabsContent>
                        <TabsContent value='advancements' className='mt-4'>
                            <Advancements list={details.advancements} />
                        </TabsContent>
                    </Tabs>
                )}
            </div>
        </Dialog>
    );
}

function NoData() {
    const { t } = useTranslation();
    return <p className='text-muted-foreground text-sm'>{t('minecraftTools.players.noData')}</p>;
}

function Vitals({ data }: { data: NonNullable<Details['data']> }) {
    const { t, locale } = useTranslation();
    const modes = {
        survival: t('minecraftTools.players.survival'),
        creative: t('minecraftTools.players.creative'),
        adventure: t('minecraftTools.players.adventure'),
        spectator: t('minecraftTools.players.spectator'),
    };
    const facts: [string, React.ReactNode][] = [
        [t('minecraftTools.players.gamemode'), modes[data.gamemode]],
        [t('minecraftTools.players.dimension'), readable(data.dimension)],
        [t('minecraftTools.players.position'), data.position ? data.position.join(' / ') : '-'],
        [
            t('minecraftTools.players.firstPlayed'),
            data.first_played ? formatRelativeTime(data.first_played * 1000, { locale }) : '-',
        ],
        [
            t('minecraftTools.players.lastPlayed'),
            data.last_played ? formatRelativeTime(data.last_played * 1000, { locale }) : '-',
        ],
    ];

    return (
        <>
            <div className='grid gap-4 sm:grid-cols-3'>
                <Meter
                    label={t('minecraftTools.players.health')}
                    value={`${data.health} / 20`}
                    percent={data.health * 5}
                    className='bg-red-500'
                />
                <Meter
                    label={t('minecraftTools.players.food')}
                    value={`${data.food} / 20`}
                    percent={data.food * 5}
                    className='bg-amber-500'
                />
                <Meter
                    label={t('minecraftTools.players.level')}
                    value={String(data.level)}
                    percent={data.level_progress * 100}
                    className='bg-emerald-500'
                />
            </div>
            <Facts items={facts} />
        </>
    );
}

function Meter(props: { label: string; value: string; percent: number; className: string }) {
    return (
        <div className='space-y-1.5'>
            <div className='flex justify-between text-sm'>
                <span className='text-muted-foreground'>{props.label}</span>
                <span className='font-medium tabular-nums'>{props.value}</span>
            </div>
            <Progress value={props.percent} aria-label={props.label} indicatorClassName={props.className} />
        </div>
    );
}

function Facts({ items }: { items: [string, React.ReactNode][] }) {
    return (
        <dl className='grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-3'>
            {items.map(([label, value]) => (
                <div key={label}>
                    <dt className='text-muted-foreground text-xs'>{label}</dt>
                    <dd className='text-sm font-medium break-words'>{value}</dd>
                </div>
            ))}
        </dl>
    );
}

function Statistics({ values }: { values: Record<Statistic, number> }) {
    const { t, locale } = useTranslation();
    const number = new Intl.NumberFormat(locale || 'en');
    const hours = new Intl.NumberFormat(locale || 'en', { maximumFractionDigits: 1 });

    return (
        <section className='space-y-3 border-t pt-4'>
            <h3 className='text-sm font-semibold'>{t('minecraftTools.players.statistics')}</h3>
            <Facts
                items={[
                    [
                        t('minecraftTools.players.playtime'),
                        t('minecraftTools.players.hours', { count: hours.format(values.playtime_seconds / 3600) }),
                    ],
                    [t('minecraftTools.players.deaths'), number.format(values.deaths)],
                    [t('minecraftTools.players.mobKills'), number.format(values.mob_kills)],
                    [t('minecraftTools.players.playerKills'), number.format(values.player_kills)],
                    [t('minecraftTools.players.jumps'), number.format(values.jumps)],
                    [
                        t('minecraftTools.players.distance'),
                        t('minecraftTools.players.kilometers', { count: hours.format(values.distance_meters / 1000) }),
                    ],
                    [t('minecraftTools.players.blocksMined'), number.format(values.blocks_mined)],
                    [t('minecraftTools.players.itemsCrafted'), number.format(values.items_crafted)],
                ]}
            />
        </section>
    );
}

const range = (from: number, count: number) => Array.from({ length: count }, (_, index) => from + index);

function Inventory({ data }: { data: NonNullable<Details['data']> }) {
    const { t } = useTranslation();
    const equipment: [EquipmentSlot, string][] = [
        ['head', t('minecraftTools.players.head')],
        ['chest', t('minecraftTools.players.chest')],
        ['legs', t('minecraftTools.players.legs')],
        ['feet', t('minecraftTools.players.feet')],
        ['offhand', t('minecraftTools.players.offhand')],
    ];

    return (
        <>
            <section className='space-y-2'>
                <h3 className='text-sm font-semibold'>{t('minecraftTools.players.equipment')}</h3>
                <div className='flex flex-wrap gap-3'>
                    {equipment.map(([slot, label]) => (
                        <div key={slot} className='w-14 text-center'>
                            <Slot item={data.equipment[slot]} />
                            <span className='text-muted-foreground mt-1 block truncate text-[11px]'>{label}</span>
                        </div>
                    ))}
                </div>
            </section>
            <section className='space-y-2'>
                <h3 className='text-sm font-semibold'>{t('minecraftTools.players.inventory')}</h3>
                <Grid items={data.inventory} slots={range(9, 27)} />
                <Grid items={data.inventory} slots={range(0, 9)} />
            </section>
            <section className='space-y-2'>
                <h3 className='text-sm font-semibold'>{t('minecraftTools.players.enderChest')}</h3>
                <Grid items={data.ender_chest} slots={range(0, 27)} />
            </section>
        </>
    );
}

function Grid({ items, slots }: { items: Item[]; slots: number[] }) {
    return (
        <div className='grid max-w-xl grid-cols-9 gap-1'>
            {slots.map((slot) => (
                <Slot key={slot} item={items.find((item) => item.slot === slot)} />
            ))}
        </div>
    );
}

const TEXTURES = 'https://assets.mcasset.cloud/latest/assets/minecraft/textures';

function Slot({ item }: { item?: Item }) {
    if (!item) return <div className='bg-foreground/[0.03] border-border/60 aspect-square rounded border' />;
    const [namespace, path] = item.id.includes(':') ? item.id.split(':', 2) : ['minecraft', item.id];
    const vanilla = namespace === 'minecraft';
    const enchantments = Object.entries(item.enchantments).map(([id, level]) => `${readable(id)} ${level}`);
    const title = [item.name, readable(item.id), ...enchantments].filter(Boolean).join('\n');
    const letters = <span className='line-clamp-2 px-0.5 text-[9px] leading-tight break-all'>{readable(item.id)}</span>;

    return (
        <div
            title={title}
            role='img'
            aria-label={`${item.count} × ${title.replaceAll('\n', ', ')}`}
            className={`bg-foreground/[0.03] relative flex aspect-square items-center justify-center overflow-hidden rounded border text-center ${enchantments.length > 0 ? 'border-primary/50' : 'border-border/60'}`}
        >
            {/* Items first, then blocks. Everything else shows its name. */}
            <FallbackImg
                src={vanilla ? `${TEXTURES}/item/${path}.png` : null}
                loading='lazy'
                referrerPolicy='no-referrer'
                className='h-3/4 w-3/4 object-contain [image-rendering:pixelated]'
                fallback={
                    <FallbackImg
                        src={vanilla ? `${TEXTURES}/block/${path}.png` : null}
                        loading='lazy'
                        referrerPolicy='no-referrer'
                        className='h-3/4 w-3/4 object-contain [image-rendering:pixelated]'
                        fallback={letters}
                    />
                }
            />
            {item.count > 1 && (
                <span className='bg-background/80 absolute right-0.5 bottom-0.5 rounded px-0.5 text-[10px] leading-tight font-semibold tabular-nums'>
                    {item.count}
                </span>
            )}
        </div>
    );
}

function Advancements({ list }: { list: Details['advancements'] }) {
    const { t } = useTranslation();
    if (list.length === 0) {
        return <p className='text-muted-foreground text-sm'>{t('minecraftTools.players.noAdvancements')}</p>;
    }
    const done = list.filter((item) => item.done).length;

    return (
        <div className='space-y-3'>
            <p className='text-sm font-medium'>
                {t('minecraftTools.players.advancementCount', { count: String(done) })}
            </p>
            <ul className='grid gap-2 sm:grid-cols-2'>
                {list.map((item) => (
                    <li key={item.id} className='flex items-center gap-2 rounded-md border px-3 py-2 text-sm'>
                        <Check
                            className={item.done ? 'h-4 w-4 shrink-0 text-emerald-500' : 'h-4 w-4 shrink-0 opacity-20'}
                            aria-hidden
                        />
                        <span className='min-w-0'>
                            <span className='block truncate'>{readable(item.id)}</span>
                            <span className='text-muted-foreground block text-xs'>
                                {item.done && item.date
                                    ? item.date.slice(0, 10)
                                    : t('minecraftTools.players.inProgress')}
                            </span>
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** minecraft:story/mine_stone => Mine stone */
function readable(id: string): string {
    const text = (id.split(':').pop() ?? id).split('/').pop()?.replaceAll('_', ' ') ?? id;
    return text.charAt(0).toUpperCase() + text.slice(1);
}
