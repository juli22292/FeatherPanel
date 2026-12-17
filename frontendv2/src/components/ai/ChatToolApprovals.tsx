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

import { useEffect, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/featherui/Button';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/TranslationContext';

type ApprovalStatus = 'pending' | 'executing' | 'succeeded' | 'failed' | 'rejected' | 'expired';
interface Approval {
    id: string;
    tool: string;
    target: string;
    status: ApprovalStatus;
}

export function ChatToolApprovals({ conversationId, sending }: { conversationId: number; sending: boolean }) {
    const { t } = useTranslation();
    const [approvals, setApprovals] = useState<Approval[]>([]);
    const [selected, setSelected] = useState<Approval>();
    const [params, setParams] = useState<Record<string, unknown>>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const [listError, setListError] = useState(false);
    const [refresh, setRefresh] = useState(0);

    useEffect(() => {
        if (sending) return;
        const controller = new AbortController();
        axios
            .get<{ data: { approvals: Approval[] } }>(
                '/api/user/chatbot/conversations/' + conversationId + '/approvals',
                {
                    signal: controller.signal,
                },
            )
            .then(({ data }) => {
                if (controller.signal.aborted) return;
                setApprovals(data.data.approvals);
                setListError(false);
            })
            .catch(() => {
                if (!controller.signal.aborted) setListError(true);
            });
        return () => controller.abort();
    }, [conversationId, sending, refresh]);

    useEffect(() => {
        if (!selected) return;
        const controller = new AbortController();
        axios
            .get<{ data: { params: Record<string, unknown> } }>('/api/user/chatbot/approvals/' + selected.id, {
                signal: controller.signal,
            })
            .then(({ data }) => {
                if (!controller.signal.aborted) setParams(data.data.params);
            })
            .catch(() => {
                if (!controller.signal.aborted) setError(true);
            });
        return () => controller.abort();
    }, [selected]);

    const review = (approval: Approval) => {
        setParams(undefined);
        setError(false);
        setSelected(approval);
    };

    const decide = async (decision: 'approve' | 'reject') => {
        if (!selected || !params || busy) return;
        setBusy(true);
        setError(false);
        try {
            const { data } = await axios.post<{ data: { status: ApprovalStatus } }>(
                '/api/user/chatbot/approvals/' + selected.id + '/decision',
                { decision },
            );
            setApprovals((items) =>
                items.map((item) => (item.id === selected.id ? { ...item, status: data.data.status } : item)),
            );
            setSelected(undefined);
        } catch {
            setError(true);
            setRefresh((value) => value + 1);
        } finally {
            setBusy(false);
        }
    };

    const statusLabels = {
        pending: t('chatbot.toolApproval.pending'),
        executing: t('chatbot.toolApproval.executing'),
        succeeded: t('chatbot.toolApproval.succeeded'),
        failed: t('chatbot.toolApproval.failed'),
        rejected: t('chatbot.toolApproval.rejected'),
        expired: t('chatbot.toolApproval.expired'),
    };
    const actionName = (tool: string) => {
        if (tool === 'write_file') return t('chatbot.toolApproval.writeFile');
        if (tool === 'server_power_action' || tool === 'vds_power_action') return t('chatbot.toolApproval.power');
        return tool.replaceAll('_', ' ');
    };
    const remainingParams = params ? { ...params } : undefined;
    const fileContent =
        selected?.tool === 'write_file' && typeof remainingParams?.content === 'string'
            ? remainingParams.content
            : undefined;
    if (fileContent !== undefined && remainingParams) delete remainingParams.content;

    if (approvals.length === 0 && !listError) return null;

    return (
        <section className='mx-auto w-full max-w-4xl space-y-2' aria-label={t('chatbot.toolApproval.title')}>
            {listError && (
                <div className='flex flex-wrap items-center gap-2 text-sm'>
                    <p role='alert' className='text-muted-foreground'>
                        {t('chatbot.toolApproval.unavailable')}
                    </p>
                    <Button type='button' variant='ghost' size='sm' onClick={() => setRefresh((value) => value + 1)}>
                        {t('common.refresh')}
                    </Button>
                </div>
            )}
            {approvals.map((approval) => (
                <article
                    key={approval.id}
                    className='border-border bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3'
                >
                    <div className='min-w-0 space-y-1'>
                        <p className='text-sm font-semibold'>{actionName(approval.tool)}</p>
                        <p className='text-muted-foreground text-xs break-all'>{approval.target}</p>
                        <p className='text-xs' role='status'>
                            {statusLabels[approval.status]}
                        </p>
                    </div>
                    {approval.status === 'pending' && (
                        <Button type='button' variant='outline' size='sm' onClick={() => review(approval)}>
                            {t('chatbot.toolApproval.review')}
                        </Button>
                    )}
                </article>
            ))}
            <Dialog
                open={selected !== undefined}
                onOpenChange={(open) => {
                    if (!open && !busy) setSelected(undefined);
                }}
                className='max-w-2xl'
            >
                <DialogHeader>
                    <DialogTitle>{selected ? actionName(selected.tool) : t('chatbot.toolApproval.title')}</DialogTitle>
                    <DialogDescription>{selected?.target}</DialogDescription>
                </DialogHeader>
                {error && (
                    <p role='alert' className='text-destructive text-sm'>
                        {t('chatbot.toolApproval.unavailable')}
                    </p>
                )}
                {!params && !error && <p className='text-muted-foreground text-sm'>{t('common.loading')}</p>}
                {remainingParams && (
                    <div className='max-h-[60vh] space-y-3 overflow-y-auto'>
                        <pre className='bg-muted rounded-lg p-3 font-mono text-xs break-all whitespace-pre-wrap'>
                            {JSON.stringify(remainingParams, null, 2)}
                        </pre>
                        {fileContent !== undefined && (
                            <div className='space-y-2'>
                                <p className='text-sm font-medium'>{t('chatbot.toolApproval.fileContent')}</p>
                                <pre className='bg-muted rounded-lg p-3 font-mono text-xs break-all whitespace-pre-wrap'>
                                    {fileContent}
                                </pre>
                            </div>
                        )}
                    </div>
                )}
                <DialogFooter>
                    <Button
                        type='button'
                        variant='outline'
                        disabled={!params || busy}
                        onClick={() => void decide('reject')}
                    >
                        {t('chatbot.toolApproval.reject')}
                    </Button>
                    <Button
                        type='button'
                        disabled={!params || busy}
                        loading={busy}
                        onClick={() => void decide('approve')}
                    >
                        {t('chatbot.toolApproval.approve')}
                    </Button>
                </DialogFooter>
            </Dialog>
        </section>
    );
}
