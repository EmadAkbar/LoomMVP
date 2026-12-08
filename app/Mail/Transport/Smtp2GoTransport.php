<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Sends mail through the SMTP2GO HTTP API (POST /v3/email/send) using an API key.
 *
 * @see https://developers.smtp2go.com/docs/send-an-email
 */
class Smtp2GoTransport extends AbstractTransport
{
    /**
     * Headers SMTP2GO builds itself; forwarding them would duplicate or corrupt the message.
     *
     * @var list<string>
     */
    private const RESERVED_HEADERS = [
        'bcc',
        'cc',
        'content-disposition',
        'content-id',
        'content-transfer-encoding',
        'content-type',
        'date',
        'dkim-signature',
        'from',
        'message-id',
        'mime-version',
        'received',
        'return-path',
        'sender',
        'subject',
        'to',
        'x-smtp2go-api-key',
        'x-smtpapi',
    ];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $apiKey,
        private readonly string $endpoint = 'https://api.smtp2go.com/v3/email/send',
        private readonly int $timeout = 30,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        try {
            $response = $this->http
                ->asJson()
                ->acceptJson()
                ->withHeaders(['X-Smtp2go-Api-Key' => $this->apiKey])
                ->timeout($this->timeout)
                ->post($this->endpoint, $this->payload($email));
        } catch (ConnectionException $e) {
            throw new TransportException(
                sprintf('Could not reach the SMTP2GO API: %s', $e->getMessage()),
                previous: $e,
            );
        }

        $this->assertAccepted($response);

        if ($emailId = $this->emailId($response)) {
            $message->setMessageId($emailId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Email $email): array
    {
        $payload = [
            // The key is sent in the header too; SMTP2GO documents both and accepts either.
            'api_key' => $this->apiKey,
            'sender' => $this->address($this->sender($email)),
            'to' => $this->addresses($email->getTo()),
            'subject' => $email->getSubject() ?? '',
        ];

        if ($payload['to'] === []) {
            // Mail::to() normally populates the To header, but a message addressed only
            // through the envelope (e.g. a bare bcc send) still has to go somewhere.
            $payload['to'] = $this->addresses($this->envelopeRecipients($email));
        }

        if ($cc = $this->addresses($email->getCc())) {
            $payload['cc'] = $cc;
        }

        if ($bcc = $this->addresses($email->getBcc())) {
            $payload['bcc'] = $bcc;
        }

        if (($html = $this->body($email->getHtmlBody())) !== null) {
            $payload['html_body'] = $html;
        }

        if (($text = $this->body($email->getTextBody())) !== null) {
            $payload['text_body'] = $text;
        }

        if (! isset($payload['html_body']) && ! isset($payload['text_body'])) {
            $payload['text_body'] = '';
        }

        [$attachments, $inlines] = $this->parts($email);

        if ($attachments !== []) {
            $payload['attachments'] = $attachments;
        }

        if ($inlines !== []) {
            $payload['inlines'] = $inlines;
        }

        if ($headers = $this->customHeaders($email)) {
            $payload['custom_headers'] = $headers;
        }

        return $payload;
    }

    private function sender(Email $email): Address
    {
        $from = $email->getFrom();

        if ($from !== []) {
            return $from[0];
        }

        if ($sender = $email->getSender()) {
            return $sender;
        }

        throw new TransportException('An SMTP2GO message requires a "from" address.');
    }

    /**
     * @return list<Address>
     */
    private function envelopeRecipients(Email $email): array
    {
        return array_merge($email->getTo(), $email->getCc(), $email->getBcc());
    }

    /**
     * @param  array<int, Address>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_map($this->address(...), $addresses));
    }

    private function address(Address $address): string
    {
        return $address->getName() === ''
            ? $address->getAddress()
            : $address->toString();
    }

    private function body(mixed $body): ?string
    {
        if ($body === null) {
            return null;
        }

        return is_resource($body) ? (string) stream_get_contents($body) : (string) $body;
    }

    /**
     * SMTP2GO keeps embedded images in "inlines" and everything else in "attachments".
     *
     * @return array{0: list<array<string, string>>, 1: list<array<string, string>>}
     */
    private function parts(Email $email): array
    {
        $attachments = [];
        $inlines = [];

        /** @var DataPart $part */
        foreach ($email->getAttachments() as $part) {
            $isInline = $part->getDisposition() === 'inline';

            // Inline parts are referenced from the HTML as cid:<filename>, so the
            // content id has to be the name SMTP2GO stores the part under.
            $filename = $isInline && $part->hasContentId()
                ? $part->getContentId()
                : ($part->getFilename() ?? $part->getName() ?? 'attachment');

            $entry = [
                'filename' => $filename,
                'fileblob' => base64_encode($part->getBody()),
                'mimetype' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            ];

            if ($isInline) {
                $inlines[] = $entry;
            } else {
                $attachments[] = $entry;
            }
        }

        return [$attachments, $inlines];
    }

    /**
     * The API has no reply_to field, so Reply-To and any extra headers ride along here.
     *
     * @return list<array{header: string, value: string}>
     */
    private function customHeaders(Email $email): array
    {
        $headers = [];

        if ($replyTo = $email->getReplyTo()) {
            $headers[] = [
                'header' => 'Reply-To',
                'value' => implode(', ', $this->addresses($replyTo)),
            ];
        }

        foreach ($email->getHeaders()->all() as $header) {
            $name = $header->getName();

            if (in_array(strtolower($name), self::RESERVED_HEADERS, true)) {
                continue;
            }

            if (strtolower($name) === 'reply-to') {
                continue;
            }

            $headers[] = [
                'header' => $name,
                'value' => $header->getBodyAsString(),
            ];
        }

        return $headers;
    }

    private function assertAccepted(Response $response): void
    {
        $body = $response->json();
        $data = is_array($body) ? ($body['data'] ?? $body['email_response'] ?? []) : [];
        $data = is_array($data) ? $data : [];

        if ($response->failed() || isset($data['error']) || isset($data['error_code'])) {
            throw new TransportException(sprintf(
                'SMTP2GO rejected the message (HTTP %d): %s',
                $response->status(),
                $data['error'] ?? $data['error_code'] ?? $this->truncate($response->body()),
            ));
        }

        $failed = (int) ($data['failed'] ?? 0);
        $succeeded = $data['succeeded'] ?? null;

        if ($failed > 0 || $succeeded === 0) {
            $failures = $data['failures'] ?? [];

            throw new TransportException(sprintf(
                'SMTP2GO failed to deliver the message to %d recipient(s): %s',
                $failed,
                is_array($failures) && $failures !== []
                    ? $this->truncate(json_encode($failures, JSON_UNESCAPED_SLASHES) ?: '')
                    : 'no failure detail returned',
            ));
        }
    }

    private function emailId(Response $response): ?string
    {
        $body = $response->json();

        if (! is_array($body)) {
            return null;
        }

        foreach ([$body['data'] ?? null, $body['email_response'] ?? null] as $data) {
            if (is_array($data) && is_string($data['email_id'] ?? null) && $data['email_id'] !== '') {
                return $data['email_id'];
            }
        }

        return null;
    }

    private function truncate(string $value, int $length = 500): string
    {
        return mb_strlen($value) > $length
            ? mb_substr($value, 0, $length).'...'
            : $value;
    }

    public function __toString(): string
    {
        return 'smtp2go://api.smtp2go.com';
    }
}
