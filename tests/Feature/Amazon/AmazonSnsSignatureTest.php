<?php

namespace Tests\Feature\Amazon;

use App\Jobs\Amazon\ProcessAmazonNotification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Exercises the real SNS signature check (AmazonNotificationTest stubs it out):
 * a throwaway RSA key signs messages the way SNS does, and the matching
 * certificate is served from the faked SigningCertURL.
 */
class AmazonSnsSignatureTest extends TestCase
{
    protected string $certUrl = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';

    protected \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([ProcessAmazonNotification::class]);

        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $this->key), null, $this->key, 1);
        openssl_x509_export($cert, $pem);

        Http::fake([
            'sns.us-east-1.amazonaws.com/*' => Http::response($pem),
            '*' => Http::response('', 200),
        ]);
    }

    protected function notification(array $overrides = []): array
    {
        return array_merge([
            'Type' => 'Notification',
            'MessageId' => 'msg-'.uniqid(),
            'TopicArn' => 'arn:aws:sns:us-east-1:000000000000:test',
            'Message' => json_encode(['NotificationType' => 'ORDER_CHANGE', 'Payload' => []]),
            'Timestamp' => '2026-11-23T03:00:00Z',
            'SignatureVersion' => '1',
            'SigningCertURL' => $this->certUrl,
        ], $overrides);
    }

    protected function sign(array $payload, array $fields): array
    {
        $string = '';
        foreach ($fields as $field) {
            if (isset($payload[$field])) {
                $string .= "{$field}\n{$payload[$field]}\n";
            }
        }
        openssl_sign($string, $signature, $this->key, OPENSSL_ALGO_SHA1);
        $payload['Signature'] = base64_encode($signature);

        return $payload;
    }

    protected function signedNotification(array $overrides = []): array
    {
        return $this->sign($this->notification($overrides), ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']);
    }

    protected function postSns(array $payload, string $type = 'Notification')
    {
        return $this->withHeaders(['x-amz-sns-message-type' => $type])->postJson('/api/webhooks/amazon', $payload);
    }

    public function test_correctly_signed_notification_is_accepted(): void
    {
        $this->postSns($this->signedNotification())->assertOk();
    }

    public function test_tampered_message_is_rejected(): void
    {
        $payload = $this->signedNotification();
        $payload['Message'] = json_encode(['NotificationType' => 'ORDER_CHANGE', 'Payload' => ['forged' => true]]);

        $this->postSns($payload)->assertForbidden();
        Bus::assertNotDispatched(ProcessAmazonNotification::class);
    }

    public function test_signature_from_another_key_is_rejected(): void
    {
        $payload = $this->signedNotification();
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $forged = $this->signedNotification(['MessageId' => $payload['MessageId']]);

        $this->postSns($forged)->assertForbidden();
    }

    public static function untrustedCertUrls(): array
    {
        return [
            'other host' => ['https://attacker.example/cert.pem'],
            'look-alike host' => ['https://sns.us-east-1.amazonaws.com.attacker.example/cert.pem'],
            'userinfo trick' => ['https://sns.us-east-1.amazonaws.com@attacker.example/cert.pem'],
            'plain http' => ['http://sns.us-east-1.amazonaws.com/cert.pem'],
        ];
    }

    /**
     * @dataProvider untrustedCertUrls
     */
    public function test_untrusted_signing_cert_url_is_rejected_without_fetching(string $url): void
    {
        $this->postSns($this->signedNotification(['SigningCertURL' => $url]))->assertForbidden();

        Http::assertNotSent(fn ($request) => $request->url() === $url);
    }

    public function test_missing_signature_or_unsupported_version_is_rejected(): void
    {
        $unsigned = $this->notification();
        $this->postSns($unsigned)->assertForbidden();

        $this->postSns($this->signedNotification(['SignatureVersion' => '2']))->assertForbidden();
    }

    public function test_signed_subscription_confirmation_is_confirmed(): void
    {
        $payload = $this->sign([
            'Type' => 'SubscriptionConfirmation',
            'MessageId' => 'sub-1',
            'Token' => 'token-1',
            'TopicArn' => 'arn:aws:sns:us-east-1:000000000000:test',
            'Message' => 'You have chosen to subscribe',
            'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=token-1',
            'Timestamp' => '2026-11-23T03:00:00Z',
            'SignatureVersion' => '1',
            'SigningCertURL' => $this->certUrl,
        ], ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type']);

        $this->postSns($payload, 'SubscriptionConfirmation')->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'Action=ConfirmSubscription'));
    }
}
