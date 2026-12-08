import { Link, router, usePage } from '@inertiajs/react';
import { LogOut, Repeat, Settings } from 'lucide-react';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { logout } from '@/routes';
import { update as updateActiveRole } from '@/routes/active-role';
import { edit } from '@/routes/profile';
import type { Role, User } from '@/types';

type Props = {
    user: User;
};

const roleLabels: Partial<Record<Role, string>> = {
    landlord: 'Landlord',
    manager: 'Manager',
    tenant: 'Tenant',
};

export function UserMenuContent({ user }: Props) {
    const cleanup = useMobileNavigation();
    const { auth } = usePage().props;
    const otherRoles = auth.roles.filter(
        (role) => role !== auth.activeRole && role in roleLabels,
    );

    const handleLogout = () => {
        cleanup();
        router.flushAll();
    };

    return (
        <>
            <DropdownMenuLabel className="p-0 font-normal">
                <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                    <UserInfo user={user} showEmail={true} />
                </div>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                <DropdownMenuItem asChild>
                    <Link
                        className="block w-full cursor-pointer"
                        href={edit()}
                        prefetch
                        onClick={cleanup}
                    >
                        <Settings className="mr-2" />
                        Settings
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            {otherRoles.length > 0 && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuGroup>
                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                            Switch role
                        </DropdownMenuLabel>
                        {otherRoles.map((role) => (
                            <DropdownMenuItem key={role} asChild>
                                <Link
                                    className="flex w-full cursor-pointer items-center"
                                    href={updateActiveRole()}
                                    method="put"
                                    data={{ role }}
                                    as="button"
                                    onClick={cleanup}
                                    data-test={`switch-role-${role}`}
                                >
                                    <Repeat className="mr-2" />
                                    {roleLabels[role]}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuGroup>
                </>
            )}
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                <Link
                    className="block w-full cursor-pointer"
                    href={logout()}
                    as="button"
                    onClick={handleLogout}
                    data-test="logout-button"
                >
                    <LogOut className="mr-2" />
                    Log out
                </Link>
            </DropdownMenuItem>
        </>
    );
}
