import { Link, usePage } from '@inertiajs/react';
import {
    Building2,
    House,
    LayoutGrid,
    UserCog,
    Users,
    Wallet,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { LandlordSwitcher } from '@/components/landlord-switcher';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as managersIndex } from '@/routes/managers';
import { index as paymentsIndex } from '@/routes/payments';
import { index as propertiesIndex } from '@/routes/properties';
import { homes as myHomes } from '@/routes/tenant';
import { index as tenantsIndex } from '@/routes/tenants';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const { auth, landlord, nav } = usePage().props;
    const role = auth.activeRole;
    const isOwner = role === 'landlord';
    // `landlord` is only shared on landlord-context pages; `nav` is a read-only fallback everywhere else.
    const ctx = landlord ?? nav;
    const permissions = ctx?.permissions ?? [];

    const mainNavItems: NavItem[] = [];

    if (role === 'tenant') {
        mainNavItems.push({ title: 'My homes', href: myHomes(), icon: House });
    } else {
        mainNavItems.push({
            title: 'Dashboard',
            href: dashboard(),
            icon: LayoutGrid,
        });
    }

    if (role === 'landlord' || role === 'manager') {
        mainNavItems.push({
            title: 'Properties',
            href: propertiesIndex(),
            icon: Building2,
        });

        if (isOwner || permissions.includes('tenants.view')) {
            mainNavItems.push({
                title: 'Tenants',
                href: tenantsIndex(),
                icon: Users,
            });
        }

        if (
            isOwner ||
            (permissions.includes('tenants.view') &&
                permissions.includes('payments.view'))
        ) {
            mainNavItems.push({
                title: 'Payments',
                href: paymentsIndex(),
                icon: Wallet,
            });
        }

        if (isOwner) {
            mainNavItems.push({
                title: 'Managers',
                href: managersIndex(),
                icon: UserCog,
            });
        }
    }

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                {role === 'manager' && ctx && ctx.accessible.length >= 2 && (
                    <LandlordSwitcher landlord={ctx} />
                )}
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
