<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KHQR\BakongKHQR;
use KHQR\Helpers\KHQRData;
use KHQR\Helpers\Utils;
use KHQR\Models\IndividualInfo;
use KHQR\Models\MerchantInfo;
use RuntimeException;
use Throwable;

class BakongKhqrService
{
    public function __construct(
        protected ReferralService $referralService
    ) {}

    public function isMerchantConfigured(): bool
    {
        $accountId = trim((string) config('bakong.account_id'));
        $merchantName = trim((string) config('bakong.merchant_name'));
        if ($accountId === '' || $merchantName === '' || $accountId === 'your_account@aclb') {
            return false;
        }

        if (strtolower((string) config('bakong.merchant_type', 'individual')) === 'merchant') {
            return trim((string) config('bakong.merchant_id')) !== ''
                && trim((string) config('bakong.acquiring_bank')) !== '';
        }

        return true;
    }

    public function hasApiToken(): bool
    {
        $token = trim((string) config('bakong.api_token'));
        return $token !== '' && $token !== 'your_bakong_developer_api_token';
    }

    public function getBaseUrl(): string
    {
        $configured = rtrim(trim((string) config('bakong.base_url')), '/');
        if ($configured !== '') {
            return preg_replace('#/v1$#i', '', $configured) ?: $configured;
        }

        return strtolower((string) config('bakong.env', 'sit')) === 'production'
            ? 'https://api-bakong.nbc.gov.kh'
            : 'https://sit-api-bakong.nbc.org.kh';
    }

    /**
     * Create (or reuse an active unexpired) dynamic Bakong KHQR payment for an order.
     */
    public function createForSale(Sale $sale, bool $forceRefresh = false): PaymentTransaction
    {
        if (!$this->isMerchantConfigured()) {
            throw new RuntimeException(
                'Bakong KHQR merchant account is not configured on the backend server. Please configure BAKONG_ACCOUNT_ID and BAKONG_MERCHANT_NAME.'
            );
        }

        return DB::transaction(function () use ($sale, $forceRefresh) {
            /** @var Sale $lockedSale */
            $lockedSale = Sale::lockForUpdate()->findOrFail($sale->id);

            if ($lockedSale->payment_status === Sale::PAYMENT_PAID) {
                throw new InvalidArgumentException("Order #{$lockedSale->invoice_number} has already been paid.");
            }

            if (in_array($lockedSale->status, [Sale::STATUS_CANCELLED, Sale::STATUS_RETURNED], true)) {
                throw new InvalidArgumentException("Order #{$lockedSale->invoice_number} cannot accept payment in status '{$lockedSale->status}'.");
            }

            $openPayments = PaymentTransaction::where('sale_id', $lockedSale->id)
                ->where('payment_gateway', 'bakong_khqr')
                ->whereIn('status', [PaymentTransaction::STATUS_PENDING, PaymentTransaction::STATUS_PROCESSING])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            if (!$forceRefresh) {
                $active = $openPayments->first(function (PaymentTransaction $tx) {
                    return $tx->expires_at === null || $tx->expires_at->gt(now()->addSeconds(15));
                });

                if ($active) {
                    return $active;
                }
            }

            // Expire or cancel stale pending QR records for this order before issuing a fresh one
            foreach ($openPayments as $oldTx) {
                $oldTx->status = ($oldTx->expires_at && $oldTx->expires_at->isPast())
                    ? PaymentTransaction::STATUS_EXPIRED
                    : PaymentTransaction::STATUS_CANCELLED;
                $oldTx->save();
            }

            $currency = strtoupper((string) ($lockedSale->currency ?: 'USD'));
            if (!in_array($currency, ['USD', 'KHR'], true)) {
                $currency = 'USD';
            }

            $exchangeRate = (float) ($lockedSale->exchange_rate ?: 4100.0);
            $amountKhr = (float) round((float) $lockedSale->final_total * $exchangeRate);
            $amount = $currency === 'KHR'
                ? $amountKhr
                : round((float) $lockedSale->final_total, 2);

            if ($amount <= 0) {
                throw new InvalidArgumentException('Order total must be greater than zero to generate a Bakong KHQR payment.');
            }

            $reference = $this->generateUniqueReference($lockedSale->invoice_number);
            $khqr = $this->generateDynamicKhqrPayload(
                amount: $amount,
                currency: $currency,
                billReference: $reference,
                purpose: 'Order ' . $lockedSale->invoice_number
            );

            $expiryMinutes = max(1, (int) config('bakong.qr_expiry_minutes', 5));

            return PaymentTransaction::create([
                'sale_id' => $lockedSale->id,
                'payment_method' => 'bakong_khqr',
                'transaction_reference' => $reference,
                'amount' => $amount,
                'currency' => $currency,
                'amount_khr' => $amountKhr,
                'qr_string' => $khqr['qr'],
                'md5' => $khqr['md5'],
                'bakong_account_id' => trim((string) config('bakong.account_id')),
                'status' => PaymentTransaction::STATUS_PENDING,
                'payment_gateway' => 'bakong_khqr',
                'expires_at' => now()->addMinutes($expiryMinutes),
            ]);
        });
    }

