<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OrderPusherService
{
    private $proxyUrl;
    private $proxyKey;

    public function __construct()
    {
        $this->proxyUrl = env('JAYBART_PROXY_URL', '');
        $this->proxyKey = env('JAYBART_PROXY_KEY', '');
    }

    public function pushOrderToApi(Order $order)
    {
        $apiEnabled = Setting::get('api_enabled', 'true') === 'true';

        if (!$apiEnabled) {
            Log::info('API is disabled, skipping order push', ['order_id' => $order->id]);
            $order->update(['api_status' => 'disabled']);
            return;
        }

        Log::info('Processing order for API push', ['order_id' => $order->id]);

        $items = $order->products()->withPivot('quantity', 'price', 'beneficiary_number')->get();
        Log::info('Order has items', ['count' => $items->count()]);

        foreach ($items as $item) {
            Log::info('Processing item', ['name' => $item->name]);

            $beneficiaryPhone = $item->pivot->beneficiary_number;
            $sharedBundle     = $item->pivot->quantity * 1000;
            $networkId        = $this->getNetworkIdFromProduct($item->name);

            if (empty($beneficiaryPhone)) {
                Log::warning('No beneficiary phone found for item, skipping');
                continue;
            }

            if (!$networkId || !$sharedBundle) {
                Log::warning('Missing required order data', ['order_id' => $order->id, 'item_id' => $item->id]);
                continue;
            }

            $payload = [
                'recipient_msisdn' => $this->formatPhone($beneficiaryPhone),
                'network_id'       => $networkId,
                'shared_bundle'    => $sharedBundle,
            ];

            Log::info('Sending to proxy', ['url' => $this->proxyUrl, 'payload' => $payload]);

            try {
                $response = Http::withHeaders([
                    'x-proxy-key'  => $this->proxyKey,
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ])->timeout(30)->post($this->proxyUrl, $payload);

                Log::info('Proxy Response', ['status_code' => $response->status(), 'body' => $response->body()]);

                if ($response->successful()) {
                    $responseData  = $response->json();
                    $transactionId = $responseData['transaction_id']
                        ?? $responseData['transaction_code']
                        ?? $responseData['data']['transaction_id']
                        ?? $responseData['data']['transaction_code']
                        ?? $responseData['id']
                        ?? $responseData['data']['id']
                        ?? $responseData['reference']
                        ?? $responseData['data']['reference']
                        ?? null;

                    $order->update([
                        'reference_id' => $transactionId,
                        'api_status'   => 'success',
                    ]);

                    Log::info('Order updated', ['order_id' => $order->id, 'transaction_id' => $transactionId]);
                } else {
                    $order->update(['api_status' => 'failed']);
                    Log::error('Proxy request failed', [
                        'order_id'    => $order->id,
                        'status_code' => $response->status(),
                        'response'    => $response->body(),
                    ]);
                }
            } catch (\Exception $e) {
                $order->update(['api_status' => 'failed']);
                Log::error('Proxy Error', ['order_id' => $order->id, 'message' => $e->getMessage()]);
            }
        }
    }

    private function formatPhone($phone)
    {
        return preg_replace('/[^0-9]/', '', $phone);
    }

    private function getNetworkIdFromProduct($productName)
    {
        if (stripos($productName, 'mtn') !== false) {
            return 3;
        }

        Log::info('Non-MTN order detected, skipping', ['product_name' => $productName]);
        return null;
    }
}
