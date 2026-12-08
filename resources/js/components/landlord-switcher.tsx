import { Link } from '@inertiajs/react';
import { Check, ChevronsUpDown } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { update } from '@/routes/landlord-context';
import type { LandlordContext } from '@/types';

export function LandlordSwitcher({ landlord }: { landlord: LandlordContext }) {
    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton data-test="landlord-switcher">
                            <span className="truncate">
                                {landlord.display_name}
                            </span>
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" className="min-w-56">
                        <DropdownMenuLabel>Acting for</DropdownMenuLabel>
                        {landlord.accessible.map((item) => (
                            <DropdownMenuItem key={item.id} asChild>
                                <Link
                                    href={update()}
                                    method="put"
                                    data={{ landlord_id: item.id }}
                                    as="button"
                                    className="flex w-full cursor-pointer items-center"
                                    data-test={`switch-landlord-${item.id}`}
                                >
                                    <span className="truncate">
                                        {item.display_name}
                                    </span>
                                    {item.id === landlord.id && (
                                        <Check className="ml-auto size-4" />
                                    )}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
