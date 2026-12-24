import { useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Archive, Download, RotateCcw, X } from 'lucide-react';
import { Alert, Badge, DeleteAction, Dialog, PanelLink, RowActionButton, RowActions, ServerError, Spinner, Table, actionsColumn, httpErrorToHuman, toast } from '@pterodactyl/sdk';
import { archiveAsAdmin, cancelAsAdmin, deleteArchive, downloadCopy, getArchivePage, getOfflineServers, keys, recoverAsAdmin } from '../../api';
import type { AdminArchive, OfflineServer } from '../../types';
import ArchiveStatusBadge from '../../components/ArchiveStatusBadge';
import EmptyState from '../../components/EmptyState';
import { SectionTitle } from '../../components/Field';
import { isCancellable, isMoving } from '../../lib/archives';
import { formatAgo, formatBytes, formatDate } from '../../lib/format';

const isDeletable = (archive: AdminArchive) => archive.status === 'recovered' || archive.status === 'failed' || (archive.server.id === null && archive.status === 'archived');

function When({ value, empty }: { value: string | null; empty: string }) {
    return (
        <span className='ofs:whitespace-nowrap' title={formatDate(value)}>
            {value ? formatAgo(value) : empty}
        </span>
    );
}

export default function ArchivesTab() {
    const queryClient = useQueryClient();
    const [page, setPage] = useState(1);
    const [offlinePage, setOfflinePage] = useState(1);
    const [archiving, setArchiving] = useState<OfflineServer | null>(null);
    const [removing, setRemoving] = useState<AdminArchive | null>(null);
    const archives = useQuery({
        queryKey: keys.archivePage(page),
        queryFn: () => getArchivePage(page),
        placeholderData: keepPreviousData,
        refetchInterval: (query) => (query.state.data?.data.some((archive) => isMoving(archive.status)) ? 5_000 : false),
    });
    const offline = useQuery({ queryKey: keys.offlineServers(offlinePage), queryFn: () => getOfflineServers(offlinePage), placeholderData: keepPreviousData });
    const callbacks = {
        onSuccess: () => (setArchiving(null), setRemoving(null), queryClient.invalidateQueries({ queryKey: keys.all })),
        onError: (error: unknown) => void toast.error(httpErrorToHuman(error)),
    };

    const archive = useMutation({ mutationFn: (server: OfflineServer) => archiveAsAdmin(server.id), ...callbacks });
    const recover = useMutation({ mutationFn: (item: AdminArchive) => recoverAsAdmin(item.id), ...callbacks });
    const cancel = useMutation({ mutationFn: (item: AdminArchive) => cancelAsAdmin(item.id), ...callbacks });
    const removal = useMutation({ mutationFn: (item: AdminArchive) => deleteArchive(item.id), ...callbacks });
    const download = useMutation({ mutationFn: (copyId: number) => downloadCopy(copyId), onSuccess: (url) => window.location.assign(url), onError: callbacks.onError });

    if (!archives.data) {
        return archives.isError ? <ServerError title='Could not load archives' message={httpErrorToHuman(archives.error)} onRetry={() => archives.refetch()} /> : <Spinner centered size={Spinner.Size.LARGE} />;
    }

    const { meta } = archives.data;

    return (
        <div className='ofs:grid ofs:gap-8'>
            <section className='ofs:min-w-0'>
                <SectionTitle>Archives</SectionTitle>
                <p className='ofs:mb-3 ofs:text-sm ofs:text-muted-foreground'>
                    Servers whose files moved to off-site storage. Owners archive and bring back their own servers. An archive stays until the next one of its server is complete or you delete it here, even when the server itself is deleted. Retention and
                    quotas do not touch it.
                </p>
                <div className='ofs:min-w-0 ofs:max-w-full ofs:overflow-x-auto'>
                    <Table
                        rows={archives.data.data}
                        keyOf={(item) => String(item.id)}
                        isFetching={archives.isFetching}
                        emptyState={<EmptyState compact icon='archive' title='Nothing archived' description={archives.data.available ? 'Pick an offline server below, or let its owner do it on the Backups page.' : 'Archives go to the default destination. Add one first.'} />}
                        pagination={meta.total > meta.per_page ? { page: meta.page, perPage: meta.per_page, total: meta.total, count: archives.data.data.length, itemLabel: 'archives', onPageSelect: setPage } : undefined}
                        columns={[
                            {
                                id: 'server',
                                label: 'Server',
                                cell: (item) => (
                                    <div className='ofs:min-w-0 ofs:max-w-64'>
                                        <p className='ofs:truncate ofs:text-foreground' title={item.server.name}>
                                            {item.server.id === null ? item.server.name : <PanelLink destination={{ extension: 'offsite-backups', screen: 'server-tab', params: { id: String(item.server.id) } }}>{item.server.name}</PanelLink>}
                                        </p>
                                        <p className='ofs:truncate ofs:text-xs ofs:text-muted-foreground'>{item.server.id === null ? 'Server deleted' : item.requested_by ? `by ${item.requested_by}` : ''}</p>
                                    </div>
                                ),
                            },
                            { id: 'status', label: 'Status', cell: (item) => <ArchiveStatusBadge archive={item} /> },
                            {
                                id: 'size',
                                label: 'Size',
                                cell: (item) => (
                                    <div className='ofs:whitespace-nowrap'>
                                        <p>{formatBytes(item.bytes)}</p>
                                        <p className='ofs:text-xs ofs:text-muted-foreground'>{item.destination}</p>
                                    </div>
                                ),
                            },
                            { id: 'archived', label: 'Archived', cell: (item) => <When value={item.archived_at} empty='–' /> },
                            actionsColumn(3, (item: AdminArchive) => (
                                <RowActions>
                                    {isCancellable(item.status) ? (
                                        <RowActionButton aria-label={`Cancel ${item.server.name}`} icon={X} label='Cancel' disabled={cancel.isPending} onClick={() => cancel.mutate(item)} />
                                    ) : (
                                        <RowActionButton
                                            aria-label={`Bring back ${item.server.name}`}
                                            icon={RotateCcw}
                                            label='Bring back'
                                            disabled={item.status !== 'archived' || item.server.id === null || recover.isPending}
                                            disabledReason={item.server.id === null ? 'The server no longer exists' : 'The server is not archived right now'}
                                            onClick={() => recover.mutate(item)}
                                        />
                                    )}
                                    <RowActionButton
                                        aria-label={`Download ${item.server.name}`}
                                        icon={Download}
                                        label='Download'
                                        disabled={item.copy_id === null || download.isPending}
                                        disabledReason='Available once the copy is finished'
                                        onClick={() => item.copy_id !== null && download.mutate(item.copy_id)}
                                    />
                                    <DeleteAction aria-label={`Delete the archive of ${item.server.name}`} disabled={!isDeletable(item)} disabledReason='It holds the only files of this server' onClick={() => setRemoving(item)} />
                                </RowActions>
                            )),
                        ]}
                    />
                </div>
            </section>

            <section className='ofs:min-w-0'>
                <SectionTitle>Offline servers</SectionTitle>
                <p className='ofs:mb-3 ofs:text-sm ofs:text-muted-foreground'>The biggest first. Nothing is archived on its own.</p>
                {offline.data && offline.data.unreachable.length > 0 && (
                    <Alert type='warning' className='ofs:mb-3'>
                        Not reachable right now: {offline.data.unreachable.join(', ')}
                    </Alert>
                )}
                {!offline.data ? (
                    offline.isError ? <ServerError title='Could not load offline servers' message={httpErrorToHuman(offline.error)} onRetry={() => offline.refetch()} /> : <Spinner centered size={Spinner.Size.LARGE} />
                ) : (
                    <div className='ofs:min-w-0 ofs:max-w-full ofs:overflow-x-auto'>
                        <Table
                            rows={offline.data.data}
                            keyOf={(server) => String(server.id)}
                            isFetching={offline.isFetching}
                            emptyState={<EmptyState compact icon='server' title='No offline servers' description='Only stopped servers can be archived.' />}
                            pagination={
                                offline.data.meta.total > offline.data.meta.per_page
                                    ? { page: offline.data.meta.page, perPage: offline.data.meta.per_page, total: offline.data.meta.total, count: offline.data.data.length, itemLabel: 'servers', onPageSelect: setOfflinePage }
                                    : undefined
                            }
                            columns={[
                                {
                                    id: 'server',
                                    label: 'Server',
                                    cell: (server) => (
                                        <div className='ofs:min-w-0 ofs:max-w-64'>
                                            <p className='ofs:flex ofs:min-w-0 ofs:items-center ofs:gap-2'>
                                                <span className='ofs:truncate ofs:text-foreground' title={server.name}>
                                                    {server.name}
                                                </span>
                                                {server.suspended && (
                                                    <Badge variant='soft' tone='warning' size='sm'>
                                                        Suspended
                                                    </Badge>
                                                )}
                                            </p>
                                            <p className='ofs:truncate ofs:text-xs ofs:text-muted-foreground'>
                                                {server.owner} · {server.node}
                                            </p>
                                        </div>
                                    ),
                                },
                                { id: 'size', label: 'Size', cell: (server) => <span className='ofs:whitespace-nowrap'>{formatBytes(server.bytes)}</span> },
                                { id: 'activity', label: 'Last activity', cell: (server) => <When value={server.last_activity} empty='None logged' /> },
                                { id: 'run', label: 'Last run', cell: (server) => <When value={server.last_run} empty='Never' /> },
                                actionsColumn(1, (server: OfflineServer) => (
                                    <RowActions>
                                        <RowActionButton aria-label={`Archive ${server.name}`} icon={Archive} label='Archive' disabled={!archives.data.available} disabledReason='Add a default destination first' onClick={() => setArchiving(server)} />
                                    </RowActions>
                                )),
                            ]}
                        />
                    </div>
                )}
            </section>

            <Dialog.Confirm open={archiving !== null} onClose={() => setArchiving(null)} title={`Archive ${archiving?.name}?`} confirm='Archive' pending={archive.isPending} onConfirmed={() => archiving && archive.mutate(archiving)}>
                Its files ({formatBytes(archiving?.bytes)}) are copied off-site, checked and then removed from {archiving?.node}. {archiving?.owner} can bring the server back at any time.
            </Dialog.Confirm>
            <Dialog.Confirm open={removing !== null} onClose={() => setRemoving(null)} title={`Delete the archive of ${removing?.server.name}?`} confirm='Delete' pending={removal.isPending} onConfirmed={() => removing && removal.mutate(removing)}>
                {removing?.server.id === null ? 'The server is gone, so this deletes the last copy of its files for good.' : 'The files on the node are not touched.'}
            </Dialog.Confirm>
        </div>
    );
}
