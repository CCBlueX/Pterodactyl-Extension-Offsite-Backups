import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import ArchivedConsole from './components/ArchivedConsole';

export default definePterodactylExtension({
    setup({ screens, slots, views }) {
        screens.register('admin', () => import('./screens/AdminScreen'));
        screens.register('server-tab', () => import('./screens/ServerTab'));
        views.override('server.backups', { load: () => import('./views/BackupList') });
        views.override('server.conflict', { load: () => import('./views/ArchivedServer') });
        views.override('dashboard.serverCard.metrics', { load: () => import('./views/ServerCardMetrics') });
        slots.register('server.console.before', ArchivedConsole);
    },
});
