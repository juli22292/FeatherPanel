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
import { Send } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { Textarea } from '@/components/featherui/Textarea';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

/** Sends a vote to Votifier or NuVotifier on this server, like a voting site does. */
export function VoteTester({ base, ports }: { base: string; ports: number[] }) {
    const { t } = useTranslation();
    const [protocol, setProtocol] = React.useState<'v1' | 'v2'>('v2');
    // Votifier listens on 8192 unless it was changed.
    const [port, setPort] = React.useState(() => String(ports.includes(8192) ? 8192 : (ports[1] ?? ports[0] ?? '')));
    const [player, setPlayer] = React.useState('');
    const [service, setService] = React.useState('');
    const [key, setKey] = React.useState('');
    const [sending, setSending] = React.useState(false);
    const [error, setError] = React.useState<string | null>(null);

    const submit = async (event: React.FormEvent) => {
        event.preventDefault();
        setSending(true);
        setError(null);
        try {
            await axios.post(`${base}/vote`, {
                protocol,
                port: Number(port),
                player: player.trim(),
                service: service.trim(),
                key: key.trim(),
            });
            toast.success(
                protocol === 'v2' ? t('minecraftTools.utils.voteAccepted') : t('minecraftTools.utils.voteSent'),
            );
        } catch (e) {
            setError(getApiErrorMessage(e, t, 'minecraftTools.utils.voteFailed'));
        } finally {
            setSending(false);
        }
    };

    return (
        <PageCard title={t('minecraftTools.utils.voteTitle')} description={t('minecraftTools.utils.voteHint')}>
            <form onSubmit={(event) => void submit(event)} className='space-y-4'>
                <div className='grid gap-4 sm:grid-cols-2'>
                    <Input
                        label={t('minecraftTools.players.name')}
                        value={player}
                        maxLength={17}
                        required
                        onChange={(event) => setPlayer(event.target.value)}
                    />
                    <Input
                        label={t('minecraftTools.utils.voteService')}
                        value={service}
                        maxLength={60}
                        onChange={(event) => setService(event.target.value)}
                    />
                    <Select
                        label={t('minecraftTools.utils.votePort')}
                        value={port}
                        onChange={(event) => setPort(event.target.value)}
                    >
                        {ports.map((item) => (
                            <option key={item} value={item}>
                                {item}
                            </option>
                        ))}
                    </Select>
                    <Select
                        label={t('minecraftTools.utils.voteProtocol')}
                        value={protocol}
                        onChange={(event) => setProtocol(event.target.value as 'v1' | 'v2')}
                    >
                        <option value='v2'>{t('minecraftTools.utils.voteV2')}</option>
                        <option value='v1'>{t('minecraftTools.utils.voteV1')}</option>
                    </Select>
                </div>
                {protocol === 'v2' ? (
                    <Input
                        type='password'
                        autoComplete='off'
                        label={t('minecraftTools.utils.voteToken')}
                        description={t('minecraftTools.utils.voteKeyHint')}
                        value={key}
                        maxLength={255}
                        onChange={(event) => setKey(event.target.value)}
                    />
                ) : (
                    <Textarea
                        label={t('minecraftTools.utils.votePublicKey')}
                        description={t('minecraftTools.utils.voteKeyHint')}
                        className='font-mono text-xs'
                        value={key}
                        maxLength={2000}
                        onChange={(event) => setKey(event.target.value)}
                    />
                )}
                {error && (
                    <p role='alert' className='text-destructive text-sm'>
                        {error}
                    </p>
                )}
                <Button type='submit' loading={sending} disabled={!port}>
                    {!sending && <Send className='mr-2 h-4 w-4' />}
                    {t('minecraftTools.utils.voteSend')}
                </Button>
            </form>
        </PageCard>
    );
}
