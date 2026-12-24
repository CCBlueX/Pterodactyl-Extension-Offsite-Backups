import { afterEach, expect, test, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import type * as sdk from '@pterodactyl/sdk';
import type { ServerCardModel, ViewProps } from '@pterodactyl/sdk/theme';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost } from '@pterodactyl/sdk/testing';
import * as api from '../api';
import * as archives from '../lib/archives';
import ArchivesTab from '../screens/admin/ArchivesTab';
import ArchivedServer from '../views/ArchivedServer';
import ServerCardMetrics from '../views/ServerCardMetrics';
import ArchiveCard from './ArchiveCard';
import ArchivedConsole from './ArchivedConsole';

vi.mock('@pterodactyl/sdk', async (importOriginal) => ({
    ...(await importOriginal<typeof sdk>()),
    PanelLink: ({ children }: { children: ReactNode }) => <a>{children}</a>,
}));

vi.mock('../lib/archives', async (importOriginal) => ({ ...(await importOriginal<typeof archives>()), reconnect: vi.fn() }));

vi.mock('../api', async (importOriginal) => ({
    ...(await importOriginal<typeof api>()),
    getClientOverview: vi.fn(),
    getArchives: vi.fn(),
    archiveServer: vi.fn().mockResolvedValue(undefined),
    recoverServer: vi.fn().mockResolvedValue(undefined),
    cancelArchive: vi.fn().mockResolvedValue(undefined),
    getArchivePage: vi.fn(),
    getOfflineServers: vi.fn(),
    archiveAsAdmin: vi.fn().mockResolvedValue(undefined),
    recoverAsAdmin: vi.fn().mockResolvedValue(undefined),
    deleteArchive: vi.fn().mockResolvedValue(undefined),
}));

const uuid = 'a1b2c3d4-0000-4000-8000-000000000001';
let host: ExtensionTestHost | undefined;

afterEach(() => {
    cleanup();
    host?.dispose();
    host = undefined;
    vi.clearAllMocks();
});

const archive = (changes: Partial<api.Archive> = {}): api.Archive => ({
    server: uuid,
    status: 'archived',
    suspended: false,
    manageable: true,
    progress: null,
    bytes: 2 * 1024 ** 3,
    archived_at: '2026-12-20T10:00:00+00:00',
    error: null,
    ...changes,
});

const adminArchive = (changes: Partial<api.AdminArchive> = {}): api.AdminArchive => ({
    id: 1,
    server: { id: 7, uuid, name: 'Survival' },
    status: 'archived',
    suspended: false,
    requested_by: 'liss',
    progress: null,
    bytes: 2 * 1024 ** 3,
    stored_bytes: 1024 ** 3,
    copy_id: 4,
    destination: 'Hetzner S3',
    archived_at: '2026-12-20T10:00:00+00:00',
    created_at: '2026-12-20T09:00:00+00:00',
    error: null,
    cause: null,
    ...changes,
});

function show(content: ReactNode) {
    host = createExtensionTestHost({ extensionId: 'offsite-backups', prefix: 'ofs', server: createTestServer({ identifier: 'a1b2c3d4', uuid }) });
    render(content, { wrapper: host.Wrapper });
}

