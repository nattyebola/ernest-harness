<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Conversation;
use App\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ConversationTest extends TestCase
{
    public function testATitleFitsItsColumnInCodePoints(): void
    {
        // Flags are two code points each: cut in graphemes, 120 of them would be 240.
        $conversation = new Conversation(Uuid::v7(), new User(), str_repeat("\u{1F1EB}\u{1F1F7}", 100), 'ollama');

        self::assertLessThanOrEqual(Conversation::TITLE_LENGTH, mb_strlen($conversation->getTitle()));
        self::assertStringEndsWith('…', $conversation->getTitle());
    }

    public function testAShortTitleIsKeptTrimmed(): void
    {
        self::assertSame('Les volcans', new Conversation(Uuid::v7(), new User(), '  Les volcans ', 'ollama')->getTitle());
    }
}
