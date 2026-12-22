<?php

namespace Tests\Feature\Ebay;

use App\Jobs\Ebay\ProcessEbayAccountDeletion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EbayAccountDeletionWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected $privateKey;

    protected string $publicPem;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ebay.use_sandbox' => false,
            'services.ebay.production.client_id' => 'cid',
            'services.ebay.production.client_secret' => 'csecret',
        ]);
        Cache::flush();

        $this->privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        $this->publicPem = openssl_pkey_get_details($this->privateKey)['key'];

        Queue::fake();
    }

    protected function fakeEbay(): void
    {
        $oneLine = str_replace("\n", '', $this->publicPem);

        Http::fake([
            '*/identity/v1/oauth2/token' => Http::response(['access_token' => 'app-token', 'expires_in' => 7200]),
            '*/commerce/notification/v1/public_key/*' => Http::response([
                'algorithm' => 'ECDSA',
                'digest' => 'SHA1',
                'key' => $oneLine,
            ]),
        ]);
    }

    protected function body(string $username = 'buyer_x'): string
    {
        return json_encode([
            'metadata' => ['topic' => 'MARKETPLACE_ACCOUNT_DELETION', 'schemaVersion' => '1.0', 'deprecated' => false],
            'notification' => [
                'notificationId' => 'nid-1',
                'eventDate' => '2026-11-23T00:00:00.000Z',
                'data' => ['username' => $username, 'userId' => 'uid-1', 'eiasToken' => 'tok'],
            ],
        ]);
    }

    protected function header(string $body, bool $valid = true): string
    {
        openssl_sign($body, $sig, $this->privateKey, OPENSSL_ALGO_SHA1);
        if (! $valid) {
            $sig = strrev($sig);
        }

        return base64_encode(json_encode([
            'alg' => 'ecdsa',
            'kid' => 'kid-1',
            'signature' => base64_encode($sig),
            'digest' => 'SHA1',
        ]));
    }

    protected function postRaw(string $body, ?string $header)
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($header !== null) {
            $headers['HTTP_X_EBAY_SIGNATURE'] = $header;
        }

        return $this->call('POST', '/api/webhooks/ebay', [], [], [], $headers, $body);
    }

    public function test_valid_signature_dispatches_deletion_job(): void
    {
        $this->fakeEbay();
        $body = $this->body();

        $this->postRaw($body, $this->header($body))->assertOk();

        Queue::assertPushed(ProcessEbayAccountDeletion::class, function ($job) {
            $ref = new \ReflectionClass($job);

            return $ref->getProperty('username')->getValue($job) === 'buyer_x'
                && $ref->getProperty('notificationId')->getValue($job) === 'nid-1';
        });
    }

    public function test_bad_signature_is_acknowledged_but_not_processed(): void
    {
        $this->fakeEbay();
        $body = $this->body();

        $this->postRaw($body, $this->header($body, valid: false))->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_tampered_body_is_not_processed(): void
    {
        $this->fakeEbay();
        $header = $this->header($this->body('buyer_x'));

        $this->postRaw($this->body('someone_else'), $header)->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_missing_signature_header_is_acknowledged_but_not_processed(): void
    {
        $this->fakeEbay();

        $this->postRaw($this->body(), null)->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_public_key_is_cached_between_requests(): void
    {
        $this->fakeEbay();
        $body = $this->body();
        $header = $this->header($body);

        $this->postRaw($body, $header)->assertOk();
        $this->postRaw($body, $header)->assertOk();

        Queue::assertPushed(ProcessEbayAccountDeletion::class, 2);
        Http::assertSentCount(2); // one token request + one public key request
    }
}
