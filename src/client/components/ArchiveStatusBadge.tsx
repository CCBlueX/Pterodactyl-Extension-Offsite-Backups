import { Badge, ProgressBar, Tooltip } from '@pterodactyl/sdk';
import type { AdminArchive } from '../types';
import { STATUS_LABELS, isMoving } from '../lib/archives';
import { percent } from '../lib/format';

export default function ArchiveStatusBadge({ archive }: { archive: AdminArchive }) {
    const { status, progress } = archive;
    const problem = [archive.error, archive.cause].filter(Boolean).join(' ');
    const tone = problem ? 'warning' : status === 'archived' ? 'success' : isMoving(status) ? 'info' : 'neutral';
    const badge = (
        <Badge variant='soft' tone={tone} size='sm' className='ofs:w-fit ofs:whitespace-nowrap'>
            {STATUS_LABELS[status]}
        </Badge>
    );

    return (
        <div className='ofs:grid ofs:w-32 ofs:gap-1'>
            {problem ? (
                <Tooltip content={problem}>
                    <span tabIndex={0} aria-label={problem} className='ofs:inline-flex ofs:cursor-help'>
                        {badge}
                    </span>
                </Tooltip>
            ) : (
                badge
            )}
            {progress && <ProgressBar value={percent(progress)} tone='info' label={STATUS_LABELS[status]} />}
        </div>
    );
}
