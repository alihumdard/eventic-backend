<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Payments\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /webhooks/{provider}: signed payment callbacks from Wave, Airtel Money, NITA, AMANA (section 9). */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentGateway $gateway): JsonResponse
    {
        [$status, $body] = $gateway->handleWebhook($provider, $request);

        return response()->json($body, $status);
    }
}
