import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import type { LeaseAccount } from '@/types';

type Props = {
    account: LeaseAccount;
    /** Wording for the reader: the landlord side or the tenant. */
    viewer?: 'landlord' | 'tenant';
};

export default function AccountSummary({
    account,
    viewer = 'landlord',
}: Props) {
    const balance = account.balance.amount;
    const tenant = viewer === 'tenant';
    const caption =
        balance > 0
            ? tenant
                ? 'You owe'
                : 'Owed by the tenant'
            : balance < 0
              ? tenant
                  ? 'You are in credit'
                  : 'Tenant is in credit'
              : 'All settled';

    return (
        <div className="grid gap-4 sm:grid-cols-3">
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Balance
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p
                        className="text-2xl font-semibold"
                        data-test="account-balance"
                    >
                        {formatMoney({
                            ...account.balance,
                            amount: Math.abs(balance),
                        })}
                    </p>
                    <p className="text-sm text-muted-foreground">{caption}</p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Unpaid invoices
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p className="text-2xl font-semibold">
                        {formatMoney(account.outstanding)}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Unused credit
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p className="text-2xl font-semibold">
                        {formatMoney(account.credit)}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        Applied to the next invoice
                    </p>
                </CardContent>
            </Card>
        </div>
    );
}
