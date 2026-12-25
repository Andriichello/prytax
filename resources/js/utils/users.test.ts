import { describe, expect, it } from 'vitest';
import { signedInAs } from '@/utils/users';

describe('signedInAs', () => {
    it('shows the e-mail and the roles', () => {
        expect(signedInAs({ email: 'olena@example.com', roles: ['owner'] }, false)).toBe('olena@example.com · власник');
    });

    it('shows a made-up e-mail too, while others may sign in, as signing in asks for it', () => {
        expect(signedInAs({ email: '4jl-cud-0ca@prytax.invalid', roles: ['owner'] }, false)).toBe('4jl-cud-0ca@prytax.invalid · власник');
    });

    it('shows nothing for the only user of one person\'s installation, whose e-mail is made up', () => {
        expect(signedInAs({ email: '4jl-cud-0ca@prytax.invalid', roles: ['owner'] }, true)).toBeNull();
    });
});
