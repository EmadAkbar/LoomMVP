<?php

namespace Tests\Feature;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class Smtp2GoMailTransportTest extends TestCase
{
    private const ENDPOINT = 'https://api.smtp2go.com/v3/email/send';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp2go',
            'mail.mailers.smtp2go' => [
                'transport' => 'smtp2go',
                'key' => 'api-test-key',
                'endpoint' => self::ENDPOINT,
                'timeout' => 10,
            ],
            'mail.from' => [
                'address' => 'no-reply@clipnudge.com',
                'name' => 'ClipNudge',
            ],
            'services.smtp2go.key' => 'api-test-key',
        ]);

        Mail::purge('smtp2go');
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response([
                'request_id' => '40cbb6f2-935f-11e7-b5be-480fcf01a6f2',
                'data' => [
                    'succeeded' => 1,
                    'failed' => 0,
                    'failures' => [],
                    'email_id' => '1er8bV-6Tw0Mi-7h',
                ],
            ]),
        ]);
    }

    public function test_it_posts_the_message_to_the_smtp2go_api(): void
    {
        $this->fakeSuccess();

        Mail::to('viewer@example.com')
            ->cc('manager@example.com')
            ->bcc('audit@example.com')
            ->send(new Smtp2GoTestMailable);

        Http::assertSent(function ($request) {
            $body = $request->data();

            $this->assertSame(self::ENDPOINT, $request->url());
            $this->assertSame('api-test-key', $request->header('X-Smtp2go-Api-Key')[0]);
            $this->assertSame('api-test-key', $body['api_key']);
            $this->assertSame('"ClipNudge" <no-reply@clipnudge.com>', $body['sender']);
            $this->assertSame(['viewer@example.com'], $body['to']);
            $this->assertSame(['manager@example.com'], $body['cc']);
            $this->assertSame(['audit@example.com'], $body['bcc']);
            $this->assertSame('Transport check', $body['subject']);
            $this->assertStringContainsString('Hello from ClipNudge', $body['html_body']);

            return true;
        });
    }

    public function test_it_forwards_reply_to_as_a_custom_header(): void
    {
        $this->fakeSuccess();

        Mail::to('viewer@example.com')->send(
            (new Smtp2GoTestMailable)->replyTo('support@clipnudge.com', 'ClipNudge Support')
        );

        Http::assertSent(function ($request) {
            $headers = collect($request->data()['custom_headers'] ?? [])
                ->pluck('value', 'header');

            $this->assertSame(
                '"ClipNudge Support" <support@clipnudge.com>',
                $headers['Reply-To'] ?? null
            );

            return true;
        });
    }

    public function test_it_sends_attachments_as_base64_fileblobs(): void
    {
        $this->fakeSuccess();

        Mail::to('viewer@example.com')->send(
            (new Smtp2GoTestMailable)->attachData('report-bytes', 'report.txt', [
                'mime' => 'text/plain',
            ])
        );

        Http::assertSent(function ($request) {
            $attachment = $request->data()['attachments'][0] ?? null;

            $this->assertSame('report.txt', $attachment['filename'] ?? null);
            $this->assertSame(base64_encode('report-bytes'), $attachment['fileblob'] ?? null);
            $this->assertSame('text/plain', $attachment['mimetype'] ?? null);

            return true;
        });
    }

    public function test_it_omits_the_display_name_when_the_address_has_none(): void
    {
        $this->fakeSuccess();
        config(['mail.from.name' => '']);

        Mail::to('viewer@example.com')->send(new Smtp2GoTestMailable);

        Http::assertSent(function ($request) {
            $this->assertSame('no-reply@clipnudge.com', $request->data()['sender']);

            return true;
        });
    }

    public function test_it_raises_a_transport_exception_when_smtp2go_returns_an_error(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response([
                'request_id' => '22e5acba-43bf-11e6-ae42-408d5cce2644',
                'data' => [
                    'error_code' => 'E_ApiResponseCodes.ENDPOINT_PERMISSION_DENIED',
                    'error' => 'You do not have permission to access this API endpoint',
                ],
            ], 400),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('You do not have permission to access this API endpoint');

        Mail::to('viewer@example.com')->send(new Smtp2GoTestMailable);
    }

    public function test_it_raises_a_transport_exception_when_delivery_fails_for_a_recipient(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response([
                'data' => [
                    'succeeded' => 0,
                    'failed' => 1,
                    'failures' => ['viewer@example.com: sender not verified'],
                ],
            ]),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('sender not verified');

        Mail::to('viewer@example.com')->send(new Smtp2GoTestMailable);
    }

    public function test_it_requires_an_api_key(): void
    {
        config(['mail.mailers.smtp2go.key' => '', 'services.smtp2go.key' => '']);
        Mail::purge('smtp2go');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SMTP2GO_API_KEY');

        Mail::to('viewer@example.com')->send(new Smtp2GoTestMailable);
    }
}

class Smtp2GoTestMailable extends Mailable
{
    public function build(): self
    {
        return $this->subject('Transport check')
            ->html('<p>Hello from ClipNudge</p>');
    }
}
