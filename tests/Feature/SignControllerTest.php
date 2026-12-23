<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Qredit\LaravelQredit\Exceptions\QreditException;
use Qredit\LaravelQredit\Qredit;
use Qredit\LaravelQredit\Security\HmacSigner;

const SIGN_SECRET = 'CF63DBB1ADCEEBD3451985746B7D619998CB8E8AAC00715660D0CC911484B335';

/**
 * What the gateway expects: HMAC-SHA512 of the body with the raw MD5 of (signing key + msgId), uppercase hex.
 */
function gatewaySignature(string $body, string $msgId): string
{
    return strtoupper(hash_hmac('sha512', $body, md5(SIGN_SECRET.$msgId, true)));
}

beforeEach(function () {
    config([
        'qredit.api_key' => 'k',
        'qredit.secret_key' => SIGN_SECRET,
        'qredit.client.version' => 'ccc1.0',
        'qredit.signing.case' => HmacSigner::CASE_UPPER,
    ]);
    Route::qreditSign();
});

it('signs the body as it arrives with the msgId sent next to it', function (string $body) {
    $this->postJson('/qredit/sign', ['body' => $body, 'msgId' => '01062571545OiZoS'], ['X-Skip-Signature' => 'true'])
        ->assertOk()
        ->assertExactJson(['signature' => gatewaySignature($body, '01062571545OiZoS')]);
})->with([
    'joined values' => ['01062571545OiZoS10ILStest'],
    'a value that starts and ends with a space' => [' Nablus10ILStest '],
    'a body that is a number' => ['0106257154510'],
    'another msgId inside the values' => ['10ILSpp-1775133836693-abc'],
]);

it('still finds the msgId inside the values for widget 1.x, which does not send it', function () {
    $body = '10ILSpp-1775133836693-abcDEF';

    $this->postJson('/qredit/sign', ['body' => $body])
        ->assertOk()
        ->assertExactJson(['signature' => gatewaySignature($body, 'pp-1775133836693-abcDEF')]);
});

it('refuses to sign without a msgId anywhere', function () {
    $this->postJson('/qredit/sign', ['body' => '10ILStest'])->assertStatus(400);
});

it('refuses a client version the checkout would not accept', function (string $version) {
    Qredit::make(['api_key' => 'k', 'secret_key' => 's', 'client_version' => $version, 'skip_auth' => true]);
})->with(['with a space' => 'ccc 1.0', 'too long' => str_repeat('1', 33), 'a line end' => "ccc1.0\n"])
    ->throws(QreditException::class, 'at most 32 characters');
