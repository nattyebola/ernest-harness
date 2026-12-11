<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\ConversationHit;
use App\Chat\ConversationSearch;
use App\Chat\FailedTurn;
use App\Chat\TurnRetry;
use App\Context\ConversationPreferences;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Full-text search on histories written by the real message store: the generated column depends on symfony/ai's
 * JSON format (class names as types, debt C1), which a change would empty without an error.
 */
final class ConversationSearchTest extends KernelTestCase
{
    use UsesConnectors;

    private ConversationSearch $search;
    private User $owner;

    protected function setUp(): void
    {
        $this->search = self::getContainer()->get(ConversationSearch::class);
        $this->owner = $this->user('search@example.test');
    }

    public function testStemsAndAccentsAreIgnoredAndTheMatchingMessageIsGiven(): void
    {
        $answer = Message::ofAssistant('Ton **équipe** a dessiné un `volcan` en éruption, avec la lave qui coule.');
        $conversation = $this->conversationOf($this->owner, 'Volcans', 'fr', [
            Message::ofUser('Comment dessiner un volcan ?'),
            $answer,
            Message::ofUser('Merci !'),
            Message::ofAssistant('Avec plaisir.'),
        ]);

        $hits = $this->search->of($this->owner, 'equipe dessiner');

        self::assertCount(1, $hits);
        self::assertSame($conversation->getId()->toRfc4122(), $hits[0]->conversationId);
        self::assertSame('Volcans', $hits[0]->title);
        self::assertSame($answer->getId()->toRfc4122(), $hits[0]->messageId, 'The message holding both words.');
        self::assertSame(['équipe', 'dessiné'], $this->marked($hits[0]), 'The words as written, marked.');
        self::assertStringNotContainsString('**', implode('', array_column($hits[0]->excerptParts(), 'text')), 'Plain text, no Markdown marks.');
        self::assertStringContainsString(' volcan ', implode('', array_column($hits[0]->excerptParts(), 'text')));
    }

    public function testTheWordBeingTypedIsAPrefix(): void
    {
        $this->conversationOf($this->owner, 'Forêt', 'fr', [
            Message::ofUser('Le petit du sanglier ?'),
            Message::ofAssistant("C'est le marcassin, rayé pour se camoufler dans les feuilles, comme l'écureuil."),
        ]);

        $hits = $this->search->of($this->owner, 'marca');
        self::assertCount(1, $hits, 'The last word while typing.');
        self::assertSame(['marcassin'], $this->marked($hits[0]), 'The whole word found is marked.');
        self::assertCount(1, $this->search->of($this->owner, 'sanglier marca'), 'After whole words.');
        self::assertCount(1, $this->search->of($this->owner, "sanglier l'ecur"), 'After an apostrophe, accents left out.');
        self::assertCount(1, $this->search->of($this->owner, 'feuil'), 'Stemmed like the index: feuil:* finds feuilles.');
        self::assertSame([], $this->search->of($this->owner, 'marca '), 'A space after it: a finished word, matched whole.');
        self::assertSame([], $this->search->of($this->owner, 'marca sanglier'), 'Only the last word is a prefix.');
        self::assertSame([], $this->search->of($this->owner, '"le marca'), 'Not inside an open "phrase".');
        self::assertSame([], $this->search->of($this->owner, 'ma'), 'Too short to be a prefix.');
        self::assertCount(1, $this->search->of($this->owner, 'sanglier -marca'), 'An exclusion stays a whole word.');
        self::assertSame([], $this->search->of($this->owner, 'sanglier -marcassin'));
    }

    public function testOnlyTheQuestionsAndTheAgentsTextsAreSearched(): void
    {
        $call = new ToolCall('call_1', 'run_command', ['command' => 'cat scratch/notes.txt']);
        $retry = new TurnRetry('empty_answer')->message('Réponds avec un texte (pingouin).');
        $failure = Message::ofAssistant('Le tour a échoué (pingouin).');
        $failure->getMetadata()->add(FailedTurn::METADATA_KEY, 'failed');
        $this->conversationOf($this->owner, 'Notes', 'fr', [
            Message::ofUser('Lis mes notes'),
            Message::ofAssistant("Je lis le fichier.\n\n```bash\ncat scratch/notes.txt # pingouin\n```", $call),
            Message::ofToolCall($call, 'Le pingouin vit en Antarctique.'),
            $retry,
            Message::ofAssistant("Voici un exemple :\n\n```python\nprint('pingouin')\n```\n\nC'est fait."),
            $failure,
        ]);

        self::assertSame([], $this->search->of($this->owner, 'pingouin'), 'Command outputs, fenced blocks, retries and failure notes are not searched.');
        self::assertCount(1, $this->search->of($this->owner, 'fichier'), 'The text around a block is.');
    }

