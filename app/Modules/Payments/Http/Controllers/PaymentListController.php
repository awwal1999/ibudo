<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\PaymentFilters;
use App\Modules\Payments\Support\CsvCell;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;
use App\Support\BusinessDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentListController extends Controller
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $scope = $this->scope($request);
        $filters = PaymentFilters::fromRequest($request);

        $payments = $this->query($scope, $filters)
            ->orderByDesc('paid_on')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Payment $payment) => [
                ...AccountRows::payment($payment, internal: true, canReverse: false),
                'tenant_name' => $payment->tenant->name,
                'property_name' => $payment->lease->unit->property->name,
                'unit_label' => $payment->lease->unit->label,
                'lease_id' => $payment->lease_id,
            ]);

        return Inertia::render('payments/index', [
            'payments' => $payments,
            'filters' => $filters->toArray(),
            'properties' => Property::query()
                ->visibleTo($scope)
                ->orderBy('name')
                ->get(['properties.id', 'properties.name'])
                ->map(fn (Property $property) => ['id' => $property->id, 'label' => $property->name]),
            'statuses' => PaymentStatus::options(),
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Payment::class);

        $query = $this->query($this->scope($request), PaymentFilters::fromRequest($request))
            ->orderBy('paid_on')
            ->orderBy('id');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'Paid on', 'Tenant', 'Property', 'Unit', 'Amount', 'Net amount', 'Currency', 'Status', 'Method',
                'Note', 'Recorded by', 'Reversed at', 'Reversal reason',
            ], ',', '"', '');

            $query->chunk(500, function (Collection $payments) use ($out): void {
                foreach ($payments as $payment) {
                    /** @var Payment $payment */
                    fputcsv($out, [
                        $payment->paid_on->toDateString(),
                        CsvCell::text($payment->tenant->name),
                        CsvCell::text($payment->lease->unit->property->name),
                        CsvCell::text($payment->lease->unit->label),
                        $payment->amount->toDecimalString(),
                        // Reversed payments net to zero, so summing this column gives money actually received.
                        $payment->status === PaymentStatus::Succeeded ? $payment->amount->toDecimalString() : '0.00',
                        $payment->amount->currency,
                        $payment->status->label(),
                        $payment->method->label(),
                        CsvCell::text($payment->note ?? ''),
                        CsvCell::text($payment->recordedBy->name ?? ''),
                        $payment->reversed_at?->setTimezone((string) config('ibudo.timezone'))->toDateTimeString() ?? '',
                        CsvCell::text($payment->reversal_reason ?? ''),
                    ], ',', '"', '');
                }
            });

            fclose($out);
        }, 'payments-'.BusinessDate::today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return Builder<Payment>
     */
    private function query(AccessScope $scope, PaymentFilters $filters): Builder
    {
        return $filters->apply(Payment::query()->visibleTo($scope))
            ->with(['tenant', 'lease.unit.property', 'recordedBy']);
    }

    private function scope(Request $request): AccessScope
    {
        /** @var User $user */
        $user = $request->user();

        return $this->access->forUserOrFail($user);
    }
}
