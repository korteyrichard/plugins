<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class JaybartProxyController extends Controller
{
    public function buyOtherPackage(Request $request)
    {
        if ($request->header('x-proxy-key') !== env('JAYBART_PROXY_KEY')) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'recipient_msisdn' => 'required|string',
            'network_id'       => 'required|integer',
            'shared_bundle'    => 'required|integer',
        ]);

        $response = Http::withHeaders([
            'x-api-key'    => env('ORDER_PUSHER_API_KEY'),
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        ])->timeout(30)->post(env('ORDER_PUSHER_BASE_URL') . '/buy-other-package', $request->only([
            'recipient_msisdn',
            'network_id',
            'shared_bundle',
        ]));

        return response($response->body(), $response->status())
            ->header('Content-Type', 'application/json');
    }
}
