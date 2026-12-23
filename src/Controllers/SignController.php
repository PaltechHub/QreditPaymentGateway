<?php

declare(strict_types=1);

namespace Qredit\LaravelQredit\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Qredit\LaravelQredit\Contracts\CredentialProvider;
use Qredit\LaravelQredit\Contracts\TenantResolver;
use Qredit\LaravelQredit\Exceptions\QreditException;
use Qredit\LaravelQredit\Security\HmacSigner;
use Qredit\LaravelQredit\Security\ValueFlattener;

/**
 * Ready-made signing proxy for the BlockBuilders payment widget.
 *
 * The checkout (web widget, Android and iOS SDK) POSTs { "body", "msgId" } and
 * expects { "signature": "<hex>" } back. Widget 1.x sends no `msgId` field.
 * We must never expose the secret to the browser, so this controller sits on the
 * merchant's server, pulls the tenant-specific secret from the bound
 * CredentialProvider, signs the body with HmacSigner, and returns only the hex.
 *
 * Wire it via `Route::qreditSign()` in your routes file (see RouteMacros).
 */
class SignController extends Controller
{
    public function __construct(
        protected CredentialProvider $credentials,
        protected TenantResolver $tenants,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Read from the raw request: Laravel's TrimStrings would change what gets signed.
        $payload = json_decode($request->getContent(), true);
        $body = $payload['body'] ?? $request->input('body');

        if (! is_string($body) || $body === '') {
            return response()->json(['error' => 'Missing "body" field in request.'], 400);
        }

        $decoded = json_decode($body, true);
        $sentMsgId = $payload['msgId'] ?? $request->input('msgId');

        if (is_string($sentMsgId) && $sentMsgId !== '') {
            // Guide V1.5, section 6: `body` is already sorted and joined; sign it as it arrives.
            $msgId = $sentMsgId;
            $message = $body;
        } elseif (is_array($decoded)) {
            $msgId = $decoded['msgId'] ?? null;
            $message = null;
        } else {
            // Widget 1.x (still live) joins the values too, but sends no msgId:
            // the only copy is the one embedded in that string. A V1.5 redirect
            // result has none either and is refused: we never send `redirectUrl`.
            $msgId = preg_match('/pp-\d{10,}-[A-Za-z0-9]+/', $body, $m) === 1 ? $m[0] : null;
            $message = $body;
        }

        if (! is_string($msgId) || $msgId === '') {
            return response()->json(['error' => 'Payload missing msgId.'], 400);
        }

        try {
            $tenantId = $this->tenants->currentTenantId($request);
            $creds = $this->credentials->credentialsFor($tenantId);
        } catch (QreditException $e) {
            Log::warning('Qredit sign rejected — no credentials for tenant', [
                'tenant' => $tenantId ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Qredit is not configured for this tenant.'], 400);
        }

        // A single-element list survives sort()+implode() untouched, so passing
        // the pre-built message signs it verbatim.
        $signature = HmacSigner::sign(
            $creds->secretKey,
            $msgId,
            $message === null ? ValueFlattener::flatten($decoded) : [$message],
            $creds->signatureCase,
        );

        return response()->json(['signature' => $signature]);
    }
}
