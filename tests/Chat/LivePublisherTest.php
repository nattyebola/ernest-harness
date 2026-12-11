<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\LivePublisher;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Exception\InvalidArgumentException as MercureInvalidArgumentException;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Uid\Uuid;

/**
 * A signal lost to an unreachable hub is logged, never thrown at the caller (a turn).
 */
final class LivePublisherTest extends KernelTestCase
{
    use UsesConnectors;

    public function testAnUnreachableHubIsLoggedNotThrown(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $logs = [];

            public function log(mixed $level, \Stringable|string $message, array $context = []): void
            {
                $this->logs[] = [$level, (string) $message];
            }
        };
        $live = new LivePublisher(new MockHub('http://hub', new StaticTokenProvider('jwt'), static function (): never {
            throw new MercureRuntimeException('Failed to send an update.', 0, new TransportException('Connection refused.'));
        }), $logger);

        $live->refresh($this->conversation(), LivePublisher::CONVERSATION, LivePublisher::turn('0193d1a0-0000-7000-8000-000000000001'));

        self::assertSame([['warning', 'Mercure signal lost (#conversation, #turn-0193d1a0-0000-7000-8000-000000000001): Connection refused.']], $logger->logs);
    }

    /** The hub refuses the token (wrong secret): every signal will fail, so an error, never the turn's failure. */
    public function testAHubRefusingTheTokenIsAnError(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            public function log(mixed $level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };
        $refused = new MockResponse('Unauthorized', ['http_code' => 401]);
        // A well-formed token the hub does not accept.
        $hub = new Hub('http://hub/.well-known/mercure', new StaticTokenProvider('eyJhbGciOiJIUzI1NiJ9.e30.c2lnbmF0dXJl'), httpClient: new MockHttpClient($refused));
        $live = new LivePublisher($hub, $logger);

        $live->refresh($this->conversation(), LivePublisher::CONVERSATION);

        self::assertSame(['error'], $logger->levels);
    }

    /**
     * Anything but a failed delivery (an invalid JWT, a bad URL) is a configuration bug: it must stay loud.
     */
    public function testAConfigurationErrorStillThrows(): void
    {
        $live = new LivePublisher(new MockHub('http://hub', new StaticTokenProvider('jwt'), static function (): never {
            throw new MercureInvalidArgumentException('The provided JWT is not valid.');
        }), new NullLogger());

        $this->expectException(MercureInvalidArgumentException::class);
        $live->refresh($this->conversation(), LivePublisher::CONVERSATION);
    }

    private function conversation(): Conversation
    {
        // The topic needs the owner's id.
        $owner = new User();
        $owner->setEmail('marie@example.com');
        $owner->setPassword('unused');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($owner);
        $entityManager->flush();

        return new Conversation(Uuid::v7(), $owner, 'Bonjour', self::ollama());
    }
}
