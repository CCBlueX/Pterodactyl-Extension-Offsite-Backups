import { Alert, Button, type SlotComponentProps, type SlotData } from '@pterodactyl/sdk';
import { isLocked, stepText } from '../lib/archives';
import useArchiveActions from './useArchiveActions';
import { useArchiveOf } from './useArchives';

export default function ArchivedConsole({ data: server }: SlotComponentProps<SlotData<'server.console.before'>>) {
    const { uuid, status } = server.attributes;
    const { archive } = useArchiveOf(uuid, status !== null);
    const { recover } = useArchiveActions(uuid);

    if (!archive || !isLocked(archive.status)) {
        return null;
    }

    const archived = archive.status === 'archived';

    return (
        <Alert type='info' title='This server is archived' className='ofs:mb-4'>
            <div className='ofs:flex ofs:flex-col ofs:gap-3 ofs:sm:flex-row ofs:sm:items-center ofs:sm:justify-between'>
                <span>{archive.error ?? (archived ? 'Its files are in off-site storage and it cannot be started until they are back.' : stepText(archive.status, archive.progress))}</span>
                {archived && (
                    <Button size='small' className='ofs:shrink-0' isLoading={recover.isPending} onClick={() => recover.mutate()}>
                        Bring it back
                    </Button>
                )}
            </div>
        </Alert>
    );
}
