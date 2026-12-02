<?php

namespace App\Http\Controllers;

use App\Support\BusinessTime;
use App\Support\OrderFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Paid amount (stored integer) for the outer `orders` row. */
    public const PAID_SQL = '(SELECT COALESCE(SUM(invoice_payments.amount), 0) FROM invoice_payments WHERE invoice_payments.order_id = orders.id AND invoice_payments.voided_at IS NULL)';

    /**
     * limit/offset paging. Returns null when the client did not ask for a page,
     * so older callers (and form pick lists) still get the full array.
     *
     * @return array{0:int,1:int}|null
     */
    protected function pageParams(Request $request): ?array
    {
        $this->rejectListParams($request);
        $offset = $request->query('offset', '0');
        abort_unless(is_string($offset) && preg_match('/^\d{1,9}$/D', $offset), 422, __('offset must be zero or a positive integer.'));
        if (! $request->query->has('limit')) {
            return null;
        }
        $limit = $request->query('limit');
        abort_unless(is_string($limit) && preg_match('/^\d{1,3}$/D', $limit) && (int) $limit >= 1 && (int) $limit <= 100, 422, __('limit must be between 1 and 100.'));
        abort_unless(is_string($offset) && preg_match('/^\d{1,9}$/D', $offset), 422, __('offset must be zero or a positive integer.'));

        return [(int) $limit, (int) $offset];
    }

    /** One page of rows plus the total that matched, mapped to payloads. */
    protected function page(Builder $query, array $page, callable $map, array $extra = []): array
    {
        [$limit, $offset] = $page;
        $total = (clone $query)->count();
        $rows = $query->offset($offset)->limit($limit)->get();

        return ['items' => array_values($map($rows)), 'total' => $total, 'limit' => $limit, 'offset' => $offset] + $extra;
    }

    /** List filters are single values: limit[]=1 or status[]=x is a 422, never a server error. */
    protected function rejectListParams(Request $request): void
    {
        foreach (['limit', 'offset', 'q', 'status', 'from', 'to', 'active', 'customerId', 'month', 'sort', 'scope'] as $name) {
            abort_if(is_array($request->query($name)), 422, __('The :name parameter must be a single value.', ['name' => $name]));
        }
    }

    protected function searchTerm(Request $request): string
    {
        $this->rejectListParams($request);
        $q = $request->query('q', '');

        return is_string($q) ? mb_substr(trim($q), 0, 100) : '';
    }

    protected function like(string $term): string
    {
        return '%'.addcslashes(mb_strtolower($term), '\\%_').'%';
    }

    /** Order code search: "#0012", "0012" and "12" all find order 12. */
    protected function orderIdFromTerm(string $term): ?int
    {
        return preg_match('/^#?0*(\d{1,9})$/D', $term, $m) ? (int) $m[1] : null;
    }

    /** Local business date (YYYY-MM-DD) to the UTC bound used in stored timestamps. */
    protected function utcBound(mixed $value, bool $end): ?string
    {
        abort_if(is_array($value), 422, __('Dates must use YYYY-MM-DD.'));
        if (! is_string($value) || $value === '') {
            return null;
        }
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)), 422, __('Dates must use YYYY-MM-DD.'));
        $local = CarbonImmutable::parse($value, BusinessTime::zone());

        return ($end ? $local->addDay() : $local)->utc()->toDateTimeString();
    }

    /**
     * SQL that limits `orders` to one status (pending … refunded, cancelled), or for the
     * invoice list to a payment state of a billed order (due, partial, paid).
     */
    protected function whereOrderState(Builder $query, mixed $state): void
    {
        abort_unless(is_string($state), 422, __('Unknown status filter.'));
        $paid = self::PAID_SQL;
        $billed = OrderFlow::billedSql();
        match (true) {
            $state === 'all' => null,
            in_array($state, OrderFlow::STATUSES, true) => $query->where('orders.status', $state),
            $state === 'due' => $query->whereRaw($billed)->whereRaw("$paid = 0")->whereRaw("$paid < orders.total"),
            $state === 'partial' => $query->whereRaw($billed)->whereRaw("$paid > 0")->whereRaw("$paid < orders.total"),
            $state === 'paid' => $query->whereRaw($billed)->whereRaw("$paid >= orders.total"),
            default => abort(422, __('Unknown status filter.')),
        };
    }
}
