import type { ArchiveStatus, Progress } from '../types';
import { percent } from './format';

const LOCKED: readonly ArchiveStatus[] = ['backing_up', 'copying', 'checking', 'deleting', 'undoing', 'archived', 'recover_queued', 'recovering'];
const CANCELLABLE: readonly ArchiveStatus[] = ['queued', 'backing_up', 'copying', 'checking', 'recover_queued'];
const SETTLED: readonly ArchiveStatus[] = ['archived', 'recovered', 'failed'];

export const isLocked = (status: ArchiveStatus | undefined) => status !== undefined && LOCKED.includes(status);
export const isCancellable = (status: ArchiveStatus) => CANCELLABLE.includes(status);
export const reconnect = () => window.location.reload();
export const isMoving = (status: ArchiveStatus) => !SETTLED.includes(status);

export const STATUS_LABELS: Record<ArchiveStatus, string> = {
    queued: 'Waiting',
    backing_up: 'Backing up',
    copying: 'Copying',
    checking: 'Checking',
    deleting: 'Removing files',
    undoing: 'Unlocking',
    archived: 'Archived',
    recover_queued: 'Waiting to return',
    recovering: 'Coming back',
    recovered: 'In use again',
    failed: 'Failed',
};

const STEPS: Partial<Record<ArchiveStatus, string>> = {
    backing_up: 'Step 1 of 4: backing up every file',
    copying: 'Step 2 of 4: copying the backup off-site',
    checking: 'Step 3 of 4: reading the copy back and comparing it with the server',
    deleting: 'Step 4 of 4: removing the files from the node',
    undoing: 'Putting everything back the way it was',
    recover_queued: 'Waiting for its turn: the node is busy with another server',
    recovering: 'Copying the files back to the node',
};

export function stepText(status: ArchiveStatus, progress: Progress | null): string {
    const done = progress === null ? null : percent(progress);

    return `${STEPS[status] ?? ''}${done === null || done === 0 ? '' : ` (${Math.floor(done)}%)`}`;
}
