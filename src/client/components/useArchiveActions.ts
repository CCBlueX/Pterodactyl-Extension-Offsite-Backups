import { useMutation, useQueryClient } from '@tanstack/react-query';
import { httpErrorToHuman, toast } from '@pterodactyl/sdk';
import { archiveServer, cancelArchive, keys, recoverServer } from '../api';

export default function useArchiveActions(uuid: string) {
    const queryClient = useQueryClient();
    const callbacks = {
        onSuccess: () => queryClient.invalidateQueries({ queryKey: keys.archives }),
        onError: (error: unknown) => void toast.error(httpErrorToHuman(error)),
    };

    return {
        archive: useMutation({ mutationFn: () => archiveServer(uuid), ...callbacks }),
        recover: useMutation({ mutationFn: () => recoverServer(uuid), ...callbacks }),
        cancel: useMutation({ mutationFn: () => cancelArchive(uuid), ...callbacks }),
    };
}