    /**
     * Generate EMVCo-compliant KHQR string & MD5 hash via official Bakong KHQR SDK.
     *
     * @return array{qr: string, md5: string}
     */
    public function generateDynamicKhqrPayload(
        float $amount,
        string $currency,
        string $billReference,
        ?string $purpose = null
    ): array {
        $curr = strtoupper($currency);
        $sdkCurrency = $curr === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;
        $normalizedAmount = $curr === 'KHR' ? (float) round($amount) : round($amount, 2);
        if ($normalizedAmount <= 0) {
            throw new InvalidArgumentException('Dynamic Bakong KHQR payments require a positive amount greater than zero.');
        }

        $accountId = Str::limit(trim((string) config('bakong.account_id')), 32, '');
        $merchantName = Str::limit(trim(Str::ascii((string) config('bakong.merchant_name', 'PHANET THAI'))), 25, '') ?: 'PHANET THAI';
        $merchantCity = Str::limit(trim(Str::ascii((string) config('bakong.merchant_city', 'Phnom Penh'))), 15, '') ?: 'Phnom Penh';
        $acquiringBank = trim(Str::ascii((string) config('bakong.acquiring_bank', ''))) ?: null;
        if ($acquiringBank !== null) {
            $acquiringBank = Str::limit($acquiringBank, 32, '');
        }
        $accountInfo = $curr === 'KHR'
            ? trim((string) config('bakong.account_information_khr', ''))
            : trim((string) config('bakong.account_information_usd', ''));
        $accountInfo = $accountInfo !== '' ? Str::limit($accountInfo, 32, '') : null;

        $billNumber = Str::limit(trim(Str::ascii($billReference)), 25, '');
        $storeLabel = Str::limit(trim(Str::ascii((string) config('bakong.store_label', $merchantName))), 25, '') ?: null;
        $terminalLabel = Str::limit(trim(Str::ascii((string) config('bakong.terminal_label', 'Web Checkout'))), 25, '') ?: null;
        $mobileNumber = trim((string) config('bakong.mobile_number')) ?: null;
        if ($mobileNumber !== null) {
            $mobileNumber = Str::limit($mobileNumber, 25, '');
        }
        $purposeText = $purpose ? Str::limit(trim(Str::ascii($purpose)), 25, '') : null;

        if (strtolower((string) config('bakong.merchant_type', 'individual')) === 'merchant') {
            $info = new MerchantInfo(
                bakongAccountID: $accountId,
                merchantName: $merchantName,
                merchantCity: $merchantCity,
                merchantID: Str::limit(trim((string) config('bakong.merchant_id')), 32, ''),
                acquiringBank: $acquiringBank ?: 'ABA Bank',
                accountInformation: $accountInfo,
                currency: $sdkCurrency,
                amount: $normalizedAmount,
                billNumber: $billNumber,
                storeLabel: $storeLabel,
                terminalLabel: $terminalLabel,
                mobileNumber: $mobileNumber,
                purposeOfTransaction: $purposeText
            );
            $response = BakongKHQR::generateMerchant($info);
        } else {
            $info = new IndividualInfo(
                bakongAccountID: $accountId,
                merchantName: $merchantName,
                merchantCity: $merchantCity,
                acquiringBank: $acquiringBank,
                accountInformation: $accountInfo,
                currency: $sdkCurrency,
                amount: $normalizedAmount,
                billNumber: $billNumber,
                storeLabel: $storeLabel,
                terminalLabel: $terminalLabel,
                mobileNumber: $mobileNumber,
                purposeOfTransaction: $purposeText
            );
            $response = BakongKHQR::generateIndividual($info);
        }

        $qrString = (string) ($response->data['qr'] ?? '');
        $md5 = (string) ($response->data['md5'] ?? '');

        if (($response->status['code'] ?? 1) !== 0 || $qrString === '' || $md5 === '') {
            throw new RuntimeException('Failed to generate valid Bakong KHQR payload.');
        }

        // Inject ABA Bank P2P Tag 40 when generating dynamic KHQR for ABA gateway accounts (@abaa)
        $abaP2pTag = trim((string) config('bakong.aba_p2p_tag', ''));
        if (
            $abaP2pTag !== ''
            && str_ends_with(strtolower($accountId), '@abaa')
            && str_starts_with(substr($qrString, -8), '6304')
            && !str_contains($qrString, '0006abaP2P')
        ) {
            $bodyWithoutCrc = substr($qrString, 0, -8);
            $mccPos = strpos($bodyWithoutCrc, '52045999');
            if ($mccPos !== false) {
                $rebuiltBody = substr($bodyWithoutCrc, 0, $mccPos)
                    . $abaP2pTag
                    . substr($bodyWithoutCrc, $mccPos)
                    . '6304';
                $qrString = $rebuiltBody . Utils::crc16($rebuiltBody);
                $md5 = md5($qrString);
            }
        }

        if (!BakongKHQR::verify($qrString)->isValid) {
            throw new RuntimeException('Generated Bakong KHQR payload failed CRC verification.');
        }

        return [
            'qr' => $qrString,
            'md5' => $md5,
        ];
    }

