<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Booking;
use App\Models\FnbOrder;
use App\Models\StockTransaction;
use App\Services\MidtransDirectDebitService;
use Illuminate\Support\Facades\Log;
use SnapBi\SnapBi;

class WebhookController extends Controller
{
    public function midtransHandler(Request $request)
    {
        $payload = $request->all();

        if (empty($payload)) {
            $payload = json_decode($request->getContent(), true) ?: [];
        }

        if (empty($payload['order_id']) || empty($payload['transaction_status'])) {
            Log::warning('Midtrans Webhook: payload tidak lengkap', ['payload' => $payload]);

            return response()->json(['message' => 'Invalid webhook payload'], 422);
        }

        if (!$this->signatureIsValid($payload)) {
            Log::warning('Midtrans Webhook: signature tidak valid', [
                'order_id' => $payload['order_id'] ?? null,
            ]);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $transactionStatus = (string) $payload['transaction_status'];
        $orderId = (string) $payload['order_id'];
        $customField1 = (string) ($payload['custom_field1'] ?? '');
        $fraudStatus = (string) ($payload['fraud_status'] ?? '');

        Log::info('Midtrans Webhook diterima', [
            'order_id' => $orderId,
            'transaction_status' => $transactionStatus,
            'payment_type' => $payload['payment_type'] ?? null,
        ]);

        if (strpos($orderId, 'ORDER-') === 0 && !empty($customField1)) {
            $this->updateBookings($customField1, $transactionStatus, $fraudStatus);
        } elseif (strpos($orderId, 'FNB-') === 0) {
            $this->updateFnbOrder($orderId, $payload, $transactionStatus, $fraudStatus);
        } else {
            Log::warning('Midtrans Webhook: order_id tidak dikenali', ['order_id' => $orderId]);
        }

        return response()->json(['message' => 'Webhook processed successfully'], 200);
    }

    public function pakasirHandler(Request $request)
    {
        $payload = $request->all();

        if (empty($payload)) {
            $payload = json_decode($request->getContent(), true) ?: [];
        }

        $orderId = (string) ($payload['order_id'] ?? '');
        $rawStatus = (string) ($payload['status'] ?? '');

        if ($orderId === '' || $rawStatus === '') {
            Log::warning('Pakasir Webhook: payload tidak lengkap', ['payload' => $payload]);

            return response()->json(['message' => 'Invalid webhook payload'], 422);
        }

        $configuredProject = config('services.pakasir.project');
        if ($configuredProject && !empty($payload['project']) && $payload['project'] !== $configuredProject) {
            Log::warning('Pakasir Webhook: project mismatch', [
                'received' => $payload['project'],
                'expected' => $configuredProject,
            ]);

            return response()->json(['message' => 'Invalid project'], 403);
        }

        Log::info('Pakasir Webhook diterima', [
            'order_id' => $orderId,
            'status' => $rawStatus,
            'amount' => $payload['amount'] ?? null,
            'payment_method' => $payload['payment_method'] ?? null,
        ]);

        $paymentStatus = $this->paymentStatusFromPakasir($rawStatus);
        $paymentMethod = (string) ($payload['payment_method'] ?? 'pakasir');

        if (strpos($orderId, 'ORDER-') === 0) {
            $customField1 = (string) ($payload['custom_field1'] ?? '');
            $bookingIds = $this->bookingIdsFromPakasirOrderId($orderId, $customField1);
            $this->updateBookingsByStatus($bookingIds, $paymentStatus);
        } elseif (strpos($orderId, 'FNB-') === 0) {
            $this->updateFnbOrderFromPakasir($orderId, $payload, $paymentStatus, $paymentMethod);
        } else {
            Log::warning('Pakasir Webhook: order_id tidak dikenali', ['order_id' => $orderId]);
        }

        return response()->json(['message' => 'Webhook processed successfully'], 200);
    }

    public function snapBiDirectDebitHandler(Request $request, MidtransDirectDebitService $directDebit)
    {
        $payload = $request->all();

        if (empty($payload)) {
            $payload = json_decode($request->getContent(), true) ?: [];
        }

        $orderId = (string) ($payload['originalPartnerReferenceNo'] ?? '');
        if ($orderId === '' || empty($payload['latestTransactionStatus'])) {
            Log::warning('Midtrans Snap-BI Webhook: payload tidak lengkap', ['payload' => $payload]);

            return response()->json(['message' => 'Invalid webhook payload'], 422);
        }

        if (!$this->snapBiSignatureIsValid($request, $payload, $directDebit)) {
            Log::warning('Midtrans Snap-BI Webhook: signature tidak valid', ['order_id' => $orderId]);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $paymentStatus = $directDebit->directDebitStatusToPaymentStatus($payload['latestTransactionStatus'] ?? null);

        Log::info('Midtrans Snap-BI Webhook diterima', [
            'order_id' => $orderId,
            'latest_transaction_status' => $payload['latestTransactionStatus'] ?? null,
            'payment_status' => $paymentStatus,
        ]);

        if (strpos($orderId, 'FNB-') === 0) {
            $this->updateFnbOrderFromDirectDebit($orderId, $payload, $paymentStatus);
        } elseif (strpos($orderId, 'ORDER-') === 0) {
            $this->updateBookingsFromDirectDebit($orderId, $paymentStatus);
        } else {
            Log::warning('Midtrans Snap-BI Webhook: order_id tidak dikenali', ['order_id' => $orderId]);
        }

        return response()->json(['message' => 'Webhook processed successfully'], 200);
    }

    private function updateBookings(string $bookingIdsValue, string $transactionStatus, string $fraudStatus): void
    {
        $bookingIds = collect(explode(',', $bookingIdsValue))
            ->map(fn ($id) => trim($id))
            ->filter(fn ($id) => ctype_digit($id))
            ->values()
            ->all();

        if (empty($bookingIds)) {
            Log::warning('Midtrans Webhook: custom_field1 booking kosong', [
                'custom_field1' => $bookingIdsValue,
            ]);

            return;
        }

        $paymentStatus = $this->paymentStatusFromMidtrans($transactionStatus, $fraudStatus);

        if ($paymentStatus === 'paid') {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'booked']); // 'booked' = paid, waiting admin confirmation
        } elseif (in_array($paymentStatus, ['cancelled', 'failed', 'expired'], true)) {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'cancelled']);
        } elseif ($paymentStatus === 'pending') {
            Booking::whereIn('id', $bookingIds)
                ->whereNotIn('status', ['booked', 'confirmed']) // don't revert already-paid bookings
                ->update(['status' => 'pending']);
        }
    }

    private function updateFnbOrder(string $orderId, array $payload, string $transactionStatus, string $fraudStatus): void
    {
        $order = FnbOrder::where('midtrans_order_id', $orderId)->first();

        if (!$order) {
            Log::warning('Midtrans Webhook: F&B order tidak ditemukan', ['order_id' => $orderId]);

            return;
        }

        $paymentStatus = $this->paymentStatusFromMidtrans($transactionStatus, $fraudStatus);

        if ($order->status === 'paid' && $paymentStatus === 'pending') {
            $paymentStatus = 'paid';
        }

        $updates = [
            'status' => $paymentStatus,
            'payment_method' => $payload['payment_type'] ?? $order->payment_method,
            'midtrans_transaction_id' => $payload['transaction_id'] ?? $order->midtrans_transaction_id,
            'midtrans_payload' => $payload,
        ];

        if ($paymentStatus === 'paid' && !$order->paid_at) {
            $updates['paid_at'] = now();
            
            // Reduce stock when payment is successful
            $this->reduceStockForOrder($order);
        }

        $order->update($updates);
    }

    private function updateBookingsFromDirectDebit(string $orderId, string $paymentStatus): void
    {
        $bookingIds = $this->bookingIdsFromDirectDebitOrderId($orderId);

        if (empty($bookingIds)) {
            Log::warning('Midtrans Snap-BI Webhook: booking id kosong', ['order_id' => $orderId]);

            return;
        }

        if ($paymentStatus === 'paid') {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'booked']); // 'booked' = paid, waiting admin confirmation
        } elseif (in_array($paymentStatus, ['cancelled', 'failed', 'expired'], true)) {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'cancelled']);
        } elseif ($paymentStatus === 'pending') {
            Booking::whereIn('id', $bookingIds)
                ->whereNotIn('status', ['booked', 'confirmed']) // don't revert already-paid bookings
                ->update(['status' => 'pending']);
        }
    }

    private function updateFnbOrderFromDirectDebit(string $orderId, array $payload, string $paymentStatus): void
    {
        $order = FnbOrder::where('midtrans_order_id', $orderId)->first();

        if (!$order) {
            Log::warning('Midtrans Snap-BI Webhook: F&B order tidak ditemukan', ['order_id' => $orderId]);

            return;
        }

        if ($order->status === 'paid' && $paymentStatus === 'pending') {
            $paymentStatus = 'paid';
        }

        $updates = [
            'status' => $paymentStatus,
            'payment_method' => 'dana',
            'midtrans_transaction_id' => $payload['originalReferenceNo'] ?? $order->midtrans_transaction_id,
            'midtrans_payload' => $payload,
        ];

        if ($paymentStatus === 'paid' && !$order->paid_at) {
            $updates['paid_at'] = now();
            
            // Reduce stock when payment is successful
            $this->reduceStockForOrder($order);
        }

        $order->update($updates);
    }

    private function reduceStockForOrder(FnbOrder $order): void
    {
        $items = $order->items ?? [];
        
        foreach ($items as $item) {
            $menuId = $item['menu_id'] ?? null;
            $quantity = (int) ($item['quantity'] ?? 0);
            
            if ($menuId && $quantity > 0) {
                $menu = \App\Models\Menu::find($menuId);
                if ($menu) {
                    $reduced = $menu->reduceStock($quantity);

                    if ($reduced) {
                        // Catat ke stock_transactions untuk laporan stok admin
                        StockTransaction::create([
                            'menu_id'  => $menu->id,
                            'type'     => 'out',
                            'quantity' => $quantity,
                            'note'     => 'Penjualan otomatis (FnB Order: ' . $order->midtrans_order_id . ')',
                        ]);

                        Log::info('Stock reduced for menu', [
                            'menu_id'         => $menuId,
                            'menu_name'       => $menu->name,
                            'quantity'        => $quantity,
                            'remaining_stock' => $menu->fresh()->stock,
                        ]);
                    } else {
                        Log::warning('Stock tidak mencukupi saat proses webhook', [
                            'menu_id'       => $menuId,
                            'menu_name'     => $menu->name,
                            'requested_qty' => $quantity,
                            'current_stock' => $menu->stock,
                        ]);
                    }
                }
            }
        }
    }

    private function paymentStatusFromMidtrans(string $transactionStatus, string $fraudStatus): string
    {
        if ($transactionStatus === 'capture') {
            return $fraudStatus === 'challenge' ? 'pending' : 'paid';
        }

        if ($transactionStatus === 'settlement') {
            return 'paid';
        }

        if ($transactionStatus === 'pending') {
            return 'pending';
        }

        if ($transactionStatus === 'expire') {
            return 'expired';
        }

        if (in_array($transactionStatus, ['cancel', 'deny'], true)) {
            return 'cancelled';
        }

        if ($transactionStatus === 'failure') {
            return 'failed';
        }

        if (in_array($transactionStatus, ['refund', 'partial_refund'], true)) {
            return 'refunded';
        }

        return 'pending';
    }

    private function signatureIsValid(array $payload): bool
    {
        $requiredFields = ['order_id', 'status_code', 'gross_amount', 'signature_key'];

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                Log::warning('Midtrans Webhook: signature field kosong', ['field' => $field]);

                return app()->environment('local', 'testing');
            }
        }

        $expectedSignature = hash(
            'sha512',
            $payload['order_id'] . $payload['status_code'] . $payload['gross_amount'] . config('services.midtrans.server_key')
        );

        return hash_equals($expectedSignature, (string) $payload['signature_key']);
    }

    private function snapBiSignatureIsValid(Request $request, array $payload, MidtransDirectDebitService $directDebit): bool
    {
        $publicKey = config('services.midtrans.snap_bi.public_key');

        if (blank($publicKey)) {
            return app()->environment('local', 'testing');
        }

        try {
            $directDebit->configure();

            return SnapBi::notification()
                ->withBody($payload)
                ->withSignature((string) $request->header('X-Signature'))
                ->withTimeStamp((string) $request->header('X-Timestamp'))
                ->withNotificationUrlPath('/v1.0/debit/notify')
                ->isWebhookNotificationVerified();
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function bookingIdsFromDirectDebitOrderId(string $orderId): array
    {
        if (!preg_match('/^ORDER-([0-9.]+)-/', $orderId, $matches)) {
            return [];
        }

        return collect(explode('.', $matches[1]))
            ->filter(fn ($id) => ctype_digit($id))
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function paymentStatusFromPakasir(string $status): string
    {
        $normalized = strtolower(trim($status));

        if (in_array($normalized, ['completed', 'success', 'paid', 'settlement'], true)) {
            return 'paid';
        }

        if ($normalized === 'pending') {
            return 'pending';
        }

        if (in_array($normalized, ['cancelled', 'canceled', 'failed', 'expired', 'expire', 'deny'], true)) {
            return 'cancelled';
        }

        return 'pending';
    }

    private function bookingIdsFromPakasirOrderId(string $orderId, string $customField1 = ''): array
    {
        if (!empty($customField1)) {
            $ids = collect(explode(',', $customField1))
                ->map(fn ($id) => trim($id))
                ->filter(fn ($id) => ctype_digit($id))
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            if (!empty($ids)) {
                return $ids;
            }
        }

        if (preg_match('/^ORDER-([0-9.,]+)/i', $orderId, $matches)) {
            $clean = str_replace(',', '.', $matches[1]);

            return collect(explode('.', $clean))
                ->filter(fn ($id) => ctype_digit($id))
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        return [];
    }

    private function updateBookingsByStatus(array $bookingIds, string $paymentStatus): void
    {
        if (empty($bookingIds)) {
            Log::warning('Pakasir Webhook: booking ID kosong');

            return;
        }

        if ($paymentStatus === 'paid') {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'booked']); // 'booked' = paid, waiting admin confirmation
        } elseif (in_array($paymentStatus, ['cancelled', 'failed', 'expired'], true)) {
            Booking::whereIn('id', $bookingIds)->update(['status' => 'cancelled']);
        } elseif ($paymentStatus === 'pending') {
            Booking::whereIn('id', $bookingIds)
                ->whereNotIn('status', ['booked', 'confirmed'])
                ->update(['status' => 'pending']);
        }
    }

    private function updateFnbOrderFromPakasir(string $orderId, array $payload, string $paymentStatus, string $paymentMethod): void
    {
        $order = FnbOrder::where('midtrans_order_id', $orderId)->first();

        if (!$order) {
            Log::warning('Pakasir Webhook: F&B order tidak ditemukan', ['order_id' => $orderId]);

            return;
        }

        if ($order->status === 'paid' && $paymentStatus === 'pending') {
            $paymentStatus = 'paid';
        }

        $updates = [
            'status' => $paymentStatus,
            'payment_method' => $paymentMethod ?: $order->payment_method,
            'midtrans_payload' => $payload,
        ];

        if ($paymentStatus === 'paid' && !$order->paid_at) {
            $updates['paid_at'] = now();
            $this->reduceStockForOrder($order);
        }

        $order->update($updates);
    }
}