function showConflict(archives: api.Archive[], kind: ViewProps<'server.conflict'>['model']['kind'] = 'suspended') {
    vi.mocked(api.getArchives).mockResolvedValue(archives);
    show(<ArchivedServer model={{ kind }} Default={() => <p>The panel's notice</p>} />);
}

function showCard(archives: api.Archive[], allowed = true) {
    vi.mocked(api.getArchives).mockResolvedValue(archives);
    vi.mocked(api.getClientOverview).mockResolvedValue({ protected: false, destinations: [], stored_bytes: 0, count: 0, copies: [], can_archive: allowed });
    show(<ArchiveCard />);
}

test("a suspended server without an archive keeps the panel's notice", async () => {
    showConflict([archive({ status: 'recovered' })]);

    expect(await screen.findByText("The panel's notice")).toBeTruthy();
    expect(screen.queryByText('Server archived')).toBeNull();
});

test('installing servers never ask for archives', async () => {
    showConflict([], 'installing');

    expect(await screen.findByText("The panel's notice")).toBeTruthy();
    expect(api.getArchives).not.toHaveBeenCalled();
});

test('the owner brings an archived server back from its page', async () => {
    showConflict([archive()]);

    expect(await screen.findByRole('heading', { name: 'Server archived' })).toBeTruthy();
    expect(screen.getByText(/2 GiB/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Bring it back' }));

    await waitFor(() => expect(api.recoverServer).toHaveBeenCalledWith(uuid));
});

test('the page connects again once the server is back', async () => {
    showConflict([archive()]);
    await screen.findByRole('heading', { name: 'Server archived' });
    expect(archives.reconnect).not.toHaveBeenCalled();

    vi.mocked(api.getArchives).mockResolvedValue([archive({ status: 'recovered' })]);
    fireEvent.click(screen.getByRole('button', { name: 'Bring it back' }));
    await waitFor(() => expect(archives.reconnect).toHaveBeenCalledTimes(1));
});

test('others see why the server is gone but no button', async () => {
    showConflict([archive({ manageable: false })]);

    expect(await screen.findByText(/Only its owner can bring it back/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Bring it back' })).toBeNull();
});

test('a server an admin suspended shows the suspension to its owner', async () => {
    showConflict([archive({ suspended: true, manageable: false })]);

    expect(await screen.findByText("The panel's notice")).toBeTruthy();
});

test('progress is shown and can be cancelled until files are removed', async () => {
    showConflict([archive({ status: 'copying', progress: { done: 45, total: 100 } })]);

    expect(await screen.findByText('Step 2 of 4: copying the backup off-site (45%)')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(api.cancelArchive).toHaveBeenCalledWith(uuid));

    cleanup();
    host?.dispose();
    showConflict([archive({ status: 'deleting' })]);
    expect(await screen.findByText(/Step 4 of 4/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Cancel' })).toBeNull();
});

test('a failed return says why and can be tried again', async () => {
    showConflict([archive({ error: 'The node does not have enough free disk space right now.' })]);

    expect(await screen.findByText('The node does not have enough free disk space right now.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Bring it back' })).toBeTruthy();
});

test('the card archives after confirming and is hidden when it is not possible', async () => {
    showCard([]);

    fireEvent.click(await screen.findByRole('button', { name: 'Archive server' }));
    const dialog = await screen.findByRole('dialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Archive' }));
    await waitFor(() => expect(api.archiveServer).toHaveBeenCalledWith(uuid));

    cleanup();
    host?.dispose();
    showCard([], false);
    await waitFor(() => expect(api.getClientOverview).toHaveBeenCalledTimes(2));
    expect(screen.queryByText('Archive this server')).toBeNull();
});

test('the card tells about a waiting or failed try', async () => {
    showCard([archive({ status: 'queued' })]);
    expect(await screen.findByText(/Waiting for its turn/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(api.cancelArchive).toHaveBeenCalledWith(uuid));

    cleanup();
    host?.dispose();
    showCard([archive({ status: 'failed', error: 'The files changed while they were archived.' })]);
    expect(await screen.findByText('The files changed while they were archived.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Archive server' })).toBeTruthy();
});

test('the dashboard says archived instead of suspended', async () => {
    const model = { uuid, state: { kind: 'unavailable', reason: 'suspended' } } as unknown as ServerCardModel;
    const card = <ServerCardMetrics model={model} server={createTestServer({ uuid })} Default={() => <p>Suspended</p>} />;

    vi.mocked(api.getArchives).mockResolvedValue([archive()]);
    show(card);
    expect(await screen.findByText('Archived')).toBeTruthy();

    cleanup();
    host?.dispose();
    vi.mocked(api.getArchives).mockResolvedValue([]);
    show(card);
    expect(await screen.findByText('Suspended')).toBeTruthy();
});

test('admins who still see the console can bring the server back there', async () => {
    vi.mocked(api.getArchives).mockResolvedValue([archive()]);
    show(<ArchivedConsole data={createTestServer({ uuid, status: 'suspended' })} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Bring it back' }));
    await waitFor(() => expect(api.recoverServer).toHaveBeenCalledWith(uuid));

    cleanup();
    host?.dispose();
    vi.clearAllMocks();
    show(<ArchivedConsole data={createTestServer({ uuid })} />);
    expect(api.getArchives).not.toHaveBeenCalled();
});

test('admins archive an offline server and only delete archives nobody needs', async () => {
    vi.mocked(api.getArchivePage).mockResolvedValue({
        available: true,
        data: [adminArchive(), adminArchive({ id: 2, server: { id: null, uuid: 'gone', name: 'Old one' } }), adminArchive({ id: 3, server: { id: 9, uuid: 'x', name: 'Busy' }, status: 'checking', progress: { done: 1, total: 2 } })],
        meta: { page: 1, per_page: 25, total: 3 },
    });
    vi.mocked(api.getOfflineServers).mockResolvedValue({
        data: [{ id: 8, name: 'Idle', owner: 'liss', node: 'alpha', suspended: false, bytes: 19 * 1024 ** 3, last_activity: null, last_run: null }],
        meta: { page: 1, per_page: 25, total: 1 },
        unreachable: ['beta'],
    });
    show(<ArchivesTab />);

    expect(await screen.findByText('Not reachable right now: beta')).toBeTruthy();
    expect(screen.getByText('Server deleted')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Delete the archive of Survival' }) as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('button', { name: 'Bring back Old one' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByRole('button', { name: 'Cancel Busy' })).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Archive Idle' }));
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Archive' }));
    await waitFor(() => expect(api.archiveAsAdmin).toHaveBeenCalledWith(8));

    fireEvent.click(screen.getByRole('button', { name: 'Bring back Survival' }));
    await waitFor(() => expect(api.recoverAsAdmin).toHaveBeenCalledWith(1));

    fireEvent.click(screen.getByRole('button', { name: 'Delete the archive of Old one' }));
    await waitFor(() => expect(screen.getByText(/deletes the last copy of its files for good/)).toBeTruthy());
});
