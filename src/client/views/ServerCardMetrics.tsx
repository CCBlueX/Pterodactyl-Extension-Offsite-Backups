import { Badge } from '@pterodactyl/sdk';
import type { ViewProps } from '@pterodactyl/sdk/theme';
import useArchives from '../components/useArchives';
import { isLocked, STATUS_LABELS } from '../lib/archives';

export default function ServerCardMetrics({ model, Default }: ViewProps<'dashboard.serverCard.metrics'>) {
    const suspended = model.state.kind === 'unavailable' && model.state.reason === 'suspended';
    const archive = useArchives(suspended).data?.find((item) => item.server === model.uuid);

    if (!suspended || !archive || !isLocked(archive.status) || archive.suspended) {
        return <Default model={model} />;
    }

    return (
        <div className='ofs:col-span-7 ofs:hidden ofs:items-baseline ofs:justify-center ofs:sm:flex ofs:lg:col-span-4'>
            <Badge tone='neutral'>{STATUS_LABELS[archive.status]}</Badge>
        </div>
    );
}