    /**
     * Poll Bakong Open API and verify payment strictly server-side before confirming any order.
     *
     * @return array{
     *   verified: bool,
     *   status: string,
     *   message: string,
     *   payment: PaymentTransaction,
     *   order: Sale,
     *   network_error?: bool,
     *   error_code?: string
     * }
     */
    public function checkAndVerifyPayment(PaymentTransaction $payment, ?string $submittedHash = null): array
    {
        $payment->loadMissing('sale.details.product', 'sale.customer');
        $sale = $payment->sale;

        if ($payment->isPaid()) {
            return [
                'verified' => true,
                'status' => PaymentTransaction::STATUS_PAID,
                'message' => 'Payment already confirmed.',
                'payment' => $payment,
                'order' => $sale,
            ];
        }

        if ($payment->status === PaymentTransaction::STATUS_CANCELLED) {
            return [
                'verified' => false,
                'status' => PaymentTransaction::STATUS_CANCELLED,
                'message' => 'This KHQR payment was cancelled.',
                'payment' => $payment,
                'order' => $sale,
                'error_code' => 'payment_cancelled',
            ];
        }

        if (!$this->hasApiToken()) {
            return [
                'verified' => false,
                'status' => $payment->isExpired() ? PaymentTransaction::STATUS_EXPIRED : PaymentTransaction::STATUS_PENDING,
                'message' => 'Bakong Open API token (BAKONG_API_TOKEN) is not configured on the server.',
                'payment' => $payment,
                'order' => $sale,
                'error_code' => 'bakong_not_configured',
            ];
        }

        // Query Bakong Open API outside DB transaction so locks are never held on HTTP I/O
        try {
            $apiResult = null;
            if (!empty($payment->md5)) {
                $apiResult = $this->postBakongApi('/v1/check_transaction_by_md5', ['md5' => $payment->md5]);
            }

            if ((!$apiResult || ($apiResult['responseCode'] ?? 1) !== 0) && !empty($submittedHash)) {
                $apiResult = $this->postBakongApi('/v1/check_transaction_by_hash', ['hash' => trim($submittedHash)]);
            }
        } catch (Throwable $e) {
            Log::warning('Bakong Open API network error during verification.', [
                'payment_id' => $payment->id,
                'sale_id' => $payment->sale_id,
                'error' => $e->getMessage(),
            ]);

            return [
                'verified' => false,
                'status' => $payment->isExpired() ? PaymentTransaction::STATUS_EXPIRED : $payment->status,
                'message' => 'Temporary connection issue contacting Bakong gateway. Retrying shortly.',
                'payment' => $payment,
                'order' => $sale,
                'network_error' => true,
                'error_code' => 'gateway_unreachable',
            ];
        }

        if (!is_array($apiResult) || (int) ($apiResult['responseCode'] ?? -1) !== 0 || empty($apiResult['data']) || !is_array($apiResult['data'])) {
            if ($payment->isExpired()) {
                $expired = $this->markPaymentStatus($payment->id, PaymentTransaction::STATUS_EXPIRED, $apiResult);
                return [
                    'verified' => false,
                    'status' => PaymentTransaction::STATUS_EXPIRED,
                    'message' => 'This KHQR code has expired. Please generate a new QR code to complete payment.',
                    'payment' => $expired,
                    'order' => $sale,
                    'error_code' => 'qr_expired',
                ];
            }

            return [
                'verified' => false,
                'status' => $payment->status,
                'message' => (string) ($apiResult['responseMessage'] ?? 'Waiting for customer payment via Bakong KHQR.'),
                'payment' => $payment,
                'order' => $sale,
                'error_code' => 'payment_pending',
            ];
        }

        $txData = $apiResult['data'];
        $validationError = $this->validateBakongTransactionData($payment, $txData, $submittedHash);
        if ($validationError !== null) {
            Log::warning('Bakong transaction rejected during server validation.', [
                'payment_id' => $payment->id,
                'sale_id' => $payment->sale_id,
                'reason' => $validationError['code'],
            ]);

            if ($validationError['mark_failed'] ?? false) {
                $payment = $this->markPaymentStatus($payment->id, $validationError['target_status'] ?? PaymentTransaction::STATUS_FAILED, $apiResult);
            }

            return [
                'verified' => false,
                'status' => $payment->status,
                'message' => $validationError['message'],
                'payment' => $payment,
                'order' => $sale,
                'error_code' => $validationError['code'],
            ];
        }

        // Persist authoritative paid status atomically under row locks
        return DB::transaction(function () use ($payment, $apiResult, $txData, $submittedHash) {
            /** @var PaymentTransaction $lockedPayment */
            $lockedPayment = PaymentTransaction::lockForUpdate()->findOrFail($payment->id);
            /** @var Sale $lockedSale */
            $lockedSale = Sale::lockForUpdate()->findOrFail($lockedPayment->sale_id);

            if ($lockedPayment->isPaid()) {
                return [
                    'verified' => true,
                    'status' => PaymentTransaction::STATUS_PAID,
                    'message' => 'Payment already confirmed.',
                    'payment' => $lockedPayment,
                    'order' => $lockedSale->load(['details.product', 'customer']),
                ];
            }

            $txHash = trim((string) ($txData['hash'] ?? $submittedHash ?? ''));
            if ($txHash === '') {
                return [
                    'verified' => false,
                    'status' => PaymentTransaction::STATUS_FAILED,
                    'message' => 'Bakong response did not include a transaction hash.',
                    'payment' => $lockedPayment,
                    'order' => $lockedSale,
                    'error_code' => 'missing_transaction_hash',
                ];
            }

            // Prevent one Bakong transaction hash from paying multiple orders
            $duplicateHashExists = PaymentTransaction::where('transaction_hash', $txHash)
                ->where('id', '!=', $lockedPayment->id)
                ->exists();

            if ($duplicateHashExists || $lockedSale->payment_status === Sale::PAYMENT_PAID) {
                return [
                    'verified' => false,
                    'status' => PaymentTransaction::STATUS_FAILED,
                    'message' => 'This Bakong transaction has already been applied to another order.',
                    'payment' => $lockedPayment,
                    'order' => $lockedSale,
                    'error_code' => 'duplicate_transaction',
                ];
            }

            $paidAt = !empty($txData['acknowledgedDateMs'])
                ? Carbon::createFromTimestampMs((int) $txData['acknowledgedDateMs'])
                : now();

            $lockedPayment->update([
                'status' => PaymentTransaction::STATUS_PAID,
                'transaction_hash' => $txHash,
                'external_ref' => !empty($txData['externalRef']) ? (string) $txData['externalRef'] : $lockedPayment->external_ref,
                'payer_account_id' => !empty($txData['fromAccountId']) ? (string) $txData['fromAccountId'] : null,
                'paid_at' => $paidAt,
                'gateway_response' => $this->sanitizeGatewayResponse($apiResult),
            ]);

            $lockedSale->payment_type = 'qr';
            $lockedSale->payment_status = Sale::PAYMENT_PAID;
            if ($lockedSale->status === Sale::STATUS_PENDING) {
                $lockedSale->status = Sale::STATUS_CONFIRMED;
            }
            $refNote = '[Bakong KHQR Paid: ' . substr($txHash, 0, 16) . ']';
            if (!str_contains((string) $lockedSale->order_notes, $refNote)) {
                $lockedSale->order_notes = $lockedSale->order_notes ? "{$lockedSale->order_notes} | {$refNote}" : $refNote;
            }
            $lockedSale->save();

            // Trigger any deferred referral reward now that the order is confirmed & paid
            if (!empty($lockedSale->applied_referral_code)) {
                $this->referralService->rewardReferrer($lockedSale);
            }

            return [
                'verified' => true,
                'status' => PaymentTransaction::STATUS_PAID,
                'message' => 'Bakong KHQR payment verified successfully.',
                'payment' => $lockedPayment->fresh(),
                'order' => $lockedSale->load(['details.product', 'customer']),
            ];
        });
    }

