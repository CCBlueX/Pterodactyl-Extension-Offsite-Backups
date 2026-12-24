import { useState } from 'react';
import { Alert, Button, Dialog, TitledGreyBox, useCurrentServerRequired } from '@pterodactyl/sdk';
import { formatAgo } from '../lib/format';
import useArchiveActions from './useArchiveActions';
import { useArchiveOf } from './useArchives';
import useClientOverview from './useClientOverview';

export default function ArchiveCard() {
    const { uuid } = useCurrentServerRequired().attributes;
    const allowed = useClientOverview().query.data?.can_archive ?? false;
    const { archive } = useArchiveOf(uuid, allowed);
    const actions = useArchiveActions(uuid);
    const [asking, setAsking] = useState(false);

    if (!allowed) {
        return null;
    }

    const waiting = archive?.status === 'queued';

    return (
        <TitledGreyBox title='Archive this server' className='ofs:mt-6'>
            <div className='ofs:grid ofs:gap-4'>
                {archive?.error && (
                    <Alert type='warning' title='The last try did not work'>
                        {archive.error}
                    </Alert>
                )}
                <div className='ofs:flex ofs:flex-col ofs:gap-4 ofs:sm:flex-row ofs:sm:items-center ofs:sm:justify-between'>
                    <p className='ofs:max-w-2xl ofs:text-sm ofs:text-muted-foreground' role={waiting ? 'status' : undefined}>
                        {waiting
                            ? 'Waiting for its turn: the node is busy with another server. This one stays usable until then, but it has to be stopped when its turn comes.'
                            : "Not using it for a while? Move the server's files to off-site storage and bring them back whenever you want. Address, settings, schedules, users and databases stay."}
                        {archive?.status === 'recovered' && ` The archive from ${formatAgo(archive.archived_at)} is kept until the next one is complete.`}
                    </p>
                    {waiting ? (
                        <Button.Text className='ofs:shrink-0' isLoading={actions.cancel.isPending} onClick={() => actions.cancel.mutate()}>
                            Cancel
                        </Button.Text>
                    ) : (
                        <Button className='ofs:shrink-0' onClick={() => setAsking(true)}>
                            Archive server
                        </Button>
                    )}
                </div>
            </div>
            <Dialog.Confirm
                open={asking}
                onClose={() => setAsking(false)}
                title='Archive this server?'
                confirm='Archive'
                pending={actions.archive.isPending}
                onConfirmed={() => actions.archive.mutate(undefined, { onSettled: () => setAsking(false) })}
            >
                <p>Stop the server first. It is backed up and the off-site copy is checked. Only then are the files removed from the node.</p>
                <p className='ofs:mt-2'>Nobody can start or open the server until you bring it back, which you can do at any time.</p>
            </Dialog.Confirm>
        </TitledGreyBox>
    );
}
