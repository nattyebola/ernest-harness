<?php

declare(strict_types=1);

namespace App\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * The messages the worker could not handle: every transport has max_retries 0, so
 * a failure goes straight to the "failed" transport. Read and removed here for the admin section "Failures", never
 * retried: a turn is not idempotent (its question is already stored and the turn closed by FailedTurn), an eval trial
 * costs tokens. What `messenger:failed:show` and `messenger:failed:remove` do, through the same receiver API.
 *
 * Messenger already keeps no stack trace (ErrorDetailsStamp empties it, file and line only), so no call argument is
 * ever shown.
 */
final readonly class FailedMessages
{
    /** Messages listed at most, the oldest ones (the transport's order), shown newest first. */
    public const int LIMIT = 100;

    public function __construct(
        // Typed as a receiver, like TurnQueue: the service is declared as a TransportInterface, and lint:container
        // checks the declared class, not the Doctrine transport behind it.
        #[Autowire(service: 'messenger.transport.failed')]
        private ReceiverInterface $receiver,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function count(): int
    {
        return $this->receiver instanceof MessageCountAwareInterface ? $this->receiver->getMessageCount() : 0;
    }

    /**
     * @return list<FailedMessage> newest first
     */
    public function latest(): array
    {
        $messages = [];
        foreach ($this->listable()?->all(self::LIMIT) ?? [] as $envelope) {
            $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
            if (is_scalar($id)) {
                $messages[] = $this->describe((string) $id, $envelope);
            }
        }

        usort($messages, static fn (FailedMessage $a, FailedMessage $b): int => $b->failedAt <=> $a->failedAt);

        return $messages;
    }

    /**
     * @return bool false when the message was already gone (removed in another tab, from the console)
     */
    public function remove(string $id): bool
    {
        $envelope = $this->listable()?->find($id);
        if (!$envelope instanceof Envelope) {
            return false;
        }

        $this->receiver->reject($envelope);

        return true;
    }

    /**
     * @return int how many were removed
     */
    public function removeAll(): int
    {
        $removed = 0;
        // Batch by batch: all() without a limit would load every body at once.
        while ([] !== $batch = iterator_to_array($this->listable()?->all(self::LIMIT) ?? [], false)) {
            foreach ($batch as $envelope) {
                $this->receiver->reject($envelope);
                ++$removed;
            }
        }

        return $removed;
    }

    private function listable(): ?ListableReceiverInterface
    {
        return $this->receiver instanceof ListableReceiverInterface ? $this->receiver : null;
    }

    private function describe(string $id, Envelope $envelope): FailedMessage
    {
        $message = $envelope->getMessage();
        $failedAt = $envelope->last(RedeliveryStamp::class)?->getRedeliveredAt();
        $transport = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();

        // A message whose class changed since it failed (no backward compatibility during development): the receiver
        // hands back the decoding error instead, still removable.
        if ($message instanceof MessageDecodingFailedException) {
            return new FailedMessage($id, null, $transport, null, null, $message->getMessage(), null);
        }

        $error = $envelope->last(ErrorDetailsStamp::class);
        $flat = $error?->getFlattenException();

        return new FailedMessage(
            $id,
            new \ReflectionClass($message)->getShortName(),
            $transport,
            null === $failedAt ? null : \DateTimeImmutable::createFromInterface($failedAt),
            $error?->getExceptionClass(),
            $error?->getExceptionMessage() ?? '',
            null === $flat ? null : $this->location($flat),
            null === $flat ? [] : array_values(array_map(fn (FlattenException $cause): array => [
                'class' => $cause->getClass(),
                'message' => $cause->getMessage(),
                'location' => $this->location($cause),
            ], $flat->getAllPrevious())),
        );
    }

    /**
     * "src/Chat/TurnRunner.php:212": the project's directory left out, vendor paths kept as they are below it.
     */
    private function location(FlattenException $exception): string
    {
        $file = $exception->getFile();
        $prefix = rtrim($this->projectDir, '/').'/';

        return (str_starts_with($file, $prefix) ? substr($file, \strlen($prefix)) : $file).':'.$exception->getLine();
    }
}
