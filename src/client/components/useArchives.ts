import { useEffect, useRef } from 'react';
import { useQuery } from '@tanstack/react-query';
import { toast } from '@pterodactyl/sdk';
import { getArchives, keys } from '../api';
import { isLocked, isMoving, reconnect } from '../lib/archives';

const SUSPENDED_TOAST = 'server:websocket:token-error';

export default function useArchives(enabled = true) {
    return useQuery({
        queryKey: keys.archives,
        queryFn: getArchives,
        enabled,
        refetchInterval: (query) => (query.state.data?.some((archive) => isMoving(archive.status)) ? 5_000 : false),
    });
}

export function useArchiveOf(uuid: string, enabled = true) {
    const query = useArchives(enabled);
    const archive = query.data?.find((item) => item.server === uuid);
    const locked = query.data ? isLocked(archive?.status) : undefined;
    const known = useRef(locked);

    useEffect(() => {
        if (known.current !== undefined && known.current !== locked) {
            reconnect();
        }

        known.current = locked;

        if (!locked) {
            return;
        }

        const timer = setTimeout(() => toast.dismiss(SUSPENDED_TOAST), 1_000);

        return () => clearTimeout(timer);
    }, [locked]);

    return { archive, query };
}
