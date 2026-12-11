<?php

declare(strict_types=1);

namespace App\Voice;

use App\Chat\CurrentConversation;
use App\Chat\LivePublisher;
use App\Chat\TranscriptBuilder;
use App\Chat\TranscriptEntry;
use App\Entity\Conversation;
use App\Entity\User;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;

/**
 * A turn's answer read aloud, chunk by chunk: the bubble's last text (SpokenText),
 * synthesized with the account's voice the first time a chunk is asked, then kept on disk per turn and voice, so that
 * hearing it again costs nothing. Deleted with the conversation (ConversationDeleter) or the account (UserManager).
 *
 * The call is made as the conversation's, for its turn (CurrentConversation): SharingGuard checks the account's share
 * and the harness's dollars, ModelCallRecorder puts the cost on the account, the conversation and the turn read. The
 * page is then told (LivePublisher): the bubble's "$" and the composer's "Context" (total, share) show that cost at once.
 */
final readonly class TurnSpeech
{
    /*
     * Seconds, all within PHP's 30 for a web request (a fatal error skips "finally": the lock stays until its TTL).
     * The holder's call ends within OpenRouterAudioClient::MAX_DURATION (20), so the lock outlives it; a waiter gives
     * up after LOCK_WAIT, then still has time for its own call (8 + 20 < 30).
     */
    public const int LOCK_TTL = 30;
    public const int LOCK_WAIT = 8;

    public function __construct(
        private TranscriptBuilder $transcript,
        private SpokenText $spoken,
        private AccountSpeech $account,
        private SpeechSynthesizer $synthesizer,
        private CurrentConversation $current,
        private LockFactory $locks,
        private LivePublisher $live,
        private ClockInterface $clock,
        #[Autowire(param: 'app.speech_dir')]
        private string $directory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * The chunks a turn's 🔊 reads; empty when there is nothing to read or no such turn.
     *
     * @return list<string>
     */
    public function chunks(Conversation $conversation, string $turnId): array
    {
        $bubble = array_find(
            $this->transcript->fold($this->transcript->build($conversation)),
            static fn (TranscriptEntry $entry): bool => TranscriptEntry::BUBBLE === $entry->kind && $turnId === $entry->turnId,
        );

        return $bubble instanceof TranscriptEntry ? $this->spoken->chunks($bubble->spokenMarkdown()) : [];
    }

    /**
     * The MP3 file of one chunk, synthesized the first time. Two requests for the same chunk (a click while it is
     * being fetched ahead) wait for each other, LOCK_WAIT at most: it is paid once.
     *
     * @throws \OutOfRangeException                                       when the turn has no such chunk
     * @throws LockConflictedException                                    when the chunk is still being synthesized
     * @throws \Symfony\AI\Platform\Exception\ExceptionInterface          when OpenRouter refuses or fails
     * @throws \Symfony\Contracts\HttpClient\Exception\ExceptionInterface when OpenRouter cannot be reached or answers no JSON
     * @throws \App\Sharing\LimitReached                                  when the account's share or the harness's dollars are spent
     * @throws \InvalidArgumentException                                  without a speech model
     */
    public function path(Conversation $conversation, string $turnId, int $index): string
    {
        $text = $this->chunks($conversation, $turnId)[$index] ?? throw new \OutOfRangeException(\sprintf('No chunk %d to read in turn %s.', $index, $turnId));
        $connector = $this->account->connector();
        $model = (string) $connector->getModel();
        $provider = $connector->getProviders()[0] ?? '';
        $voice = $this->account->voiceOf($conversation->getOwner());

        // The text is in the key: another wording (a translated sentence, another language) is another file.
        $name = \sprintf('%s-%d-%s.mp3', $turnId, $index, hash('xxh3', implode("\0", [$model, $provider, $voice, $text])));
        $path = $this->conversationDirectory($conversation).'/'.$name;
        if (is_file($path)) {
            return $path;
        }

        $lock = $this->locks->createLock(self::lockKey($turnId, $index), self::LOCK_TTL);
        // Not acquire(true): it would wait as long as the lock lives, past PHP's 30 s if its holder died.
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', self::LOCK_WAIT));
        while (!$lock->acquire()) {
            if ($this->clock->now() >= $deadline) {
                throw new LockConflictedException(\sprintf('Chunk %d of turn %s is still being read aloud.', $index, $turnId));
            }
            $this->clock->sleep(0.2);
        }
        try {
            if (!is_file($path)) {
                $this->current->set($conversation, $turnId);
                try {
                    $audio = $this->synthesizer->synthesize($text, $model, $provider, $voice);
                } finally {
                    $this->current->reset();
                }
                $this->filesystem->dumpFile($path, $audio);
                // A reading re-renders the thread: the player keeps playing (speech_controller.js, module scope).
                $this->live->costChanged($conversation);
            }
        } finally {
            $lock->release();
        }

        return $path;
    }

    /** A chunk's lock (turn ids are UUIDs: unique across conversations). */
    public static function lockKey(string $turnId, int $index): string
    {
        return \sprintf('speech.%s.%d', $turnId, $index);
    }

    public function conversationDirectory(Conversation $conversation): string
    {
        return $this->accountDirectory($conversation->getOwner()).'/'.$conversation->getId()->toRfc4122();
    }

    public function accountDirectory(User $owner): string
    {
        return $this->directory.'/'.$owner->getId();
    }
}
