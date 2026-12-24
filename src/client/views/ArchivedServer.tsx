import { Alert, Button, PageContentBlock, ProgressBar, Spinner, screenImages, useCurrentServerRequired } from '@pterodactyl/sdk';
import type { ViewProps } from '@pterodactyl/sdk/theme';
import type { Archive } from '../types';
import useArchiveActions from '../components/useArchiveActions';
import { useArchiveOf } from '../components/useArchives';
import { isCancellable, isLocked, stepText } from '../lib/archives';
import { formatBytes, formatDate, percent } from '../lib/format';

function heading({ status }: Archive): string {
    if (status === 'archived') {
        return 'Server archived';
    }

    return status === 'recover_queued' || status === 'recovering' ? 'Bringing the server back' : 'Archiving the server';
}

function Notice({ archive }: { archive: Archive }) {
    const { recover, cancel } = useArchiveActions(archive.server);
    const archived = archive.status === 'archived';

    return (
        <PageContentBlock title={heading(archive)}>
            <div className='ofs:mx-auto ofs:w-full ofs:max-w-xl ofs:rounded-lg ofs:bg-card ofs:px-6 ofs:py-10 ofs:text-center ofs:shadow-lg ofs:sm:px-12'>
                <img src={archived ? screenImages.restoring : screenImages.installing} alt='' className='ofs:mx-auto ofs:h-auto ofs:w-1/2 ofs:select-none' />
                <h2 className='ofs:mt-8 ofs:text-3xl ofs:font-bold ofs:text-foreground'>{heading(archive)}</h2>
                {archived ? (
                    <p className='ofs:mt-3 ofs:text-sm ofs:text-muted-foreground'>
                        Its files have been in off-site storage since {formatDate(archive.archived_at)} ({formatBytes(archive.bytes)}). Address, settings, schedules, users and databases are still here.
                        {archive.manageable ? ' Nothing runs until you bring it back.' : ' Only its owner can bring it back.'}
                    </p>
                ) : (
                    <div className='ofs:mt-3 ofs:grid ofs:gap-4' role='status'>
                        <p className='ofs:text-sm ofs:text-muted-foreground'>{stepText(archive.status, archive.progress)}</p>
                        <ProgressBar value={archive.progress === null ? null : percent(archive.progress)} tone='info' label={heading(archive)} />
                        <p className='ofs:text-xs ofs:text-muted-foreground'>You can leave this page. It goes on without you.</p>
                    </div>
                )}
                {archive.error && (
                    <Alert type='warning' className='ofs:mt-6 ofs:text-left'>
                        {archive.error}
                    </Alert>
                )}
                {archive.manageable && archived && (
                    <Button className='ofs:mt-6' isLoading={recover.isPending} onClick={() => recover.mutate()}>
                        Bring it back
                    </Button>
                )}
                {archive.manageable && isCancellable(archive.status) && (
                    <Button.Text className='ofs:mt-6' isLoading={cancel.isPending} onClick={() => cancel.mutate()}>
                        Cancel
                    </Button.Text>
                )}
            </div>
        </PageContentBlock>
    );
}

export default function ArchivedServer({ model, Default }: ViewProps<'server.conflict'>) {
    const { uuid } = useCurrentServerRequired().attributes;
    const possible = model.kind === 'suspended' || model.kind === 'restoring-backup';
    const { archive, query } = useArchiveOf(uuid, possible);

    if (possible && query.isPending) {
        return <Spinner centered size={Spinner.Size.LARGE} />;
    }

    if (!archive || !isLocked(archive.status) || (archive.suspended && !archive.manageable)) {
        return <Default model={model} />;
    }

    return <Notice archive={archive} />;
}
