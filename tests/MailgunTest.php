<?php

namespace EuBourne\LaravelMailgun\Tests;

use EuBourne\LaravelMailgun\API\MailgunApiClient;
use EuBourne\LaravelMailgun\Mail\TestMail;
use EuBourne\LaravelMailgun\MailgunServiceProvider;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;
use Mailgun\HttpClient\HttpClientConfigurator;
use Nyholm\Psr7\Response;
use Orchestra\Testbench\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Mailer\Exception\TransportException;

final class MailgunTest extends TestCase
{
    private const RECIPIENT = 'recipient@example.test';

    /** @var list<RequestInterface> */
    private array $requests = [];

    private int $responseStatus = 200;

    protected function getPackageProviders($app): array
    {
        return [MailgunServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'mail.default' => 'transactional',
            'mail.from' => ['address' => 'sender@example.test', 'name' => 'Package Tests'],
            'mail.mailers.transactional' => ['transport' => 'mailgun-api', 'domain' => 'tx.example.test'],
            'mail.mailers.promotional' => ['transport' => 'mailgun-api', 'domain' => 'promo.example.test'],
            'mail.whitelist' => [self::RECIPIENT],
            'services.mailgun-api.secret' => 'fake-api-key',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturnCallback(function (RequestInterface $request): Response {
            $this->requests[] = $request;

            return new Response(
                $this->responseStatus,
                ['Content-Type' => 'application/json'],
                $this->responseStatus === 200
                    ? '{"id":"<test@example.test>","message":"Queued. Thank you."}'
                    : '{"message":"Synthetic API rejection"}',
            );
        });

        $config = (new HttpClientConfigurator())
            ->setApiKey('fake-api-key')
            ->setEndpoint('https://api.example.test')
            ->setHttpClient($httpClient);

        $this->app->instance(MailgunApiClient::class, new MailgunApiClient($config));
    }

    public function testItRoutesMailToTheSelectedDomainAndBuildsTheMailgunRequest(): void
    {
        $mailable = $this->message()->mailer('transactional')
            ->attachData('attachment contents', 'summary.txt', ['mime' => 'text/plain'])
            ->metadata('source', 'integration-test');

        $mailer = Mail::mailer('promotional');
        self::assertInstanceOf(SentMessage::class, $mailer->to(self::RECIPIENT)->send($mailable));
        self::assertInstanceOf(SentMessage::class, $mailer->to(self::RECIPIENT)->send($this->message()));

        self::assertCount(2, $this->requests);
        self::assertSame('/v3/tx.example.test/messages', $this->requests[0]->getUri()->getPath());
        self::assertSame('/v3/promo.example.test/messages', $this->requests[1]->getUri()->getPath());

        $payload = (string) $this->requests[0]->getBody();
        self::assertStringContainsString(self::RECIPIENT, $payload);
        self::assertStringContainsString('Compatibility test email', $payload);
        self::assertStringContainsString('name="o:tag"', $payload);
        self::assertStringContainsString('name="v:source"', $payload);
        self::assertStringContainsString('integration-test', $payload);
        self::assertStringContainsString('filename="summary.txt"', $payload);
        self::assertStringContainsString('attachment contents', $payload);
    }

    public function testItPreservesTheMailerAndQueueForQueuedAndDelayedMail(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects(self::once())->method('pushOn')->with(
            'outgoing', self::callback(fn (SendQueuedMailable $job) => $job->mailable->mailer === 'promotional')
        );
        $queue->expects(self::once())->method('laterOn')->with(
            'scheduled', 120, self::callback(fn (SendQueuedMailable $job) => $job->mailable->mailer === 'transactional')
        );

        $factory = $this->createStub(QueueFactory::class);
        $factory->method('connection')->willReturn($queue);
        $this->app->instance('queue', $factory);
        $mailer = Mail::mailer('promotional');

        $mailer->queue($this->message()->to(self::RECIPIENT), TestQueue::Outgoing);
        $mailer->later(120, $this->message()->to(self::RECIPIENT)->mailer('transactional'), 'scheduled');

        self::assertSame([], $this->requests);
    }

    public function testItResolvesTheClientWithoutACustomEndpoint(): void
    {
        $this->app->forgetInstance(MailgunApiClient::class);

        self::assertInstanceOf(MailgunApiClient::class, $this->app->make(MailgunApiClient::class));
    }

    public function testItReportsApiFailuresAsMailTransportExceptions(): void
    {
        $this->responseStatus = 400;

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Synthetic API rejection');

        Mail::to(self::RECIPIENT)->send($this->message());
    }

    public function testArtisanSendsOnlyToWhitelistedRecipients(): void
    {
        $this->artisan('mail:send', ['address' => 'outside@example.test'])
            ->expectsOutputToContain('is not allowed to send emails to')
            ->assertSuccessful();
        self::assertSame([], $this->requests);

        $this->artisan('mail:send', ['address' => self::RECIPIENT, '--mailer' => 'promotional'])
            ->expectsOutputToContain('Email has been sent to ' . self::RECIPIENT)
            ->assertSuccessful();

        self::assertCount(1, $this->requests);
        self::assertSame('/v3/promo.example.test/messages', $this->requests[0]->getUri()->getPath());
    }

    private function message(): TestMail
    {
        return new TestMail([
            'from' => ['address' => 'sender@example.test', 'name' => 'Package Tests'],
            'subject' => 'Compatibility test email',
            'body' => '<p>Mailgun test body</p>',
            'cc' => [],
            'bcc' => [],
            'tag' => ['compatibility'],
        ]);
    }
}

enum TestQueue: string
{
    case Outgoing = 'outgoing';
}
