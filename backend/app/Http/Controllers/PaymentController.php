<?php

namespace App\Http\Controllers;

use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\OrderFlow;
use App\Support\ReceiptImage;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PaymentController extends Controller
{
    private const IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const PRIVATE_CACHE = 'private, no-store';

    public function index(string $id): JsonResponse
    {
        $order = $this->invoice($id);

        return $this->json($this->summary((int) $order->id, (int) $order->total));
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $today = now(BusinessTime::zone())->toDateString();
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:20'],
            'paidOn' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'reference' => ['nullable', 'string', 'max:255'],
            'receipt' => ['nullable', 'file', 'max:5120'],
            // Client-generated id of this submit: a repeated submit (double click, retry) is recorded once.
            'requestKey' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9-]{8,64}\z/'],
        ], [
            'paidOn.before_or_equal' => __('Payment date cannot be in the future.'),
            'paidOn.date_format' => __('Enter the payment date as YYYY-MM-DD.'),
            'receipt.max' => __('The receipt image must not exceed 5 MB.'),
        ]);

        $places = Money::places();
        $raw = (string) $data['amount'];
        // Whole rupiah in IDR; the one exception is paying off a balance that still has sen
        // (left from amounts entered in MYR), checked against the balance below.
        if (! preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/', $raw)) {
            throw ValidationException::withMessages(['amount' => $places === 0 ? __('Enter a positive amount in whole rupiah.') : __('Enter a positive amount with up to two decimal places.')]);
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $amount = (int) $whole * Money::SCALE + (int) str_pad(substr($fraction, 0, 2), 2, '0');
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('Payment must be greater than zero.')]);
        }
        $order = $this->invoice($id);
        $orderId = (int) $order->id;
        $key = $data['requestKey'] ?? null;
        if ($key !== null && DB::table('invoice_payments')->where('order_id', $orderId)->where('request_key', $key)->exists()) {
            return $this->json($this->summary($orderId, (int) $order->total) + ['duplicate' => true]);
        }
        $file = $data['receipt'] ?? null;
        $path = null;
        $mime = null;
        $disk = Storage::disk('local');

        try {
            if ($file instanceof UploadedFile) {
                $mime = $this->receiptMime($file);
                $dir = 'invoice-receipts/'.$orderId;
                $name = Str::uuid().'.'.self::IMAGE_EXTENSIONS[$mime];
                $path = $dir.'/'.$name;
                // Stored as a freshly encoded image, so nothing appended to the upload is kept.
                abort_unless($disk->put($path, ReceiptImage::reencode($file->getPathname(), $mime), 'private'), 500, 'Could not save the receipt.');
            }

            $summary = DB::transaction(function () use ($request, $id, $orderId, $data, $amount, $path, $mime, $places, $key) {
                $invoice = $this->invoice($id, lock: true);
                if ($key !== null && DB::table('invoice_payments')->where('order_id', $orderId)->where('request_key', $key)->exists()) {
                    return null;
                }
                $paid = (int) DB::table('invoice_payments')->where('order_id', $orderId)->whereNull('voided_at')->sum('amount');
                $balance = (int) $invoice->total - $paid;
                abort_if($amount > $balance, 409, __('The payment exceeds the outstanding balance. Refresh the invoice to see the current balance.'));
                if ($places === 0 && $amount % Money::SCALE !== 0 && $amount !== $balance) {
                    throw ValidationException::withMessages(['amount' => __('Enter a positive amount in whole rupiah.')]);
                }

                $at = now('UTC')->toDateTimeString();
                try {
                    $paymentId = DB::table('invoice_payments')->insertGetId([
                        'order_id' => $orderId,
                        'amount' => $amount,
                        'paid_on' => $data['paidOn'],
                        'reference' => $data['reference'] ?? null,
                        'receipt_path' => $path,
                        'receipt_mime' => $mime,
                        'recorded_by' => $request->user()->id,
                        'created_at' => $at,
                        'request_key' => $key,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    return null;
                }
                OrderDeskController::paymentEvent($orderId, (int) $request->user()->id, 'payment_recorded', $at, [
                    'paymentId' => $paymentId, 'amount' => $amount, 'paidOn' => $data['paidOn'], 'reference' => $data['reference'] ?? null,
                ]);
                OrderFlow::settle($orderId, (int) $request->user()->id, $at);

                return $this->summary($orderId, (int) $invoice->total);
            }, 3);
        } catch (Throwable $error) {
            if ($path !== null) {
                try {
                    if (! $disk->delete($path)) {
                        report('A receipt upload could not be cleaned up.');
                    }
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }
        if ($summary === null) {
            // The same submit was recorded by a parallel request; drop this copy's receipt.
            if ($path !== null) {
                $disk->delete($path);
            }

            return $this->json($this->summary($orderId, (int) $order->total) + ['duplicate' => true]);
        }

        return $this->json($summary, 201);
    }

    /**
     * Corrects a mistaken payment: it stays listed (struck through, with the reason)
     * and in the order history, but no longer counts towards the paid total.
     * Record the right amount as a new payment afterwards.
     */
    public function void(Request $request, string $id, string $payment): JsonResponse
    {
        abort_unless(preg_match('/^\d{1,15}$/D', $payment) && (int) $payment > 0, 422, __(':label must be a positive integer.', ['label' => __('ID')]));
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => __('Enter why this payment is being voided.'),
        ]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Enter why this payment is being voided.')]);
        }
        $userId = (int) $request->user()->id;

        $summary = DB::transaction(function () use ($id, $payment, $reason, $userId) {
            $invoice = $this->invoice($id, lock: true);
            $row = DB::table('invoice_payments')->where('order_id', $invoice->id)->where('id', (int) $payment)->lockForUpdate()->first()
                ?? abort(404, __('Payment not found.'));
            abort_if($row->voided_at !== null, 409, __('This payment has already been voided.'));
            $at = now('UTC')->toDateTimeString();
            DB::table('invoice_payments')->where('id', $row->id)->update(['voided_at' => $at, 'voided_by' => $userId, 'void_reason' => $reason]);
            OrderDeskController::paymentEvent((int) $invoice->id, $userId, 'payment_voided', $at, [
                'paymentId' => (int) $row->id, 'amount' => (int) $row->amount, 'paidOn' => $row->paid_on, 'reference' => $row->reference, 'reason' => $reason,
            ]);
            OrderFlow::settle((int) $invoice->id, $userId, $at);

            return $this->summary((int) $invoice->id, (int) $invoice->total);
        }, 3);

        return $this->json($summary);
    }

    public function receipt(string $id, string $payment): StreamedResponse
    {
        $row = DB::table('invoice_payments')
            ->where('order_id', $id)
            ->where('id', $payment)
            ->first(['receipt_path', 'receipt_mime']);
        abort_unless($row && $row->receipt_path && isset(self::IMAGE_EXTENSIONS[$row->receipt_mime]), 404, 'Receipt not found.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($row->receipt_path), 404, 'Receipt not found.');

        return $disk->response($row->receipt_path, 'receipt.'.self::IMAGE_EXTENSIONS[$row->receipt_mime], [
            'Content-Type' => $row->receipt_mime,
            'Cache-Control' => self::PRIVATE_CACHE,
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    private function invoice(string $id, bool $lock = false): object
    {
        $query = DB::table('orders')->where('id', $id);
        $order = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'status', 'total', 'invoice_number']);
        abort_unless($order, 404, __('Invoice not found.'));
        // Reading the list also works while an edited invoice waits for new prices, and after a refund.
        $readable = $order->invoice_number !== null && in_array($order->status, ['pending', 'refunded'], true);
        abort_unless(OrderFlow::billed($order->status) || (! $lock && $readable), 409, __('Payments can only be recorded for issued invoices.'));

        return $order;
    }

    private function receiptMime(UploadedFile $file): string
    {
        $mime = $file->getMimeType();
        $headers = @getimagesize($file->getPathname());
        if (! $headers || ! isset(self::IMAGE_EXTENSIONS[$mime]) || $headers['mime'] !== $mime
            || $headers[0] < 1 || $headers[1] < 1 || $headers[0] * $headers[1] > ReceiptImage::MAX_PIXELS) {
            throw ValidationException::withMessages(['receipt' => __('Upload a valid JPEG, PNG, or WebP receipt image.')]);
        }

        return $mime;
    }

    private function summary(int $orderId, int $invoiceTotal): array
    {
        $records = DB::table('invoice_payments as p')
            ->join('users as u', 'u.id', '=', 'p.recorded_by')
            ->leftJoin('users as v', 'v.id', '=', 'p.voided_by')
            ->where('p.order_id', $orderId)
            ->orderByDesc('p.id')
            ->get(['p.id', 'p.amount', 'p.paid_on', 'p.reference', 'p.receipt_path', 'p.created_at', 'u.username', 'p.voided_at', 'p.void_reason', 'v.username as voided_username']);
        $paid = (int) $records->whereNull('voided_at')->sum('amount');
        $balance = $invoiceTotal - $paid;

        return [
            'payments' => $records->map(fn ($row) => [
                'id' => (int) $row->id,
                'amount' => Money::out($row->amount),
                'paidOn' => $row->paid_on,
                'reference' => $row->reference,
                'receiptUrl' => $row->receipt_path ? route('invoice-payments.receipt', ['id' => $orderId, 'payment' => $row->id], false) : null,
                'recordedBy' => $row->username,
                'createdAt' => CarbonImmutable::parse($row->created_at, 'UTC')->toISOString(),
                'voidedAt' => $row->voided_at === null ? null : CarbonImmutable::parse($row->voided_at, 'UTC')->toISOString(),
                'voidedBy' => $row->voided_username,
                'voidReason' => $row->void_reason,
            ])->all(),
            'total' => Money::out($invoiceTotal),
            'paidTotal' => Money::out($paid),
            'balance' => Money::out(max(0, $balance)),
            // Paid more than the (edited) invoice total: shown as a credit, never hidden.
            'overpaid' => Money::out(max(0, -$balance)),
            'status' => $balance <= 0 ? 'paid' : ($paid === 0 ? 'unpaid' : 'partially_paid'),
        ];
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => self::PRIVATE_CACHE]);
    }
}
