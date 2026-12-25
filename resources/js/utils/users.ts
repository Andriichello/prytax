import type { Me } from '@/api/types';
import { roleName } from '@/utils/statuses';

/**
 * Whether the e-mail is made up, as one person's installation's (`k3x-9qa-w7m@prytax.invalid`, builds.md §1.4): the
 * reserved `invalid` domain never receives mail, so it means nothing to the person.
 */
export function isMadeUpEmail(email: string): boolean {
    return /@[^@]*invalid$/i.test(email.trim());
}

/**
 * Who is signed in, as the menus show it: the e-mail and the roles, with a made-up e-mail too once others may sign in, as
 * signing in then asks for it; nothing for the only user of one person's installation with a made-up e-mail, who
 * couldn't be anyone else.
 *
 * @param isOnlyUser Whether the installation is one person's with this user alone (`password_only`).
 */
export function signedInAs(user: Pick<Me, 'email' | 'roles'>, isOnlyUser: boolean): string | null {
    return isOnlyUser && isMadeUpEmail(user.email) ? null : `${user.email} · ${user.roles.map(roleName).join(', ')}`;
}