    public function cancelPayment(PaymentTransaction $payment): PaymentTransaction
    {
        return DB::transaction(function () use ($payment) {
            /** @var PaymentTransaction $locked */
            $locked = PaymentTransaction::lockForUpdate()->findOrFail($payment->id);
            if ($locked->isPaid()) {
                throw new InvalidArgumentException('Cannot cancel a payment that has already been confirmed.');
            }
            if ($locked->status === PaymentTransaction::STATUS_EXPIRED) {
                return $locked;
            }

            $locked->status = PaymentTransaction::STATUS_CANCELLED;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Validate trusted Bakong transaction attributes against our payment & order record.
     *
     * @return array{code: string, message: string, mark_failed?: bool, target_status?: string}|null
     */
    protected function validateBakongTransactionData(PaymentTransaction $payment, array $txData, ?string $submittedHash = null): ?array
    {
        $expectedAccount = strtolower(trim((string) ($payment->bakong_account_id ?: config('bakong.account_id'))));
        $receivedAccount = strtolower(trim((string) ($txData['toAccountId'] ?? '')));
        $currencyAccountInfo = strtolower(trim((string) (
            strtoupper((string) $payment->currency) === 'KHR'
                ? config('bakong.account_information_khr', '')
                : config('bakong.account_information_usd', '')
        )));

        $acceptedAccounts = array_values(array_filter([
            $expectedAccount,
            $currencyAccountInfo !== '' ? $currencyAccountInfo : null,
            $currencyAccountInfo !== '' ? "{$currencyAccountInfo}@abaa" : null,
        ]));

        if ($expectedAccount !== '' && $receivedAccount !== '' && !in_array($receivedAccount, $acceptedAccounts, true)) {
            return [
                'code' => 'receiver_mismatch',
                'message' => 'Payment receiver account does not match merchant Bakong account.',
                'mark_failed' => true,
                'target_status' => PaymentTransaction::STATUS_FAILED,
            ];
        }

        $expectedCurrency = strtoupper((string) $payment->currency);
        $receivedCurrency = strtoupper(trim((string) ($txData['currency'] ?? '')));
        if ($receivedCurrency === '' || $receivedCurrency !== $expectedCurrency) {
            return [
                'code' => 'currency_mismatch',
                'message' => "Payment currency mismatch (expected {$expectedCurrency}, received {$receivedCurrency}).",
                'mark_failed' => true,
                'target_status' => PaymentTransaction::STATUS_FAILED,
            ];
        }

        $expectedAmount = (float) $payment->amount;
        $receivedAmount = (float) ($txData['amount'] ?? 0);
        $tolerance = $expectedCurrency === 'KHR' ? 1.0 : 0.01;

        if ($receivedAmount <= 0 || abs($receivedAmount - $expectedAmount) > $tolerance) {
            return [
                'code' => 'amount_mismatch',
                'message' => "Payment amount mismatch (expected {$expectedAmount} {$expectedCurrency}, received {$receivedAmount} {$receivedCurrency}).",
                'mark_failed' => true,
                'target_status' => PaymentTransaction::STATUS_FAILED,
            ];
        }

        // Check expiration strictly unless payment settled before expiry (with 30s settlement clock skew grace)
        if ($payment->expires_at) {
            $ackedMs = isset($txData['acknowledgedDateMs']) ? (int) $txData['acknowledgedDateMs'] : null;
            $expiryCutoffMs = $payment->expires_at->getTimestampMs() + 30000;
            if ($payment->status === PaymentTransaction::STATUS_EXPIRED || ($payment->expires_at->isPast() && ($ackedMs === null || $ackedMs > $expiryCutoffMs))) {
                return [
                    'code' => 'qr_expired',
                    'message' => 'This KHQR code has expired before settlement was confirmed.',
                    'mark_failed' => true,
                    'target_status' => PaymentTransaction::STATUS_EXPIRED,
                ];
            }
        }

        $txHash = trim((string) ($txData['hash'] ?? $submittedHash ?? ''));
        if ($txHash === '') {
            return [
                'code' => 'missing_hash',
                'message' => 'Missing Bakong transaction hash.',
            ];
        }

        if ($submittedHash && !empty($txData['hash']) && !hash_equals(strtolower(trim($submittedHash)), strtolower((string) $txData['hash']))) {
            return [
                'code' => 'hash_mismatch',
                'message' => 'Provided transaction hash does not match Bakong record.',
            ];
        }

        return null;
    }

    protected function postBakongApi(string $endpoint, array $payload): array
    {
        $response = $this->httpClient()->post($endpoint, $payload);

        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('Bakong API authentication rejected (token expired or unauthorized).');
        }

        if ($response->serverError()) {
            throw new RuntimeException('Bakong Open API returned HTTP ' . $response->status());
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new RuntimeException('Invalid JSON response received from Bakong Open API.');
        }

        return $json;
    }

    protected function httpClient(): PendingRequest
    {
        return Http::baseUrl($this->getBaseUrl())
            ->withToken((string) config('bakong.api_token'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) config('bakong.connect_timeout_seconds', 5))
            ->timeout((int) config('bakong.timeout_seconds', 10));
    }

    protected function markPaymentStatus(int $paymentId, string $status, ?array $gatewayResponse = null): PaymentTransaction
    {
        return DB::transaction(function () use ($paymentId, $status, $gatewayResponse) {
            /** @var PaymentTransaction $locked */
            $locked = PaymentTransaction::lockForUpdate()->findOrFail($paymentId);
            if ($locked->isPaid()) {
                return $locked;
            }
            $locked->status = $status;
            if ($gatewayResponse !== null) {
                $locked->gateway_response = $this->sanitizeGatewayResponse($gatewayResponse);
            }
            $locked->save();

            return $locked;
        });
    }

    protected function sanitizeGatewayResponse(array $response): array
    {
        unset($response['token'], $response['access_token']);
        return $response;
    }

    protected function generateUniqueReference(string $invoiceNumber): string
    {
        $cleanInvoice = preg_replace('/[^A-Za-z0-9\-]/', '', $invoiceNumber) ?: 'ORD';
        return Str::limit($cleanInvoice, 18, '') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }
}
