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
import { Copy, GitBranch, KeySquare, ListChecks, MonitorCog, Stamp } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { Badge } from '@/components/ui/badge';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateInTz } from '@/lib/dateUtils';
import { copyToClipboard } from '@/lib/utils';
import type { IssuedLicenseKey, LicenseIssuerStatus } from '@/types/license';

const endpoint = '/api/admin/license/issuer';

const date = (value: number | null) => (value ? formatDateInTz(new Date(value * 1000)) : null);

/**
 * Issuing activation keys in the provider's own panel. Every panel runs the same
 * release; issuing only works where the provider stored the private license key.
 */
export default function LicenseIssuer() {
    const { t } = useTranslation();
    const [status, setStatus] = useState<LicenseIssuerStatus | null>();
    const [busy, setBusy] = useState(false);
    const [signingKey, setSigningKey] = useState('');
    const [signingError, setSigningError] = useState<string>();
    const [installation, setInstallation] = useState('');
    const [label, setLabel] = useState('');
    const [days, setDays] = useState('');
    const [issueError, setIssueError] = useState<string>();
    const [issuedKey, setIssuedKey] = useState<string>();
    const [token, setToken] = useState('');
    const [tokenError, setTokenError] = useState<string>();
    const [controlToken, setControlToken] = useState<string>();
    const [revoking, setRevoking] = useState<IssuedLicenseKey>();
    const [now, setNow] = useState(0);

    const load = useCallback(async (signal?: AbortSignal) => {
        try {
            const { data } = await axios.get<{ data: LicenseIssuerStatus }>(endpoint, { signal });
            setStatus(data.data);
            setNow(Date.now() / 1000);
        } catch (err) {
            if (!axios.isCancel(err)) setStatus(null);
        }
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [load]);

    async function run<T>(action: () => Promise<T>, onError?: (message: string) => void) {
        setBusy(true);
        try {
            return await action();
        } catch (err) {
            const message = getApiErrorMessage(err, t, 'license.activationFailed');
            if (onError) onError(message);
            else toast.error(message);
            return undefined;
        } finally {
            setBusy(false);
        }
    }

    async function enable() {
        setSigningError(undefined);
        await run(async () => {
            const { data } = await axios.put<{ data: LicenseIssuerStatus }>(endpoint, {
                signing_key: signingKey.trim(),
            });
            setStatus(data.data);
            setSigningKey('');
            toast.success(t('license.issuer.enabled'));
        }, setSigningError);
    }

    async function disable() {
        await run(async () => {
            const { data } = await axios.delete<{ data: LicenseIssuerStatus }>(endpoint);
            setStatus(data.data);
            setIssuedKey(undefined);
            toast.success(t('license.issuer.disabled'));
        });
    }

    async function issue() {
        setIssueError(undefined);
        await run(async () => {
            const { data } = await axios.post<{ data: { key: string } }>(endpoint + '/keys', {
                installation_id: installation.trim(),
                label: label.trim() || null,
                days: days.trim() ? Number(days) : null,
            });
            setIssuedKey(data.data.key);
            setInstallation('');
            setLabel('');
            setDays('');
            await load();
        }, setIssueError);
    }

    async function revoke(entry: IssuedLicenseKey) {
        await run(async () => {
            const { data } = await axios.post<{
                data: LicenseIssuerStatus & { published: boolean; error: string | null };
            }>(endpoint + '/keys/' + entry.kid + '/revoke');
            setStatus(data.data);
            if (data.data.published) toast.success(t('license.issuer.revokedPublished'));
            else if (data.data.error) toast.warning(t('license.issuer.revokeGithubFailed'));
            else toast.success(t('license.issuer.revokedLocal'));
        });
        setRevoking(undefined);
    }

    async function saveToken(value: string) {
        setTokenError(undefined);
        await run(async () => {
            const { data } = await axios.put<{ data: LicenseIssuerStatus }>(endpoint + '/github', { token: value });
            setStatus(data.data);
            setToken('');
            toast.success(t('license.issuer.githubSaved'));
        }, setTokenError);
    }

    async function createControlToken() {
        await run(async () => {
            const { data } = await axios.post<{ data: LicenseIssuerStatus & { token: string } }>(endpoint + '/control');
            const { token: created, ...next } = data.data;
            setStatus(next);
            setControlToken(created);
        });
    }

    async function removeControlToken() {
        await run(async () => {
            const { data } = await axios.delete<{ data: LicenseIssuerStatus }>(endpoint + '/control');
            setStatus(data.data);
            setControlToken(undefined);
            toast.success(t('license.issuer.controlRemoved'));
        });
    }

    if (!status) return null;

    return (
        <>
            <PageCard title={t('license.issuer.title')} description={t('license.issuer.description')} icon={Stamp}>
                {!status.public_key_configured ? (
                    <p className='text-muted-foreground text-sm'>{t('license.issuer.noPublicKey')}</p>
                ) : !status.enabled ? (
                    <form
                        className='space-y-4'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (signingKey.trim()) void enable();
                        }}
                    >
                        <p className='text-muted-foreground text-sm'>{t('license.issuer.setupDescription')}</p>
                        <Input
                            type='password'
                            label={t('license.issuer.signingKeyLabel')}
                            placeholder={t('license.issuer.signingKeyPlaceholder')}
                            value={signingKey}
                            onChange={(event) => setSigningKey(event.target.value)}
                            autoComplete='off'
                            spellCheck={false}
                            className='font-mono'
                            error={signingError}
                            data-testid='license-issuer-signing-key'
                        />
                        <Button type='submit' loading={busy} disabled={busy || !signingKey.trim()}>
                            {t('license.issuer.enable')}
                        </Button>
                    </form>
                ) : (
                    <div className='space-y-5'>
                        <form
                            className='grid gap-4 sm:grid-cols-3'
                            onSubmit={(event) => {
                                event.preventDefault();
                                if (installation.trim()) void issue();
                            }}
                        >
                            <Input
                                label={t('license.issuer.installationLabel')}
                                placeholder='FP-1A2B-3C4D-5E6F-7A8B'
                                value={installation}
                                onChange={(event) => setInstallation(event.target.value)}
                                autoComplete='off'
                                spellCheck={false}
                                className='font-mono uppercase'
                                error={issueError}
                                data-testid='license-issuer-installation'
                            />
                            <Input
                                label={t('license.issuer.labelLabel')}
                                value={label}
                                maxLength={80}
                                onChange={(event) => setLabel(event.target.value)}
                            />
                            <Input
                                label={t('license.issuer.daysLabel')}
                                type='number'
                                min={1}
                                max={36500}
                                value={days}
                                onChange={(event) => setDays(event.target.value)}
                            />
                            <div className='flex flex-wrap gap-3 sm:col-span-3'>
                                <Button type='submit' loading={busy} disabled={busy || !installation.trim()}>
                                    {t('license.issuer.issue')}
                                </Button>
                                <Button
                                    type='button'
                                    variant='destructive'
                                    disabled={busy}
                                    onClick={() => void disable()}
                                >
                                    {t('license.issuer.disable')}
                                </Button>
                            </div>
                        </form>

                        {issuedKey && (
                            <div className='border-primary/30 bg-primary/5 space-y-3 rounded-xl border p-4'>
                                <p className='font-semibold'>{t('license.issuer.issuedTitle')}</p>
                                <p className='text-muted-foreground text-sm'>{t('license.issuer.issuedHint')}</p>
                                <code
                                    className='bg-muted/30 block rounded-xl border px-4 py-3 font-mono text-xs break-all select-all'
                                    data-testid='license-issuer-new-key'
                                >
                                    {issuedKey}
                                </code>
                                <Button
                                    type='button'
                                    variant='outline'
                                    size='sm'
                                    onClick={() => void copyToClipboard(issuedKey, t)}
                                >
                                    <Copy className='mr-2 h-4 w-4' />
                                    {t('license.issuer.copyKey')}
                                </Button>
                            </div>
                        )}
                    </div>
                )}
            </PageCard>

            {status.enabled && (
                <PageCard title={t('license.issuer.listTitle')} icon={ListChecks}>
                    {status.issued.length === 0 ? (
                        <p className='text-muted-foreground text-sm'>{t('license.issuer.listEmpty')}</p>
                    ) : (
                        <div className='overflow-x-auto'>
                            <table className='w-full text-sm'>
                                <thead className='text-muted-foreground text-left'>
                                    <tr className='border-b'>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colKey')}</th>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colCustomer')}</th>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colInstallation')}</th>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colIssued')}</th>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colExpires')}</th>
                                        <th className='py-2 pr-4 font-medium'>{t('license.issuer.colStatus')}</th>
                                        <th className='py-2' />
                                    </tr>
                                </thead>
                                <tbody>
                                    {status.issued.map((entry) => {
                                        const expired = entry.expires_at !== null && entry.expires_at < now;
                                        return (
                                            <tr key={entry.kid} className='border-b last:border-0'>
                                                <td className='py-2 pr-4 font-mono'>{entry.kid}</td>
                                                <td className='py-2 pr-4'>{entry.label ?? '-'}</td>
                                                <td className='py-2 pr-4 font-mono'>{entry.installation_id}</td>
                                                <td className='py-2 pr-4'>{date(entry.issued_at)}</td>
                                                <td className='py-2 pr-4'>
                                                    {date(entry.expires_at) ?? t('license.noExpiry')}
                                                </td>
                                                <td className='py-2 pr-4'>
                                                    {entry.revoked_at ? (
                                                        <Badge variant='destructive'>
                                                            {t('license.issuer.statusRevoked')}
                                                        </Badge>
                                                    ) : expired ? (
                                                        <Badge variant='secondary'>
                                                            {t('license.issuer.statusExpired')}
                                                        </Badge>
                                                    ) : (
                                                        <Badge>{t('license.issuer.statusActive')}</Badge>
                                                    )}
                                                </td>
                                                <td className='py-2 text-right'>
                                                    {!entry.revoked_at && (
                                                        <Button
                                                            type='button'
                                                            size='sm'
                                                            variant='destructive'
                                                            disabled={busy}
                                                            onClick={() => setRevoking(entry)}
                                                        >
                                                            {t('license.issuer.revoke')}
                                                        </Button>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </PageCard>
            )}

            {status.enabled && (
                <PageCard
                    title={t('license.issuer.githubTitle')}
                    description={t('license.issuer.githubDescription')}
                    icon={GitBranch}
                >
                    <form
                        className='space-y-4'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (token.trim()) void saveToken(token.trim());
                        }}
                    >
                        {status.github_configured && (
                            <p className='flex items-center gap-2 text-sm'>
                                <KeySquare className='text-primary h-4 w-4' />
                                {t('license.issuer.githubConfigured')}
                            </p>
                        )}
                        <Input
                            type='password'
                            label={t('license.issuer.githubLabel')}
                            value={token}
                            onChange={(event) => setToken(event.target.value)}
                            autoComplete='off'
                            spellCheck={false}
                            className='font-mono'
                            error={tokenError}
                        />
                        <div className='flex flex-wrap gap-3'>
                            <Button type='submit' loading={busy} disabled={busy || !token.trim()}>
                                {t('license.issuer.githubSave')}
                            </Button>
                            {status.github_configured && (
                                <Button
                                    type='button'
                                    variant='outline'
                                    disabled={busy}
                                    onClick={() => void saveToken('')}
                                >
                                    {t('license.issuer.githubRemove')}
                                </Button>
                            )}
                        </div>
                    </form>
                </PageCard>
            )}

            {status.enabled && (
                <PageCard
                    title={t('license.issuer.controlTitle')}
                    description={t('license.issuer.controlDescription')}
                    icon={MonitorCog}
                >
                    <div className='space-y-4' data-testid='license-control'>
                        {status.control_configured && !controlToken && (
                            <p className='flex items-center gap-2 text-sm'>
                                <KeySquare className='text-primary h-4 w-4' />
                                {t('license.issuer.controlConfigured')}
                            </p>
                        )}
                        {controlToken && (
                            <div className='border-primary/30 bg-primary/5 space-y-3 rounded-xl border p-4'>
                                <p className='text-muted-foreground text-sm'>{t('license.issuer.controlHint')}</p>
                                <code
                                    className='bg-muted/30 block rounded-xl border px-4 py-3 font-mono text-xs break-all select-all'
                                    data-testid='license-control-token'
                                >
                                    {controlToken}
                                </code>
                                <Button
                                    type='button'
                                    variant='outline'
                                    size='sm'
                                    onClick={() => void copyToClipboard(controlToken, t)}
                                >
                                    <Copy className='mr-2 h-4 w-4' />
                                    {t('license.issuer.controlCopy')}
                                </Button>
                            </div>
                        )}
                        <div className='flex flex-wrap gap-3'>
                            <Button type='button' disabled={busy} onClick={() => void createControlToken()}>
                                {status.control_configured
                                    ? t('license.issuer.controlReplace')
                                    : t('license.issuer.controlCreate')}
                            </Button>
                            {status.control_configured && (
                                <Button
                                    type='button'
                                    variant='outline'
                                    disabled={busy}
                                    onClick={() => void removeControlToken()}
                                >
                                    {t('license.issuer.controlRemove')}
                                </Button>
                            )}
                        </div>
                    </div>
                </PageCard>
            )}

            <ConfirmDialog
                open={!!revoking}
                onOpenChange={(open) => !open && setRevoking(undefined)}
                title={t('license.issuer.revoke')}
                description={t('license.issuer.revokeConfirm')}
                confirmLabel={t('license.issuer.revoke')}
                cancelLabel={t('common.cancel')}
                destructive
                loading={busy}
                onConfirm={() => (revoking ? revoke(revoking) : undefined)}
            />
        </>
    );
}
