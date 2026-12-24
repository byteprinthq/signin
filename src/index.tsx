import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import Account, { Connect } from './Account';
import { ButtonsAbove, ButtonsBelow } from './SignIn';
import { tell, type Shown } from './shown';

export default definePterodactylExtension({
    setup({ slots, screens, config }) {
        tell(config as unknown as Shown);
        slots.register('auth.login.before', ButtonsAbove);
        slots.register('auth.login.form.after', ButtonsBelow);
        slots.register('account.overview.before', Connect);
        slots.register('account.overview.after', Account);
        screens.register('providers', () => import('./admin/Page'));
    },
});