    public function testATitleWeighsMoreThanAMessageAndMayBeFoundAlone(): void
    {
        $inMessage = $this->conversationOf($this->owner, 'Notes', 'fr', [
            Message::ofUser('Parle-moi des dinosaures'),
            Message::ofAssistant('Les dinosaures ont vécu il y a très longtemps.'),
        ]);
        $inTitle = $this->conversationOf($this->owner, 'Les dinosaures', 'fr', [
            Message::ofUser('Raconte une histoire'),
            Message::ofAssistant('Il était une fois…'),
        ]);

        $hits = $this->search->of($this->owner, 'dinosaure');

        self::assertSame([$inTitle->getId()->toRfc4122(), $inMessage->getId()->toRfc4122()], array_map(static fn (ConversationHit $hit): string => $hit->conversationId, $hits));
        self::assertNull($hits[0]->messageId, 'Found by its title only: no message to open on.');
        self::assertSame([], $hits[0]->excerptParts());
    }

    public function testAConversationInEnglishIsFoundInItsOwnLanguage(): void
    {
        $this->conversationOf($this->owner, 'Art', 'en', [
            Message::ofUser('Show me some drawings'),
            Message::ofAssistant('Here are three drawings of horses.'),
        ]);

        self::assertCount(1, $this->search->of($this->owner, 'horse drawing'), 'English stems: horses, drawings.');
    }

    public function testAnotherAccountsConversationsAreNeverFound(): void
    {
        $this->conversationOf($this->user('other@example.test'), 'Secret', 'fr', [
            Message::ofUser('Mon secret est une licorne'),
            Message::ofAssistant('Je garde ta licorne secrète.'),
        ]);

        self::assertSame([], $this->search->of($this->owner, 'licorne'));
        self::assertSame([], $this->search->of($this->owner, 'secret'));
    }

    public function testABlankQueryOrOneWithoutWordsFindsNothing(): void
    {
        $this->conversationOf($this->owner, 'Le chat', 'fr', [Message::ofUser('Le chat'), Message::ofAssistant('Un chat.')]);

        self::assertSame([], $this->search->of($this->owner, '   '));
        self::assertSame([], $this->search->of($this->owner, 'le la les'), 'Stop words only.');
        self::assertSame([], $this->search->of($this->owner, '<script>'), 'No word, no error.');
    }

    public function testTheExcerptIsTextNeverHtml(): void
    {
        $this->conversationOf($this->owner, 'HTML', 'fr', [
            Message::ofUser('Est-ce que 1 < 2 & la grenouille <b>saute</b> ?'),
            Message::ofAssistant('Oui.'),
        ]);

        $parts = $this->search->of($this->owner, 'grenouille')[0]->excerptParts();

        // ts_headline drops tags, keeps the rest as typed: the template escapes it (ConversationListSearchTest).
        self::assertSame('Est-ce que 1 < 2 & la ', $parts[0]['text']);
        self::assertSame(['text' => 'grenouille', 'marked' => true], $parts[1]);
    }

    /**
     * @return list<string>
     */
    private function marked(ConversationHit $hit): array
    {
        return array_values(array_map(
            static fn (array $part): string => $part['text'],
            array_filter($hit->excerptParts(), static fn (array $part): bool => $part['marked']),
        ));
    }

    /**
     * @param list<MessageInterface> $messages
     */
    private function conversationOf(User $owner, string $title, string $locale, array $messages): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, $title, self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(MessageStoreInterface::class)->save(
            ConversationPreferences::apply(MessageBag::forId($conversation->getId(), ...$messages), $locale, 'Europe/Paris'),
        );

        return $conversation;
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'a-strong-password');
        $users->save($user);

        return $user;
    }
}
