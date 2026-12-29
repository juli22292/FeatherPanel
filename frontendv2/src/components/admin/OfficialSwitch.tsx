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

import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Undo2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateInTz } from '@/lib/dateUtils';
import type { OfficialStatus } from '@/types/license';

const endpoint = '/api/admin/license/official';
const CONFIRMATION = 'FeatherPanel';
const docs =
    'https://github.com/juli22292/FeatherPanel/blob/main/docs/updates.md#zum-offiziellen-featherpanel-wechseln';

const blockedKeys = {
    issuer: 'license.official.blockedIssuer',
    updater_missing: 'license.official.blockedMissing',
    updater_outdated: 'license.official.blockedOutdated',
} as const;

const lostKeys = {
    reverse_proxies: 'license.official.lostReverseProxies',
    subdomain_requests: 'license.official.lostSubdomainRequests',
    address_subdomains: 'license.official.lostAddressSubdomains',
    guest_access: 'license.official.lostGuestAccess',
} as const;

/** Moves this panel to the official FeatherPanel release. Only the operator can start it. */
export default function OfficialSwitch() {
    const { t } = useTranslation();
    const [status, setStatus] = useState<OfficialStatus>();
    const [open, setOpen] = useState(false);
    const [confirmation, setConfirmation] = useState('');
    const [starting, setStarting] = useState(false);
    const [moving, setMoving] = useState(false);
    const [error, setError] = useState<string>();

    const load = useCallback(async (signal?: AbortSignal) => {
        try {
            const { data } = await axios.get<{ data: OfficialStatus }>(endpoint, { signal });
            setStatus(data.data);
            setMoving(data.data.busy && data.data.last?.result === 'running');
        } catch (err) {
            // The official release does not know this address: the move is done.
            if (axios.isAxiosError(err) && err.response?.status === 404) {
                // A full load, because a different frontend answers now.
                // eslint-disable-next-line @next/next/no-location-assign-relative-destination
                window.location.assign('/');
            }
        }
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [load]);

    useEffect(() => {
        if (!moving) return;
        const controller = new AbortController();
        const timer = window.setInterval(() => void load(controller.signal), 5000);
        return () => {
            controller.abort();
            window.clearInterval(timer);
        };
    }, [moving, load]);

    async function start() {
        setStarting(true);
        setError(undefined);
        try {
            await axios.post(endpoint, { confirm: confirmation });
            setMoving(true);
            setConfirmation('');
        } catch (err) {
            setError(getApiErrorMessage(err, t, 'license.official.startFailed'));
        } finally {
            setStarting(false);
        }
    }

    if (!status) return null;

    const lost = (Object.keys(lostKeys) as (keyof typeof lostKeys)[]).filter((key) => status.lost[key] > 0);

    return (
        <PageCard
            id='official'
            title={t('license.official.title')}
            description={t('license.official.description')}
            icon={Undo2}
            variant={status.notice ? 'warning' : 'default'}
        >
            <div className='space-y-4 text-sm' data-testid='official-switch'>
                {status.notice && (
                    <div className='space-y-1'>
                        <p className='font-semibold'>
                            {t('license.official.noticeFrom', {
                                date: formatDateInTz(new Date(status.notice.at * 1000)),
                            })}
                        </p>
                        <p className='text-muted-foreground break-words whitespace-pre-line'>{status.notice.reason}</p>
                    </div>
                )}

                {moving ? (
                    <p role='status' className='font-semibold'>
                        {t('license.official.running')}
                    </p>
                ) : status.blocked ? (
                    <p className='text-muted-foreground'>
                        {t(blockedKeys[status.blocked])}{' '}
                        {status.blocked !== 'issuer' && (
                            <a href={docs} className='text-primary underline' target='_blank' rel='noreferrer'>
                                {t('license.official.guide')}
                            </a>
                        )}
                    </p>
                ) : (
                    <>
                        {(status.last?.result === 'failed' || status.last?.result === 'broken') && (
                            <div role='alert' className='text-destructive space-y-1'>
                                <p className='font-semibold'>{t('license.official.failed')}</p>
                                {status.last.error && <p className='break-words'>{status.last.error}</p>}
                            </div>
                        )}
                        {!open ? (
                            <Button type='button' variant='outline' onClick={() => setOpen(true)}>
                                {t('license.official.prepare')}
                            </Button>
                        ) : (
                            <form
                                className='space-y-4'
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    if (confirmation === CONFIRMATION) void start();
                                }}
                            >
                                <div className='space-y-1'>
                                    <p className='font-semibold'>{t('license.official.keepsTitle')}</p>
                                    <p className='text-muted-foreground'>{t('license.official.keeps')}</p>
                                </div>
                                <div className='space-y-1'>
                                    <p className='font-semibold'>{t('license.official.resetTitle')}</p>
                                    <p className='text-muted-foreground'>{t('license.official.reset')}</p>
                                    {lost.length > 0 && (
                                        <ul className='list-inside list-disc'>
                                            {lost.map((key) => (
                                                <li key={key}>
                                                    {t(lostKeys[key], { count: String(status.lost[key]) })}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                                <p className='text-muted-foreground'>
                                    {t('license.official.process', { version: status.upstream })}
                                </p>
                                <Input
                                    label={t('license.official.confirm', { word: CONFIRMATION })}
                                    value={confirmation}
                                    onChange={(event) => setConfirmation(event.target.value)}
                                    autoComplete='off'
                                    spellCheck={false}
                                    error={error}
                                    data-testid='official-confirm'
                                />
                                <div className='flex flex-wrap gap-3'>
                                    <Button
                                        type='submit'
                                        variant='destructive'
                                        loading={starting}
                                        disabled={starting || confirmation !== CONFIRMATION}
                                    >
                                        {t('license.official.start')}
                                    </Button>
                                    <Button
                                        type='button'
                                        variant='outline'
                                        disabled={starting}
                                        onClick={() => {
                                            setOpen(false);
                                            setConfirmation('');
                                            setError(undefined);
                                        }}
                                    >
                                        {t('common.cancel')}
                                    </Button>
                                </div>
                            </form>
                        )}
                    </>
                )}
            </div>
        </PageCard>
    );
}
